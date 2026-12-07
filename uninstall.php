<?php
/**
 * Removes the plugin's roles, capabilities, settings and activity log on uninstall.
 * Events and attendee records are kept on purpose and come back on reinstall;
 * delete them from the Events and Attendees screens first if you want them gone.
 *
 * @package Kapiyo
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

remove_role( 'wpeg_door_staff' );
$wpeg_admin = get_role( 'administrator' );
if ( $wpeg_admin ) {
	$wpeg_admin->remove_cap( 'wpeg_manage_events' );
	$wpeg_admin->remove_cap( 'wpeg_scan_tickets' );
}
delete_option( 'wpeg_settings' );
delete_option( 'wpeg_version' );
delete_metadata( 'user', 0, 'wpeg_pro_notice_dismissed', '', true );

// The activity log is operational data and is removed with the plugin.
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpeg_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange
wp_clear_scheduled_hook( 'wpeg_log_purge' );
