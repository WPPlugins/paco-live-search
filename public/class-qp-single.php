<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Record page: shows the fields of the record (and its categories) with the content.
 */
class QueryPress_Single {

	public static function init() {
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 ); // After the shortcode registered the style.
	}

	public static function enqueue_assets() {
		if ( ! is_singular( QueryPress_Plugin::CPT ) ) {
			return;
		}

		wp_enqueue_style( QueryPress_Shortcode::STYLE_HANDLE );

		wp_enqueue_script(
			'querypress-back',
			QUERYPRESS_URL . 'public/js/back-link.js',
			array(),
			QUERYPRESS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Page where the "Back to results" link goes when the visitor does not come from the site itself.
	 * Empty if none was chosen in the settings (or it is not published).
	 */
	private static function get_results_url() {
		$page_id = (int) QueryPress_Plugin::get_setting( 'results_page' );

		if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
			return (string) get_permalink( $page_id );
		}

		return '';
	}

	/**
	 * Adds the attributes block to the content of a record page.
	 */
	public static function filter_content( $content ) {
		if ( is_admin() || is_feed() || ! is_singular( QueryPress_Plugin::CPT ) || ! is_main_query() ) {
			return $content;
		}

		// WordPress builds automatic excerpts by running the content filters: keep the block out of them.
		if ( doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) ) {
			return $content;
		}

		// Only the record being shown (not other posts that the theme may print on the page).
		$post_id = get_the_ID();
		if ( ! $post_id || get_queried_object_id() !== $post_id ) {
			return $content;
		}

		if ( post_password_required( $post_id ) ) {
			return $content;
		}

		$html = self::get_attributes_html( $post_id );
		if ( '' === $html ) {
			return $content;
		}

		// 'before' (default) puts the data above the description; 'after' puts it below.
		$position = apply_filters( 'querypress_single_position', 'before' );

		return ( 'after' === $position ) ? $content . $html : $html . $content;
	}

	private static function get_attributes_html( $post_id ) {
		$rows = array();

		foreach ( QueryPress_Plugin::get_fields() as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}

			$value = get_post_meta( $post_id, QueryPress_Plugin::get_meta_key( $field['key'] ), true );

			if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				continue;
			}

			$rows[] = array(
				'key'   => $field['key'],
				'label' => isset( $field['label'] ) ? $field['label'] : $field['key'],
				'value' => QueryPress_Plugin::format_field_value( $field, (string) $value ),
				'html'  => QueryPress_Plugin::format_field_value_html( $field, (string) $value, 'single', $post_id ),
			);
		}

		$terms = get_the_terms( $post_id, QueryPress_Plugin::TAXONOMY );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$rows[] = array(
				'key'   => '_category',
				'label' => __( 'Category', 'paco-live-search' ),
				'value' => implode( ', ', wp_list_pluck( $terms, 'name' ) ),
			);
		}

		/**
		 * Lets you change, reorder or remove the rows shown on the record page.
		 *
		 * @param array $rows    Each row: key, label, value (plain text, it is escaped on output)
		 *                       and, optionally, html (shown instead of value, filtered with wp_kses_post()).
		 * @param int   $post_id Record ID.
		 */
		$rows = apply_filters( 'querypress_single_attributes', $rows, $post_id );

		if ( empty( $rows ) ) {
			return '';
		}

		/* translators: %s: singular name of the records, e.g. "Business". */
		$title       = sprintf( __( '%s details', 'paco-live-search' ), QueryPress_Plugin::get_setting( 'label_singular' ) );
		$results_url = self::get_results_url();

		ob_start();
		?>
		<div class="qp-container qp-single">
			<?php // Hidden until the script finds the page the visitor came from (or until a results page is set). ?>
			<p class="qp-back"<?php echo '' === $results_url ? ' hidden' : ''; ?>><a href="<?php echo esc_url( '' === $results_url ? '#' : $results_url ); ?>" data-qp-back><span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Back to results', 'paco-live-search' ); ?></a></p>
			<h2 class="qp-attributes-title"><?php echo esc_html( $title ); ?></h2>
			<dl class="qp-attributes">
				<?php foreach ( $rows as $row ) : ?>
					<div class="qp-attribute">
						<dt><?php echo esc_html( $row['label'] ); ?></dt>
						<dd><?php echo isset( $row['html'] ) ? wp_kses_post( $row['html'] ) : esc_html( $row['value'] ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</div>
		<?php
		return ob_get_clean();
	}
}
