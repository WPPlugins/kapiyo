<?php
/**
 * Post types, capabilities, upgrades and translations.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WPEG_CAP_MANAGE = 'wpeg_manage_events';
const WPEG_CAP_SCAN   = 'wpeg_scan_tickets';
const WPEG_ROLE_DOOR  = 'wpeg_door_staff';

function wpeg_register_cpts() {
	register_post_type(
		'wpeg_event',
		array(
			'labels'       => array(
				'name'          => __( 'Events', 'kapiyo' ),
				'singular_name' => __( 'Event', 'kapiyo' ),
			),
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
		)
	);
	register_post_type(
		'wpeg_attendee',
		array(
			'labels'       => array(
				'name'          => __( 'Attendees', 'kapiyo' ),
				'singular_name' => __( 'Attendee', 'kapiyo' ),
			),
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
		)
	);
}
add_action( 'init', 'wpeg_register_cpts' );

/**
 * Install / upgrade. The activation hook does not run when plugin files are replaced over
 * FTP, so the version is compared on every request with a cheap option lookup.
 */
function wpeg_install() {
	$admin = get_role( 'administrator' );
	if ( $admin ) {
		$admin->add_cap( WPEG_CAP_MANAGE );
		$admin->add_cap( WPEG_CAP_SCAN );
	}

	if ( ! get_role( WPEG_ROLE_DOOR ) ) {
		add_role(
			WPEG_ROLE_DOOR,
			__( 'Door Staff', 'kapiyo' ),
			array(
				'read'        => true,
				WPEG_CAP_SCAN => true,
			)
		);
	}

	if ( false === get_option( 'wpeg_settings' ) ) {
		add_option( 'wpeg_settings', array(), '', 'no' );
	}

	wpeg_log_install();

	/**
	 * Runs after the core plugin is installed or upgraded. Add-ons create their roles and tables here.
	 */
	do_action( 'wpeg_install' );

	update_option( 'wpeg_version', WPEG_VERSION, false );
}

add_action(
	'init',
	function () {
		if ( get_option( 'wpeg_version' ) !== WPEG_VERSION ) {
			wpeg_install();
		}
	},
	5
);

/** Door staff land on the site, not in the dashboard, after logging in. */
add_filter(
	'login_redirect',
	function ( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && in_array( WPEG_ROLE_DOOR, (array) $user->roles, true ) && ( empty( $requested ) || false !== strpos( $requested, 'wp-admin' ) ) ) {
			return home_url( '/' );
		}
		return $redirect_to;
	},
	10,
	3
);

add_action(
	'after_setup_theme',
	function () {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( in_array( WPEG_ROLE_DOOR, (array) $user->roles, true ) && count( $user->roles ) === 1 ) {
				show_admin_bar( false );
			}
		}
	}
);
