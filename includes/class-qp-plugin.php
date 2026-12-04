<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QueryPress_Plugin {

	const OPTION_FIELDS   = 'querypress_fields';
	const OPTION_SETTINGS = 'querypress_settings';
	const CPT             = 'querypress_record';
	const TAXONOMY        = 'querypress_category';
	const META_PREFIX     = '_querypress_';
	const MENU_SLUG       = 'querypress';

	/**
	 * Boots the plugin. Runs on plugins_loaded.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_content_types' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite' ), 20 );

		QueryPress_Shortcode::init();

		if ( is_admin() ) {
			QueryPress_Admin::init();
			QueryPress_Metaboxes::init();
		}

		// Hook for add-ons (e.g. the paid version).
		do_action( 'querypress_loaded' );
	}

	public static function activate() {
		// The CPT is not registered yet in this request, so do it by hand before flushing.
		self::register_content_types();
		flush_rewrite_rules();

		if ( false === get_option( self::OPTION_FIELDS ) ) {
			add_option( self::OPTION_FIELDS, array(), '', 'no' ); // Not needed on every page load.
		}
		if ( false === get_option( self::OPTION_SETTINGS ) ) {
			add_option( self::OPTION_SETTINGS, array(), '', 'yes' ); // Needed on every request.
		}
	}

	public static function deactivate() {
		flush_rewrite_rules();
	}

	/**
	 * Flushes rewrite rules on the request after the slug was changed.
	 * The flag lives inside the settings option, which is already loaded,
	 * so this costs no extra database query.
	 */
	public static function maybe_flush_rewrite() {
		$settings = get_option( self::OPTION_SETTINGS, array() );

		if ( is_array( $settings ) && ! empty( $settings['needs_flush'] ) ) {
			flush_rewrite_rules();
			unset( $settings['needs_flush'] );
			update_option( self::OPTION_SETTINGS, $settings, true );
		}
	}

	/**
	 * Default settings. Labels are translatable, so they are computed at runtime
	 * instead of being stored.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'slug'                     => 'directory',
			'label_singular'           => __( 'Record', 'paco-live-search' ),
			'label_plural'             => __( 'Records', 'paco-live-search' ),
			'results_per_page'         => 10,
			'results_page'             => 0,
			'delete_data_on_uninstall' => 0,
		);
	}

	/**
	 * Saved settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();

		// An empty text must not override the default.
		foreach ( array( 'slug', 'label_singular', 'label_plural' ) as $key ) {
			if ( isset( $saved[ $key ] ) && '' === trim( (string) $saved[ $key ] ) ) {
				unset( $saved[ $key ] );
			}
		}

		return wp_parse_args( $saved, self::get_defaults() );
	}

	public static function get_setting( $key ) {
		$settings = self::get_settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	public static function register_content_types() {
		$settings = self::get_settings();

		$slug = sanitize_title( $settings['slug'] );
		if ( '' === $slug ) {
			$slug = 'directory';
		}

		$singular = $settings['label_singular'];
		$plural   = $settings['label_plural'];

		/* translators: %s: singular name of the records, e.g. "Business". */
		$add_new_item = __( 'Add New %s', 'paco-live-search' );
		/* translators: %s: singular name of the records. */
		$edit_item = __( 'Edit %s', 'paco-live-search' );
		/* translators: %s: singular name of the records. */
		$new_item = __( 'New %s', 'paco-live-search' );
		/* translators: %s: singular name of the records. */
		$view_item = __( 'View %s', 'paco-live-search' );
		/* translators: %s: plural name of the records. */
		$search_items = __( 'Search %s', 'paco-live-search' );
		/* translators: %s: plural name of the records. */
		$not_found = __( 'No %s found', 'paco-live-search' );
		/* translators: %s: plural name of the records. */
		$not_found_trash = __( 'No %s found in the trash', 'paco-live-search' );

		$labels = array(
			'name'               => $plural,
			'singular_name'      => $singular,
			'menu_name'          => $plural,
			'all_items'          => $plural,
			'add_new'            => __( 'Add New', 'paco-live-search' ),
			'add_new_item'       => sprintf( $add_new_item, $singular ),
			'edit_item'          => sprintf( $edit_item, $singular ),
			'new_item'           => sprintf( $new_item, $singular ),
			'view_item'          => sprintf( $view_item, $singular ),
			'search_items'       => sprintf( $search_items, $plural ),
			'not_found'          => sprintf( $not_found, $plural ),
			'not_found_in_trash' => sprintf( $not_found_trash, $plural ),
		);

		$args = array(
			'labels'          => $labels,
			'public'          => true,
			'show_in_rest'    => true,
			'show_in_menu'    => self::MENU_SLUG,
			'supports'        => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
			'has_archive'     => false,
			'rewrite'         => array(
				'slug'       => $slug,
				'with_front' => false,
			),
			'capability_type' => 'post',
			'map_meta_cap'    => true,
		);

		register_post_type( self::CPT, apply_filters( 'querypress_cpt_args', $args ) );

		$tax_labels = array(
			'name'          => __( 'Categories', 'paco-live-search' ),
			'singular_name' => __( 'Category', 'paco-live-search' ),
			'add_new_item'  => __( 'Add New Category', 'paco-live-search' ),
		);

		$tax_args = array(
			'labels'            => $tax_labels,
			'hierarchical'      => true,
			'public'            => false,
			'show_ui'           => true,
			'show_admin_column' => true,
			'show_in_rest'      => true,
			'show_in_nav_menus' => false,
			'rewrite'           => false,
		);

		register_taxonomy( self::TAXONOMY, self::CPT, apply_filters( 'querypress_taxonomy_args', $tax_args ) );
	}

	/**
	 * Allowed field types (key => label). Add-ons can extend this list.
	 *
	 * @return array
	 */
	public static function get_field_types() {
		$types = array(
			'text'   => __( 'Text', 'paco-live-search' ),
			'number' => __( 'Number', 'paco-live-search' ),
		);

		return apply_filters( 'querypress_field_types', $types );
	}

	/**
	 * All user-defined fields.
	 *
	 * @return array
	 */
	public static function get_fields() {
		$fields = get_option( self::OPTION_FIELDS, array() );
		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Definition of a single field by its key.
	 *
	 * @param string $key Field key.
	 * @return array|null
	 */
	public static function get_field( $key ) {
		foreach ( self::get_fields() as $field ) {
			if ( isset( $field['key'] ) && $field['key'] === $key ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * Post meta key used to store a field value.
	 *
	 * @param string $field_key Field key.
	 * @return string
	 */
	public static function get_meta_key( $field_key ) {
		return self::META_PREFIX . $field_key;
	}

	/**
	 * Text to show for a field value: number fields get thousands separators
	 * (according to the site language) and every field gets its prefix and suffix.
	 * Used by the result cards and the record page. The result is plain text: escape it on output.
	 *
	 * @param array  $field Field definition.
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function format_field_value( $field, $value ) {
		$raw  = trim( (string) $value );
		$text = $raw;
		$type = isset( $field['type'] ) ? $field['type'] : 'text';

		if ( 'number' === $type && preg_match( '/^-?\d+(\.\d+)?$/', $raw ) ) {
			$decimals = 0;
			$dot      = strpos( $raw, '.' );

			if ( false !== $dot ) {
				$decimals = min( 6, strlen( rtrim( substr( $raw, $dot + 1 ), '0' ) ) );
			}

			$text = number_format_i18n( (float) $raw, $decimals );
		}

		$nbsp   = "\xC2\xA0"; // Non-breaking space: the unit never ends up alone on the next line.
		$prefix = isset( $field['prefix'] ) ? trim( (string) $field['prefix'] ) : '';
		$suffix = isset( $field['suffix'] ) ? trim( (string) $field['suffix'] ) : '';

		if ( '' !== $prefix ) {
			$text = $prefix . $nbsp . $text;
		}
		if ( '' !== $suffix ) {
			$text = $text . $nbsp . $suffix;
		}

		/**
		 * Lets you change how a value is shown.
		 *
		 * @param string $text  Text to show.
		 * @param array  $field Field definition.
		 * @param string $raw   Stored value.
		 */
		return apply_filters( 'querypress_format_field_value', $text, $field, $raw );
	}

	/**
	 * A field value ready to print as HTML: the formatted text, escaped, which add-ons
	 * may turn into a link or add an icon to. Only safe HTML is kept.
	 *
	 * @param array  $field   Field definition.
	 * @param string $raw     Stored value.
	 * @param string $context Where it is shown: 'card' (results) or 'single' (record page).
	 * @param int    $post_id Record ID.
	 * @return string
	 */
	public static function format_field_value_html( $field, $raw, $context = 'card', $post_id = 0 ) {
		$html = esc_html( self::format_field_value( $field, $raw ) );

		/**
		 * Lets you change the HTML of a value, for example to make a phone number a link.
		 * The text arrives already escaped; the result is filtered with wp_kses_post().
		 *
		 * @param string $html    Escaped text of the value.
		 * @param array  $field   Field definition.
		 * @param string $raw     Stored value.
		 * @param string $context 'card' or 'single'.
		 * @param int    $post_id Record ID.
		 */
		$html = apply_filters( 'querypress_field_value_html', $html, $field, $raw, $context, (int) $post_id );

		return wp_kses_post( (string) $html );
	}
}
