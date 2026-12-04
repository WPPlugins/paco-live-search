<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The search index lives in two custom tables, so direct database queries are intended here.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * Search index: two custom tables kept in sync with the records.
 *
 * - {prefix}querypress_index:  one row per published record with its normalized text
 *                              (lowercase, no accents) and FULLTEXT indexes.
 * - {prefix}querypress_values: one row per record and filterable field, used by the filters.
 *
 * The original data stays in post meta. These tables can be rebuilt at any time.
 */
class QueryPress_Index {

	const DB_VERSION   = '2';
	const OPTION_STATE = 'querypress_index_state';
	const CRON_HOOK    = 'querypress_rebuild_batch';
	const BATCH_SIZE   = 200;
	const MAX_TEXT_LEN = 40000;

	private static $queue           = array();
	private static $shutdown_hooked = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 30 );

		// Keep the index in sync with the records.
		add_action( 'save_post_' . QueryPress_Plugin::CPT, array( __CLASS__, 'queue_post' ), 99 );
		add_action( 'querypress_record_saved', array( __CLASS__, 'queue_post' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete' ), 10, 2 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta_change' ), 10, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_object_terms' ), 10, 4 );
		add_action( 'edited_term', array( __CLASS__, 'on_term_edited' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term_deleted' ), 10, 5 );

		// Changing which fields are searchable or filterable needs a rebuild.
		add_action( 'update_option_' . QueryPress_Plugin::OPTION_FIELDS, array( __CLASS__, 'on_fields_updated' ), 10, 2 );
		add_action( 'add_option_' . QueryPress_Plugin::OPTION_FIELDS, array( __CLASS__, 'on_fields_added' ), 10, 2 );

		// Next batch of a rebuild.
		add_action( self::CRON_HOOK, array( __CLASS__, 'process_batch' ) );
	}

	/* ---------------------------------------------------------------------
	 * Tables and state
	 * ------------------------------------------------------------------ */

	public static function index_table() {
		global $wpdb;
		return $wpdb->prefix . 'querypress_index';
	}

	public static function values_table() {
		global $wpdb;
		return $wpdb->prefix . 'querypress_values';
	}

	public static function get_state() {
		$state = get_option( self::OPTION_STATE, array() );

		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'db_version' => '',
				'fulltext'   => false,
				'rebuilding' => false,
				'last_id'    => 0,
			)
		);
	}

	private static function save_state( $state ) {
		update_option( self::OPTION_STATE, $state, true );
	}

	/**
	 * True when the tables exist and can be used.
	 */
	public static function is_ready() {
		$state = self::get_state();
		return self::DB_VERSION === $state['db_version'];
	}

	/**
	 * True when MySQL FULLTEXT indexes are available on the index table.
	 */
	public static function has_fulltext() {
		$state = self::get_state();
		return self::is_ready() && ! empty( $state['fulltext'] );
	}

	/**
	 * Creates or updates the tables when the database version changes.
	 * Also covers the first activation.
	 */
	public static function maybe_upgrade() {
		if ( self::is_ready() ) {
			return;
		}

		// Do not retry on every request if something fails.
		if ( get_transient( 'querypress_install_lock' ) ) {
			return;
		}
		set_transient( 'querypress_install_lock', 1, 5 * MINUTE_IN_SECONDS );

		if ( self::install() ) {
			delete_transient( 'querypress_install_lock' );
		}
	}

	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$index   = self::index_table();
		$values  = self::values_table();

		// FULLTEXT indexes are added separately below, so an old MySQL does not block the tables.
		dbDelta(
			"CREATE TABLE {$index} (
  post_id bigint(20) unsigned NOT NULL,
  title_norm text NOT NULL,
  meta_norm longtext NOT NULL,
  content_norm longtext NOT NULL,
  PRIMARY KEY  (post_id)
) ENGINE=InnoDB {$charset};"
		);

		// Version 1 indexed the full value_text column, which can exceed the 767-byte key
		// limit of older MySQL/MariaDB setups. Drop that index so dbDelta adds the shorter one.
		if ( self::table_exists( $values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from $wpdb->prefix and contains no user input.
			$old_key = $wpdb->get_var( "SHOW INDEX FROM {$values} WHERE Key_name = 'field_text' AND Column_name = 'value_text' AND Sub_part IS NULL" );
			if ( null !== $old_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from $wpdb->prefix and contains no user input.
				$wpdb->query( "ALTER TABLE {$values} DROP INDEX field_text" );
			}
		}

		dbDelta(
			"CREATE TABLE {$values} (
  post_id bigint(20) unsigned NOT NULL,
  field_key varchar(40) NOT NULL,
  value_text varchar(191) NOT NULL,
  value_num double DEFAULT NULL,
  PRIMARY KEY  (post_id,field_key),
  KEY field_text (field_key,value_text(150)),
  KEY field_num (field_key,value_num)
) ENGINE=InnoDB {$charset};"
		);

		if ( ! self::table_exists( $index ) || ! self::table_exists( $values ) ) {
			return false;
		}

		$state               = self::get_state();
		$state['db_version'] = self::DB_VERSION;
		$state['fulltext']   = self::ensure_fulltext();
		self::save_state( $state );

		self::start_rebuild();

		return true;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Adds the FULLTEXT indexes if they are missing. Returns false if the server cannot.
	 */
	private static function ensure_fulltext() {
		global $wpdb;

		$table = self::index_table();
		$have  = self::get_fulltext_indexes( $table );

		$wanted = array(
			'ft_title' => 'title_norm',
			'ft_all'   => 'title_norm,meta_norm,content_norm',
		);

		foreach ( $wanted as $name => $columns ) {
			if ( isset( $have[ $name ] ) ) {
				continue;
			}
			$wpdb->suppress_errors( true );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and contains no user input.
			$wpdb->query( "ALTER TABLE `{$table}` ADD FULLTEXT KEY {$name} ({$columns})" );
			$wpdb->suppress_errors( false );
		}

		$have = self::get_fulltext_indexes( $table );

		return isset( $have['ft_title'], $have['ft_all'] );
	}

	private static function get_fulltext_indexes( $table ) {
		global $wpdb;

		$found = array();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and contains no user input.
		$rows  = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['Index_type'], $row['Key_name'] ) && 'FULLTEXT' === strtoupper( $row['Index_type'] ) ) {
					$found[ $row['Key_name'] ] = true;
				}
			}
		}

		return $found;
	}

	/* ---------------------------------------------------------------------
	 * Sync: collect changes and process them once, at the end of the request
	 * ------------------------------------------------------------------ */

	public static function queue_post( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return;
		}

		self::$queue[ $post_id ] = true;

		if ( ! self::$shutdown_hooked ) {
			add_action( 'shutdown', array( __CLASS__, 'process_queue' ) );
			self::$shutdown_hooked = true;
		}
	}

	private static function queue_many( $ids ) {
		if ( count( $ids ) > self::BATCH_SIZE ) {
			self::start_rebuild(); // Too many for one request.
			return;
		}

		foreach ( $ids as $id ) {
			self::queue_post( $id );
		}
	}

	public static function process_queue() {
		$ids         = array_keys( self::$queue );
		self::$queue = array();

		if ( empty( $ids ) || ! self::is_ready() ) {
			return;
		}

		foreach ( $ids as $id ) {
			self::index_post( $id );
		}
	}

	public static function on_status_change( $new_status, $old_status, $post ) {
		if ( ! $post instanceof WP_Post || QueryPress_Plugin::CPT !== $post->post_type ) {
			return;
		}

		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::queue_post( $post->ID );
		}
	}

	public static function on_before_delete( $post_id, $post = null ) {
		if ( $post instanceof WP_Post && QueryPress_Plugin::CPT === $post->post_type ) {
			self::queue_post( $post_id );
		}
	}

	/**
	 * Fires for any post meta on the site, so check the key first (cheap).
	 */
	public static function on_meta_change( $meta_id, $post_id, $meta_key ) {
		if ( is_string( $meta_key ) && 0 === strpos( $meta_key, QueryPress_Plugin::META_PREFIX ) ) {
			self::queue_post( $post_id );
		}
	}

	public static function on_object_terms( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( QueryPress_Plugin::TAXONOMY === $taxonomy ) {
			self::queue_post( $object_id );
		}
	}

	public static function on_term_edited( $term_id, $tt_id, $taxonomy ) {
		if ( QueryPress_Plugin::TAXONOMY !== $taxonomy ) {
			return;
		}

		$ids = get_objects_in_term( $term_id, $taxonomy );
		if ( ! is_wp_error( $ids ) && ! empty( $ids ) ) {
			self::queue_many( $ids );
		}
	}

	public static function on_term_deleted( $term, $tt_id, $taxonomy, $deleted_term = null, $object_ids = array() ) {
		if ( QueryPress_Plugin::TAXONOMY === $taxonomy && is_array( $object_ids ) && ! empty( $object_ids ) ) {
			self::queue_many( $object_ids );
		}
	}

	public static function on_fields_added( $option, $value ) {
		self::on_fields_updated( array(), $value );
	}

	public static function on_fields_updated( $old_value, $new_value ) {
		if ( ! self::is_ready() ) {
			return;
		}

		if ( self::fields_signature( $old_value ) !== self::fields_signature( $new_value ) ) {
			self::start_rebuild();
		}
	}

	/**
	 * Only what affects the index: which fields exist and how they are used.
	 * Changing a label does not require a rebuild.
	 */
	private static function fields_signature( $fields ) {
		$signature = array();

		foreach ( (array) $fields as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}
			$signature[ $field['key'] ] = ( ! empty( $field['searchable'] ) ? 's' : '' )
				. ( ! empty( $field['filterable'] ) ? 'f' : '' )
				. ( isset( $field['type'] ) ? $field['type'] : 'text' );
		}

		ksort( $signature );

		return $signature;
	}

	/* ---------------------------------------------------------------------
	 * Indexing one record
	 * ------------------------------------------------------------------ */

	public static function index_post( $post_id ) {
		global $wpdb;

		$post_id = (int) $post_id;
		$post    = get_post( $post_id );

		// Password-protected records are never indexed, so their data cannot appear in searches.
		if ( ! $post || QueryPress_Plugin::CPT !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			self::delete_post( $post_id );
			return;
		}

		$meta_parts = array();
		$values     = array();

		foreach ( QueryPress_Plugin::get_fields() as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}

			$raw = get_post_meta( $post_id, QueryPress_Plugin::get_meta_key( $field['key'] ), true );
			if ( ! is_scalar( $raw ) ) {
				continue;
			}

			$raw = trim( (string) $raw );
			if ( '' === $raw ) {
				continue;
			}

			if ( ! empty( $field['searchable'] ) ) {
				$meta_parts[] = $raw;
			}
			if ( ! empty( $field['filterable'] ) ) {
				$values[ $field['key'] ] = array(
					'type'  => isset( $field['type'] ) ? $field['type'] : 'text',
					'value' => $raw,
				);
			}
		}

		// Category names are searchable too.
		$terms = wp_get_object_terms( $post_id, QueryPress_Plugin::TAXONOMY, array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $terms ) ) {
			$meta_parts = array_merge( $meta_parts, $terms );
		}

		$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) . ' ' . $post->post_excerpt );

		$wpdb->replace(
			self::index_table(),
			array(
				'post_id'      => $post_id,
				'title_norm'   => self::limit( self::normalize( $post->post_title ) ),
				'meta_norm'    => self::limit( self::normalize( implode( ' ', $meta_parts ) ) ),
				'content_norm' => self::limit( self::normalize( $content ) ),
			),
			array( '%d', '%s', '%s', '%s' )
		);

		$wpdb->delete( self::values_table(), array( 'post_id' => $post_id ), array( '%d' ) );

		foreach ( $values as $key => $data ) {
			$number = ( 'number' === $data['type'] && is_numeric( $data['value'] ) ) ? (float) $data['value'] : null;

			$wpdb->insert(
				self::values_table(),
				array(
					'post_id'    => $post_id,
					'field_key'  => $key,
					'value_text' => self::limit( $data['value'], 191 ),
					'value_num'  => $number,
				),
				array( '%d', '%s', '%s', '%f' )
			);
		}
	}

	public static function delete_post( $post_id ) {
		global $wpdb;

		$post_id = (int) $post_id;

		$wpdb->delete( self::index_table(), array( 'post_id' => $post_id ), array( '%d' ) );
		$wpdb->delete( self::values_table(), array( 'post_id' => $post_id ), array( '%d' ) );
	}

	/* ---------------------------------------------------------------------
	 * Full rebuild, in batches
	 * ------------------------------------------------------------------ */

	/**
	 * Starts a rebuild: the first batch runs now, the rest through WP-Cron.
	 * The old index keeps working while it is rebuilt.
	 */
	public static function start_rebuild() {
		if ( ! self::is_ready() ) {
			return;
		}

		$state               = self::get_state();
		$state['rebuilding'] = true;
		$state['last_id']    = 0;
		self::save_state( $state );

		self::process_batch();
	}

	public static function process_batch() {
		global $wpdb;

		$state = self::get_state();
		if ( empty( $state['rebuilding'] ) || ! self::is_ready() ) {
			return;
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID ASC LIMIT %d",
				QueryPress_Plugin::CPT,
				(int) $state['last_id'],
				self::BATCH_SIZE
			)
		);

		foreach ( $ids as $id ) {
			self::index_post( (int) $id );
			$state['last_id'] = (int) $id;
		}

		if ( count( $ids ) < self::BATCH_SIZE ) {
			self::remove_orphans();
			$state['rebuilding'] = false;
			$state['last_id']    = 0;
			self::save_state( $state );
			return;
		}

		self::save_state( $state );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}
	}

	/**
	 * Removes rows of records that no longer exist, are not published or are password-protected.
	 */
	private static function remove_orphans() {
		global $wpdb;

		foreach ( array( self::index_table(), self::values_table() ) as $table ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and contains no user input.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE t FROM {$table} t LEFT JOIN {$wpdb->posts} p ON p.ID = t.post_id AND p.post_type = %s AND p.post_status = 'publish' AND p.post_password = '' WHERE p.ID IS NULL",
					QueryPress_Plugin::CPT
				)
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Text helpers (also used by the search)
	 * ------------------------------------------------------------------ */

	/**
	 * Lowercase, no accents, no punctuation: "Teléfono, 24h" becomes "telefono 24h".
	 * The search applies the same function to what the user types.
	 */
	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = wp_check_invalid_utf8( $text, true );
		$text = remove_accents( $text );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );

		$clean = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		if ( null === $clean ) {
			$clean = $text;
		}

		return trim( $clean );
	}

	private static function limit( $text, $max = self::MAX_TEXT_LEN ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max, 'UTF-8' );
		}

		return substr( $text, 0, $max );
	}
}