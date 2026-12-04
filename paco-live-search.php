<?php
/**
 * Plugin Name:       Paco Live Search & Directory
 * Plugin URI:        https://querypress.es
 * Description:       Build searchable directories, catalogs and listings with your own fields, live search and filters.
 * Version:           0.2.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Paco Carbonell
 * Author URI:        https://profiles.wordpress.org/pacocarbonell/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paco-live-search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'QUERYPRESS_VERSION', '0.2.1' );
define( 'QUERYPRESS_FILE', __FILE__ );
define( 'QUERYPRESS_PATH', plugin_dir_path( __FILE__ ) );
define( 'QUERYPRESS_URL', plugin_dir_url( __FILE__ ) );

require_once QUERYPRESS_PATH . 'includes/class-qp-plugin.php';
require_once QUERYPRESS_PATH . 'includes/class-qp-index.php';
require_once QUERYPRESS_PATH . 'includes/class-qp-search.php';
require_once QUERYPRESS_PATH . 'public/class-qp-shortcode.php';
require_once QUERYPRESS_PATH . 'public/class-qp-single.php';

if ( is_admin() ) {
	require_once QUERYPRESS_PATH . 'admin/class-qp-admin.php';
	require_once QUERYPRESS_PATH . 'admin/class-qp-metaboxes.php';
	require_once QUERYPRESS_PATH . 'admin/class-qp-index-admin.php';
}

register_activation_hook( QUERYPRESS_FILE, array( 'QueryPress_Plugin', 'activate' ) );
register_deactivation_hook( QUERYPRESS_FILE, array( 'QueryPress_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'QueryPress_Plugin', 'init' ) );
add_action( 'plugins_loaded', array( 'QueryPress_Index', 'init' ) );
add_action( 'plugins_loaded', array( 'QueryPress_Search', 'init' ) );
add_action( 'plugins_loaded', array( 'QueryPress_Single', 'init' ) );

if ( is_admin() ) {
	add_action( 'plugins_loaded', array( 'QueryPress_Index_Admin', 'init' ) );
}
