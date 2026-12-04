<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * By default the user's content is kept: records, fields, settings and the search index
 * are only removed if "Delete all data on uninstall" was checked in the settings.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The index tables are the plugin's own, so a direct query is intended here.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

( function () {
	global $wpdb;

	// Always: leftovers that are not user content.
	wp_clear_scheduled_hook( 'querypress_rebuild_batch' );
	delete_transient( 'querypress_install_lock' );
	delete_transient( 'querypress_ft_min_len' );

	$settings = get_option( 'querypress_settings', array() );

	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return; // Keep everything else.
	}

	$post_type = 'querypress_record';
	$taxonomy  = 'querypress_category';

	// 1. Records (and their custom field values), in batches to avoid exhausting memory.
	// get_posts() already skips query filters by default, so this runs unaffected by other plugins.
	do {
		$ids = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft' ),
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$deleted = 0;
		foreach ( $ids as $id ) {
			if ( wp_delete_post( $id, true ) ) {
				++$deleted;
			}
		}
	} while ( $deleted > 0 );

	// 2. Categories. The taxonomy is not registered during uninstall, so register it briefly.
	register_taxonomy(
		$taxonomy,
		$post_type,
		array(
			'public'  => false,
			'rewrite' => false,
		)
	);

	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);

	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term_id ) {
			wp_delete_term( (int) $term_id, $taxonomy );
		}
	}

	// 3. Search index tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}querypress_index" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}querypress_values" );

	// 4. Options.
	delete_option( 'querypress_fields' );
	delete_option( 'querypress_settings' );
	delete_option( 'querypress_index_state' );

	// 5. Remove the plugin's URLs from the rewrite rules.
	flush_rewrite_rules();
} )();
