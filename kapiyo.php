<?php
/**
 * Plugin Name:       Kapiyo
 * Plugin URI:        https://wordpress.org/plugins/kapiyo/
 * Description:       Event registration forms, QR code door check-in for multiple staff at once, name badges and verifiable attendance certificates.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Levent Sadık Yavuz
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kapiyo
 * Domain Path:       /languages
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPEG_VERSION', '1.1.0' );
define( 'WPEG_FILE', __FILE__ );
define( 'WPEG_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPEG_URL', plugin_dir_url( __FILE__ ) );

require_once WPEG_DIR . 'includes/class-wpeg-qr.php';
require_once WPEG_DIR . 'includes/helpers.php';
require_once WPEG_DIR . 'includes/log.php';
require_once WPEG_DIR . 'includes/install.php';
require_once WPEG_DIR . 'includes/mail.php';
require_once WPEG_DIR . 'includes/rest.php';
require_once WPEG_DIR . 'includes/ticket.php';
require_once WPEG_DIR . 'includes/turnstile.php';
require_once WPEG_DIR . 'includes/pdf.php';
require_once WPEG_DIR . 'includes/admin.php';
require_once WPEG_DIR . 'includes/admin-log.php';
require_once WPEG_DIR . 'includes/shortcodes.php';
require_once WPEG_DIR . 'includes/canvas.php';
require_once WPEG_DIR . 'includes/door-auth.php';
require_once WPEG_DIR . 'includes/privacy.php';
require_once WPEG_DIR . 'includes/upsell.php';

register_activation_hook( __FILE__, 'wpeg_install' );

/**
 * Lets add-ons (such as Kapiyo Pro) know the core is loaded.
 */
do_action( 'wpeg_loaded' );
