<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QueryPress_Metaboxes {

	const NONCE_ACTION = 'querypress_save_record';
	const NONCE_NAME   = 'querypress_record_nonce';
	const FIELD_NAME   = 'querypress_meta';

	public static function init() {
		add_action( 'add_meta_boxes_' . QueryPress_Plugin::CPT, array( __CLASS__, 'add_metabox' ) );
		add_action( 'save_post_' . QueryPress_Plugin::CPT, array( __CLASS__, 'save_metabox' ), 10, 2 );
	}

	public static function add_metabox() {
		/* translators: %s: singular name of the records, e.g. "Business". */
		$title = sprintf( __( '%s details', 'paco-live-search' ), QueryPress_Plugin::get_setting( 'label_singular' ) );

		add_meta_box(
			'querypress_record_fields',
			$title,
			array( __CLASS__, 'render_metabox' ),
			QueryPress_Plugin::CPT,
			'normal',
			'high'
		);
	}

	/* ---------------------------------------------------------------------
	 * Render
	 * ------------------------------------------------------------------ */

	public static function render_metabox( $post ) {
		$fields = QueryPress_Plugin::get_fields();

		if ( empty( $fields ) ) {
			echo '<p>' . esc_html__( 'No fields have been defined yet.', 'paco-live-search' );

			if ( current_user_can( 'manage_options' ) ) {
				printf(
					' <a href="%s">%s</a>',
					esc_url( admin_url( 'admin.php?page=' . QueryPress_Admin::PAGE_FIELDS ) ),
					esc_html__( 'Create your first field', 'paco-live-search' )
				);
			}

			echo '</p>';
			return;
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		echo '<table class="form-table" role="presentation">';

		foreach ( $fields as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}

			$key   = $field['key'];
			$label = isset( $field['label'] ) ? $field['label'] : $key;
			$value = get_post_meta( $post->ID, QueryPress_Plugin::get_meta_key( $key ), true );
			$id    = 'querypress_field_' . $key;
			$name  = self::FIELD_NAME . '[' . $key . ']';

			echo '<tr>';
			echo '<th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th>';
			echo '<td>';
			self::render_input( $field, $value, $id, $name );
			echo '</td>';
			echo '</tr>';
		}

		echo '</table>';
	}

	/**
	 * Prints the input for one field. Add-ons render their own types through the action.
	 */
	private static function render_input( $field, $value, $id, $name ) {
		$type = isset( $field['type'] ) ? $field['type'] : 'text';

		switch ( $type ) {
			case 'number':
				printf(
					'<input type="number" step="any" inputmode="decimal" name="%1$s" id="%2$s" value="%3$s" class="regular-text">',
					esc_attr( $name ),
					esc_attr( $id ),
					esc_attr( $value )
				);
				break;

			case 'text':
				printf(
					'<input type="text" name="%1$s" id="%2$s" value="%3$s" class="regular-text">',
					esc_attr( $name ),
					esc_attr( $id ),
					esc_attr( $value )
				);
				break;

			default:
				/**
				 * Renders the input of a field type added by an add-on.
				 *
				 * @param array  $field Field definition.
				 * @param mixed  $value Saved value.
				 * @param string $id    HTML id to use.
				 * @param string $name  HTML name to use.
				 */
				do_action( 'querypress_render_field_input', $field, $value, $id, $name );
		}
	}

	/* ---------------------------------------------------------------------
	 * Save
	 * ------------------------------------------------------------------ */

	public static function save_metabox( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || QueryPress_Plugin::CPT !== $post->post_type ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// The array is unslashed here; each value is sanitized below, field by field.
		$submitted = ( isset( $_POST[ self::FIELD_NAME ] ) && is_array( $_POST[ self::FIELD_NAME ] ) ) ? wp_unslash( $_POST[ self::FIELD_NAME ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		foreach ( QueryPress_Plugin::get_fields() as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}

			$key = $field['key'];

			// Only touch fields that were actually in the form. A field created after the
			// editor was opened must not have its value wiped by this save.
			if ( ! array_key_exists( $key, $submitted ) ) {
				continue;
			}

			$raw      = is_scalar( $submitted[ $key ] ) ? trim( (string) $submitted[ $key ] ) : '';
			$value    = self::sanitize_value( $field, $raw );
			$meta_key = QueryPress_Plugin::get_meta_key( $key );

			if ( '' === $value ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
			}
		}

		/**
		 * Fires after the field values of a record were saved.
		 * The search index will hook here.
		 *
		 * @param int $post_id Record ID.
		 */
		do_action( 'querypress_record_saved', $post_id );
	}

	/**
	 * Cleans one value according to the field type. Returns '' when it is not valid.
	 *
	 * @param array  $field Field definition.
	 * @param string $raw   Unslashed, trimmed value.
	 * @return string
	 */
	private static function sanitize_value( $field, $raw ) {
		$type = isset( $field['type'] ) ? $field['type'] : 'text';

		if ( 'number' === $type ) {
			// Accept "19,99" (for imports and pasted values) as 19.99.
			if ( preg_match( '/^-?\d+,\d+$/', $raw ) ) {
				$raw = str_replace( ',', '.', $raw );
			}
			$value = preg_match( '/^-?\d+(\.\d+)?$/', $raw ) ? $raw : '';
		} else {
			$value = sanitize_text_field( $raw );
		}

		/**
		 * Lets add-ons sanitize their own field types.
		 *
		 * @param string $value Sanitized value.
		 * @param array  $field Field definition.
		 * @param string $raw   Original value.
		 */
		return (string) apply_filters( 'querypress_sanitize_field_value', $value, $field, $raw );
	}
}