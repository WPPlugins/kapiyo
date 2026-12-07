<?php
/**
 * Cloudflare Turnstile: bot protection for the registration form (no picture puzzles; most people see nothing).
 *
 * Keys can be entered in Settings, or kept out of the database in wp-config.php
 * (constants take priority):
 *   define( 'WPEG_TURNSTILE_SITE_KEY', '0x4AAAA...' );
 *   define( 'WPEG_TURNSTILE_SECRET', '0x4AAAA...' );
 * Without both keys the check is off and the form works as usual.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WPEG_TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
const WPEG_TURNSTILE_ACTION     = 'wpeg_register';

function wpeg_turnstile_site_key() {
	if ( defined( 'WPEG_TURNSTILE_SITE_KEY' ) ) {
		return trim( (string) WPEG_TURNSTILE_SITE_KEY );
	}
	return trim( (string) wpeg_settings( 'turnstile_site_key' ) );
}

function wpeg_turnstile_secret() {
	if ( defined( 'WPEG_TURNSTILE_SECRET' ) ) {
		return trim( (string) WPEG_TURNSTILE_SECRET );
	}
	return trim( (string) wpeg_settings( 'turnstile_secret' ) );
}

/** Are the keys coming from wp-config.php? */
function wpeg_turnstile_from_config() {
	return defined( 'WPEG_TURNSTILE_SITE_KEY' ) || defined( 'WPEG_TURNSTILE_SECRET' );
}

function wpeg_turnstile_enabled() {
	$on = '' !== wpeg_turnstile_site_key() && '' !== wpeg_turnstile_secret();
	return (bool) apply_filters( 'wpeg_turnstile_enabled', $on );
}

add_filter(
	'wpeg_default_settings',
	function ( $d ) {
		$d['turnstile_site_key'] = '';
		$d['turnstile_secret']   = '';
		return $d;
	}
);

add_action(
	'wp_enqueue_scripts',
	function () {
		// render=explicit: register.js renders the widget so it can be reset after an error.
		wp_register_script( 'wpeg-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare does not version this URL.
	}
);

/** Placeholder inside the form. */
function wpeg_turnstile_markup() {
	if ( ! wpeg_turnstile_enabled() ) {
		return '';
	}
	wp_enqueue_script( 'wpeg-turnstile' );
	return '<div class="wpeg-turnstile" data-wpeg-turnstile data-sitekey="' . esc_attr( wpeg_turnstile_site_key() ) . '" data-action="' . esc_attr( WPEG_TURNSTILE_ACTION ) . '"></div>'
		. '<p class="wpeg-field__error" data-for="turnstile"></p>';
}

/**
 * Verifies the Turnstile token from the form with Cloudflare.
 *
 * If Cloudflare cannot be reached the registration is not blocked (the honeypot and timing
 * checks still apply) and the event is written to the activity log, so an outage at
 * Cloudflare never stops registrations.
 *
 * @return true|WP_Error
 */
function wpeg_turnstile_verify( $token, $event_id = 0 ) {
	if ( ! wpeg_turnstile_enabled() ) {
		return true;
	}
	$token = (string) $token;
	if ( '' === $token || strlen( $token ) > 2048 ) {
		return new WP_Error(
			'wpeg_captcha',
			__( 'The security check is not complete. Wait a few seconds and try again.', 'kapiyo' ),
			array(
				'status' => 403,
				'fields' => array( 'turnstile' => __( 'The security check is not complete.', 'kapiyo' ) ),
			)
		);
	}

	$response = wp_remote_post(
		WPEG_TURNSTILE_VERIFY_URL,
		array(
			'timeout' => 5,
			'body'    => array(
				'secret'   => wpeg_turnstile_secret(),
				'response' => $token,
				'remoteip' => wpeg_client_ip(),
			),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		wpeg_log(
			'register',
			array(
				'event_id' => $event_id,
				'result'   => 'warning',
				'source'   => 'form',
				'message'  => __( 'Turnstile could not be reached; the check was skipped.', 'kapiyo' ),
			)
		);
		return true;
	}

	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$ok   = is_array( $data ) && ! empty( $data['success'] )
		&& ( empty( $data['action'] ) || WPEG_TURNSTILE_ACTION === $data['action'] );

	if ( ! $ok ) {
		$codes = is_array( $data ) && ! empty( $data['error-codes'] ) ? implode( ', ', array_map( 'sanitize_key', (array) $data['error-codes'] ) ) : '-';
		// A wrong secret key should not close the form; log it so the admin sees it.
		if ( false !== strpos( $codes, 'invalid-input-secret' ) || false !== strpos( $codes, 'missing-input-secret' ) ) {
			wpeg_log(
				'register',
				array(
					'event_id' => $event_id,
					'result'   => 'error',
					'source'   => 'form',
					'message'  => __( 'The Turnstile secret key is invalid. The check was skipped.', 'kapiyo' ),
				)
			);
			return true;
		}
		wpeg_log(
			'register',
			array(
				'event_id' => $event_id,
				'result'   => 'warning',
				'source'   => 'form',
				/* translators: %s: Cloudflare error codes */
				'message'  => sprintf( __( 'Rejected: Turnstile check failed (%s).', 'kapiyo' ), $codes ),
			)
		);
		return new WP_Error(
			'wpeg_captcha',
			__( 'The security check failed. Reload the page and try again.', 'kapiyo' ),
			array(
				'status' => 403,
				'fields' => array( 'turnstile' => __( 'The security check failed.', 'kapiyo' ) ),
			)
		);
	}
	return true;
}
