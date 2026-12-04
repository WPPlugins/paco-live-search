<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The search runs against the custom index tables, so direct database queries are intended here.
// Every value is prepared one by one; the final SQL is never passed through prepare() again.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

/**
 * Search engine: finds records in the index tables.
 *
 * - Every word typed must match (AND), at the start of a word: "alcant" finds "Alcantarilla".
 * - Case, accents and punctuation are ignored.
 * - Words that FULLTEXT cannot handle (too short, or stopwords such as "la" or "de")
 *   are matched with LIKE against the title and the searchable fields.
 * - Results are ordered by relevance (a match in the title counts triple), then by date.
 */
class QueryPress_Search {

	const MAX_TOKENS     = 8;
	const MAX_TOKEN_LEN  = 50;
	const MAX_SEARCH_LEN = 100;

	/** Default InnoDB stopwords: they are never stored in a FULLTEXT index. */
	const STOPWORDS = array(
		'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i',
		'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when',
		'where', 'who', 'will', 'with', 'und', 'www',
	);

	public static function init() {
		add_filter( 'querypress_query_args', array( __CLASS__, 'filter_query_args' ), 10, 3 );
		add_filter( 'found_posts', array( __CLASS__, 'filter_found_posts' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Connection with the shortcode
	 * ------------------------------------------------------------------ */

	/**
	 * Replaces the text search, the filters and the categories of the shortcode query
	 * with a list of IDs found in the index. WP_Query only loads those posts.
	 *
	 * Expected $params keys: search (string), specs (list of filters), categories (list of slugs).
	 */
	public static function filter_query_args( $args, $params, $atts ) {
		if ( ! QueryPress_Index::is_ready() ) {
			return $args;
		}

		// While the index is being rebuilt it may be incomplete: use the plain query.
		$state = QueryPress_Index::get_state();
		if ( ! empty( $state['rebuilding'] ) ) {
			return $args;
		}

		$search     = isset( $params['search'] ) ? trim( (string) $params['search'] ) : '';
		$filters    = ( isset( $params['specs'] ) && is_array( $params['specs'] ) ) ? $params['specs'] : array();
		$categories = ( isset( $params['categories'] ) && is_array( $params['categories'] ) ) ? $params['categories'] : array();
		$sort       = self::get_sort_rules( $params, $atts );

		// Plain listing in the normal order: the normal query is enough.
		if ( '' === $search && empty( $filters ) && empty( $categories ) && empty( $sort ) ) {
			return $args;
		}

		$result = self::search(
			array(
				'search'     => $search,
				'filters'    => $filters,
				'categories' => $categories,
				'sort'       => $sort,
				'page'       => isset( $args['paged'] ) ? $args['paged'] : 1,
				'per_page'   => isset( $args['posts_per_page'] ) ? $args['posts_per_page'] : 10,
			)
		);

		unset( $args['s'], $args['meta_query'], $args['tax_query'] );

		$args['post__in'] = empty( $result['ids'] ) ? array( 0 ) : $result['ids'];
		$args['orderby']  = 'post__in';
		$args['paged']    = 1; // The index already returned the right page.
		$args['qp_total'] = (int) $result['total'];

		return $args;
	}

	/**
	 * Extra ordering rules for the results, applied before the normal order
	 * (relevance when there is a search, then newest first). Empty by default.
	 *
	 * Each rule is one of:
	 * - array( 'type' => 'ids_first', 'ids' => int[] )   These records first (for example, featured ones).
	 * - array( 'type' => 'field', 'key' => 'price', 'dir' => 'asc'|'desc', 'numeric' => true|false )
	 * - array( 'type' => 'title', 'dir' => 'asc'|'desc' )
	 * - array( 'type' => 'date', 'dir' => 'asc'|'desc' )
	 *
	 * @param array $params Search parameters of the request.
	 * @param array $atts   Shortcode attributes.
	 * @return array Clean rules.
	 */
	public static function get_sort_rules( $params, $atts ) {
		/**
		 * Lets you change the order of the results. Rules are applied in the given order.
		 *
		 * @param array $rules  Ordering rules (see QueryPress_Search::get_sort_rules()).
		 * @param array $params Search parameters of the request.
		 * @param array $atts   Shortcode attributes.
		 */
		$rules = apply_filters( 'querypress_sort_rules', array(), $params, $atts );

		return self::clean_sort_rules( $rules );
	}

	/**
	 * Keeps only valid ordering rules, with safe values.
	 *
	 * @param mixed $rules Rules to check.
	 * @return array
	 */
	private static function clean_sort_rules( $rules ) {
		$clean = array();

		if ( ! is_array( $rules ) ) {
			return $clean;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['type'] ) ) {
				continue;
			}

			$dir = ( isset( $rule['dir'] ) && 'desc' === strtolower( (string) $rule['dir'] ) ) ? 'DESC' : 'ASC';

			switch ( $rule['type'] ) {
				case 'ids_first':
					$ids = isset( $rule['ids'] ) ? array_filter( array_map( 'absint', (array) $rule['ids'] ) ) : array();
					if ( ! empty( $ids ) ) {
						$clean[] = array(
							'type' => 'ids_first',
							'ids'  => array_slice( array_values( array_unique( $ids ) ), 0, 1000 ),
						);
					}
					break;

				case 'field':
					$key = isset( $rule['key'] ) ? sanitize_key( (string) $rule['key'] ) : '';
					if ( '' !== $key ) {
						$clean[] = array(
							'type'    => 'field',
							'key'     => $key,
							'dir'     => $dir,
							'numeric' => ! empty( $rule['numeric'] ),
						);
					}
					break;

				case 'title':
				case 'date':
					$clean[] = array(
						'type' => $rule['type'],
						'dir'  => $dir,
					);
					break;
			}
		}

		return $clean;
	}

	/**
	 * ORDER BY parts for the ordering rules.
	 *
	 * @param array  $rules  Clean rules.
	 * @param string $values Name of the values table.
	 * @return string[]
	 */
	private static function sort_sql( $rules, $values ) {
		global $wpdb;

		$parts = array();

		foreach ( $rules as $rule ) {
			switch ( $rule['type'] ) {
				case 'ids_first':
					$in      = implode( ',', array_map( 'absint', $rule['ids'] ) );
					$parts[] = "CASE WHEN i.post_id IN ({$in}) THEN 0 ELSE 1 END ASC";
					break;

				case 'field':
					$column = $rule['numeric'] ? 'value_num' : 'value_text';
					$agg    = ( 'DESC' === $rule['dir'] ) ? 'MAX' : 'MIN';
					$sub    = $wpdb->prepare( "(SELECT {$agg}(sv.{$column}) FROM {$values} sv WHERE sv.post_id = i.post_id AND sv.field_key = %s)", $rule['key'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column, function and table names are fixed values.
					// Records without a value always go last.
					$parts[] = "{$sub} IS NULL ASC";
					$parts[] = "{$sub} {$rule['dir']}";
					break;

				case 'title':
					$parts[] = "p.post_title {$rule['dir']}";
					break;

				case 'date':
					$parts[] = "p.post_date {$rule['dir']}";
					break;
			}
		}

		return $parts;
	}

	/**
	 * WP_Query only sees one page of IDs, so give it the real total for the pagination.
	 */
	public static function filter_found_posts( $found_posts, $query ) {
		$total = $query->get( 'qp_total' );

		if ( is_numeric( $total ) ) {
			return (int) $total;
		}

		return $found_posts;
	}

	/* ---------------------------------------------------------------------
	 * Data for the filter controls
	 * ------------------------------------------------------------------ */

	/**
	 * Distinct values of a field, for a dropdown. Returns null if there are more than $limit
	 * (a text box is better then) or if the index is not ready.
	 *
	 * @param string   $key        Field key.
	 * @param int      $limit      Maximum number of values.
	 * @param string[] $categories Category slugs: only values of records in them (and their children).
	 * @return string[]|null
	 */
	public static function get_filter_options( $key, $limit = 50, $categories = array() ) {
		global $wpdb;

		static $cache = array();

		$limit = max( 1, (int) $limit );
		$slugs = self::clean_slugs( $categories );
		$id    = $key . '|' . $limit . '|' . implode( ',', $slugs );

		if ( array_key_exists( $id, $cache ) ) {
			return $cache[ $id ];
		}

		$cache[ $id ] = null;

		if ( ! QueryPress_Index::is_ready() ) {
			return null;
		}

		$category_sql = '';

		if ( ! empty( $slugs ) ) {
			$category_sql = self::category_condition( $slugs, 'v.post_id' );

			if ( false === $category_sql ) {
				$cache[ $id ] = array(); // The category does not exist: nothing to offer.
				return $cache[ $id ];
			}

			$category_sql = ' AND ' . $category_sql;
		}

		$sql = 'SELECT DISTINCT v.value_text FROM ' . QueryPress_Index::values_table() . ' v WHERE '
			. $wpdb->prepare( 'v.field_key = %s', (string) $key )
			. $category_sql
			. ' ORDER BY v.value_text ASC LIMIT ' . ( (int) $limit + 1 );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names come from $wpdb->prefix and every value is prepared or cast to int.
		$rows = $wpdb->get_col( $sql );

		if ( is_array( $rows ) && count( $rows ) <= $limit ) {
			$cache[ $id ] = array_map( 'strval', $rows );
		}

		return $cache[ $id ];
	}

	/**
	 * Smallest and largest value of a number field, to hint the range inputs.
	 *
	 * @param string   $key        Field key.
	 * @param string[] $categories Category slugs: only values of records in them (and their children).
	 * @return array|null array( 'min' => float, 'max' => float )
	 */
	public static function get_number_bounds( $key, $categories = array() ) {
		global $wpdb;

		if ( ! QueryPress_Index::is_ready() ) {
			return null;
		}

		$slugs        = self::clean_slugs( $categories );
		$category_sql = '';

		if ( ! empty( $slugs ) ) {
			$category_sql = self::category_condition( $slugs, 'v.post_id' );

			if ( false === $category_sql ) {
				return null;
			}

			$category_sql = ' AND ' . $category_sql;
		}

		$sql = 'SELECT MIN(v.value_num) AS min_v, MAX(v.value_num) AS max_v FROM ' . QueryPress_Index::values_table() . ' v WHERE '
			. $wpdb->prepare( 'v.field_key = %s', (string) $key )
			. ' AND v.value_num IS NOT NULL'
			. $category_sql;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names come from $wpdb->prefix and every value is prepared or cast to int.
		$row = $wpdb->get_row( $sql, ARRAY_A );

		if ( ! $row || null === $row['min_v'] || null === $row['max_v'] ) {
			return null;
		}

		return array(
			'min' => (float) $row['min_v'],
			'max' => (float) $row['max_v'],
		);
	}

	/* ---------------------------------------------------------------------
	 * Search
	 * ------------------------------------------------------------------ */

	/**
	 * Searches the index.
	 *
	 * @param array $args {
	 *     @type string $search     Text typed by the user.
	 *     @type array  $filters    List of array( 'key', 'mode' => exact|contains|range, 'value', 'min', 'max' ).
	 *     @type array  $categories Category slugs (any of them).
	 *     @type array  $sort       Extra ordering rules (see get_sort_rules()).
	 *     @type int    $page       Page number.
	 *     @type int    $per_page   Results per page.
	 * }
	 * @return array array( 'ids' => int[] for the requested page, 'total' => int )
	 */
	public static function search( $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'     => '',
				'filters'    => array(),
				'categories' => array(),
				'sort'       => array(),
				'page'       => 1,
				'per_page'   => 10,
			)
		);

		$empty    = array(
			'ids'   => array(),
			'total' => 0,
		);
		$page     = max( 1, (int) $args['page'] );
		$per_page = max( 1, min( 100, (int) $args['per_page'] ) );
		$offset   = ( $page - 1 ) * $per_page;

		$index  = QueryPress_Index::index_table();
		$values = QueryPress_Index::values_table();

		$where = array( '1=1' );
		$score = '0';

		/* Text */
		$raw_search = trim( (string) $args['search'] );
		$tokens     = self::tokenize( $raw_search );

		if ( '' !== $raw_search && empty( $tokens ) ) {
			return $empty; // Only symbols were typed.
		}

		if ( ! empty( $tokens ) ) {
			$use_ft   = QueryPress_Index::has_fulltext();
			$min_len  = self::ft_min_len();
			$ft_terms = array();
			$lk_terms = array();

			foreach ( $tokens as $token ) {
				if ( $use_ft && self::strlen( $token ) >= $min_len && ! in_array( $token, self::STOPWORDS, true ) ) {
					$ft_terms[] = $token;
				} else {
					$lk_terms[] = $token;
				}
			}

			if ( ! empty( $ft_terms ) ) {
				$boolean = '+' . implode( '* +', $ft_terms ) . '*';

				$where[] = $wpdb->prepare(
					'MATCH(i.title_norm,i.meta_norm,i.content_norm) AGAINST (%s IN BOOLEAN MODE)',
					$boolean
				);
				$score   = $wpdb->prepare(
					'(MATCH(i.title_norm) AGAINST (%s IN BOOLEAN MODE) * 3 + MATCH(i.title_norm,i.meta_norm,i.content_norm) AGAINST (%s IN BOOLEAN MODE))',
					$boolean,
					$boolean
				);
			}

			// Short words and stopwords: word-start match in the title and the searchable fields.
			// Without FULLTEXT support the description is searched too.
			$columns = $use_ft ? array( 'i.title_norm', 'i.meta_norm' ) : array( 'i.title_norm', 'i.meta_norm', 'i.content_norm' );

			foreach ( $lk_terms as $token ) {
				$escaped    = $wpdb->esc_like( $token );
				$conditions = array();

				foreach ( $columns as $column ) {
					$conditions[] = $wpdb->prepare( "{$column} LIKE %s", $escaped . '%' );
					$conditions[] = $wpdb->prepare( "{$column} LIKE %s", '% ' . $escaped . '%' );
				}

				$where[] = '(' . implode( ' OR ', $conditions ) . ')';
			}
		}

		/* Filters */
		foreach ( (array) $args['filters'] as $filter ) {
			if ( empty( $filter['key'] ) ) {
				continue;
			}

			$mode      = isset( $filter['mode'] ) ? $filter['mode'] : 'exact';
			$condition = $wpdb->prepare( 'v.field_key = %s', (string) $filter['key'] );

			if ( 'range' === $mode ) {
				$has_bound = false;

				if ( isset( $filter['min'] ) && is_numeric( $filter['min'] ) ) {
					$condition .= $wpdb->prepare( ' AND v.value_num >= %f', (float) $filter['min'] );
					$has_bound  = true;
				}
				if ( isset( $filter['max'] ) && is_numeric( $filter['max'] ) ) {
					$condition .= $wpdb->prepare( ' AND v.value_num <= %f', (float) $filter['max'] );
					$has_bound  = true;
				}
				if ( ! $has_bound ) {
					continue;
				}
			} else {
				$value = isset( $filter['value'] ) ? trim( (string) $filter['value'] ) : '';
				if ( '' === $value ) {
					continue;
				}

				if ( 'contains' === $mode ) {
					$condition .= $wpdb->prepare( ' AND v.value_text LIKE %s', '%' . $wpdb->esc_like( $value ) . '%' );
				} else {
					$condition .= $wpdb->prepare( ' AND v.value_text = %s', $value );
				}
			}

			$where[] = "EXISTS (SELECT 1 FROM {$values} v WHERE v.post_id = i.post_id AND {$condition})";
		}

		/* Categories */
		$slugs = array_filter( array_map( 'sanitize_title', (array) $args['categories'] ) );

		if ( ! empty( $slugs ) ) {
			$term_ids = self::get_term_ids( $slugs );

			if ( empty( $term_ids ) ) {
				return $empty;
			}

			$in      = implode( ',', array_map( 'absint', $term_ids ) );
			$where[] = $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = i.post_id AND tt.taxonomy = %s AND tt.term_id IN ({$in}))",
				QueryPress_Plugin::TAXONOMY
			);
		}

		/* Query */
		$from      = "FROM {$index} i INNER JOIN {$wpdb->posts} p ON p.ID = i.post_id AND p.post_status = 'publish' AND p.post_password = ''";
		$where_sql = implode( ' AND ', $where );
		$order     = ( '0' === $score ) ? 'p.post_date DESC, i.post_id DESC' : 'qp_score DESC, p.post_date DESC, i.post_id DESC';
		$sort      = self::sort_sql( self::clean_sort_rules( $args['sort'] ), $values );

		if ( ! empty( $sort ) ) {
			$order = implode( ', ', $sort ) . ', ' . $order;
		}

		// LIMIT and OFFSET are integers, so they are safe to add directly.
		$sql = "SELECT i.post_id, {$score} AS qp_score {$from} WHERE {$where_sql} ORDER BY {$order} LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names come from $wpdb->prefix and every value is prepared or cast to int.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $sql ) );

		// First page that is not full: the total is already known, no COUNT needed.
		if ( 0 === $offset && count( $ids ) < $per_page ) {
			$total = count( $ids );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names come from $wpdb->prefix and every value is prepared or cast to int.
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) {$from} WHERE {$where_sql}" );
		}

		return array(
			'ids'   => $ids,
			'total' => $total,
		);
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Normalizes what the user typed and splits it into words.
	 */
	private static function tokenize( $search ) {
		$search = function_exists( 'mb_substr' )
			? mb_substr( (string) $search, 0, self::MAX_SEARCH_LEN, 'UTF-8' )
			: substr( (string) $search, 0, self::MAX_SEARCH_LEN );

		$normalized = QueryPress_Index::normalize( $search );
		if ( '' === $normalized ) {
			return array();
		}

		$tokens = array_slice( array_values( array_unique( explode( ' ', $normalized ) ) ), 0, self::MAX_TOKENS );

		return array_map(
			function ( $token ) {
				return function_exists( 'mb_substr' ) ? mb_substr( $token, 0, QueryPress_Search::MAX_TOKEN_LEN, 'UTF-8' ) : substr( $token, 0, QueryPress_Search::MAX_TOKEN_LEN );
			},
			$tokens
		);
	}

	private static function strlen( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Shortest word the server indexes in FULLTEXT (3 by default in InnoDB, but hosts change it).
	 */
	private static function ft_min_len() {
		global $wpdb;

		$len = get_transient( 'querypress_ft_min_len' );

		if ( false === $len ) {
			$row = $wpdb->get_row( "SHOW VARIABLES LIKE 'innodb_ft_min_token_size'", ARRAY_N );
			$len = ( $row && isset( $row[1] ) && (int) $row[1] > 0 ) ? (int) $row[1] : 3;
			set_transient( 'querypress_ft_min_len', $len, DAY_IN_SECONDS );
		}

		return max( 1, (int) $len );
	}

	/**
	 * Clean, sorted list of category slugs.
	 */
	private static function clean_slugs( $categories ) {
		$slugs = array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $categories ) ) ) );
		sort( $slugs );

		return $slugs;
	}

	/**
	 * SQL condition "the post is in one of these categories (or their children)".
	 * Returns false if none of the slugs exists.
	 *
	 * @param string[] $slugs          Category slugs.
	 * @param string   $post_id_column Column with the post ID. Always a literal from this class.
	 * @return string|false
	 */
	private static function category_condition( $slugs, $post_id_column ) {
		global $wpdb;

		$term_ids = self::get_term_ids( $slugs );

		if ( empty( $term_ids ) ) {
			return false;
		}

		$in = implode( ',', array_map( 'absint', $term_ids ) );

		return $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = {$post_id_column} AND tt.taxonomy = %s AND tt.term_id IN ({$in}))",
			QueryPress_Plugin::TAXONOMY
		);
	}

	/**
	 * Term IDs for the given slugs, including their child categories.
	 */
	private static function get_term_ids( $slugs ) {
		$ids = get_terms(
			array(
				'taxonomy'   => QueryPress_Plugin::TAXONOMY,
				'slug'       => array_values( $slugs ),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $ids ) || empty( $ids ) ) {
			return array();
		}

		$all = array();
		foreach ( $ids as $id ) {
			$all[]    = (int) $id;
			$children = get_term_children( (int) $id, QueryPress_Plugin::TAXONOMY );
			if ( ! is_wp_error( $children ) ) {
				$all = array_merge( $all, array_map( 'intval', $children ) );
			}
		}

		return array_values( array_unique( $all ) );
	}
}