<?php
/**
 * Shared helpers: settings, event and attendee data, check-in, locks and rate limiting.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------- */

function wpeg_default_settings() {
	$defaults = array(
		'org_name'           => get_bloginfo( 'name' ),
		'from_name'          => '',
		'from_email'         => '',
		'privacy_url'        => '',
		'consent_label'      => '',
		'color_primary'      => '#14213D',
		'color_accent'       => '#B8892B',
		'rate_limit'         => 20,
		'require_org'        => 1,
		'require_phone'      => 0,
		'done_message'       => '',
		'reg_canvas'         => 1,
		'log_retention_days' => 180,
	);
	/**
	 * Filters the default plugin settings. Add-ons register their own keys here.
	 *
	 * @param array $defaults Default settings.
	 */
	return (array) apply_filters( 'wpeg_default_settings', $defaults );
}

function wpeg_settings( $key = null ) {
	$s = wp_parse_args( (array) get_option( 'wpeg_settings', array() ), wpeg_default_settings() );
	if ( null === $key ) {
		return $s;
	}
	return isset( $s[ $key ] ) ? $s[ $key ] : null;
}

/** Consent checkbox text; translatable default when the setting is empty. */
function wpeg_consent_label() {
	$label = trim( (string) wpeg_settings( 'consent_label' ) );
	return '' !== $label ? $label : __( 'I have read the privacy notice on how my personal data is processed for event registration and attendance.', 'kapiyo' );
}

/** Message shown after a successful registration; translatable default when the setting is empty. */
function wpeg_done_message() {
	$msg = trim( (string) wpeg_settings( 'done_message' ) );
	return '' !== $msg ? $msg : __( 'Your registration has been received. A confirmation has been sent to your email address.', 'kapiyo' );
}

/** Sender name for event emails. */
function wpeg_from_name() {
	$name = trim( (string) wpeg_settings( 'from_name' ) );
	return '' !== $name ? $name : (string) wpeg_settings( 'org_name' );
}

/* ---------------------------------------------------------------------
 * Events
 * ------------------------------------------------------------------- */

/** Returns a valid event post or null. Trashed events are not valid. */
function wpeg_get_event_post( $event_id ) {
	$event_id = absint( $event_id );
	if ( ! $event_id ) {
		return null;
	}
	$post = get_post( $event_id );
	if ( ! $post || 'wpeg_event' !== $post->post_type || 'trash' === $post->post_status ) {
		return null;
	}
	return $post;
}

/** Event status: active / inactive. Inactive events accept neither registrations nor check-ins. */
function wpeg_event_status( $event_id ) {
	return get_post_meta( $event_id, '_wpeg_event_status', true ) === 'inactive' ? 'inactive' : 'active';
}

/** Registration status: open / closed. */
function wpeg_reg_status( $event_id ) {
	$v = get_post_meta( $event_id, '_wpeg_reg_status', true );
	if ( 'open' === $v || 'closed' === $v ) {
		return $v;
	}
	return 'inactive' === wpeg_event_status( $event_id ) ? 'closed' : 'open';
}

function wpeg_yes( $event_id, $key ) {
	return 'no' !== get_post_meta( $event_id, $key, true );
}

/** Attendee counts for a single event. */
function wpeg_event_counts( $event_id ) {
	global $wpdb;
	// One event only: the door screen calls this on every scan, so it must not aggregate all events.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS total, SUM(CASE WHEN d.meta_value = 'checked_in' THEN 1 ELSE 0 END) AS checked
			 FROM %i p
			 INNER JOIN %i e ON e.post_id = p.ID AND e.meta_key = '_wpeg_event_id' AND e.meta_value = %s
			 LEFT JOIN %i d ON d.post_id = p.ID AND d.meta_key = '_wpeg_status'
			 WHERE p.post_type = 'wpeg_attendee' AND p.post_status = 'publish'",
			$wpdb->posts,
			$wpdb->postmeta,
			(string) absint( $event_id ),
			$wpdb->postmeta
		)
	);
	return array(
		'total'   => $row ? (int) $row->total : 0,
		'checked' => $row ? (int) $row->checked : 0,
	);
}

/** Attendee counts for several events in one query. */
function wpeg_all_event_counts( $event_ids = null ) {
	global $wpdb;
	$only = null;
	if ( is_array( $event_ids ) ) {
		$only = array_flip( array_filter( array_map( 'absint', $event_ids ) ) );
		if ( ! $only ) {
			return array();
		}
	}
	// One grouped query for all events; the caller's events are picked out below.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$rows = $wpdb->get_results(
		"SELECT e.meta_value AS event_id, COUNT(*) AS total, SUM(CASE WHEN d.meta_value = 'checked_in' THEN 1 ELSE 0 END) AS checked
		 FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = '_wpeg_event_id'
		 LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_wpeg_status'
		 WHERE p.post_type = 'wpeg_attendee' AND p.post_status = 'publish'
		 GROUP BY e.meta_value"
	);
	$out = array();
	foreach ( (array) $rows as $r ) {
		$id = (int) $r->event_id;
		if ( null !== $only && ! isset( $only[ $id ] ) ) {
			continue;
		}
		$out[ $id ] = array(
			'total'   => (int) $r->total,
			'checked' => (int) $r->checked,
		);
	}
	return $out;
}

/** Normalized event data for the admin app and the front end. */
function wpeg_event_data( $post, $counts = null ) {
	$id = $post->ID;
	if ( null === $counts ) {
		$counts = wpeg_event_counts( $id );
	}
	$pages = array();
	foreach ( array( 'register', 'scan' ) as $type ) {
		$pid            = (int) get_post_meta( $id, '_wpeg_page_' . $type, true );
		$pages[ $type ] = ( $pid && 'publish' === get_post_status( $pid ) ) ? get_permalink( $pid ) : '';
	}
	$data = array(
		'id'            => $id,
		'title'         => $post->post_title,
		'date'          => (string) get_post_meta( $id, '_wpeg_event_date', true ),
		'time'          => (string) get_post_meta( $id, '_wpeg_event_time', true ),
		'location'      => (string) get_post_meta( $id, '_wpeg_event_location', true ),
		'signature'     => (string) get_post_meta( $id, '_wpeg_event_signature', true ),
		'signer'        => (string) get_post_meta( $id, '_wpeg_event_signer', true ),
		'badge_label'   => (string) get_post_meta( $id, '_wpeg_badge_label', true ),
		'capacity'      => (int) get_post_meta( $id, '_wpeg_capacity', true ),
		'status'        => wpeg_event_status( $id ),
		'reg_status'    => wpeg_reg_status( $id ),
		'generate_cert' => wpeg_yes( $id, '_wpeg_generate_cert' ) ? 'yes' : 'no',
		'generate_qr'   => wpeg_yes( $id, '_wpeg_generate_qr' ) ? 'yes' : 'no',
		'ticket_mail'   => wpeg_yes( $id, '_wpeg_ticket_mail' ) ? 'yes' : 'no',
		'total'         => $counts['total'],
		'checked'       => $counts['checked'],
		'pages'         => $pages,
	);
	/**
	 * Filters the event data sent to the admin app.
	 *
	 * @param array   $data Event data.
	 * @param WP_Post $post Event post.
	 */
	return (array) apply_filters( 'wpeg_event_data', $data, $post );
}

/**
 * Is the event open for registration? Returns true, or a WP_Error with a message safe to show visitors.
 *
 * @param int    $event_id Event ID.
 * @param string $source   Registration source ('form', 'panel' or an add-on source).
 */
function wpeg_registration_open( $event_id, $source = 'form' ) {
	if ( ! wpeg_get_event_post( $event_id ) || 'publish' !== get_post_status( $event_id ) ) {
		return new WP_Error( 'wpeg_no_event', __( 'Event not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}
	/**
	 * Filters whether "Registration: closed" blocks this registration source.
	 * Add-ons can let a separate channel (for example on-site registration) stay open.
	 *
	 * @param bool   $blocked  Whether closed registration blocks this source.
	 * @param string $source   Registration source.
	 * @param int    $event_id Event ID.
	 */
	$closed_blocks = (bool) apply_filters( 'wpeg_closed_registration_blocks', true, $source, $event_id );
	if ( 'inactive' === wpeg_event_status( $event_id ) || ( $closed_blocks && 'closed' === wpeg_reg_status( $event_id ) ) ) {
		return new WP_Error( 'wpeg_closed', __( 'This event is closed for new registrations.', 'kapiyo' ), array( 'status' => 403 ) );
	}
	$cap = (int) get_post_meta( $event_id, '_wpeg_capacity', true );
	if ( $cap > 0 ) {
		$c = wpeg_event_counts( $event_id );
		if ( $c['total'] >= $cap ) {
			return new WP_Error( 'wpeg_full', __( 'This event is fully booked.', 'kapiyo' ), array( 'status' => 409 ) );
		}
	}
	return true;
}

/** Formats a Y-m-d date in the site language, e.g. "14 November 2026, Saturday". */
function wpeg_format_date( $ymd, $format = '' ) {
	if ( ! $ymd || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
		return '';
	}
	if ( '' === $format ) {
		/* translators: Date format for event dates, see https://www.php.net/manual/datetime.format.php */
		$format = __( 'l, F j, Y', 'kapiyo' );
	}
	$ts = strtotime( $ymd . ' 12:00:00' );
	return $ts ? date_i18n( $format, $ts ) : '';
}

/* ---------------------------------------------------------------------
 * Attendees
 * ------------------------------------------------------------------- */

function wpeg_get_attendee_post( $id ) {
	$post = get_post( absint( $id ) );
	if ( ! $post || 'wpeg_attendee' !== $post->post_type ) {
		return null;
	}
	return $post;
}

function wpeg_attendee_data( $post, $event_titles = array() ) {
	$id       = $post->ID;
	$event_id = (int) get_post_meta( $id, '_wpeg_event_id', true );
	if ( ! isset( $event_titles[ $event_id ] ) ) {
		$event_titles[ $event_id ] = $event_id ? get_the_title( $event_id ) : '';
	}
	$data = array(
		'id'           => $id,
		'name'         => $post->post_title,
		'email'        => (string) get_post_meta( $id, '_wpeg_email', true ),
		'phone'        => (string) get_post_meta( $id, '_wpeg_phone', true ),
		'organization' => (string) get_post_meta( $id, '_wpeg_organization', true ),
		'job_title'    => (string) get_post_meta( $id, '_wpeg_job_title', true ),
		'status'       => get_post_meta( $id, '_wpeg_status', true ) === 'checked_in' ? 'checked_in' : 'registered',
		'checkin_time' => (string) get_post_meta( $id, '_wpeg_checkin_time', true ),
		'cert_sent'    => (bool) get_post_meta( $id, '_wpeg_cert_sent', true ),
		'source'       => (string) get_post_meta( $id, '_wpeg_source', true ),
		'created'      => get_post_time( 'Y-m-d H:i', false, $post ),
		'event_id'     => $event_id,
		'event_name'   => $event_titles[ $event_id ],
		'code'         => (string) get_post_meta( $id, '_wpeg_code', true ),
	);
	/**
	 * Filters attendee data used by the admin app, exports and reports.
	 *
	 * @param array   $data Attendee data.
	 * @param WP_Post $post Attendee post.
	 */
	return (array) apply_filters( 'wpeg_attendee_data', $data, $post );
}

/** Human-readable label for a registration source. */
function wpeg_source_label( $source ) {
	$labels = array(
		'form'  => __( 'Registration form', 'kapiyo' ),
		'panel' => __( 'Added by admin', 'kapiyo' ),
	);
	/**
	 * Filters the labels for registration sources.
	 *
	 * @param array $labels Source => label.
	 */
	$labels = (array) apply_filters( 'wpeg_source_labels', $labels );
	return isset( $labels[ $source ] ) ? $labels[ $source ] : $labels['form'];
}

/** Normalizes a door code. Scanners sometimes add spaces or send lowercase. */
function wpeg_normalize_code( $code ) {
	$code = strtoupper( trim( (string) $code ) );
	$code = preg_replace( '/\s+/', '', $code );
	return preg_match( '/^[A-Z0-9-]{4,64}$/', $code ) ? $code : '';
}

/** Avoids look-alike characters such as 0/O and 1/I so codes can be typed by hand. */
function wpeg_generate_code() {
	$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	$max      = strlen( $alphabet ) - 1;
	for ( $attempt = 0; $attempt < 5; $attempt++ ) {
		$code = 'EV-';
		for ( $i = 0; $i < 12; $i++ ) {
			$code .= $alphabet[ random_int( 0, $max ) ];
		}
		if ( ! wpeg_find_attendee_by_code( $code ) ) {
			return $code;
		}
	}
	return 'EV-' . strtoupper( wp_generate_password( 16, false, false ) );
}

function wpeg_find_attendee_by_code( $code ) {
	$code = wpeg_normalize_code( $code );
	if ( '' === $code ) {
		return null;
	}
	$posts = get_posts(
		array(
			'post_type'        => 'wpeg_attendee',
			'post_status'      => 'publish',
			'meta_key'         => '_wpeg_code', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'       => $code, // phpcs:ignore WordPress.DB.SlowDBQuery
			'posts_per_page'   => 1,
			'no_found_rows'    => true,
			'suppress_filters' => true,
		)
	);
	return $posts ? $posts[0] : null;
}

/** Secret certificate token, independent of the door code. */
function wpeg_cert_token( $attendee_id ) {
	$t = get_post_meta( $attendee_id, '_wpeg_cert_token', true );
	if ( ! $t ) {
		$t = wp_generate_password( 32, false, false );
		update_post_meta( $attendee_id, '_wpeg_cert_token', $t );
	}
	return $t;
}

function wpeg_cert_url( $attendee_id ) {
	return add_query_arg(
		array(
			'action' => 'wpeg_view_cert',
			't'      => wpeg_cert_token( $attendee_id ),
		),
		admin_url( 'admin-post.php' )
	);
}

function wpeg_verify_url( $attendee_id ) {
	return add_query_arg(
		array(
			'action' => 'wpeg_verify_cert',
			't'      => wpeg_cert_token( $attendee_id ),
		),
		admin_url( 'admin-post.php' )
	);
}

function wpeg_find_attendee_by_cert_token( $token ) {
	$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
	if ( strlen( $token ) < 20 ) {
		return null;
	}
	$posts = get_posts(
		array(
			'post_type'      => 'wpeg_attendee',
			'post_status'    => 'publish',
			'meta_key'       => '_wpeg_cert_token', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery
			'posts_per_page' => 1,
			'no_found_rows'  => true,
		)
	);
	return $posts ? $posts[0] : null;
}

/**
 * Atomic check-in. Even if the same badge is scanned at two doors at the same moment, only one gets "ok".
 *
 * @return string 'ok' | 'already'
 */
function wpeg_check_in( $attendee_id, $source = 'scan' ) {
	global $wpdb;
	$attendee_id = (int) $attendee_id;

	if ( ! metadata_exists( 'post', $attendee_id, '_wpeg_status' ) ) {
		add_post_meta( $attendee_id, '_wpeg_status', 'registered', true );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a conditional UPDATE is the atomic step.
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = 'checked_in' WHERE post_id = %d AND meta_key = '_wpeg_status' AND meta_value <> 'checked_in'",
			$attendee_id
		)
	);
	wp_cache_delete( $attendee_id, 'post_meta' );

	if ( ! $updated ) {
		return 'already';
	}

	update_post_meta( $attendee_id, '_wpeg_checkin_time', current_time( 'mysql' ) );
	update_post_meta( $attendee_id, '_wpeg_checkin_by', get_current_user_id() );
	update_post_meta( $attendee_id, '_wpeg_checkin_source', sanitize_key( $source ) );

	do_action( 'wpeg_attendee_checked_in', $attendee_id );
	return 'ok';
}

function wpeg_undo_check_in( $attendee_id ) {
	update_post_meta( $attendee_id, '_wpeg_status', 'registered' );
	delete_post_meta( $attendee_id, '_wpeg_checkin_time' );
	delete_post_meta( $attendee_id, '_wpeg_checkin_by' );
	delete_post_meta( $attendee_id, '_wpeg_checkin_source' );
}

/* ---------------------------------------------------------------------
 * Locks and rate limiting
 * ------------------------------------------------------------------- */

/**
 * Named lock. Serializes concurrent registrations for the same event so there are
 * no duplicate registrations and capacity is never exceeded.
 *
 * Uses MySQL/MariaDB GET_LOCK(): it is atomic and is released automatically when the
 * database connection closes, even if the request dies. Where GET_LOCK is not available
 * (some database proxies), an INSERT IGNORE row in the options table is used instead,
 * which is atomic thanks to the unique option_name index.
 *
 * @return string|false Lock handle, or false if the lock could not be acquired.
 */
function wpeg_acquire_lock( $name, $ttl = 15, $wait = 5 ) {
	global $wpdb;
	$key = 'wpeg_lock_' . md5( $name ); // 42 characters; GET_LOCK allows 64.

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, (int) $wait ) );
	if ( null !== $got ) {
		return '1' === (string) $got ? 'db:' . $key : false;
	}

	// Fallback: INSERT IGNORE only adds the row if it does not exist; only one of two requests affects 1 row.
	$deadline = microtime( true ) + $wait;
	do {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", $key, time() ) ); // Expired lock.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $key, time() + $ttl ) );
		// phpcs:enable
		if ( 1 === (int) $inserted ) {
			return 'opt:' . $key;
		}
		usleep( 150000 );
	} while ( microtime( true ) < $deadline );
	return false;
}

function wpeg_release_lock( $lock ) {
	global $wpdb;
	if ( ! $lock ) {
		return;
	}
	list( $type, $key ) = explode( ':', $lock, 2 );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	if ( 'db' === $type ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	} else {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	}
	// phpcs:enable
}

/**
 * Client IP. Only REMOTE_ADDR is trusted by default; behind Cloudflare or a reverse proxy,
 * change it with the 'wpeg_client_ip' filter.
 */
function wpeg_client_ip() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	return (string) apply_filters( 'wpeg_client_ip', $ip );
}

/** Fixed-window counter. Returns true when the limit is exceeded. */
function wpeg_rate_limited( $bucket, $limit, $window = 600 ) {
	$limit = (int) $limit;
	if ( $limit <= 0 ) {
		return false;
	}
	$key  = 'wpeg_rl_' . md5( $bucket );
	$data = get_transient( $key );
	if ( ! is_array( $data ) || $data['reset'] < time() ) {
		$data = array(
			'count' => 0,
			'reset' => time() + $window,
		);
	}
	++$data['count'];
	set_transient( $key, $data, max( 1, $data['reset'] - time() ) );
	return $data['count'] > $limit;
}

/* ---------------------------------------------------------------------
 * Misc
 * ------------------------------------------------------------------- */

/** Uppercase that respects Turkish and Azerbaijani dotted/dotless i when the site uses those languages. */
function wpeg_upper( $text ) {
	$text = (string) $text;
	if ( preg_match( '/^(tr|az)/', (string) get_locale() ) ) {
		$text = str_replace( array( 'i', 'ı' ), array( 'İ', 'I' ), $text );
	}
	return mb_strtoupper( $text, 'UTF-8' );
}

/** Validates colors from the settings. */
function wpeg_hex( $value, $fallback ) {
	return preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $value ) ? $value : $fallback;
}

/** CSS variables used by the front end and PDF templates. */
function wpeg_css_vars() {
	$d = wpeg_default_settings();
	return '--wpeg-primary:' . wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] ) . ';--wpeg-accent:' . wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] ) . ';';
}

/** Tells page cache plugins not to cache this page. */
function wpeg_do_not_cache() {
	// Standard constant and action read by page cache plugins (WP Super Cache, W3 Total Cache, LiteSpeed Cache...).
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
	}
	do_action( 'litespeed_control_set_nocache', 'kapiyo' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
}

/** Validates a phone number; returns the tidied number or '' if invalid. */
function wpeg_clean_phone( $raw ) {
	$raw = trim( preg_replace( '/\s+/', ' ', (string) $raw ) );
	if ( '' === $raw || ! preg_match( '/^[0-9+()\s.\-]{6,25}$/', $raw ) ) {
		return '';
	}
	$digits = preg_replace( '/\D/', '', $raw );
	return ( strlen( $digits ) >= 6 && strlen( $digits ) <= 15 ) ? $raw : '';
}

/** Admin thumbnail URL for an image attachment. */
function wpeg_image_thumb( $id ) {
	return ( $id && wp_attachment_is_image( $id ) ) ? (string) wp_get_attachment_image_url( $id, 'medium' ) : '';
}

/*
 * Standalone documents (the ticket page, print pages and the HTML given to Dompdf) are full
 * HTML documents without wp_head(). Their CSS and scripts still go through the WordPress
 * styles/scripts API: they are registered and printed at the right place in the document.
 */

/** Prints a document's CSS as a registered inline style. */
function wpeg_print_doc_style( $css ) {
	static $n = 0;
	$handle = 'wpeg-doc-' . ( ++$n ); // Unique: several documents can be built in one request (e.g. PDF e-mails).
	wp_register_style( $handle, false, array(), WPEG_VERSION );
	wp_add_inline_style( $handle, $css );
	wp_print_styles( array( $handle ) );
}

/** Same as wpeg_print_doc_style(), returned as a string for documents built as strings. */
function wpeg_doc_style( $css ) {
	ob_start();
	wpeg_print_doc_style( $css );
	return (string) ob_get_clean();
}

/** Prints the print page script (print button, fit to screen, badge layout). Put it at the end of the body. */
function wpeg_print_page_script() {
	if ( ! wp_script_is( 'wpeg-print-page', 'registered' ) ) {
		wp_register_script( 'wpeg-print-page', WPEG_URL . 'assets/js/print-page.js', array(), WPEG_VERSION, false );
	}
	wp_print_scripts( array( 'wpeg-print-page' ) );
}
