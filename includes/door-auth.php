<?php
/**
 * Separate login for door staff, right on the door check-in page, without the WordPress
 * login screen or the dashboard.
 *
 * Flow: when the door page is opened without a session, a login form is shown. The form
 * posts to the same URL, is handled in template_redirect and redirects back to the same page
 * with the result (so a reload does not resubmit). Error details travel in the URL as a code only.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Does the user have only the "Door Staff" role (and no other role)? */
function wpeg_is_door_only_user( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	if ( ! $user instanceof WP_User || ! $user->exists() ) {
		return false;
	}
	$roles = (array) $user->roles;
	return in_array( WPEG_ROLE_DOOR, $roles, true ) && 1 === count( $roles );
}

/* ---------------------------------------------------------------------
 * Failed attempt limit
 * ------------------------------------------------------------------- */

function wpeg_door_fail_key( $kind, $value ) {
	return 'wpeg_df_' . md5( $kind . '|' . strtolower( (string) $value ) );
}

function wpeg_door_locked( $username ) {
	$by_ip   = (int) get_transient( wpeg_door_fail_key( 'ip', wpeg_client_ip() ) );
	$by_user = $username ? (int) get_transient( wpeg_door_fail_key( 'user', $username ) ) : 0;
	return $by_ip >= (int) apply_filters( 'wpeg_door_max_fail_ip', 10 ) || $by_user >= (int) apply_filters( 'wpeg_door_max_fail_user', 5 );
}

function wpeg_door_add_fail( $username ) {
	foreach ( array( array( 'ip', wpeg_client_ip() ), array( 'user', $username ) ) as $k ) {
		if ( '' === (string) $k[1] ) {
			continue;
		}
		$key = wpeg_door_fail_key( $k[0], $k[1] );
		set_transient( $key, (int) get_transient( $key ) + 1, 15 * MINUTE_IN_SECONDS );
	}
}

function wpeg_door_clear_fails( $username ) {
	delete_transient( wpeg_door_fail_key( 'ip', wpeg_client_ip() ) );
	delete_transient( wpeg_door_fail_key( 'user', $username ) );
}

/* ---------------------------------------------------------------------
 * Form submission and logout (on the door page's own URL)
 * ------------------------------------------------------------------- */

add_action( 'template_redirect', 'wpeg_door_handle_requests', 5 );
function wpeg_door_handle_requests() {
	if ( 'scan' !== wpeg_current_screen_type() ) {
		return;
	}
	$page = get_permalink( get_queried_object_id() );

	// Logout.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified below.
	if ( isset( $_GET['wpeg_logout'] ) ) {
		if ( is_user_logged_in() && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'wpeg_door_logout' ) ) {
			wpeg_log(
				'door_logout',
				array(
					'source'  => 'door',
					'message' => wp_get_current_user()->user_login,
				)
			);
			wp_logout();
			wp_safe_redirect( add_query_arg( 'wpeg_login', 'logout', $page ) );
		} else {
			wp_safe_redirect( $page );
		}
		exit;
	}

	// Login.
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' !== $method || ! isset( $_POST['wpeg_door_login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		return;
	}
	nocache_headers();

	$back = function ( $code ) use ( $page ) {
		wp_safe_redirect( add_query_arg( 'wpeg_login', $code, $page ) );
		exit;
	};

	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpeg_nonce'] ?? '' ) ), 'wpeg_door_login' ) ) {
		$back( 'expired' );
	}

	$username = sanitize_user( wp_unslash( $_POST['log'] ?? '' ) );
	$password = (string) wp_unslash( $_POST['pwd'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are used as typed.
	$remember = ! empty( $_POST['rememberme'] );

	if ( '' === $username || '' === $password ) {
		$back( 'empty' );
	}
	if ( wpeg_door_locked( $username ) ) {
		wpeg_log(
			'door_login',
			array(
				'result'  => 'error',
				'source'  => 'door',
				/* translators: %s: username */
				'message' => sprintf( __( 'Locked: too many failed attempts (%s)', 'kapiyo' ), $username ),
			)
		);
		$back( 'locked' );
	}

	$user = wp_signon(
		array(
			'user_login'    => $username,
			'user_password' => $password,
			'remember'      => $remember,
		),
		is_ssl()
	);

	if ( is_wp_error( $user ) ) {
		wpeg_door_add_fail( $username );
		wpeg_log(
			'door_login',
			array(
				'result'  => 'error',
				'source'  => 'door',
				/* translators: %s: username */
				'message' => sprintf( __( 'Failed login attempt (%s)', 'kapiyo' ), $username ),
			)
		);
		$back( 'wrong' );
	}

	wp_set_current_user( $user->ID );
	if ( ! wpeg_can_scan() ) {
		wpeg_log(
			'door_login',
			array(
				'result'  => 'warning',
				'source'  => 'door',
				/* translators: %s: username */
				'message' => sprintf( __( 'Account without access: %s', 'kapiyo' ), $user->user_login ),
			)
		);
		wp_logout();
		$back( 'denied' );
	}

	wpeg_door_clear_fails( $username );
	wpeg_log(
		'door_login',
		array(
			'result'  => 'ok',
			'source'  => 'door',
			'message' => $user->user_login . ( $remember ? ' ' . __( '(stays logged in for 14 days)', 'kapiyo' ) : '' ),
		)
	);
	wp_safe_redirect( $page );
	exit;
}

/** Logout link for the door screen (does not go through the WordPress login page). */
function wpeg_door_logout_url() {
	return wp_nonce_url( add_query_arg( 'wpeg_logout', 1, get_permalink( get_queried_object_id() ) ), 'wpeg_door_logout' );
}

/* ---------------------------------------------------------------------
 * Door staff cannot open the dashboard
 * ------------------------------------------------------------------- */

add_action(
	'admin_init',
	function () {
		if ( wp_doing_ajax() || ( isset( $GLOBALS['pagenow'] ) && 'admin-post.php' === $GLOBALS['pagenow'] ) ) {
			return;
		}
		if ( wpeg_is_door_only_user() ) {
			wp_safe_redirect( (string) apply_filters( 'wpeg_door_home_url', home_url( '/' ) ) );
			exit;
		}
	}
);

/* ---------------------------------------------------------------------
 * Login screen
 * ------------------------------------------------------------------- */

function wpeg_door_messages() {
	return array(
		'wrong'   => array( 'error', __( 'The username or password is incorrect.', 'kapiyo' ) ),
		'empty'   => array( 'error', __( 'Enter your username and password.', 'kapiyo' ) ),
		'locked'  => array( 'error', __( 'Too many failed attempts. Try again in 15 minutes or contact the event manager.', 'kapiyo' ) ),
		'expired' => array( 'error', __( 'The page has expired. Please enter your details again.', 'kapiyo' ) ),
		'denied'  => array( 'error', __( 'This account cannot use door check-in. Ask the event manager to give your account the "Door Staff" role.', 'kapiyo' ) ),
		'logout'  => array( 'info', __( 'You have logged out.', 'kapiyo' ) ),
	);
}

/** Login form shown on the door page when nobody is logged in. */
function wpeg_door_login_screen( $event_id ) {
	wp_enqueue_style( 'wpeg-public' );
	wp_enqueue_script( 'wpeg-door-login' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message code only.
	$code = isset( $_GET['wpeg_login'] ) ? sanitize_key( wp_unslash( $_GET['wpeg_login'] ) ) : '';
	$msgs = wpeg_door_messages();
	$msg  = $msgs[ $code ] ?? null;
	$date = wpeg_format_date( get_post_meta( $event_id, '_wpeg_event_date', true ) );

	ob_start();
	?>
	<div class="wpeg wpeg-auth" style="<?php echo esc_attr( wpeg_css_vars() ); ?>">
		<div class="wpeg-auth__card">
			<div class="wpeg-auth__head">
				<p class="wpeg-auth__org"><?php echo esc_html( wpeg_settings( 'org_name' ) ); ?></p>
				<h1 class="wpeg-auth__title"><?php esc_html_e( 'Door check-in', 'kapiyo' ); ?></h1>
				<p class="wpeg-auth__event"><?php echo esc_html( get_the_title( $event_id ) ); ?><?php echo $date ? '<span>' . esc_html( $date ) . '</span>' : ''; ?></p>
			</div>

			<?php if ( $msg ) : ?>
				<p class="wpeg-auth__msg wpeg-auth__msg--<?php echo esc_attr( $msg[0] ); ?>" role="<?php echo 'error' === $msg[0] ? 'alert' : 'status'; ?>"><?php echo esc_html( $msg[1] ); ?></p>
			<?php endif; ?>

			<form class="wpeg-auth__form" method="post" action="<?php echo esc_url( get_permalink( get_queried_object_id() ) ); ?>" autocomplete="on">
				<input type="hidden" name="wpeg_door_login" value="1">
				<input type="hidden" name="_wpeg_nonce" value="<?php echo esc_attr( wp_create_nonce( 'wpeg_door_login' ) ); ?>">

				<div class="wpeg-auth__field">
					<label for="wpeg-door-user"><?php esc_html_e( 'Username or email', 'kapiyo' ); ?></label>
					<input id="wpeg-door-user" class="wpeg-auth__input" name="log" type="text" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required <?php echo 'wrong' === $code ? '' : 'autofocus'; ?>>
				</div>
				<div class="wpeg-auth__field">
					<label for="wpeg-door-pass"><?php esc_html_e( 'Password', 'kapiyo' ); ?></label>
					<div class="wpeg-auth__pw">
						<input id="wpeg-door-pass" class="wpeg-auth__input" name="pwd" type="password" autocomplete="current-password" required <?php echo 'wrong' === $code ? 'autofocus' : ''; ?>>
						<button type="button" class="wpeg-auth__reveal" aria-label="<?php esc_attr_e( 'Show password', 'kapiyo' ); ?>" aria-pressed="false" data-reveal data-show="<?php esc_attr_e( 'Show password', 'kapiyo' ); ?>" data-hide="<?php esc_attr_e( 'Hide password', 'kapiyo' ); ?>">
							<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
						</button>
					</div>
				</div>
				<label class="wpeg-auth__remember"><input type="checkbox" name="rememberme" value="1"> <?php esc_html_e( 'Keep me logged in on this device for 14 days', 'kapiyo' ); ?></label>
				<button type="submit" class="wpeg-auth__submit" data-busy="<?php esc_attr_e( 'Logging in', 'kapiyo' ); ?>"><?php esc_html_e( 'Log in', 'kapiyo' ); ?></button>
			</form>

			<p class="wpeg-auth__help"><?php esc_html_e( 'Get your account details from the event manager. If you forgot your password, contact the event manager.', 'kapiyo' ); ?></p>
		</div>
	</div>
	<?php
	return ob_get_clean();
}

/** Screen for a logged-in account without door access. */
function wpeg_door_no_access_screen() {
	wp_enqueue_style( 'wpeg-public' );
	$user = wp_get_current_user();
	ob_start();
	?>
	<div class="wpeg wpeg-auth" style="<?php echo esc_attr( wpeg_css_vars() ); ?>">
		<div class="wpeg-auth__card">
			<div class="wpeg-auth__head">
				<p class="wpeg-auth__org"><?php echo esc_html( wpeg_settings( 'org_name' ) ); ?></p>
				<h1 class="wpeg-auth__title"><?php esc_html_e( 'Door check-in', 'kapiyo' ); ?></h1>
			</div>
			<p class="wpeg-auth__msg wpeg-auth__msg--error" role="alert">
				<?php
				/* translators: %s: account display name */
				echo esc_html( sprintf( __( 'The account %s cannot use door check-in. Ask the event manager to give your account the "Door Staff" role.', 'kapiyo' ), $user->display_name ) );
				?>
			</p>
			<a class="wpeg-auth__submit" href="<?php echo esc_url( wpeg_door_logout_url() ); ?>"><?php esc_html_e( 'Log in with a different account', 'kapiyo' ); ?></a>
		</div>
	</div>
	<?php
	return ob_get_clean();
}
