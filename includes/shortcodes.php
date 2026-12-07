<?php
/**
 * Shortcodes: [kapiyo_registration_form] and [kapiyo_door_scanner].
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_register_style( 'wpeg-public', WPEG_URL . 'assets/css/public.css', array(), WPEG_VERSION );
		wp_register_script( 'wpeg-register', WPEG_URL . 'assets/js/register.js', array( 'wp-i18n' ), WPEG_VERSION, true );
		wp_register_script( 'wpeg-scanner', WPEG_URL . 'assets/js/scanner.js', array( 'wp-i18n' ), WPEG_VERSION, true );
		wp_register_script( 'wpeg-door-login', WPEG_URL . 'assets/js/door-login.js', array(), WPEG_VERSION, true );
		wp_set_script_translations( 'wpeg-register', 'kapiyo' );
		wp_set_script_translations( 'wpeg-scanner', 'kapiyo' );
	}
);

/**
 * Cache and optimization plugins (LiteSpeed Cache, WP Rocket, Autoptimize, Cloudflare Rocket Loader)
 * may defer and combine JavaScript; the door screen would then not start until the user taps.
 * The plugin's scripts are excluded from that.
 */
add_filter(
	'script_loader_tag',
	function ( $tag, $handle ) {
		if ( in_array( $handle, array( 'wpeg-register', 'wpeg-scanner', 'wpeg-turnstile' ), true ) && false === strpos( $tag, 'data-no-optimize' ) ) {
			$tag = str_replace( ' src=', ' data-no-optimize="1" data-no-defer="1" data-no-minify="1" data-cfasync="false" nowprocket src=', $tag );
		}
		return $tag;
	},
	10,
	2
);

/**
 * QR scanning library for browsers without a built-in barcode detector (for example Safari).
 * Bundled with the plugin; empty if the file is missing, in which case only browsers with a
 * built-in detector can scan and codes can still be typed by hand.
 */
function wpeg_qr_lib_url() {
	$url = file_exists( WPEG_DIR . 'assets/vendor/html5-qrcode.min.js' ) ? WPEG_URL . 'assets/vendor/html5-qrcode.min.js' : '';
	return (string) apply_filters( 'wpeg_qr_lib_url', $url );
}

function wpeg_notice_box( $title, $text, $tone = 'neutral', $action = '' ) {
	wp_enqueue_style( 'wpeg-public' );
	return '<div class="wpeg wpeg-notice wpeg-notice--' . esc_attr( $tone ) . '" style="' . esc_attr( wpeg_css_vars() ) . '"><p class="wpeg-notice__title">' . esc_html( $title ) . '</p><p class="wpeg-notice__text">' . esc_html( $text ) . '</p>' . $action . '</div>';
}

/** Event details panel (the ticket stub) on the registration form and door screen. */
function wpeg_render_stub( $event_id ) {
	$date     = (string) get_post_meta( $event_id, '_wpeg_event_date', true );
	$time     = (string) get_post_meta( $event_id, '_wpeg_event_time', true );
	$location = (string) get_post_meta( $event_id, '_wpeg_event_location', true );
	$has_date = (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date );
	$ts       = $has_date ? strtotime( $date . ' 12:00:00' ) : 0;

	ob_start();
	?>
	<aside class="wpeg-stub">
		<div class="wpeg-stub__head">
			<p class="wpeg-stub__org"><?php echo esc_html( wpeg_settings( 'org_name' ) ); ?></p>
			<h2 class="wpeg-stub__title"><?php echo esc_html( get_the_title( $event_id ) ); ?></h2>
		</div>
		<div class="wpeg-stub__when">
			<?php if ( $has_date ) : ?>
				<time class="wpeg-stub__date" datetime="<?php echo esc_attr( $date . ( $time ? 'T' . $time : '' ) ); ?>">
					<span class="wpeg-stub__day"><?php echo esc_html( date_i18n( 'j', $ts ) ); ?></span>
					<span class="wpeg-stub__month"><?php echo esc_html( date_i18n( 'F Y', $ts ) ); ?></span>
					<span class="wpeg-stub__weekday"><?php echo esc_html( date_i18n( 'l', $ts ) . ( $time ? ', ' . $time : '' ) ); ?></span>
				</time>
			<?php endif; ?>
			<?php if ( $location ) : ?>
				<p class="wpeg-stub__place"><?php echo esc_html( $location ); ?></p>
			<?php endif; ?>
		</div>
		<div class="wpeg-stub__stamp" aria-hidden="true"><?php esc_html_e( 'Registered', 'kapiyo' ); ?></div>
	</aside>
	<?php
	return ob_get_clean();
}

/* ---------------------------------------------------------------------
 * Registration form
 * ------------------------------------------------------------------- */

add_shortcode( 'kapiyo_registration_form', 'wpeg_render_registration_form' );
function wpeg_render_registration_form( $atts ) {
	$atts     = shortcode_atts( array( 'event_id' => 0 ), $atts, 'kapiyo_registration_form' );
	$event_id = absint( $atts['event_id'] );

	if ( ! $event_id || ! wpeg_get_event_post( $event_id ) ) {
		return current_user_can( 'edit_posts' )
			? wpeg_notice_box( __( 'Event not found', 'kapiyo' ), __( 'The event_id in the shortcode does not match an event. (Only administrators see this notice.)', 'kapiyo' ), 'danger' )
			: '';
	}

	wp_enqueue_style( 'wpeg-public' );

	$ctx = array(
		'source'     => 'form',
		'title'      => __( 'Registration', 'kapiyo' ),
		'lead'       => __( 'You will receive a confirmation email when your registration is complete.', 'kapiyo' ),
		'button'     => __( 'Complete registration', 'kapiyo' ),
		'eyebrow'    => '',
		'attributes' => array(),
	);
	/**
	 * Filters the registration form context: source, texts and extra data attributes.
	 * Add-ons can switch the form into another mode (for example on-site registration).
	 *
	 * @param array $ctx      Context.
	 * @param int   $event_id Event ID.
	 */
	$ctx  = (array) apply_filters( 'wpeg_registration_form_context', $ctx, $event_id );
	$open = wpeg_registration_open( $event_id, $ctx['source'] );

	$privacy_url   = esc_url( (string) wpeg_settings( 'privacy_url' ) );
	$consent_label = esc_html( wpeg_consent_label() );
	if ( $privacy_url ) {
		$consent_label .= ' <a href="' . $privacy_url . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy notice', 'kapiyo' ) . '</a>';
	}
	$require_org   = (bool) wpeg_settings( 'require_org' );
	$require_phone = (bool) wpeg_settings( 'require_phone' );
	$uid           = 'wpeg-' . $event_id . '-' . wp_rand( 100, 999 );
	$optional      = ' <span class="wpeg-optional">' . esc_html__( '(optional)', 'kapiyo' ) . '</span>';
	$optional_tags = array( 'span' => array( 'class' => true ) );

	$attrs = '';
	foreach ( (array) $ctx['attributes'] as $k => $v ) {
		$attrs .= ' data-' . sanitize_key( $k ) . '="' . esc_attr( $v ) . '"';
	}

	ob_start();
	?>
	<div class="wpeg wpeg-reg" style="<?php echo esc_attr( wpeg_css_vars() ); ?>" data-wpeg-register data-endpoint="<?php echo esc_url( rest_url( 'wpeg/v1/register' ) ); ?>" data-event="<?php echo (int) $event_id; ?>"<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>>
	<div class="wpeg-ticket">
		<?php echo wpeg_render_stub( $event_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
		<section class="wpeg-panel">
			<?php if ( is_wp_error( $open ) ) : ?>
				<div class="wpeg-state">
					<h3 class="wpeg-panel__title"><?php echo 'wpeg_full' === $open->get_error_code() ? esc_html__( 'Fully booked', 'kapiyo' ) : esc_html__( 'Registration closed', 'kapiyo' ); ?></h3>
					<p class="wpeg-panel__lead">
						<?php
						echo 'wpeg_full' === $open->get_error_code()
							? esc_html__( 'All places for this event have been taken.', 'kapiyo' )
							: esc_html__( 'This event is no longer accepting registrations.', 'kapiyo' );
						echo ' ' . esc_html__( 'If you have questions, please contact the organizers.', 'kapiyo' );
						?>
					</p>
				</div>
			<?php else : ?>
				<form class="wpeg-form" novalidate>
					<?php if ( '' !== $ctx['eyebrow'] ) : ?>
						<p class="wpeg-eyebrow"><?php echo esc_html( $ctx['eyebrow'] ); ?></p>
					<?php endif; ?>
					<h3 class="wpeg-panel__title"><?php echo esc_html( $ctx['title'] ); ?></h3>
					<p class="wpeg-panel__lead"><?php echo esc_html( $ctx['lead'] ); ?></p>

					<div class="wpeg-field">
						<label for="<?php echo esc_attr( $uid ); ?>-name"><?php esc_html_e( 'Full name', 'kapiyo' ); ?></label>
						<input class="wpeg-input" id="<?php echo esc_attr( $uid ); ?>-name" name="name" type="text" autocomplete="name" required minlength="3" maxlength="100">
						<p class="wpeg-field__error" data-for="name"></p>
					</div>
					<div class="wpeg-row">
						<div class="wpeg-field">
							<label for="<?php echo esc_attr( $uid ); ?>-email"><?php esc_html_e( 'Email', 'kapiyo' ); ?></label>
							<input class="wpeg-input" id="<?php echo esc_attr( $uid ); ?>-email" name="email" type="email" autocomplete="email" inputmode="email" required maxlength="120">
							<p class="wpeg-field__error" data-for="email"></p>
						</div>
						<div class="wpeg-field">
							<label for="<?php echo esc_attr( $uid ); ?>-phone"><?php esc_html_e( 'Phone', 'kapiyo' ); ?><?php echo $require_phone ? '' : wp_kses( $optional, $optional_tags ); ?></label>
							<input class="wpeg-input" id="<?php echo esc_attr( $uid ); ?>-phone" name="phone" type="tel" autocomplete="tel" inputmode="tel" <?php echo $require_phone ? 'required' : ''; ?> maxlength="25">
							<p class="wpeg-field__error" data-for="phone"></p>
						</div>
					</div>
					<div class="wpeg-row">
						<div class="wpeg-field">
							<label for="<?php echo esc_attr( $uid ); ?>-org"><?php esc_html_e( 'Organization', 'kapiyo' ); ?><?php echo $require_org ? '' : wp_kses( $optional, $optional_tags ); ?></label>
							<input class="wpeg-input" id="<?php echo esc_attr( $uid ); ?>-org" name="organization" type="text" autocomplete="organization" <?php echo $require_org ? 'required minlength="2"' : ''; ?> maxlength="150">
							<p class="wpeg-field__error" data-for="organization"></p>
						</div>
						<div class="wpeg-field">
							<label for="<?php echo esc_attr( $uid ); ?>-title"><?php esc_html_e( 'Job title', 'kapiyo' ); ?><?php echo wp_kses( $optional, $optional_tags ); ?></label>
							<input class="wpeg-input" id="<?php echo esc_attr( $uid ); ?>-title" name="job_title" type="text" autocomplete="organization-title" maxlength="100">
						</div>
					</div>
					<?php
					/**
					 * Prints extra fields after the standard fields. Field names are sent to
					 * the registration endpoint as they are.
					 *
					 * @param int    $event_id Event ID.
					 * @param string $uid      Unique prefix for field IDs.
					 */
					do_action( 'wpeg_registration_form_fields', $event_id, $uid );
					?>

					<div class="wpeg-hp" aria-hidden="true">
						<label for="<?php echo esc_attr( $uid ); ?>-web"><?php esc_html_e( 'Website', 'kapiyo' ); ?></label>
						<input id="<?php echo esc_attr( $uid ); ?>-web" name="website" type="text" tabindex="-1" autocomplete="off">
					</div>

					<div class="wpeg-field wpeg-field--check">
						<input id="<?php echo esc_attr( $uid ); ?>-consent" name="consent" type="checkbox" value="1" required>
						<label for="<?php echo esc_attr( $uid ); ?>-consent"><?php echo wp_kses( $consent_label, array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ); ?></label>
						<p class="wpeg-field__error" data-for="consent"></p>
					</div>

					<?php echo wpeg_turnstile_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
					<p class="wpeg-form__error" role="alert"></p>
					<button class="wpeg-button" type="submit"><span class="wpeg-button__label"><?php echo esc_html( $ctx['button'] ); ?></span></button>
				</form>
			<?php endif; ?>
		</section>
	</div>
	<?php if ( ! is_wp_error( $open ) ) : ?>
		<!-- When registration is complete the form part tears off; the stub stays and this message shows below it. -->
		<div class="wpeg-done" hidden tabindex="-1" aria-live="polite">
			<h3 class="wpeg-done__title"><?php esc_html_e( 'You are registered', 'kapiyo' ); ?></h3>
			<p class="wpeg-done__lead"><?php echo nl2br( esc_html( wpeg_done_message() ) ); ?><span class="wpeg-done__email" hidden></span></p>
			<button class="wpeg-link" type="button" data-wpeg-again><?php esc_html_e( 'Register another person', 'kapiyo' ); ?></button>
		</div>
		<?php
		/**
		 * Prints extra result panels after the form (shown by add-on scripts).
		 *
		 * @param int   $event_id Event ID.
		 * @param array $ctx      Form context.
		 */
		do_action( 'wpeg_registration_form_after', $event_id, $ctx );
		?>
	<?php endif; ?>
	</div>
	<?php
	if ( ! is_wp_error( $open ) ) {
		wp_enqueue_script( 'wpeg-register' );
	}
	return ob_get_clean();
}

/* ---------------------------------------------------------------------
 * Door check-in
 * ------------------------------------------------------------------- */

add_shortcode( 'kapiyo_door_scanner', 'wpeg_render_scanner' );
function wpeg_render_scanner( $atts ) {
	$atts     = shortcode_atts( array( 'event_id' => 0 ), $atts, 'kapiyo_door_scanner' );
	$event_id = absint( $atts['event_id'] );
	wpeg_do_not_cache();

	$event = wpeg_get_event_post( $event_id );
	if ( ! $event ) {
		return wpeg_notice_box( __( 'Event not found', 'kapiyo' ), __( 'The event_id in the shortcode does not match an event.', 'kapiyo' ), 'danger' );
	}
	// Without a session, show the door staff login form instead of the WordPress login screen.
	if ( ! is_user_logged_in() ) {
		return wpeg_door_login_screen( $event_id );
	}
	if ( ! wpeg_can_scan() ) {
		return wpeg_door_no_access_screen();
	}
	if ( 'inactive' === wpeg_event_status( $event_id ) ) {
		return wpeg_notice_box( __( 'Event inactive', 'kapiyo' ), __( 'Door check-in is not available while the event is inactive. Make the event active in the admin.', 'kapiyo' ), 'warning' );
	}
	/**
	 * Filters whether the door scanner is available for an event. By default it is when QR codes are on.
	 *
	 * @param bool $enabled  Enabled.
	 * @param int  $event_id Event ID.
	 */
	if ( ! apply_filters( 'wpeg_scanner_enabled', wpeg_yes( $event_id, '_wpeg_generate_qr' ), $event_id ) ) {
		return wpeg_notice_box( __( 'This event does not use QR codes', 'kapiyo' ), __( 'You can confirm check-ins from the attendee list in the admin.', 'kapiyo' ), 'warning' );
	}

	wp_enqueue_style( 'wpeg-public' );
	wp_enqueue_script( 'wpeg-scanner' );
	$counts = wpeg_event_counts( $event_id );

	ob_start();
	?>
	<div class="wpeg wpeg-scan" style="<?php echo esc_attr( wpeg_css_vars() ); ?>"
		data-wpeg-scanner
		data-event="<?php echo (int) $event_id; ?>"
		data-endpoint="<?php echo esc_url( rest_url( 'wpeg/v1/scan' ) ); ?>"
		data-stats="<?php echo esc_url( add_query_arg( 'event_id', $event_id, rest_url( 'wpeg/v1/scan/stats' ) ) ); ?>"
		data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
		data-lib="<?php echo esc_url( wpeg_qr_lib_url() ); ?>">

		<header class="wpeg-scan__bar">
			<div class="wpeg-scan__event">
				<p class="wpeg-scan__label">
					<span>
					<?php
					/* translators: %s: staff member's display name */
					echo esc_html( sprintf( __( 'Staff: %s', 'kapiyo' ), wp_get_current_user()->display_name ) );
					?>
					</span>
					<a class="wpeg-scan__logout" href="<?php echo esc_url( wpeg_door_logout_url() ); ?>"><?php esc_html_e( 'Log out', 'kapiyo' ); ?></a>
				</p>
				<h1 class="wpeg-scan__title"><?php echo esc_html( $event->post_title ); ?></h1>
			</div>
			<p class="wpeg-scan__count" aria-live="polite"><strong data-checked><?php echo (int) $counts['checked']; ?></strong><span> / <span data-total><?php echo (int) $counts['total']; ?></span> <?php esc_html_e( 'inside', 'kapiyo' ); ?></span></p>
			<div class="wpeg-scan__progress"><span data-progress style="width:<?php echo esc_attr( $counts['total'] ? round( $counts['checked'] / $counts['total'] * 100, 1 ) : 0 ); ?>%"></span></div>
		</header>

		<main class="wpeg-scan__main">
			<div class="wpeg-scan__viewport">
				<div id="wpeg-reader-<?php echo (int) $event_id; ?>" class="wpeg-scan__reader" data-reader></div>
				<div class="wpeg-scan__frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
			</div>
			<p class="wpeg-scan__hint" data-hint><?php esc_html_e( 'Starting the camera…', 'kapiyo' ); ?></p>
			<button type="button" class="wpeg-scan__btn wpeg-scan__retry" data-retry hidden><?php esc_html_e( 'Start camera', 'kapiyo' ); ?></button>
			<p class="wpeg-scan__detail" data-detail></p>
		</main>

		<footer class="wpeg-scan__actions">
			<button type="button" class="wpeg-scan__btn" data-manual><?php esc_html_e( 'Type code', 'kapiyo' ); ?></button>
			<button type="button" class="wpeg-scan__btn wpeg-scan__btn--icon" data-sound aria-pressed="true" aria-label="<?php esc_attr_e( 'Sound', 'kapiyo' ); ?>">
				<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M4 9v6h4l5 4V5L8 9H4z"/><path data-wave fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M16.5 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12"/></svg>
			</button>
		</footer>

		<div class="wpeg-result" data-result hidden role="alertdialog" aria-live="assertive" aria-labelledby="wpeg-result-title">
			<div class="wpeg-result__body">
				<img class="wpeg-result__photo" data-r-photo alt="" referrerpolicy="no-referrer" hidden>
				<p class="wpeg-result__title" id="wpeg-result-title" data-r-title></p>
				<p class="wpeg-result__name" data-r-name></p>
				<p class="wpeg-result__meta" data-r-meta></p>
				<p class="wpeg-result__msg" data-r-msg></p>
			</div>
			<button type="button" class="wpeg-result__next" data-next><?php esc_html_e( 'Next badge', 'kapiyo' ); ?></button>
			<span class="wpeg-result__timer" data-timer></span>
		</div>

		<form class="wpeg-sheet" data-sheet hidden>
			<label for="wpeg-code-<?php echo (int) $event_id; ?>"><?php esc_html_e( 'Code on the badge', 'kapiyo' ); ?></label>
			<input id="wpeg-code-<?php echo (int) $event_id; ?>" class="wpeg-sheet__input" name="code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="EV-XXXXXXXXXXXX">
			<div class="wpeg-sheet__actions">
				<button type="button" class="wpeg-scan__btn" data-sheet-close><?php esc_html_e( 'Cancel', 'kapiyo' ); ?></button>
				<button type="submit" class="wpeg-scan__btn wpeg-scan__btn--primary"><?php esc_html_e( 'Check', 'kapiyo' ); ?></button>
			</div>
		</form>
	</div>
	<?php
	return ob_get_clean();
}
