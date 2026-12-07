<?php
/**
 * Kapiyo Pro links: a plugin-row link, a card on the settings page and one
 * dismissible notice on Kapiyo's own screens. Nothing shows when Pro is active,
 * and nothing shows outside Kapiyo's pages.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Is Kapiyo Pro active? */
function wpeg_has_pro() {
	return defined( 'WPEG_PRO_VERSION' );
}

/**
 * Link to the Pro pricing on kapiyo.net, tagged with where it was clicked.
 *
 * @param string $where Short placement name, e.g. 'plugins' or 'settings'.
 */
function wpeg_pro_url( $where ) {
	return add_query_arg(
		array(
			'utm_source'   => 'kapiyo-plugin',
			'utm_medium'   => 'wp-admin',
			'utm_campaign' => sanitize_key( $where ),
		),
		'https://kapiyo.net/'
	) . '#pricing';
}

/* Plugins screen: "Get Pro" next to Settings. */
add_filter(
	'plugin_action_links_' . plugin_basename( WPEG_FILE ),
	function ( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=wpeg-settings' ) ) . '">' . esc_html__( 'Settings', 'kapiyo' ) . '</a>' );
		}
		if ( ! wpeg_has_pro() ) {
			$links[] = '<a href="' . esc_url( wpeg_pro_url( 'plugins' ) ) . '" target="_blank" rel="noopener" style="font-weight:600">' . esc_html__( 'Get Pro', 'kapiyo' ) . '</a>';
		}
		return $links;
	}
);

/** Card at the top of the settings page. */
function wpeg_render_pro_card() {
	if ( wpeg_has_pro() ) {
		return;
	}
	$items = array(
		__( 'Walk-in registration at the door, with a printable QR poster', 'kapiyo' ),
		__( 'A read-only registration report for organizers', 'kapiyo' ),
		__( 'Certificate and name badge templates with your own design', 'kapiyo' ),
		__( 'One-click PDF downloads for badges and certificates', 'kapiyo' ),
	);
	?>
	<div class="wpeg-pro-card">
		<div>
			<h2><?php esc_html_e( 'Kapiyo Pro', 'kapiyo' ); ?></h2>
			<ul>
				<?php foreach ( $items as $item ) : ?>
					<li><?php echo esc_html( $item ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<p><a class="button button-primary" href="<?php echo esc_url( wpeg_pro_url( 'settings' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Pro plans', 'kapiyo' ); ?></a></p>
	</div>
	<?php
}

/* One notice on Kapiyo's screens, after the first event exists. Dismissed for good per user. */
add_action(
	'admin_notices',
	function () {
		if ( wpeg_has_pro() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'wpeg-events' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'wpeg_pro_notice_dismissed', true ) ) {
			return;
		}
		$has_event = get_posts(
			array(
				'post_type'      => 'wpeg_event',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( ! $has_event ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=wpeg_dismiss_pro_notice' ), 'wpeg_dismiss_pro_notice' );
		echo '<div class="notice notice-info inline wpeg-pro-notice"><p>'
			. esc_html__( 'Expecting guests without a registration? Kapiyo Pro adds walk-in registration at the door, organizer reports and one-click PDF badges and certificates.', 'kapiyo' )
			. ' <a href="' . esc_url( wpeg_pro_url( 'notice' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro plans', 'kapiyo' ) . '</a>'
			. ' · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Don\'t show again', 'kapiyo' ) . '</a>'
			. '</p></div>';
	}
);

add_action(
	'admin_post_wpeg_dismiss_pro_notice',
	function () {
		check_admin_referer( 'wpeg_dismiss_pro_notice' );
		update_user_meta( get_current_user_id(), 'wpeg_pro_notice_dismissed', 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wpeg-events' ) );
		exit;
	}
);
