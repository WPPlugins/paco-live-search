<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The public search form uses GET and changes no data, so no nonce is needed.
// phpcs:disable WordPress.Security.NonceVerification.Recommended

class QueryPress_Shortcode {

	const TAG                = 'querypress';
	const STYLE_HANDLE       = 'querypress-public';
	const SCRIPT_HANDLE      = 'querypress-live';
	const REST_NAMESPACE     = 'querypress/v1';
	const PARAM_SEARCH       = 'qp_search';
	const PARAM_FILTER       = 'qp_filter';
	const PARAM_RANGE        = 'qp_range';
	const PARAM_CAT          = 'qp_cat';
	const PARAM_PAGE         = 'qp_page';
	const MAX_SELECT_OPTIONS = 50;

	public static function init() {
		add_shortcode( self::TAG, array( __CLASS__, 'render_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'filter_robots' ) );
	}

	/* ---------------------------------------------------------------------
	 * Assets and SEO
	 * ------------------------------------------------------------------ */

	public static function register_assets() {
		wp_register_style( self::STYLE_HANDLE, QUERYPRESS_URL . 'public/css/public.css', array(), QUERYPRESS_VERSION );

		wp_register_script(
			self::SCRIPT_HANDLE,
			QUERYPRESS_URL . 'public/js/live-search.js',
			array(),
			QUERYPRESS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.QueryPressLive = ' . wp_json_encode(
				array(
					// Relative URL: it works even if the site is opened with and without "www".
					'endpoint' => wp_make_link_relative( rest_url( self::REST_NAMESPACE . '/search' ) ),
					'delay'    => 250,
				)
			) . ';',
			'before'
		);

		// Load the CSS only on pages that contain the shortcode.
		if ( self::current_post_has_shortcode() ) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}
	}

	private static function current_post_has_shortcode() {
		if ( ! is_singular() ) {
			return false;
		}

		$post = get_post();

		return $post && has_shortcode( $post->post_content, self::TAG );
	}

	/**
	 * Search result pages (?qp_search=...) are near-duplicates of the base page,
	 * so keep them out of search engines.
	 */
	public static function filter_robots( $robots ) {
		if ( ! self::current_post_has_shortcode() ) {
			return $robots;
		}

		$params = array( self::PARAM_SEARCH, self::PARAM_FILTER, self::PARAM_RANGE, self::PARAM_CAT, self::PARAM_PAGE );

		foreach ( $params as $param ) {
			if ( isset( $_GET[ $param ] ) ) {
				$robots['noindex'] = true;
				$robots['follow']  = true;
				break;
			}
		}

		return $robots;
	}

	/* ---------------------------------------------------------------------
	 * REST endpoint for the live search
	 * ------------------------------------------------------------------ */

	public static function register_rest_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_search' ),
				'permission_callback' => '__return_true', // Public on purpose: it only returns published records without a password.
				'args'                => array(
					'per_page'             => array( 'type' => 'string' ),
					'category'             => array( 'type' => 'string' ),
					'show_filters'         => array( 'type' => 'string' ),
					'show_category_filter' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Answers the live search with the results markup, built by the same code as the page.
	 */
	public static function rest_search( WP_REST_Request $request ) {
		$raw_atts = array();

		foreach ( array( 'per_page', 'category', 'show_filters', 'show_category_filter' ) as $name ) {
			$value = $request->get_param( $name );

			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$raw_atts[ $name ] = (string) $value;
			}
		}

		$atts = self::parse_atts( $raw_atts );
		$ctx  = self::build_context( $atts );

		// The request already has its values unslashed; the shared code unslashes again, so slash them first.
		$params = self::get_request_params( $ctx['controls'], $ctx['show_cat'], $atts, wp_slash( $request->get_query_params() ) );
		$query  = new WP_Query( self::build_query_args( $atts, $params ) );

		ob_start();
		self::render_results( $query, $params, $ctx['fields'] );
		$html = ob_get_clean();

		$response = rest_ensure_response(
			array(
				'html'   => $html,
				'total'  => (int) $query->found_posts,
				'pages'  => (int) $query->max_num_pages,
				'status' => self::status_text( $query ),
				'active' => self::is_search_active( $params ),
			)
		);

		// Results change when content changes: keep browsers and page caches from storing them.
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );

		wp_reset_postdata();

		return $response;
	}

	/* ---------------------------------------------------------------------
	 * Attributes and filter controls
	 * ------------------------------------------------------------------ */

	private static function is_yes( $value ) {
		return ! in_array( strtolower( (string) $value ), array( 'no', 'false', '0' ), true );
	}

	private static function parse_atts( $atts ) {
		$atts = shortcode_atts(
			array(
				'per_page'             => QueryPress_Plugin::get_setting( 'results_per_page' ),
				'category'             => '',
				'show_filters'         => 'yes',
				'show_category_filter' => 'yes',
			),
			$atts,
			self::TAG
		);

		$atts['per_page'] = max( 1, min( 100, absint( $atts['per_page'] ) ) );

		$atts['category'] = array_values(
			array_filter( array_map( 'sanitize_title', explode( ',', (string) $atts['category'] ) ) )
		);

		$atts['show_filters']         = self::is_yes( $atts['show_filters'] );
		$atts['show_category_filter'] = self::is_yes( $atts['show_category_filter'] );

		return $atts;
	}

	/**
	 * Fields, filter controls and whether the category dropdown is shown.
	 * The page and the REST endpoint must agree on this, so it lives in one place.
	 */
	private static function build_context( $atts ) {
		$fields   = QueryPress_Plugin::get_fields();
		$controls = $atts['show_filters'] ? self::build_controls( $fields, $atts['category'] ) : array();
		$show_cat = $atts['show_filters'] && $atts['show_category_filter'] && empty( $atts['category'] ) && self::has_categories();

		return array(
			'fields'   => $fields,
			'controls' => $controls,
			'show_cat' => $show_cat,
		);
	}

	/**
	 * Decides which control each filterable field gets:
	 * - number fields: a min-max range;
	 * - text fields with few different values: a dropdown;
	 * - any other text field: a text box.
	 *
	 * When the shortcode is limited to categories, the options and the range only use records of those categories.
	 */
	private static function build_controls( $fields, $categories = array() ) {
		$controls = array();

		foreach ( $fields as $field ) {
			if ( empty( $field['key'] ) || empty( $field['filterable'] ) ) {
				continue;
			}

			$key = $field['key'];

			$control = array(
				'key'     => $key,
				'label'   => isset( $field['label'] ) ? $field['label'] : $key,
				'kind'    => 'text',
				'options' => array(),
				'min'     => null,
				'max'     => null,
			);

			if ( isset( $field['type'] ) && 'number' === $field['type'] ) {
				$control['kind'] = 'range';
				$bounds          = QueryPress_Search::get_number_bounds( $key, $categories );

				if ( $bounds ) {
					$control['min'] = $bounds['min'];
					$control['max'] = $bounds['max'];
				}
			} else {
				$options = QueryPress_Search::get_filter_options( $key, self::MAX_SELECT_OPTIONS, $categories );

				if ( is_array( $options ) && ! empty( $options ) ) {
					$control['kind']    = 'select';
					$control['options'] = $options;
				}
			}

			$controls[ $key ] = $control;
		}

		return $controls;
	}

	private static function has_categories() {
		$ids = get_terms(
			array(
				'taxonomy'   => QueryPress_Plugin::TAXONOMY,
				'hide_empty' => true,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);

		return ! is_wp_error( $ids ) && ! empty( $ids );
	}

	/* ---------------------------------------------------------------------
	 * Input
	 * ------------------------------------------------------------------ */

	private static function clean_number( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = str_replace( ',', '.', trim( (string) $value ) );

		return preg_match( '/^-?\d+(\.\d+)?$/', $value ) ? $value : '';
	}

	/**
	 * Reads and cleans the search, the filters, the category and the page.
	 * Only the controls that exist are accepted, and dropdown values must be real options.
	 *
	 * 'values' feeds the form inputs, 'specs' feeds the search.
	 *
	 * @param array      $controls       Filter controls.
	 * @param bool       $allow_category Whether the category dropdown is shown.
	 * @param array      $atts           Shortcode attributes.
	 * @param array|null $source         Slashed input. Defaults to $_GET.
	 */
	private static function get_request_params( $controls, $allow_category, $atts, $source = null ) {
		$source = ( null === $source ) ? $_GET : $source;

		$search = '';
		if ( isset( $source[ self::PARAM_SEARCH ] ) && is_scalar( $source[ self::PARAM_SEARCH ] ) ) {
			$search = sanitize_text_field( wp_unslash( $source[ self::PARAM_SEARCH ] ) );
		}

		$raw_filters = array();
		if ( isset( $source[ self::PARAM_FILTER ] ) && is_array( $source[ self::PARAM_FILTER ] ) ) {
			$raw_filters = wp_unslash( $source[ self::PARAM_FILTER ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized below.
		}

		$raw_ranges = array();
		if ( isset( $source[ self::PARAM_RANGE ] ) && is_array( $source[ self::PARAM_RANGE ] ) ) {
			$raw_ranges = wp_unslash( $source[ self::PARAM_RANGE ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized below.
		}

		$values = array(
			'filter' => array(),
			'range'  => array(),
		);
		$specs  = array();

		foreach ( $controls as $key => $control ) {

			if ( 'range' === $control['kind'] ) {
				$min = '';
				$max = '';

				if ( isset( $raw_ranges[ $key ] ) && is_array( $raw_ranges[ $key ] ) ) {
					$min = self::clean_number( isset( $raw_ranges[ $key ]['min'] ) ? $raw_ranges[ $key ]['min'] : '' );
					$max = self::clean_number( isset( $raw_ranges[ $key ]['max'] ) ? $raw_ranges[ $key ]['max'] : '' );
				}

				if ( '' !== $min && '' !== $max && (float) $min > (float) $max ) {
					list( $min, $max ) = array( $max, $min );
				}

				if ( '' !== $min || '' !== $max ) {
					$values['range'][ $key ] = array(
						'min' => $min,
						'max' => $max,
					);

					$spec = array(
						'key'  => $key,
						'mode' => 'range',
					);
					if ( '' !== $min ) {
						$spec['min'] = $min;
					}
					if ( '' !== $max ) {
						$spec['max'] = $max;
					}
					$specs[] = $spec;
				}

				continue;
			}

			if ( ! isset( $raw_filters[ $key ] ) || ! is_scalar( $raw_filters[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( (string) $raw_filters[ $key ] );
			if ( '' === $value ) {
				continue;
			}

			if ( 'select' === $control['kind'] ) {
				if ( ! in_array( $value, $control['options'], true ) ) {
					continue; // Not one of the real options.
				}
				$mode = 'exact';
			} else {
				$mode = 'contains';
			}

			$values['filter'][ $key ] = $value;
			$specs[]                  = array(
				'key'   => $key,
				'mode'  => $mode,
				'value' => $value,
			);
		}

		// Category chosen in the dropdown (wp_dropdown_categories sends "0" for "All").
		$category = '';
		if ( $allow_category && isset( $source[ self::PARAM_CAT ] ) && is_scalar( $source[ self::PARAM_CAT ] ) ) {
			$category = sanitize_title( wp_unslash( $source[ self::PARAM_CAT ] ) );
			if ( '0' === $category ) {
				$category = '';
			}
		}

		// A category fixed in the shortcode wins over the dropdown.
		$categories = $atts['category'];
		if ( empty( $categories ) && '' !== $category ) {
			$categories = array( $category );
		}

		$page = 1;
		if ( isset( $source[ self::PARAM_PAGE ] ) && is_scalar( $source[ self::PARAM_PAGE ] ) ) {
			$page = max( 1, absint( $source[ self::PARAM_PAGE ] ) );
		}

		return array(
			'search'     => $search,
			'values'     => $values,
			'specs'      => $specs,
			'category'   => $category,
			'categories' => $categories,
			'page'       => $page,
		);
	}

	private static function is_search_active( $params ) {
		return '' !== $params['search'] || ! empty( $params['specs'] ) || '' !== $params['category'];
	}

	/* ---------------------------------------------------------------------
	 * Query
	 * ------------------------------------------------------------------ */

	/**
	 * Builds the WP_Query arguments.
	 *
	 * This plain query is the fallback: when the search index is ready, QueryPress_Search
	 * replaces the text search, the filters and the categories through 'querypress_query_args'.
	 */
	private static function build_query_args( $atts, $params ) {
		$args = array(
			'post_type'              => QueryPress_Plugin::CPT,
			'post_status'            => 'publish',
			'has_password'           => false, // Password-protected records are never listed.
			'posts_per_page'         => $atts['per_page'],
			'paged'                  => $params['page'],
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false, // The cards do not use terms.
		);

		if ( '' !== $params['search'] ) {
			$args['s'] = $params['search'];
		}

		if ( ! empty( $params['categories'] ) ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Needed to limit results to the chosen categories.
				array(
					'taxonomy' => QueryPress_Plugin::TAXONOMY,
					'field'    => 'slug',
					'terms'    => $params['categories'],
				),
			);
		}

		if ( ! empty( $params['specs'] ) ) {
			$meta_query = array( 'relation' => 'AND' );

			foreach ( $params['specs'] as $spec ) {
				$meta_key = QueryPress_Plugin::get_meta_key( $spec['key'] );

				if ( 'range' === $spec['mode'] ) {
					$has_min = isset( $spec['min'] );
					$has_max = isset( $spec['max'] );

					if ( $has_min && $has_max ) {
						$meta_query[] = array(
							'key'     => $meta_key,
							'value'   => array( $spec['min'], $spec['max'] ),
							'type'    => 'NUMERIC',
							'compare' => 'BETWEEN',
						);
					} else {
						$meta_query[] = array(
							'key'     => $meta_key,
							'value'   => $has_min ? $spec['min'] : $spec['max'],
							'type'    => 'NUMERIC',
							'compare' => $has_min ? '>=' : '<=',
						);
					}
				} else {
					$meta_query[] = array(
						'key'     => $meta_key,
						'value'   => $spec['value'],
						'compare' => ( 'exact' === $spec['mode'] ) ? '=' : 'LIKE',
					);
				}
			}

			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Fallback only: the search index normally replaces it.
		}

		return apply_filters( 'querypress_query_args', $args, $params, $atts );
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------ */

	public static function render_shortcode( $atts ) {
		static $instance = 0;
		++$instance;
		$uid = 'querypress-' . $instance;

		wp_enqueue_style( self::STYLE_HANDLE );
		wp_enqueue_script( self::SCRIPT_HANDLE );

		$atts     = self::parse_atts( $atts );
		$ctx      = self::build_context( $atts );
		$fields   = $ctx['fields'];
		$controls = $ctx['controls'];
		$show_cat = $ctx['show_cat'];

		$params = self::get_request_params( $controls, $show_cat, $atts );
		$query  = new WP_Query( self::build_query_args( $atts, $params ) );

		$is_active = self::is_search_active( $params );
		$clear_url = remove_query_arg(
			array( self::PARAM_SEARCH, self::PARAM_FILTER, self::PARAM_RANGE, self::PARAM_CAT, self::PARAM_PAGE )
		);

		/**
		 * Lets you add CSS classes to the main box of the search.
		 *
		 * @param string[] $classes Classes. 'qp-container' must stay.
		 * @param array    $atts    Shortcode attributes.
		 */
		$container_classes = (array) apply_filters( 'querypress_container_classes', array( 'qp-container' ), $atts );
		$container_classes = array_unique( array_filter( array_map( 'sanitize_html_class', array_merge( array( 'qp-container' ), $container_classes ) ) ) );

		ob_start();
		?>
		<div class="<?php echo esc_attr( implode( ' ', $container_classes ) ); ?>"
			data-qp-live="1"
			data-qp-per-page="<?php echo esc_attr( $atts['per_page'] ); ?>"
			data-qp-category="<?php echo esc_attr( implode( ',', $atts['category'] ) ); ?>"
			data-qp-show-filters="<?php echo $atts['show_filters'] ? 'yes' : 'no'; ?>"
			data-qp-show-category-filter="<?php echo $atts['show_category_filter'] ? 'yes' : 'no'; ?>">

			<form method="get" action="" class="qp-search-form" role="search" aria-label="<?php esc_attr_e( 'Search', 'paco-live-search' ); ?>">

				<?php
				// With plain permalinks the page is identified by a query var that a GET form would drop.
				if ( ! get_option( 'permalink_structure' ) && get_queried_object_id() ) :
					?>
					<input type="hidden" name="<?php echo is_page() ? 'page_id' : 'p'; ?>" value="<?php echo esc_attr( get_queried_object_id() ); ?>">
				<?php endif; ?>

				<div class="qp-search-row">
					<label class="qp-sr-only" for="<?php echo esc_attr( $uid ); ?>-search"><?php esc_html_e( 'Search', 'paco-live-search' ); ?></label>
					<input type="search" id="<?php echo esc_attr( $uid ); ?>-search" name="<?php echo esc_attr( self::PARAM_SEARCH ); ?>" value="<?php echo esc_attr( $params['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search...', 'paco-live-search' ); ?>" enterkeyhint="search" autocomplete="off">
					<button type="submit"><?php esc_html_e( 'Search', 'paco-live-search' ); ?></button>
				</div>

				<?php if ( ! empty( $controls ) || $show_cat ) : ?>
					<div class="qp-filters-row">
						<?php
						foreach ( $controls as $control ) {
							self::render_control( $control, $params, $uid );
						}

						if ( $show_cat ) {
							self::render_category_control( $params, $uid );
						}
						?>
					</div>
				<?php endif; ?>

				<p class="qp-clear-wrap" data-qp-clear<?php echo $is_active ? '' : ' hidden'; ?>><a class="qp-clear" href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear search', 'paco-live-search' ); ?></a></p>
			</form>

			<?php // Screen readers hear the result count here when the live search updates the list. ?>
			<div class="qp-sr-only" role="status" aria-live="polite" data-qp-status></div>

			<div class="qp-results">
				<?php self::render_results( $query, $params, $fields ); ?>
			</div>
		</div>
		<?php
		wp_reset_postdata();

		return ob_get_clean();
	}

	/**
	 * Text with the number of results, e.g. "3 results" or "No results found."
	 */
	private static function status_text( $query ) {
		if ( 0 === (int) $query->post_count ) {
			return __( 'No results found.', 'paco-live-search' );
		}

		$total = (int) $query->found_posts;

		/* translators: %s: number of results found. */
		return sprintf( _n( '%s result', '%s results', $total, 'paco-live-search' ), number_format_i18n( $total ) );
	}

	/**
	 * Prints what goes inside .qp-results: count, cards, pagination or the "no results" message.
	 * Used by the page and by the REST endpoint, so both always look the same.
	 */
	private static function render_results( $query, $params, $fields ) {
		if ( ! $query->have_posts() ) {
			echo '<p class="qp-no-results">' . esc_html__( 'No results found.', 'paco-live-search' ) . '</p>';
			return;
		}

		if ( self::is_search_active( $params ) ) {
			echo '<p class="qp-count">' . esc_html( self::status_text( $query ) ) . '</p>';
		}

		echo '<div class="qp-results-grid">';

		while ( $query->have_posts() ) {
			$query->the_post();
			self::render_card( $fields );
		}

		echo '</div>';

		if ( $query->max_num_pages > 1 ) {
			$links = paginate_links(
				array(
					'base'      => add_query_arg( self::PARAM_PAGE, '%#%' ),
					'format'    => '',
					'total'     => (int) $query->max_num_pages,
					'current'   => $params['page'],
					'mid_size'  => 1,
					'prev_text' => __( 'Previous', 'paco-live-search' ),
					'next_text' => __( 'Next', 'paco-live-search' ),
				)
			);

			if ( $links ) {
				echo '<nav class="qp-pagination" aria-label="' . esc_attr__( 'Results pages', 'paco-live-search' ) . '">' . wp_kses_post( $links ) . '</nav>';
			}
		}
	}

	private static function format_number( $number ) {
		$text = rtrim( rtrim( number_format( (float) $number, 6, '.', '' ), '0' ), '.' );

		if ( '' === $text ) {
			return '0';
		}

		$dot      = strpos( $text, '.' );
		$decimals = ( false !== $dot ) ? strlen( substr( $text, $dot + 1 ) ) : 0;

		return number_format_i18n( (float) $text, $decimals );
	}

	/**
	 * Prints the control of one filterable field: range, dropdown or text box.
	 */
	private static function render_control( $control, $params, $uid ) {
		$key   = $control['key'];
		$label = $control['label'];
		$id    = $uid . '-filter-' . $key;

		echo '<div class="qp-filter-item' . ( 'range' === $control['kind'] ? ' qp-filter-range' : '' ) . '">';

		if ( 'range' === $control['kind'] ) {
			$range = isset( $params['values']['range'][ $key ] ) ? $params['values']['range'][ $key ] : array(
				'min' => '',
				'max' => '',
			);

			/* translators: %s: smallest value of the field, e.g. "Min. 10". */
			$min_hint = ( null !== $control['min'] ) ? sprintf( __( 'Min. %s', 'paco-live-search' ), self::format_number( $control['min'] ) ) : __( 'Min.', 'paco-live-search' );
			/* translators: %s: largest value of the field, e.g. "Max. 90". */
			$max_hint = ( null !== $control['max'] ) ? sprintf( __( 'Max. %s', 'paco-live-search' ), self::format_number( $control['max'] ) ) : __( 'Max.', 'paco-live-search' );

			echo '<span class="qp-filter-label" id="' . esc_attr( $id ) . '-label">' . esc_html( $label ) . '</span>';
			echo '<div class="qp-range" role="group" aria-labelledby="' . esc_attr( $id ) . '-label">';

			printf(
				'<input type="number" step="any" inputmode="decimal" name="%1$s" value="%2$s" placeholder="%3$s" aria-label="%4$s">',
				esc_attr( self::PARAM_RANGE . '[' . $key . '][min]' ),
				esc_attr( $range['min'] ),
				esc_attr( $min_hint ),
				/* translators: %s: field name. */
				esc_attr( sprintf( __( '%s, minimum', 'paco-live-search' ), $label ) )
			);

			printf(
				'<input type="number" step="any" inputmode="decimal" name="%1$s" value="%2$s" placeholder="%3$s" aria-label="%4$s">',
				esc_attr( self::PARAM_RANGE . '[' . $key . '][max]' ),
				esc_attr( $range['max'] ),
				esc_attr( $max_hint ),
				/* translators: %s: field name. */
				esc_attr( sprintf( __( '%s, maximum', 'paco-live-search' ), $label ) )
			);

			echo '</div></div>';
			return;
		}

		$current = isset( $params['values']['filter'][ $key ] ) ? $params['values']['filter'][ $key ] : '';
		$name    = self::PARAM_FILTER . '[' . $key . ']';

		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';

		if ( 'select' === $control['kind'] ) {
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
			echo '<option value="">' . esc_html__( 'All', 'paco-live-search' ) . '</option>';

			foreach ( $control['options'] as $option ) {
				/**
				 * Lets you change the text shown for an option of a filter dropdown.
				 * The value sent by the form does not change.
				 *
				 * @param string $label   Text shown (plain text, it is escaped).
				 * @param string $option  Stored value.
				 * @param array  $control Filter: key, label, kind, options.
				 */
				$option_label = (string) apply_filters( 'querypress_filter_option_label', $option, $option, $control );

				printf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( $option ),
					selected( $current, $option, false ),
					esc_html( $option_label )
				);
			}

			echo '</select>';
		} else {
			printf(
				'<input type="text" id="%1$s" name="%2$s" value="%3$s">',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( $current )
			);
		}

		echo '</div>';
	}

	/**
	 * Prints the category dropdown (only categories that have records).
	 */
	private static function render_category_control( $params, $uid ) {
		$id = $uid . '-cat';

		echo '<div class="qp-filter-item">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Category', 'paco-live-search' ) . '</label>';

		wp_dropdown_categories(
			array(
				'taxonomy'        => QueryPress_Plugin::TAXONOMY,
				'name'            => self::PARAM_CAT,
				'id'              => $id,
				'show_option_all' => __( 'All categories', 'paco-live-search' ),
				'value_field'     => 'slug',
				'selected'        => $params['category'],
				'hierarchical'    => true,
				'hide_empty'      => true,
				'orderby'         => 'name',
				'echo'            => true,
			)
		);

		echo '</div>';
	}

	/**
	 * Prints one result card. Must be called inside the loop.
	 */
	private static function render_card( $fields ) {
		$post_id = get_the_ID();

		/**
		 * Lets you add CSS classes to a result card, for example to highlight it.
		 *
		 * @param string[] $classes Classes. 'qp-result-card' must stay.
		 * @param int      $post_id Record ID.
		 */
		$card_classes = (array) apply_filters( 'querypress_card_classes', array( 'qp-result-card' ), $post_id );
		$card_classes = array_unique( array_filter( array_map( 'sanitize_html_class', array_merge( array( 'qp-result-card' ), $card_classes ) ) ) );
		?>
		<article class="<?php echo esc_attr( implode( ' ', $card_classes ) ); ?>">
			<?php
			/**
			 * Runs at the start of a result card, before the image. Print safe HTML only.
			 *
			 * @param int   $post_id Record ID.
			 * @param array $fields  Fields of the search.
			 */
			do_action( 'querypress_card_start', $post_id, $fields );
			?>
			<?php if ( has_post_thumbnail() ) : ?>
				<a class="qp-card-image" href="<?php the_permalink(); ?>" tabindex="-1" aria-hidden="true">
					<?php the_post_thumbnail( 'medium_large', array( 'loading' => 'lazy' ) ); ?>
				</a>
			<?php endif; ?>

			<h3 class="qp-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>

			<div class="qp-meta">
				<?php
				foreach ( $fields as $field ) {
					if ( empty( $field['key'] ) || empty( $field['show_in_card'] ) ) {
						continue;
					}

					$value = get_post_meta( $post_id, QueryPress_Plugin::get_meta_key( $field['key'] ), true );

					// Show "0" too: only skip values that are really empty.
					if ( ! is_scalar( $value ) || '' === (string) $value ) {
						continue;
					}

					echo '<p><strong>' . esc_html( isset( $field['label'] ) ? $field['label'] : $field['key'] ) . ':</strong> ' . QueryPress_Plugin::format_field_value_html( $field, (string) $value, 'card', $post_id ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped and filtered with wp_kses_post() in format_field_value_html().
				}
				?>
			</div>
			<?php
			/**
			 * Runs at the end of a result card, after the fields. Print safe HTML only.
			 *
			 * @param int   $post_id Record ID.
			 * @param array $fields  Fields of the search.
			 */
			do_action( 'querypress_card_end', $post_id, $fields );
			?>
		</article>
		<?php
	}
}