<?php
/**
 * Full-screen template: the registration and door check-in pages open without the theme header,
 * menu and footer. The page type is detected from the shortcode, so there is no template
 * to choose per page.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Is the current page one of the plugin screens?
 *
 * @return string 'scan' | 'register' | ''
 */
function wpeg_current_screen_type() {
	static $type = null;
	if ( null !== $type ) {
		return $type;
	}
	$type = '';
	if ( ! is_singular() ) {
		return $type;
	}
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post ) {
		return $type;
	}
	if ( has_shortcode( $post->post_content, 'kapiyo_door_scanner' ) ) {
		$type = 'scan';
	} elseif ( has_shortcode( $post->post_content, 'kapiyo_registration_form' ) ) {
		$type = 'register';
	}
	return $type;
}

/** Should this page use the plugin's full-screen template? */
function wpeg_use_canvas() {
	$type = wpeg_current_screen_type();
	if ( '' === $type ) {
		return false;
	}
	// The door screen is always full screen; the registration form depends on the setting.
	$use = 'scan' === $type || (bool) wpeg_settings( 'reg_canvas' );

	/**
	 * Turns the full-screen template on or off per page.
	 *
	 * @param bool   $use  Whether to use full screen.
	 * @param string $type 'register' or 'scan'.
	 * @param int    $id   Page ID.
	 */
	return (bool) apply_filters( 'wpeg_use_canvas', $use, $type, get_queried_object_id() );
}

add_filter(
	'template_include',
	function ( $template ) {
		if ( wpeg_use_canvas() ) {
			return WPEG_DIR . 'templates/canvas.php';
		}
		return $template;
	},
	99
);

// Load the stylesheet in <head> so the page never flashes unstyled.
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( wpeg_current_screen_type() ) {
			wp_enqueue_style( 'wpeg-public' );
		}
	},
	11
);

// Browser theme color for the door screen.
add_action(
	'wp_head',
	function () {
		$type = wpeg_current_screen_type();
		if ( 'scan' === $type ) {
			echo '<meta name="theme-color" content="#0D1424">' . "\n";
		}
	},
	1
);

// Keep the door check-in page out of search engines.
add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( 'scan' === wpeg_current_screen_type() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}
);
