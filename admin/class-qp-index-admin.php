<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Counting rows of the plugin's own index table needs a direct query.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Admin page "Search index": shows the state of the index and rebuilds it with a progress bar.
 * The rebuild runs in small batches driven by the page itself, so it does not depend on WP-Cron.
 */
class QueryPress_Index_Admin {

	const PAGE  = 'querypress-index';
	const NONCE = 'querypress_index_admin';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 12 );
		add_action( 'wp_ajax_querypress_index_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_querypress_index_step', array( __CLASS__, 'ajax_step' ) );
	}

	public static function register_menu() {
		add_submenu_page(
			QueryPress_Plugin::MENU_SLUG,
			__( 'Search index', 'paco-live-search' ),
			__( 'Search index', 'paco-live-search' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Status
	 * ------------------------------------------------------------------ */

	private static function get_status() {
		global $wpdb;

		$state     = QueryPress_Index::get_state();
		$ready     = QueryPress_Index::is_ready();
		$rebuild   = ! empty( $state['rebuilding'] );
		$counts    = wp_count_posts( QueryPress_Plugin::CPT );
		$published = ( $counts && isset( $counts->publish ) ) ? (int) $counts->publish : 0;
		$indexed   = 0;
		$processed = $published;

		if ( $ready ) {
			$table = QueryPress_Index::index_table();

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and contains no user input.
			$indexed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );

			if ( $rebuild ) {
				$processed = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID <= %d",
						QueryPress_Plugin::CPT,
						(int) $state['last_id']
					)
				);
			}
		}

		return array(
			'ready'      => $ready,
			'rebuilding' => $rebuild,
			'fulltext'   => QueryPress_Index::has_fulltext(),
			'published'  => $published,
			'indexed'    => $indexed,
			'processed'  => $processed,
		);
	}

	/* ---------------------------------------------------------------------
	 * Ajax
	 * ------------------------------------------------------------------ */

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'paco-live-search' ), 403 );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Index batches can take a while on large catalogs.
		}
	}

	/**
	 * Repairs the tables if needed, checks FULLTEXT again and starts a rebuild.
	 * The first batch runs now; the page asks for the rest.
	 */
	public static function ajax_start() {
		self::guard();

		delete_transient( 'querypress_install_lock' );

		if ( ! QueryPress_Index::install() ) {
			wp_send_json_error( __( 'The index tables could not be created. Check the database permissions or ask your host.', 'paco-live-search' ) );
		}

		wp_clear_scheduled_hook( QueryPress_Index::CRON_HOOK ); // This page drives the rebuild.

		wp_send_json_success( self::get_status() );
	}

	public static function ajax_step() {
		self::guard();

		$state = QueryPress_Index::get_state();

		if ( ! empty( $state['rebuilding'] ) ) {
			QueryPress_Index::process_batch();
			wp_clear_scheduled_hook( QueryPress_Index::CRON_HOOK );
		}

		wp_send_json_success( self::get_status() );
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$status = self::get_status();

		wp_register_script( 'querypress-index-admin', false, array(), QUERYPRESS_VERSION, true );
		wp_enqueue_script( 'querypress-index-admin' );
		wp_add_inline_script(
			'querypress-index-admin',
			'window.QueryPressIndexAdmin = ' . wp_json_encode(
				array(
					'nonce'  => wp_create_nonce( self::NONCE ),
					'status' => $status,
					'text'   => array(
						'ready'      => __( 'Ready', 'paco-live-search' ),
						'notReady'   => __( 'Not ready', 'paco-live-search' ),
						'rebuilding' => __( 'Rebuilding...', 'paco-live-search' ),
						'fulltext'   => __( 'FULLTEXT (fast)', 'paco-live-search' ),
						'basic'      => __( 'Basic (slower with many records)', 'paco-live-search' ),
						'working'    => __( 'Indexing...', 'paco-live-search' ),
						'done'       => __( 'Done. The index is up to date.', 'paco-live-search' ),
						'notReadyEnd' => __( 'The index could not be completed. Try again, or ask your host.', 'paco-live-search' ),
						'error'      => __( 'Stopped:', 'paco-live-search' ),
					),
				)
			) . ';',
			'before'
		);
		wp_add_inline_script( 'querypress-index-admin', self::get_script() );

		$warn_hidden = ! ( $status['ready'] && ! $status['rebuilding'] && $status['indexed'] !== $status['published'] );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Search index', 'paco-live-search' ); ?></h1>

			<p><?php esc_html_e( 'The plugin keeps its own index of your records so searches stay fast. It is updated automatically when you save, publish, trash or delete a record, and when you change which fields are searchable or filterable.', 'paco-live-search' ); ?></p>

			<div class="notice notice-warning inline" id="qpi-warning"<?php echo $warn_hidden ? ' hidden' : ''; ?>>
				<p><?php esc_html_e( 'Some published records are missing from the index, so they may not appear in searches. Rebuild the index to fix it.', 'paco-live-search' ); ?></p>
			</div>

			<div class="card" style="max-width:100%;margin-top:20px;">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'State', 'paco-live-search' ); ?></th>
						<td id="qpi-state"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Search method', 'paco-live-search' ); ?></th>
						<td id="qpi-engine"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Published records', 'paco-live-search' ); ?></th>
						<td id="qpi-published"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Records in the index', 'paco-live-search' ); ?></th>
						<td id="qpi-indexed"></td>
					</tr>
				</table>

				<p>
					<button type="button" class="button button-primary" id="qpi-rebuild"><?php esc_html_e( 'Rebuild index', 'paco-live-search' ); ?></button>
				</p>

				<p><progress id="qpi-progress" value="0" max="1" hidden style="width:100%;max-width:400px;"></progress></p>
				<p id="qpi-message" role="status" aria-live="polite"></p>

				<p class="description">
					<?php esc_html_e( 'Use it if you imported records straight into the database, restored a backup, or search results look wrong. It also checks again whether your server supports FULLTEXT. Your records and fields are never changed.', 'paco-live-search' ); ?>
				</p>
				<noscript><p><?php esc_html_e( 'This page needs JavaScript to rebuild the index.', 'paco-live-search' ); ?></p></noscript>
			</div>
		</div>
		<?php
	}

	private static function get_script() {
		return <<<'JS'
( function () {
	'use strict';

	var cfg = window.QueryPressIndexAdmin;

	if ( ! cfg ) {
		return;
	}

	var button  = document.getElementById( 'qpi-rebuild' );
	var message = document.getElementById( 'qpi-message' );
	var bar     = document.getElementById( 'qpi-progress' );
	var warning = document.getElementById( 'qpi-warning' );
	var running = false;

	function post( action ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );

		return fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data ) || 'Error' );
				}
				return json.data;
			} );
	}

	function show( s ) {
		document.getElementById( 'qpi-state' ).textContent     = s.rebuilding ? cfg.text.rebuilding : ( s.ready ? cfg.text.ready : cfg.text.notReady );
		document.getElementById( 'qpi-engine' ).textContent    = s.fulltext ? cfg.text.fulltext : cfg.text.basic;
		document.getElementById( 'qpi-published' ).textContent = s.published;
		document.getElementById( 'qpi-indexed' ).textContent   = s.indexed;

		bar.max    = Math.max( 1, s.published );
		bar.value  = s.rebuilding ? s.processed : bar.max;
		bar.hidden = ! s.rebuilding;

		warning.hidden = ! ( s.ready && ! s.rebuilding && s.indexed !== s.published );
	}

	function finish( s ) {
		running         = false;
		button.disabled = false;
		message.textContent = ( s.ready && ! s.rebuilding ) ? cfg.text.done : cfg.text.notReadyEnd;
	}

	function fail( error ) {
		running         = false;
		button.disabled = false;
		message.textContent = cfg.text.error + ' ' + error.message;
	}

	function loop() {
		// A short pause between batches keeps the server relaxed.
		window.setTimeout( function () {
			post( 'querypress_index_step' ).then( function ( s ) {
				show( s );

				if ( s.rebuilding ) {
					message.textContent = cfg.text.working + ' ' + s.processed + ' / ' + s.published;
					loop();
				} else {
					finish( s );
				}
			} ).catch( fail );
		}, 300 );
	}

	function begin() {
		running         = true;
		button.disabled = true;
		message.textContent = cfg.text.working;
	}

	button.addEventListener( 'click', function () {
		if ( running ) {
			return;
		}

		begin();

		post( 'querypress_index_start' ).then( function ( s ) {
			show( s );

			if ( s.rebuilding ) {
				loop();
			} else {
				finish( s );
			}
		} ).catch( fail );
	} );

	show( cfg.status );

	// A rebuild left half done (for example, the tab was closed): carry on from where it stopped.
	if ( cfg.status.rebuilding ) {
		begin();
		loop();
	}
}() );
JS;
	}
}