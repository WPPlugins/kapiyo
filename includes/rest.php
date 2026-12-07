<?php
/**
 * REST API endpoints (namespace wpeg/v1).
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wpeg_can_manage() {
	return current_user_can( WPEG_CAP_MANAGE ) || current_user_can( 'manage_options' );
}

function wpeg_can_scan() {
	return current_user_can( WPEG_CAP_SCAN ) || wpeg_can_manage();
}

add_action(
	'rest_api_init',
	function () {
		$ns = 'wpeg/v1';

		register_rest_route(
			$ns,
			'/register',
			array(
				'methods'             => 'POST',
				'callback'            => 'wpeg_rest_register',
				'permission_callback' => '__return_true', // Public; protections are inside the callback.
			)
		);
		register_rest_route(
			$ns,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => 'wpeg_rest_scan',
				'permission_callback' => 'wpeg_can_scan',
			)
		);
		register_rest_route(
			$ns,
			'/scan/stats',
			array(
				'methods'             => 'GET',
				'callback'            => 'wpeg_rest_scan_stats',
				'permission_callback' => 'wpeg_can_scan',
			)
		);
		register_rest_route(
			$ns,
			'/admin/events',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'wpeg_rest_get_events',
					'permission_callback' => 'wpeg_can_manage',
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'wpeg_rest_save_event',
					'permission_callback' => 'wpeg_can_manage',
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/events/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => 'wpeg_rest_delete_event',
				'permission_callback' => 'wpeg_can_manage',
			)
		);
		register_rest_route(
			$ns,
			'/admin/events/(?P<id>\d+)/page',
			array(
				'methods'             => 'POST',
				'callback'            => 'wpeg_rest_generate_page',
				'permission_callback' => 'wpeg_can_manage',
			)
		);
		register_rest_route(
			$ns,
			'/admin/attendees',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'wpeg_rest_get_attendees',
					'permission_callback' => 'wpeg_can_manage',
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'wpeg_rest_save_attendee',
					'permission_callback' => 'wpeg_can_manage',
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/attendees/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => 'wpeg_rest_bulk_attendees',
				'permission_callback' => 'wpeg_can_manage',
			)
		);
	}
);

/* ---------------------------------------------------------------------
 * Public registration
 * ------------------------------------------------------------------- */

/**
 * Handles the registration form.
 *
 * Add-ons can change the flow with these hooks:
 * - wpeg_registration_source:   the source of this registration ('form' by default).
 * - wpeg_registration_rate_limit: [ bucket, limit ] for the rate limiter.
 * - wpeg_registration_errors:   validation errors (field => message).
 * - wpeg_registration_saved:    action after the attendee is stored.
 * - wpeg_registration_duplicate: response when the email is already registered.
 * - wpeg_registration_response: the success response.
 */
function wpeg_rest_register( WP_REST_Request $request ) {
	// 1) Honeypot: invisible to people, filled in by bots. Looks like success to the bot; nothing is stored.
	if ( '' !== trim( (string) $request->get_param( 'website' ) ) ) {
		return rest_ensure_response( array( 'status' => 'success' ) );
	}

	// 2) Time between showing and submitting the form (ms).
	$elapsed = (int) $request->get_param( 'elapsed' );
	if ( $elapsed > 0 && $elapsed < 1500 ) {
		return new WP_Error( 'wpeg_too_fast', __( 'The form was submitted too quickly. Please try again in a few seconds.', 'kapiyo' ), array( 'status' => 429 ) );
	}

	$event_id = absint( $request->get_param( 'event_id' ) );
	$source   = sanitize_key( (string) apply_filters( 'wpeg_registration_source', 'form', $request, $event_id ) );

	// 3) Rate limit per IP.
	$rl = (array) apply_filters(
		'wpeg_registration_rate_limit',
		array( 'reg|' . wpeg_client_ip(), (int) wpeg_settings( 'rate_limit' ) ),
		$source,
		$event_id
	);
	if ( wpeg_rate_limited( (string) $rl[0], (int) $rl[1], 600 ) ) {
		return new WP_Error( 'wpeg_rate', __( 'Too many registration attempts from this connection. Please try again in 10 minutes.', 'kapiyo' ), array( 'status' => 429 ) );
	}

	// 4) Cloudflare Turnstile (when the keys are defined in wp-config.php).
	$captcha = wpeg_turnstile_verify( (string) $request->get_param( 'turnstile' ), $event_id );
	if ( is_wp_error( $captcha ) ) {
		return $captcha;
	}

	$name      = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$email     = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
	$org       = sanitize_text_field( (string) $request->get_param( 'organization' ) );
	$job_title = sanitize_text_field( (string) $request->get_param( 'job_title' ) );
	$consent   = rest_sanitize_boolean( $request->get_param( 'consent' ) );
	$phone_raw = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	$phone     = wpeg_clean_phone( $phone_raw );

	$errors = array();
	if ( mb_strlen( $name ) < 3 || mb_strlen( $name ) > 100 ) {
		$errors['name'] = __( 'Enter your full name.', 'kapiyo' );
	}
	if ( ! is_email( $email ) ) {
		$errors['email'] = __( 'Enter a valid email address.', 'kapiyo' );
	}
	if ( wpeg_settings( 'require_org' ) && mb_strlen( $org ) < 2 ) {
		$errors['organization'] = __( 'Enter your organization.', 'kapiyo' );
	}
	if ( mb_strlen( $org ) > 150 || mb_strlen( $job_title ) > 100 ) {
		$errors['organization'] = __( 'Organization or job title is too long.', 'kapiyo' );
	}
	if ( '' !== $phone_raw && '' === $phone ) {
		$errors['phone'] = __( 'Enter a valid phone number.', 'kapiyo' );
	} elseif ( '' === $phone && wpeg_settings( 'require_phone' ) ) {
		$errors['phone'] = __( 'Enter your phone number.', 'kapiyo' );
	}
	if ( ! $consent ) {
		$errors['consent'] = __( 'Please accept the privacy notice to continue.', 'kapiyo' );
	}
	/**
	 * Filters validation errors for the registration form.
	 *
	 * @param array           $errors   Field => message.
	 * @param WP_REST_Request $request  Request.
	 * @param int             $event_id Event ID.
	 */
	$errors = (array) apply_filters( 'wpeg_registration_errors', $errors, $request, $event_id );
	if ( $errors ) {
		return new WP_Error(
			'wpeg_invalid',
			reset( $errors ),
			array(
				'status' => 400,
				'fields' => $errors,
			)
		);
	}

	$reject = function ( WP_Error $why ) use ( $event_id, $source ) {
		wpeg_log(
			'register',
			array(
				'event_id' => $event_id,
				'result'   => 'warning',
				'source'   => $source,
				/* translators: %s: reason */
				'message'  => sprintf( __( 'Rejected: %s', 'kapiyo' ), $why->get_error_message() ),
			)
		);
		return $why;
	};

	$open = wpeg_registration_open( $event_id, $source );
	if ( is_wp_error( $open ) ) {
		return $reject( $open );
	}

	// Serialize concurrent registrations for the same event: no duplicates, no overbooking.
	$lock = wpeg_acquire_lock( 'register|' . $event_id );
	if ( ! $lock ) {
		return new WP_Error( 'wpeg_busy', __( 'The system is busy right now. Please try again in a few seconds.', 'kapiyo' ), array( 'status' => 503 ) );
	}

	$existing = 0;
	$post_id  = 0;
	try {
		$open = wpeg_registration_open( $event_id, $source ); // Re-check capacity inside the lock.
		if ( is_wp_error( $open ) ) {
			return $reject( $open );
		}

		$existing = wpeg_find_registration( $email, $event_id );
		if ( ! $existing ) {
			$post_id = wp_insert_post(
				array(
					'post_title'  => $name,
					'post_type'   => 'wpeg_attendee',
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				return new WP_Error( 'wpeg_save', __( 'Your registration could not be saved. Please try again.', 'kapiyo' ), array( 'status' => 500 ) );
			}

			update_post_meta( $post_id, '_wpeg_event_id', $event_id );
			update_post_meta( $post_id, '_wpeg_email', $email );
			update_post_meta( $post_id, '_wpeg_organization', $org );
			update_post_meta( $post_id, '_wpeg_job_title', $job_title );
			update_post_meta( $post_id, '_wpeg_phone', $phone );
			update_post_meta( $post_id, '_wpeg_status', 'registered' );
			update_post_meta( $post_id, '_wpeg_code', wpeg_generate_code() );
			update_post_meta( $post_id, '_wpeg_source', $source );
			update_post_meta( $post_id, '_wpeg_consent_at', current_time( 'mysql' ) );

			/**
			 * Fires after a registration is stored, before emails are sent. Add-ons save their fields here.
			 *
			 * @param int             $post_id  Attendee ID.
			 * @param WP_REST_Request $request  Request.
			 * @param int             $event_id Event ID.
			 */
			do_action( 'wpeg_registration_saved', $post_id, $request, $event_id );
		}
	} finally {
		wpeg_release_lock( $lock );
	}

	if ( $existing ) {
		$default = new WP_Error(
			'wpeg_exists',
			__( 'This email address is already registered for this event.', 'kapiyo' ),
			array(
				'status' => 409,
				'fields' => array( 'email' => __( 'This email is already registered.', 'kapiyo' ) ),
			)
		);
		/**
		 * Filters the response when the email is already registered for the event.
		 *
		 * @param WP_Error|array $response    Response.
		 * @param int            $existing_id Existing attendee ID.
		 * @param string         $source      Registration source.
		 */
		$dup = apply_filters( 'wpeg_registration_duplicate', $default, $existing, $source );
		if ( is_wp_error( $dup ) ) {
			return $reject( $dup );
		}
		return rest_ensure_response( $dup );
	}

	wpeg_log(
		'register',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $post_id,
			'result'      => 'ok',
			'source'      => $source,
			'message'     => __( 'Registration received.', 'kapiyo' ),
		)
	);
	wpeg_send_registration_mail( $post_id );
	do_action( 'wpeg_attendee_registered', $post_id );

	/**
	 * Filters the success response. By default the door code is not returned.
	 *
	 * @param array  $response Response.
	 * @param int    $post_id  Attendee ID.
	 * @param string $source   Registration source.
	 */
	$response = apply_filters(
		'wpeg_registration_response',
		array(
			'status' => 'success',
			'email'  => $email,
		),
		$post_id,
		$source
	);
	return rest_ensure_response( $response );
}

/** ID of the registration for this email and event (0 if none). */
function wpeg_find_registration( $email, $event_id ) {
	$found = get_posts(
		array(
			'post_type'      => 'wpeg_attendee',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'AND',
				array(
					'key'   => '_wpeg_email',
					'value' => $email,
				),
				array(
					'key'   => '_wpeg_event_id',
					'value' => (int) $event_id,
				),
			),
		)
	);
	return $found ? (int) $found[0] : 0;
}

function wpeg_email_registered( $email, $event_id, $exclude_id = 0 ) {
	$found = get_posts(
		array(
			'post_type'      => 'wpeg_attendee',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'post__not_in'   => $exclude_id ? array( (int) $exclude_id ) : array(),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'AND',
				array(
					'key'   => '_wpeg_email',
					'value' => $email,
				),
				array(
					'key'   => '_wpeg_event_id',
					'value' => (int) $event_id,
				),
			),
		)
	);
	return ! empty( $found );
}

/* ---------------------------------------------------------------------
 * Door check-in (authorized staff only)
 * ------------------------------------------------------------------- */

/** Door scan. Every scan is written to the activity log with its result. */
function wpeg_rest_scan( WP_REST_Request $request ) {
	$event_id = absint( $request->get_param( 'event_id' ) );
	$code     = wpeg_normalize_code( (string) $request->get_param( 'code' ) );
	$res      = wpeg_rest_scan_inner( $request );

	$mask = function ( $text ) use ( $code ) {
		return '' !== $code ? str_replace( $code, wpeg_log_tail( $code ), (string) $text ) : (string) $text;
	};

	if ( is_wp_error( $res ) ) {
		wpeg_log(
			'scan',
			array(
				'event_id' => $event_id,
				'result'   => 'error',
				'source'   => 'door',
				'code'     => $code,
				'message'  => $res->get_error_message(),
			)
		);
		return $res;
	}

	$attendee_id = (int) ( $res['_attendee_id'] ?? 0 );
	$source      = $res['_source'] ?? 'door';
	unset( $res['_attendee_id'], $res['_source'] );

	$status = $res['status'] ?? 'error';
	wpeg_log(
		'scan',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $attendee_id,
			'result'      => 'success' === $status ? 'ok' : ( 'warning' === $status ? 'warning' : 'error' ),
			'source'      => $source,
			'code'        => $code,
			'message'     => $mask( trim( ( $res['title'] ?? '' ) . ( ! empty( $res['message'] ) ? ': ' . $res['message'] : '' ) ) ),
		)
	);
	return rest_ensure_response( $res );
}

function wpeg_rest_scan_inner( WP_REST_Request $request ) {
	$event_id = absint( $request->get_param( 'event_id' ) );
	$code     = wpeg_normalize_code( (string) $request->get_param( 'code' ) );

	$event = wpeg_get_event_post( $event_id );
	if ( ! $event ) {
		return new WP_Error( 'wpeg_no_event', __( 'Event not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}
	if ( 'inactive' === wpeg_event_status( $event_id ) ) {
		return new WP_Error( 'wpeg_closed', __( 'The event is inactive. Door check-in is not available.', 'kapiyo' ), array( 'status' => 403 ) );
	}

	$counts = function () use ( $event_id ) {
		return wpeg_event_counts( $event_id );
	};

	if ( '' === $code ) {
		return array(
			'status'  => 'error',
			'title'   => __( 'Invalid code', 'kapiyo' ),
			'message' => __( 'The scanned code does not belong to this system.', 'kapiyo' ),
			'counts'  => $counts(),
		);
	}

	/**
	 * Lets add-ons handle codes that are not Kapiyo badges (for example an
	 * organization's member cards). Return a scan result array to take over.
	 *
	 * @param array|null $result   Null to continue with the default lookup.
	 * @param string     $code     Normalized code.
	 * @param int        $event_id Event ID.
	 */
	$pre = apply_filters( 'wpeg_pre_scan', null, $code, $event_id );
	if ( is_array( $pre ) ) {
		return $pre + array( 'counts' => $counts() );
	}

	$attendee = wpeg_find_attendee_by_code( $code );
	if ( ! $attendee ) {
		return array(
			'status'  => 'error',
			'title'   => __( 'Ticket not found', 'kapiyo' ),
			/* translators: %s: scanned code */
			'message' => sprintf( __( 'There is no registration for this code. Scanned code: %s', 'kapiyo' ), $code ),
			'code'    => $code,
			'counts'  => $counts(),
		);
	}

	$data = wpeg_attendee_data( $attendee );
	$base = array(
		'name'         => $data['name'],
		'organization' => $data['organization'],
		'job_title'    => $data['job_title'],
		'code'         => $code,
		'_attendee_id' => $attendee->ID,
	);

	if ( (int) $data['event_id'] !== $event_id ) {
		return $base + array(
			'status'  => 'error',
			'title'   => __( 'Ticket for another event', 'kapiyo' ),
			/* translators: %s: event title */
			'message' => sprintf( __( 'This badge belongs to "%s".', 'kapiyo' ), $data['event_name'] ),
			'counts'  => $counts(),
		);
	}

	$result = wpeg_check_in( $attendee->ID, 'scan' );
	if ( 'already' === $result ) {
		$when = get_post_meta( $attendee->ID, '_wpeg_checkin_time', true );
		if ( $when ) {
			$at = mysql2date( get_option( 'time_format' ), $when );
			if ( mysql2date( 'Y-m-d', $when ) !== current_time( 'Y-m-d' ) ) {
				$at .= ' (' . mysql2date( get_option( 'date_format' ), $when ) . ')';
			}
			/* translators: %s: time of the first check-in */
			$message = sprintf( __( 'First check-in: %s', 'kapiyo' ), $at );
		} else {
			$message = __( 'This badge was scanned before.', 'kapiyo' );
		}
		return $base + array(
			'status'  => 'warning',
			'title'   => __( 'Already checked in', 'kapiyo' ),
			'message' => $message,
			'counts'  => $counts(),
		);
	}

	return $base + array(
		'status'  => 'success',
		'title'   => __( 'Check-in confirmed', 'kapiyo' ),
		'message' => '',
		'counts'  => $counts(),
	);
}

function wpeg_rest_scan_stats( WP_REST_Request $request ) {
	$event_id = absint( $request->get_param( 'event_id' ) );
	if ( ! wpeg_get_event_post( $event_id ) ) {
		return new WP_Error( 'wpeg_no_event', __( 'Event not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}
	return rest_ensure_response( array( 'counts' => wpeg_event_counts( $event_id ) ) );
}

/* ---------------------------------------------------------------------
 * Admin: events
 * ------------------------------------------------------------------- */

function wpeg_rest_get_events() {
	$posts  = get_posts(
		array(
			'post_type'      => 'wpeg_event',
			'post_status'    => array( 'publish', 'draft', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);
	$counts = wpeg_all_event_counts();
	$failed = wpeg_log_failed_scan_counts();
	$out    = array();
	foreach ( $posts as $p ) {
		$row                 = wpeg_event_data(
			$p,
			isset( $counts[ $p->ID ] ) ? $counts[ $p->ID ] : array(
				'total'   => 0,
				'checked' => 0,
			)
		);
		$row['failed_scans'] = $failed[ $p->ID ] ?? 0;
		$out[]               = $row;
	}
	return rest_ensure_response( $out );
}

function wpeg_rest_save_event( WP_REST_Request $request ) {
	$id = absint( $request->get_param( 'id' ) );
	if ( $id && ! wpeg_get_event_post( $id ) ) {
		return new WP_Error( 'wpeg_no_event', __( 'The event you are trying to edit was not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}

	$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
	if ( '' === $title ) {
		return new WP_Error( 'wpeg_invalid', __( 'Event name is required.', 'kapiyo' ), array( 'status' => 400 ) );
	}

	$date = (string) $request->get_param( 'date' );
	$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '';
	$time = (string) $request->get_param( 'time' );
	$time = preg_match( '/^\d{2}:\d{2}$/', $time ) ? $time : '';

	$post_id = wp_insert_post(
		array_filter(
			array(
				'ID'          => $id,
				'post_title'  => $title,
				'post_type'   => 'wpeg_event',
				'post_status' => 'publish',
			)
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return new WP_Error( 'wpeg_save', __( 'The event could not be saved.', 'kapiyo' ), array( 'status' => 500 ) );
	}

	$enum = function ( $value, $allowed, $fallback ) {
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	};

	update_post_meta( $post_id, '_wpeg_event_date', $date );
	update_post_meta( $post_id, '_wpeg_event_time', $time );
	update_post_meta( $post_id, '_wpeg_event_location', sanitize_text_field( (string) $request->get_param( 'location' ) ) );
	update_post_meta( $post_id, '_wpeg_event_signature', sanitize_text_field( (string) $request->get_param( 'signature' ) ) );
	update_post_meta( $post_id, '_wpeg_event_signer', sanitize_text_field( (string) $request->get_param( 'signer' ) ) );
	update_post_meta( $post_id, '_wpeg_badge_label', mb_substr( sanitize_text_field( (string) $request->get_param( 'badge_label' ) ), 0, 30 ) );
	update_post_meta( $post_id, '_wpeg_capacity', absint( $request->get_param( 'capacity' ) ) );
	update_post_meta( $post_id, '_wpeg_event_status', $enum( $request->get_param( 'status' ), array( 'active', 'inactive' ), 'active' ) );
	update_post_meta( $post_id, '_wpeg_reg_status', $enum( $request->get_param( 'reg_status' ), array( 'open', 'closed' ), 'open' ) );
	update_post_meta( $post_id, '_wpeg_generate_cert', $enum( $request->get_param( 'generate_cert' ), array( 'yes', 'no' ), 'yes' ) );
	update_post_meta( $post_id, '_wpeg_generate_qr', $enum( $request->get_param( 'generate_qr' ), array( 'yes', 'no' ), 'yes' ) );
	update_post_meta( $post_id, '_wpeg_ticket_mail', $enum( $request->get_param( 'ticket_mail' ), array( 'yes', 'no' ), 'yes' ) );

	/**
	 * Fires after an event is saved from the admin app. Add-ons save their own fields here.
	 *
	 * @param int             $post_id Event ID.
	 * @param WP_REST_Request $request Request.
	 */
	do_action( 'wpeg_event_saved', $post_id, $request );

	wpeg_log(
		$id ? 'event_update' : 'event_create',
		array(
			'event_id' => $post_id,
			'source'   => 'panel',
			'message'  => $title,
		)
	);
	return rest_ensure_response( wpeg_event_data( get_post( $post_id ) ) );
}

function wpeg_rest_delete_event( WP_REST_Request $request ) {
	$id = absint( $request['id'] );
	if ( ! wpeg_get_event_post( $id ) ) {
		return new WP_Error( 'wpeg_no_event', __( 'Event not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}

	$trashed_attendees = 0;
	if ( rest_sanitize_boolean( $request->get_param( 'with_attendees' ) ) ) {
		$ids = get_posts(
			array(
				'post_type'      => 'wpeg_attendee',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_wpeg_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $aid ) {
			if ( wp_trash_post( $aid ) ) {
				++$trashed_attendees;
			}
		}
	}

	// Generated pages go to the trash too.
	foreach ( array( 'register', 'scan' ) as $type ) {
		$pid = (int) get_post_meta( $id, '_wpeg_page_' . $type, true );
		if ( $pid && 'page' === get_post_type( $pid ) ) {
			wp_trash_post( $pid );
		}
	}

	$message = get_the_title( $id );
	if ( $trashed_attendees ) {
		/* translators: %d: number of attendees */
		$message .= ' ' . sprintf( _n( '(with %d attendee)', '(with %d attendees)', $trashed_attendees, 'kapiyo' ), $trashed_attendees );
	}
	wpeg_log(
		'event_delete',
		array(
			'event_id' => $id,
			'source'   => 'panel',
			'message'  => $message,
		)
	);
	wp_trash_post( $id );
	return rest_ensure_response(
		array(
			'status'    => 'success',
			'attendees' => $trashed_attendees,
		)
	);
}

function wpeg_rest_generate_page( WP_REST_Request $request ) {
	$event_id = absint( $request['id'] );
	$type     = $request->get_param( 'type' );
	if ( ! wpeg_get_event_post( $event_id ) || ! in_array( $type, array( 'register', 'scan' ), true ) ) {
		return new WP_Error( 'wpeg_invalid', __( 'Invalid parameter.', 'kapiyo' ), array( 'status' => 400 ) );
	}
	$existing = (int) get_post_meta( $event_id, '_wpeg_page_' . $type, true );
	$created  = ! ( $existing && 'publish' === get_post_status( $existing ) );
	$page_id  = wpeg_ensure_event_page( $event_id, $type );
	if ( is_wp_error( $page_id ) ) {
		return $page_id;
	}
	return rest_ensure_response(
		array(
			'url'     => get_permalink( $page_id ),
			'edit'    => get_edit_post_link( $page_id, 'raw' ),
			'created' => $created,
		)
	);
}

/**
 * Returns the event's registration or door check-in page, creating it if needed.
 *
 * @return int|WP_Error Page ID.
 */
function wpeg_ensure_event_page( $event_id, $type ) {
	$event = wpeg_get_event_post( $event_id );
	if ( ! $event || ! in_array( $type, array( 'register', 'scan' ), true ) ) {
		return new WP_Error( 'wpeg_invalid', __( 'Invalid parameter.', 'kapiyo' ), array( 'status' => 400 ) );
	}
	$meta_key = '_wpeg_page_' . $type;
	$existing = (int) get_post_meta( $event_id, $meta_key, true );
	if ( $existing && 'publish' === get_post_status( $existing ) ) {
		return $existing;
	}

	$page_id = wp_insert_post(
		array(
			/* translators: 1: event title. Page titles for the generated pages. */
			'post_title'   => sprintf( 'register' === $type ? __( '%s – Registration', 'kapiyo' ) : __( '%s – Door Check-in', 'kapiyo' ), $event->post_title ),
			'post_content' => 'register' === $type
				? '<!-- wp:shortcode -->[kapiyo_registration_form event_id="' . $event_id . '"]<!-- /wp:shortcode -->'
				: '<!-- wp:shortcode -->[kapiyo_door_scanner event_id="' . $event_id . '"]<!-- /wp:shortcode -->',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		),
		true
	);
	if ( is_wp_error( $page_id ) ) {
		return new WP_Error( 'wpeg_save', __( 'The page could not be created.', 'kapiyo' ), array( 'status' => 500 ) );
	}
	update_post_meta( $event_id, $meta_key, $page_id );
	wpeg_log(
		'page_create',
		array(
			'event_id' => $event_id,
			'source'   => 'panel',
			'message'  => 'register' === $type ? __( 'Registration page', 'kapiyo' ) : __( 'Door check-in page', 'kapiyo' ),
		)
	);
	return (int) $page_id;
}

/* ---------------------------------------------------------------------
 * Admin: attendees
 * ------------------------------------------------------------------- */

function wpeg_rest_get_attendees( WP_REST_Request $request ) {
	$args     = array(
		'post_type'      => 'wpeg_attendee',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'orderby'        => 'ID',
		'order'          => 'DESC',
	);
	$event_id = absint( $request->get_param( 'event_id' ) );
	if ( $event_id ) {
		$args['meta_key']   = '_wpeg_event_id'; // phpcs:ignore WordPress.DB.SlowDBQuery
		$args['meta_value'] = $event_id; // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	$titles = array();
	$out    = array();
	foreach ( get_posts( $args ) as $p ) {
		$row                        = wpeg_attendee_data( $p, $titles );
		$titles[ $row['event_id'] ] = $row['event_name'];
		$out[]                      = $row;
	}
	return rest_ensure_response( $out );
}

function wpeg_rest_save_attendee( WP_REST_Request $request ) {
	$id = absint( $request->get_param( 'id' ) );
	if ( $id && ! wpeg_get_attendee_post( $id ) ) {
		return new WP_Error( 'wpeg_no_attendee', __( 'Attendee not found.', 'kapiyo' ), array( 'status' => 404 ) );
	}

	$event_id = absint( $request->get_param( 'event_id' ) );
	$name     = sanitize_text_field( (string) $request->get_param( 'name' ) );
	$email    = strtolower( sanitize_email( (string) $request->get_param( 'email' ) ) );
	$status   = 'checked_in' === $request->get_param( 'status' ) ? 'checked_in' : 'registered';

	if ( '' === $name || ! wpeg_get_event_post( $event_id ) || ! is_email( $email ) ) {
		return new WP_Error( 'wpeg_invalid', __( 'Name, a valid email address and an event are required.', 'kapiyo' ), array( 'status' => 400 ) );
	}
	if ( wpeg_email_registered( $email, $event_id, $id ) ) {
		return new WP_Error( 'wpeg_exists', __( 'This email is already registered for this event.', 'kapiyo' ), array( 'status' => 409 ) );
	}

	$post_id = wp_insert_post(
		array_filter(
			array(
				'ID'          => $id,
				'post_title'  => $name,
				'post_type'   => 'wpeg_attendee',
				'post_status' => 'publish',
			)
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return new WP_Error( 'wpeg_save', __( 'The attendee could not be saved.', 'kapiyo' ), array( 'status' => 500 ) );
	}

	update_post_meta( $post_id, '_wpeg_event_id', $event_id );
	update_post_meta( $post_id, '_wpeg_email', $email );
	update_post_meta( $post_id, '_wpeg_organization', sanitize_text_field( (string) $request->get_param( 'organization' ) ) );
	update_post_meta( $post_id, '_wpeg_job_title', sanitize_text_field( (string) $request->get_param( 'job_title' ) ) );
	$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
	$clean = wpeg_clean_phone( $phone );
	update_post_meta( $post_id, '_wpeg_phone', '' === $clean ? $phone : $clean );
	if ( ! get_post_meta( $post_id, '_wpeg_code', true ) ) {
		update_post_meta( $post_id, '_wpeg_code', wpeg_generate_code() );
	}
	if ( ! $id ) {
		update_post_meta( $post_id, '_wpeg_source', 'panel' );
		update_post_meta( $post_id, '_wpeg_status', 'registered' );
	}

	/**
	 * Fires after an attendee is saved from the admin app. Add-ons save their own fields here.
	 *
	 * @param int             $post_id Attendee ID.
	 * @param WP_REST_Request $request Request.
	 */
	do_action( 'wpeg_attendee_saved', $post_id, $request );

	wpeg_log(
		$id ? 'attendee_update' : 'attendee_create',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $post_id,
			'source'      => 'panel',
			'message'     => $name,
		)
	);

	// Status changes always go through the check-in function, so the certificate email is triggered too.
	$current = get_post_meta( $post_id, '_wpeg_status', true ) === 'checked_in' ? 'checked_in' : 'registered';
	if ( 'checked_in' === $status && 'checked_in' !== $current ) {
		wpeg_check_in( $post_id, 'panel' );
		wpeg_log(
			'checkin',
			array(
				'event_id'    => $event_id,
				'attendee_id' => $post_id,
				'source'      => 'panel',
			)
		);
	} elseif ( 'registered' === $status && 'checked_in' === $current ) {
		$was = get_post_meta( $post_id, '_wpeg_checkin_time', true );
		wpeg_undo_check_in( $post_id );
		wpeg_log(
			'undo',
			array(
				'event_id'    => $event_id,
				'attendee_id' => $post_id,
				'result'      => 'warning',
				'source'      => 'panel',
				/* translators: %s: removed check-in time */
				'message'     => $was ? sprintf( __( 'Removed check-in time: %s', 'kapiyo' ), $was ) : '',
			)
		);
	}

	if ( ! $id && rest_sanitize_boolean( $request->get_param( 'notify' ) ) ) {
		wpeg_send_registration_mail( $post_id );
	}

	return rest_ensure_response( wpeg_attendee_data( get_post( $post_id ) ) );
}

function wpeg_rest_bulk_attendees( WP_REST_Request $request ) {
	$action = (string) $request->get_param( 'action' );
	$ids    = array_filter( array_map( 'absint', (array) $request->get_param( 'ids' ) ) );
	if ( ! $ids || ! in_array( $action, array( 'checkin', 'undo', 'delete', 'resend_reg', 'resend_cert' ), true ) ) {
		return new WP_Error( 'wpeg_invalid', __( 'Invalid action.', 'kapiyo' ), array( 'status' => 400 ) );
	}

	// Sending many emails in one request would time out; queue them instead.
	if ( in_array( $action, array( 'resend_reg', 'resend_cert' ), true ) && count( $ids ) > 10 ) {
		$valid = array_filter( $ids, 'wpeg_get_attendee_post' );
		wpeg_queue_mail( 'resend_cert' === $action ? 'cert' : 'reg', $valid );
		wpeg_log(
			'mail_queue',
			array(
				'source'  => 'panel',
				'message' => 'resend_cert' === $action
					/* translators: %d: number of people */
					? sprintf( _n( 'Certificate email to %d person', 'Certificate emails to %d people', count( $valid ), 'kapiyo' ), count( $valid ) )
					/* translators: %d: number of people */
					: sprintf( _n( 'Registration email to %d person', 'Registration emails to %d people', count( $valid ), 'kapiyo' ), count( $valid ) ),
			)
		);
		return rest_ensure_response(
			array(
				'done'    => count( $valid ),
				'skipped' => count( $ids ) - count( $valid ),
				'queued'  => true,
			)
		);
	}

	$done    = 0;
	$skipped = 0;
	foreach ( $ids as $id ) {
		if ( ! wpeg_get_attendee_post( $id ) ) {
			++$skipped;
			continue;
		}
		$ev = (int) get_post_meta( $id, '_wpeg_event_id', true );
		switch ( $action ) {
			case 'checkin':
				if ( 'ok' === wpeg_check_in( $id, 'panel' ) ) {
					++$done;
					wpeg_log(
						'checkin',
						array(
							'event_id'    => $ev,
							'attendee_id' => $id,
							'source'      => 'panel',
							'message'     => __( 'Bulk action', 'kapiyo' ),
						)
					);
				} else {
					++$skipped;
				}
				break;
			case 'undo':
				$was = get_post_meta( $id, '_wpeg_checkin_time', true );
				wpeg_undo_check_in( $id );
				++$done;
				if ( $was ) {
					wpeg_log(
						'undo',
						array(
							'event_id'    => $ev,
							'attendee_id' => $id,
							'result'      => 'warning',
							'source'      => 'panel',
							/* translators: %s: removed check-in time */
							'message'     => __( 'Bulk action', 'kapiyo' ) . '. ' . sprintf( __( 'Removed check-in time: %s', 'kapiyo' ), $was ),
						)
					);
				}
				break;
			case 'delete':
				$name = get_the_title( $id );
				if ( wp_trash_post( $id ) ) {
					++$done;
					wpeg_log(
						'attendee_delete',
						array(
							'event_id'    => $ev,
							'attendee_id' => $id,
							'result'      => 'warning',
							'source'      => 'panel',
							'message'     => $name,
						)
					);
				} else {
					++$skipped;
				}
				break;
			case 'resend_reg':
				if ( wpeg_send_registration_mail( $id ) ) {
					++$done;
				} else {
					++$skipped;
				}
				break;
			case 'resend_cert':
				if ( wpeg_send_certificate_mail( $id, true ) ) {
					++$done;
				} else {
					++$skipped;
				}
				break;
		}
	}
	return rest_ensure_response(
		array(
			'done'    => $done,
			'skipped' => $skipped,
		)
	);
}
