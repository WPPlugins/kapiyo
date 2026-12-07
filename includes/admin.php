<?php
/**
 * Admin: menus, assets, settings and CSV export.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'wpeg_admin_menu' );
function wpeg_admin_menu() {
	$hooks   = array();
	$hooks[] = add_menu_page( __( 'Events', 'kapiyo' ), __( 'Kapiyo', 'kapiyo' ), WPEG_CAP_MANAGE, 'wpeg-events', 'wpeg_render_admin_app', 'dashicons-tickets-alt' );
	$hooks[] = add_submenu_page( 'wpeg-events', __( 'Events', 'kapiyo' ), __( 'Events', 'kapiyo' ), WPEG_CAP_MANAGE, 'wpeg-events', 'wpeg_render_admin_app' );
	$hooks[] = add_submenu_page( 'wpeg-events', __( 'Attendees', 'kapiyo' ), __( 'Attendees', 'kapiyo' ), WPEG_CAP_MANAGE, 'wpeg-attendees', 'wpeg_render_admin_app' );
	add_submenu_page( 'wpeg-events', __( 'Settings', 'kapiyo' ), __( 'Settings', 'kapiyo' ), 'manage_options', 'wpeg-settings', 'wpeg_render_settings_page' );

	$GLOBALS['wpeg_admin_hooks'] = $hooks;
}

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( in_array( $hook, (array) ( $GLOBALS['wpeg_admin_hooks'] ?? array() ), true ) ) {
			wpeg_admin_assets();
		} elseif ( false !== strpos( (string) $hook, 'wpeg-settings' ) ) {
			wp_enqueue_style( 'wpeg-admin', WPEG_URL . 'assets/css/admin.css', array(), WPEG_VERSION );
		}
	}
);

/** Notice on plugin screens when Dompdf is missing (badges and certificates open as print pages). */
add_action(
	'admin_notices',
	function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'wpeg-settings' ) || wpeg_has_dompdf() ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Name badges and certificates open as print-ready pages. Print them, or save them as PDF from the print dialog.', 'kapiyo' ) . '</p></div>';
	}
);

function wpeg_admin_assets() {
	wp_enqueue_style( 'wpeg-admin', WPEG_URL . 'assets/css/admin.css', array(), WPEG_VERSION );
	wp_enqueue_script( 'wpeg-admin', WPEG_URL . 'assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ), WPEG_VERSION, true );
	wp_set_script_translations( 'wpeg-admin', 'kapiyo' );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
	$page = isset( $_GET['page'] ) && 'wpeg-attendees' === $_GET['page'] ? 'attendees' : 'events';
	wp_localize_script(
		'wpeg-admin',
		'WPEG',
		array(
			'page'        => $page,
			'adminPost'   => admin_url( 'admin-post.php' ),
			'adminUrl'    => admin_url( 'admin.php' ),
			'badgeNonce'  => wp_create_nonce( 'wpeg_badges' ),
			'csvNonce'    => wp_create_nonce( 'wpeg_csv' ),
			'filterEvent' => isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'settingsUrl' => current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=wpeg-settings' ) : '',
			'cssVars'     => wpeg_css_vars(),
			'dateFormat'  => get_option( 'date_format' ),
			'locale'      => str_replace( '_', '-', get_user_locale() ),
		)
	);

	/**
	 * Fires after the admin app assets are enqueued. Add-ons enqueue their extensions here.
	 */
	do_action( 'wpeg_admin_assets' );
}

function wpeg_render_admin_app() {
	echo '<div class="wrap wpeg-admin" id="wpeg-app" style="' . esc_attr( wpeg_css_vars() ) . '"><h1 class="wp-heading-inline">' . esc_html__( 'Loading…', 'kapiyo' ) . '</h1><noscript><p>' . esc_html__( 'This page requires JavaScript.', 'kapiyo' ) . '</p></noscript></div>';
}

/* ---------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------- */

add_action(
	'admin_init',
	function () {
		register_setting(
			'wpeg_settings_group',
			'wpeg_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => 'wpeg_sanitize_settings',
				'default'           => array(),
			)
		);
	}
);

function wpeg_sanitize_settings( $in ) {
	$d   = wpeg_default_settings();
	$in  = (array) $in;
	$out = array(
		'org_name'           => sanitize_text_field( $in['org_name'] ?? $d['org_name'] ),
		'from_name'          => sanitize_text_field( $in['from_name'] ?? '' ),
		'from_email'         => sanitize_email( $in['from_email'] ?? '' ),
		'privacy_url'        => esc_url_raw( $in['privacy_url'] ?? '' ),
		'consent_label'      => sanitize_text_field( $in['consent_label'] ?? '' ),
		'color_primary'      => wpeg_hex( $in['color_primary'] ?? '', $d['color_primary'] ),
		'color_accent'       => wpeg_hex( $in['color_accent'] ?? '', $d['color_accent'] ),
		'rate_limit'         => min( 1000, absint( $in['rate_limit'] ?? $d['rate_limit'] ) ),
		'require_org'        => empty( $in['require_org'] ) ? 0 : 1,
		'require_phone'      => empty( $in['require_phone'] ) ? 0 : 1,
		'done_message'       => sanitize_textarea_field( $in['done_message'] ?? '' ),
		'reg_canvas'         => empty( $in['reg_canvas'] ) ? 0 : 1,
		'log_retention_days' => max( 7, min( 730, absint( $in['log_retention_days'] ?? $d['log_retention_days'] ) ) ),
		'turnstile_site_key' => sanitize_text_field( $in['turnstile_site_key'] ?? '' ),
		'turnstile_secret'   => sanitize_text_field( $in['turnstile_secret'] ?? '' ),
	);
	/**
	 * Filters the sanitized settings. Add-ons sanitize their own keys here.
	 *
	 * @param array $out Sanitized settings.
	 * @param array $in  Raw input.
	 */
	return (array) apply_filters( 'wpeg_sanitize_settings', $out, $in );
}

function wpeg_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s = wpeg_settings();
	$f = function ( $key ) {
		return 'wpeg_settings[' . $key . ']';
	};
	?>
	<div class="wrap wpeg-settings">
		<h1><?php esc_html_e( 'Kapiyo settings', 'kapiyo' ); ?></h1>
		<?php wpeg_render_pro_card(); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'wpeg_settings_group' ); ?>

			<h2 class="title"><?php esc_html_e( 'Organization and appearance', 'kapiyo' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpeg-org"><?php esc_html_e( 'Organization name', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-org" class="regular-text" name="<?php echo esc_attr( $f( 'org_name' ) ); ?>" value="<?php echo esc_attr( $s['org_name'] ); ?>">
					<p class="description"><?php esc_html_e( 'Shown on the registration form, emails, name badges and certificates.', 'kapiyo' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Colors', 'kapiyo' ); ?></th>
					<td>
						<label class="wpeg-color"><input type="color" name="<?php echo esc_attr( $f( 'color_primary' ) ); ?>" value="<?php echo esc_attr( $s['color_primary'] ); ?>"> <?php esc_html_e( 'Primary color', 'kapiyo' ); ?></label>
						<label class="wpeg-color"><input type="color" name="<?php echo esc_attr( $f( 'color_accent' ) ); ?>" value="<?php echo esc_attr( $s['color_accent'] ); ?>"> <?php esc_html_e( 'Accent color', 'kapiyo' ); ?></label>
						<p class="description"><?php esc_html_e( 'The primary color should be dark; white text sits on it. The accent color is used for dates, bands and labels.', 'kapiyo' ); ?></p>
					</td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Email', 'kapiyo' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpeg-from-name"><?php esc_html_e( 'Sender name', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-from-name" class="regular-text" name="<?php echo esc_attr( $f( 'from_name' ) ); ?>" value="<?php echo esc_attr( $s['from_name'] ); ?>" placeholder="<?php echo esc_attr( $s['org_name'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpeg-from-email"><?php esc_html_e( 'Sender address', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-from-email" type="email" class="regular-text" name="<?php echo esc_attr( $f( 'from_email' ) ); ?>" value="<?php echo esc_attr( $s['from_email'] ); ?>" placeholder="events@<?php echo esc_attr( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>">
					<p class="description"><?php esc_html_e( 'Leave empty to use the site default. The address must be authorized with SPF/DKIM, or emails may land in spam. This only affects event emails.', 'kapiyo' ); ?></p></td>
				</tr>
			</table>

			<h2 class="title"><?php esc_html_e( 'Registration form', 'kapiyo' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpeg-privacy-url"><?php esc_html_e( 'Privacy notice link', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-privacy-url" type="url" class="regular-text" name="<?php echo esc_attr( $f( 'privacy_url' ) ); ?>" value="<?php echo esc_attr( $s['privacy_url'] ); ?>" placeholder="https://"></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpeg-consent"><?php esc_html_e( 'Consent checkbox text', 'kapiyo' ); ?></label></th>
					<td><textarea id="wpeg-consent" class="large-text" rows="2" name="<?php echo esc_attr( $f( 'consent_label' ) ); ?>" placeholder="<?php echo esc_attr( wpeg_consent_label() ); ?>"><?php echo esc_textarea( $s['consent_label'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'The checkbox is required; the time of consent is stored with each registration.', 'kapiyo' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Page layout', 'kapiyo' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $f( 'reg_canvas' ) ); ?>" value="1" <?php checked( $s['reg_canvas'] ); ?>> <?php esc_html_e( 'Show registration pages full screen', 'kapiyo' ); ?></label>
					<p class="description"><?php esc_html_e( 'When on, pages with a registration form open without the theme header, menu and footer. When off, the form appears inside your theme. Door check-in pages always open full screen.', 'kapiyo' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Required fields', 'kapiyo' ); ?></th>
					<td><label><input type="checkbox" name="<?php echo esc_attr( $f( 'require_org' ) ); ?>" value="1" <?php checked( $s['require_org'] ); ?>> <?php esc_html_e( 'Organization is required', 'kapiyo' ); ?></label><br>
					<label><input type="checkbox" name="<?php echo esc_attr( $f( 'require_phone' ) ); ?>" value="1" <?php checked( $s['require_phone'] ); ?>> <?php esc_html_e( 'Phone is required', 'kapiyo' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpeg-done"><?php esc_html_e( 'Message after registration', 'kapiyo' ); ?></label></th>
					<td><textarea id="wpeg-done" class="large-text" rows="3" name="<?php echo esc_attr( $f( 'done_message' ) ); ?>" placeholder="<?php echo esc_attr( wpeg_done_message() ); ?>"><?php echo esc_textarea( $s['done_message'] ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpeg-rate"><?php esc_html_e( 'Rate limit', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-rate" type="number" min="0" max="1000" class="small-text" name="<?php echo esc_attr( $f( 'rate_limit' ) ); ?>" value="<?php echo esc_attr( $s['rate_limit'] ); ?>"> <?php esc_html_e( 'registrations / 10 minutes / IP', 'kapiyo' ); ?>
					<p class="description"><?php esc_html_e( 'On campus and office networks many people share one IP address; raise this for large events. 0 turns the limit off.', 'kapiyo' ); ?></p></td>
				</tr>
				<?php
				/**
				 * Prints extra rows in the "Registration form" settings table.
				 *
				 * @param array    $s Settings.
				 * @param callable $f Field name helper: $f( 'key' ) returns 'wpeg_settings[key]'.
				 */
				do_action( 'wpeg_settings_registration_rows', $s, $f );
				?>
			</table>

			<h2 class="title"><?php esc_html_e( 'Bot protection (Cloudflare Turnstile)', 'kapiyo' ); ?></h2>
			<p>
				<?php if ( wpeg_turnstile_enabled() ) : ?>
					<span class="wpeg-status is-ok"><?php esc_html_e( 'Turnstile is on', 'kapiyo' ); ?></span>
				<?php else : ?>
					<span class="wpeg-status is-off"><?php esc_html_e( 'Turnstile is off', 'kapiyo' ); ?></span>
				<?php endif; ?>
			</p>
			<p class="description"><?php esc_html_e( 'Adds Cloudflare\'s mostly invisible check to the registration form. Create a free widget in the Cloudflare dashboard and paste its keys here. If Cloudflare cannot be reached, registrations are not blocked.', 'kapiyo' ); ?></p>
			<?php if ( wpeg_turnstile_from_config() ) : ?>
				<p><?php esc_html_e( 'The keys are defined in wp-config.php.', 'kapiyo' ); ?></p>
			<?php else : ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpeg-ts-site"><?php esc_html_e( 'Site key', 'kapiyo' ); ?></label></th>
						<td><input id="wpeg-ts-site" class="regular-text" name="<?php echo esc_attr( $f( 'turnstile_site_key' ) ); ?>" value="<?php echo esc_attr( $s['turnstile_site_key'] ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpeg-ts-secret"><?php esc_html_e( 'Secret key', 'kapiyo' ); ?></label></th>
						<td><input id="wpeg-ts-secret" type="password" class="regular-text" name="<?php echo esc_attr( $f( 'turnstile_secret' ) ); ?>" value="<?php echo esc_attr( $s['turnstile_secret'] ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'To keep the keys out of the database, define WPEG_TURNSTILE_SITE_KEY and WPEG_TURNSTILE_SECRET in wp-config.php instead.', 'kapiyo' ); ?></p></td>
					</tr>
				</table>
			<?php endif; ?>

			<h2 class="title"><?php esc_html_e( 'Activity log', 'kapiyo' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpeg-log-days"><?php esc_html_e( 'Keep for', 'kapiyo' ); ?></label></th>
					<td><input id="wpeg-log-days" type="number" min="7" max="730" class="small-text" name="<?php echo esc_attr( $f( 'log_retention_days' ) ); ?>" value="<?php echo esc_attr( $s['log_retention_days'] ); ?>"> <?php esc_html_e( 'days', 'kapiyo' ); ?>
					<p class="description"><?php esc_html_e( 'Door scans, registrations and admin actions are kept for this long and then deleted automatically every day. IP addresses are stored only for staff and admin actions.', 'kapiyo' ); ?></p></td>
				</tr>
			</table>

			<?php
			/**
			 * Prints extra settings sections before the save button.
			 *
			 * @param array    $s Settings.
			 * @param callable $f Field name helper.
			 */
			do_action( 'wpeg_settings_sections', $s, $f );
			?>

			<?php submit_button( __( 'Save settings', 'kapiyo' ) ); ?>
		</form>

		<h2 class="title"><?php esc_html_e( 'Door staff', 'kapiyo' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: link to "Add New User", 2: role name */
				esc_html__( 'The door check-in page can only be used by logged-in staff. For each staff member, %1$s and choose the %2$s role. This role can only use the door screen and cannot open the dashboard. Give each device its own account so you can see who scanned what.', 'kapiyo' ),
				'<a href="' . esc_url( admin_url( 'user-new.php' ) ) . '">' . esc_html__( 'add a new user', 'kapiyo' ) . '</a>',
				'<strong>' . esc_html__( 'Door Staff', 'kapiyo' ) . '</strong>'
			);
			?>
		</p>
	</div>
	<?php
}

/* ---------------------------------------------------------------------
 * CSV export
 * ------------------------------------------------------------------- */

/** Columns of the attendee CSV export. Add-ons can add their own. */
function wpeg_csv_columns() {
	$cols = array(
		'name'         => __( 'Full name', 'kapiyo' ),
		'email'        => __( 'Email', 'kapiyo' ),
		'phone'        => __( 'Phone', 'kapiyo' ),
		'organization' => __( 'Organization', 'kapiyo' ),
		'job_title'    => __( 'Job title', 'kapiyo' ),
		'event_name'   => __( 'Event', 'kapiyo' ),
		'status'       => __( 'Status', 'kapiyo' ),
		'checkin_time' => __( 'Check-in time', 'kapiyo' ),
		'created'      => __( 'Registered on', 'kapiyo' ),
		'source'       => __( 'Source', 'kapiyo' ),
		'code'         => __( 'Door code', 'kapiyo' ),
	);
	/**
	 * Filters the CSV columns (key in attendee data => header).
	 *
	 * @param array $cols Columns.
	 */
	return (array) apply_filters( 'wpeg_csv_columns', $cols );
}

/** Spreadsheet formula injection guard. */
function wpeg_csv_safe( $v ) {
	$v = (string) $v;
	return ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $v : $v;
}

add_action( 'admin_post_wpeg_export_csv', 'wpeg_export_csv' );
function wpeg_export_csv() {
	if ( ! wpeg_can_manage() ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'kapiyo' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'wpeg_csv' );

	$event_id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0;
	$args     = array(
		'post_type'      => 'wpeg_attendee',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'orderby'        => 'title',
		'order'          => 'ASC',
	);
	if ( $event_id ) {
		$args['meta_key']   = '_wpeg_event_id'; // phpcs:ignore WordPress.DB.SlowDBQuery
		$args['meta_value'] = $event_id; // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	$file = 'attendees-' . ( $event_id ? sanitize_title( get_the_title( $event_id ) ) . '-' : '' ) . current_time( 'Y-m-d' ) . '.csv';
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $file . '"' );

	$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM so Excel detects UTF-8.

	$cols = wpeg_csv_columns();
	fputcsv( $out, array_values( $cols ), ';' );
	$titles = array();
	$list   = get_posts( $args );
	wpeg_log(
		'export_csv',
		array(
			'event_id' => $event_id,
			'source'   => 'panel',
			/* translators: %d: number of attendees */
			'message'  => sprintf( _n( '%d attendee', '%d attendees', count( $list ), 'kapiyo' ), count( $list ) ),
		)
	);
	foreach ( $list as $p ) {
		$a                        = wpeg_attendee_data( $p, $titles );
		$titles[ $a['event_id'] ] = $a['event_name'];
		$a['status']              = 'checked_in' === $a['status'] ? __( 'Checked in', 'kapiyo' ) : __( 'Not checked in', 'kapiyo' );
		$a['source']              = wpeg_source_label( $a['source'] );
		$row                      = array();
		foreach ( array_keys( $cols ) as $k ) {
			$v     = $a[ $k ] ?? '';
			$row[] = wpeg_csv_safe( is_bool( $v ) ? ( $v ? __( 'Yes', 'kapiyo' ) : '' ) : $v );
		}
		fputcsv( $out, $row, ';' );
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}
