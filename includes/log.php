<?php
/**
 * Activity log: door scans, registrations, admin actions, emails and exports.
 *
 * Not stored: passwords, email contents or full door codes (only the last 4 characters).
 * IP addresses are stored only for actions by logged-in users (staff and admins), never
 * for visitors.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpeg_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'wpeg_log';
}

/** Creates or updates the table. Called from wpeg_install(). */
function wpeg_log_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = wpeg_log_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			attendee_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(40) NOT NULL DEFAULT '',
			result varchar(10) NOT NULL DEFAULT '',
			source varchar(20) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ip varchar(45) NOT NULL DEFAULT '',
			code_tail varchar(8) NOT NULL DEFAULT '',
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY event_action (event_id,action,result),
			KEY attendee_id (attendee_id)
		) {$charset};"
	);
}

/** Display names of the action types. */
function wpeg_log_actions() {
	$actions = array(
		'scan'            => __( 'Door scan', 'kapiyo' ),
		'register'        => __( 'Form registration', 'kapiyo' ),
		'checkin'         => __( 'Checked in from admin', 'kapiyo' ),
		'undo'            => __( 'Check-in undone', 'kapiyo' ),
		'attendee_create' => __( 'Attendee added', 'kapiyo' ),
		'attendee_update' => __( 'Attendee updated', 'kapiyo' ),
		'attendee_delete' => __( 'Attendee moved to trash', 'kapiyo' ),
		'event_create'    => __( 'Event created', 'kapiyo' ),
		'event_update'    => __( 'Event updated', 'kapiyo' ),
		'event_delete'    => __( 'Event moved to trash', 'kapiyo' ),
		'page_create'     => __( 'Page created', 'kapiyo' ),
		'mail_reg'        => __( 'Registration email', 'kapiyo' ),
		'mail_ticket'     => __( 'Ticket email', 'kapiyo' ),
		'mail_cert'       => __( 'Certificate email', 'kapiyo' ),
		'mail_queue'      => __( 'Bulk email queued', 'kapiyo' ),
		'export_csv'      => __( 'CSV exported', 'kapiyo' ),
		'badge_download'  => __( 'Badges downloaded', 'kapiyo' ),
		'settings'        => __( 'Settings changed', 'kapiyo' ),
		'door_login'      => __( 'Door screen login', 'kapiyo' ),
		'door_logout'     => __( 'Door screen logout', 'kapiyo' ),
	);
	/**
	 * Filters the activity log action types. Add-ons register their own actions here.
	 *
	 * @param array $actions Action key => label.
	 */
	return (array) apply_filters( 'wpeg_log_actions', $actions );
}

/** Only the last 4 characters of a code: "…3DF1". */
function wpeg_log_tail( $code ) {
	$code = (string) $code;
	return '' === $code ? '' : '…' . substr( $code, -4 );
}

/**
 * Records an event. Never throws; if the row cannot be written, the request carries on.
 *
 * @param string $action One of the wpeg_log_actions() keys.
 * @param array  $args   event_id, attendee_id, result (ok|warning|error), source, code, duration_ms, message.
 */
function wpeg_log( $action, array $args = array() ) {
	global $wpdb;
	if ( ! apply_filters( 'wpeg_log_enabled', true, $action, $args ) ) {
		return;
	}
	$user_id = (int) get_current_user_id();
	$result  = $args['result'] ?? 'ok';
	$row     = array(
		'created_at'  => current_time( 'mysql' ),
		'event_id'    => (int) ( $args['event_id'] ?? 0 ),
		'attendee_id' => (int) ( $args['attendee_id'] ?? 0 ),
		'action'      => substr( sanitize_key( $action ), 0, 40 ),
		'result'      => in_array( $result, array( 'ok', 'warning', 'error' ), true ) ? $result : 'ok',
		'source'      => substr( sanitize_key( $args['source'] ?? '' ), 0, 20 ),
		'user_id'     => $user_id,
		'ip'          => $user_id ? substr( wpeg_client_ip(), 0, 45 ) : '', // Staff and admin IPs only.
		'code_tail'   => isset( $args['code'] ) ? wpeg_log_tail( $args['code'] ) : '',
		'duration_ms' => max( 0, (int) ( $args['duration_ms'] ?? 0 ) ),
		'message'     => mb_substr( wp_strip_all_tags( (string) ( $args['message'] ?? '' ) ), 0, 255 ),
	);
	$suppress = $wpdb->suppress_errors( true );
	$wpdb->insert( wpeg_log_table(), $row, array( '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->suppress_errors( $suppress );
}

/* ---------------------------------------------------------------------
 * Retention: expired rows are deleted daily in small batches.
 * ------------------------------------------------------------------- */

function wpeg_log_retention_days() {
	return max( 7, min( 730, (int) wpeg_settings( 'log_retention_days' ) ) );
}

add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'wpeg_log_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpeg_log_purge' );
		}
	}
);

add_action( 'wpeg_log_purge', 'wpeg_log_purge' );
function wpeg_log_purge() {
	global $wpdb;
	$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - wpeg_log_retention_days() * DAY_IN_SECONDS );
	$table  = wpeg_log_table();
	// Deletes in batches of 5,000 so the table is never locked for long.
	for ( $i = 0; $i < 40; $i++ ) {
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT 5000', $table, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $deleted ) {
			break;
		}
	}
}

/* ---------------------------------------------------------------------
 * Queries
 * ------------------------------------------------------------------- */

/** Failed door scans per event. */
function wpeg_log_failed_scan_counts() {
	global $wpdb;
	$table = wpeg_log_table();
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT event_id, COUNT(*) AS n FROM %i WHERE action = 'scan' AND result = 'error' GROUP BY event_id", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$out   = array();
	foreach ( (array) $rows as $r ) {
		$out[ (int) $r->event_id ] = (int) $r->n;
	}
	return $out;
}

/**
 * Filtered list.
 *
 * @param array $f event, action, result, from (Y-m-d), to (Y-m-d), page, per_page.
 * @return array( 'rows' => array, 'total' => int )
 */
function wpeg_log_query( array $f ) {
	global $wpdb;
	$table = wpeg_log_table();

	$event  = ! empty( $f['event'] ) ? (int) $f['event'] : 0;
	$action = ( ! empty( $f['action'] ) && isset( wpeg_log_actions()[ $f['action'] ] ) ) ? (string) $f['action'] : '';
	$result = ( ! empty( $f['result'] ) && in_array( $f['result'], array( 'ok', 'warning', 'error' ), true ) ) ? (string) $f['result'] : '';
	$from   = ( ! empty( $f['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $f['from'] ) ) ? $f['from'] . ' 00:00:00' : '';
	$to     = ( ! empty( $f['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $f['to'] ) ) ? $f['to'] . ' 23:59:59' : '';

	$per_page = max( 1, min( 5000, (int) ( $f['per_page'] ?? 50 ) ) );
	$page     = max( 1, (int) ( $f['page'] ?? 1 ) );
	$offset   = ( $page - 1 ) * $per_page;

	// Fixed SQL: an empty filter value switches its condition off.

	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$total = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM %i
			 WHERE ( %d = 0 OR event_id = %d ) AND ( %s = '' OR action = %s ) AND ( %s = '' OR result = %s )
			 AND ( %s = '' OR created_at >= %s ) AND ( %s = '' OR created_at <= %s )",
			$table,
			$event,
			$event,
			$action,
			$action,
			$result,
			$result,
			$from,
			$from,
			$to,
			$to
		)
	);
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM %i
			 WHERE ( %d = 0 OR event_id = %d ) AND ( %s = '' OR action = %s ) AND ( %s = '' OR result = %s )
			 AND ( %s = '' OR created_at >= %s ) AND ( %s = '' OR created_at <= %s )
			 ORDER BY id DESC LIMIT %d OFFSET %d",
			$table,
			$event,
			$event,
			$action,
			$action,
			$result,
			$result,
			$from,
			$from,
			$to,
			$to,
			$per_page,
			$offset
		)
	);
	// phpcs:enable

	return array(
		'rows'  => (array) $rows,
		'total' => $total,
	);
}

/* ---------------------------------------------------------------------
 * Settings change log
 * ------------------------------------------------------------------- */

add_action(
	'update_option_wpeg_settings',
	function ( $old, $new ) {
		$old     = (array) $old;
		$new     = (array) $new;
		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $k ) {
			if ( ( $old[ $k ] ?? null ) != ( $new[ $k ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
				$changed[] = $k;
			}
		}
		if ( $changed ) {
			/* translators: %s: comma-separated list of setting keys */
			wpeg_log( 'settings', array( 'source' => 'panel', 'message' => sprintf( __( 'Changed: %s', 'kapiyo' ), implode( ', ', $changed ) ) ) );
		}
	},
	10,
	2
);
