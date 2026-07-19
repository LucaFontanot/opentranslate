<?php
/**
 * Uninstall handler — cleanup on plugin removal.
 *
 * @package WPOpenTranslate
 */

// If uninstall is not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Load the DB class to drop tables.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpot-db.php';

\WPOpenTranslate\DB::drop_tables();

// Delete options.
delete_option( 'wpot_db_version' );
delete_option( 'wpot_url_mode' );
delete_option( 'wpot_hide_default_prefix' );
delete_option( 'wpot_auto_detect' );
delete_option( 'wpot_backfill_pending' );
delete_option( 'wpot_rewrite_check' );

// Clear scheduled hooks.
wp_clear_scheduled_hook( 'wpot_daily_cleanup' );

// Clear any transients.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_wpot_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wpot_' ) . '%'
	)
);
