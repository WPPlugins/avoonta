<?php
/**
 * Uninstall: removes every option, transient, scheduled send and the log
 * table, on every site of a network.
 *
 * @package Avoonta
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes the plugin's data from the current site.
 */
function avoonta_uninstall_site() {
	global $wpdb;
	foreach ( array( 'avoonta_settings', 'avoonta_api_key', 'avoonta_trigger_url', 'avoonta_forms', 'avoonta_db_version' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'avoonta_agents' );
	// Per-user notices (avoonta_notice_<user id>), kept at most two minutes.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_avoonta_notice_' ) . '%', $wpdb->esc_like( '_transient_timeout_avoonta_notice_' ) . '%' ) );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'avoonta_send' );
	}
	wp_unschedule_hook( 'avoonta_send' );

	$table = $wpdb->prefix . 'avoonta_log';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- removing our own table.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $avoonta_site_id ) {
		switch_to_blog( $avoonta_site_id );
		avoonta_uninstall_site();
		restore_current_blog();
	}
} else {
	avoonta_uninstall_site();
}
