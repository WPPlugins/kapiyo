<?php
/**
 * Emails. The sender name and address are changed for this plugin's emails only.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** All plugin emails go through here. The filters are removed right after sending. */
function wpeg_send_mail( $to, $subject, $html ) {
	$from_name  = wpeg_from_name();
	$from_email = sanitize_email( (string) wpeg_settings( 'from_email' ) );

	$name_cb  = function () use ( $from_name ) {
		return $from_name;
	};
	$email_cb = function () use ( $from_email ) {
		return $from_email;
	};

	if ( '' !== $from_name ) {
		add_filter( 'wp_mail_from_name', $name_cb, 99 );
	}
	if ( is_email( $from_email ) ) {
		add_filter( 'wp_mail_from', $email_cb, 99 );
	}

	$sent = wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );

	remove_filter( 'wp_mail_from_name', $name_cb, 99 );
	remove_filter( 'wp_mail_from', $email_cb, 99 );
	return $sent;
}

/**
 * Table-based layout that works in email clients.
 *
 * @param int    $event_id Event.
 * @param string $greeting For example "Dear Jane Doe,".
 * @param string $body     Safe HTML (escaped by the caller).
 * @param array  $cta      array( 'label' => ..., 'url' => ... ) or empty.
 */
function wpeg_mail_layout( $event_id, $greeting, $body, $cta = array() ) {
	$d       = wpeg_default_settings();
	$primary = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	$accent  = wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] );
	$org     = (string) wpeg_settings( 'org_name' );
	$title   = get_the_title( $event_id );
	$date    = wpeg_format_date( get_post_meta( $event_id, '_wpeg_event_date', true ) );
	$time    = (string) get_post_meta( $event_id, '_wpeg_event_time', true );
	$place   = (string) get_post_meta( $event_id, '_wpeg_event_location', true );

	$rows   = '';
	$fields = array(
		__( 'Date', 'kapiyo' )  => $date,
		__( 'Time', 'kapiyo' )  => $time,
		__( 'Venue', 'kapiyo' ) => $place,
	);
	foreach ( $fields as $label => $value ) {
		if ( '' === $value ) {
			continue;
		}
		$rows .= '<tr><td style="padding:6px 16px 6px 0;color:#5B6478;font-size:14px;width:64px;vertical-align:top;">' . esc_html( $label ) . '</td><td style="padding:6px 0;color:#1B2232;font-size:14px;font-weight:600;">' . esc_html( $value ) . '</td></tr>';
	}
	$details = $rows ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0;border-top:1px solid #E3E7EE;border-bottom:1px solid #E3E7EE;width:100%;"><tr><td style="padding:12px 0;"><table role="presentation" cellpadding="0" cellspacing="0">' . $rows . '</table></td></tr></table>' : '';

	$button = '';
	if ( ! empty( $cta['url'] ) ) {
		$button = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 4px;"><tr><td style="background:' . esc_attr( $primary ) . ';border-radius:6px;"><a href="' . esc_url( $cta['url'] ) . '" style="display:inline-block;padding:13px 24px;color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;">' . esc_html( $cta['label'] ) . '</a></td></tr></table>';
	}

	/* translators: %s: event title */
	$footer = sprintf( __( 'You received this email because you registered for %s.', 'kapiyo' ), $title );

	return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
		. '<body style="margin:0;padding:0;background:#F2F4F7;">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F2F4F7;"><tr><td align="center" style="padding:32px 16px;">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:10px;overflow:hidden;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
		. '<tr><td style="height:6px;background:' . esc_attr( $accent ) . ';font-size:0;line-height:0;">&nbsp;</td></tr>'
		. '<tr><td style="padding:28px 32px 0;"><div style="font-size:13px;color:#5B6478;">' . esc_html( $org ) . '</div>'
		. '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:24px;line-height:1.25;color:' . esc_attr( $primary ) . ';margin-top:6px;">' . esc_html( $title ) . '</div></td></tr>'
		. '<tr><td style="padding:24px 32px 32px;color:#1B2232;font-size:15px;line-height:1.6;">'
		. '<p style="margin:0 0 12px;">' . esc_html( $greeting ) . '</p>' . $body . $details . $button
		. '</td></tr></table>'
		. '<div style="max-width:560px;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:12px;color:#8A92A3;padding:16px 8px;line-height:1.5;">' . esc_html( $footer ) . '</div>'
		. '</td></tr></table></body></html>';
}

/** Greeting line for emails. */
function wpeg_mail_greeting( $name ) {
	/* translators: %s: attendee name */
	return sprintf( __( 'Dear %s,', 'kapiyo' ), $name );
}

/** "Add to Google Calendar" link (empty without a date). */
function wpeg_calendar_link( $event_id ) {
	$date = get_post_meta( $event_id, '_wpeg_event_date', true );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
		return '';
	}
	$time = get_post_meta( $event_id, '_wpeg_event_time', true );
	if ( preg_match( '/^\d{2}:\d{2}$/', (string) $time ) ) {
		$start = str_replace( array( '-', ':' ), '', $date . 'T' . $time ) . '00';
		$end   = gmdate( 'Ymd\THis', strtotime( $date . ' ' . $time . ':00 +2 hours' ) );
		$dates = $start . '/' . $end;
	} else {
		$dates = str_replace( '-', '', $date ) . '/' . gmdate( 'Ymd', strtotime( $date . ' +1 day' ) );
	}
	return add_query_arg(
		array(
			'action'   => 'TEMPLATE',
			'text'     => rawurlencode( get_the_title( $event_id ) ),
			'dates'    => $dates,
			'location' => rawurlencode( (string) get_post_meta( $event_id, '_wpeg_event_location', true ) ),
			'ctz'      => rawurlencode( wp_timezone_string() ),
		),
		'https://calendar.google.com/calendar/render'
	);
}

/**
 * Registration confirmation. When the event uses QR check-in and "email the entry ticket" is on,
 * the confirmation is the ticket email instead.
 */
function wpeg_send_registration_mail( $attendee_id ) {
	$post = wpeg_get_attendee_post( $attendee_id );
	if ( ! $post ) {
		return false;
	}
	$email    = get_post_meta( $attendee_id, '_wpeg_email', true );
	$event_id = (int) get_post_meta( $attendee_id, '_wpeg_event_id', true );
	if ( ! is_email( $email ) || ! $event_id ) {
		return false;
	}

	/**
	 * Short-circuits the registration email, for example to send a different email for an add-on source.
	 *
	 * @param null|bool $sent        Return a boolean to skip the default email.
	 * @param int       $attendee_id Attendee ID.
	 */
	$pre = apply_filters( 'wpeg_pre_registration_mail', null, $attendee_id );
	if ( null !== $pre ) {
		return (bool) $pre;
	}

	if ( wpeg_yes( $event_id, '_wpeg_generate_qr' ) && wpeg_yes( $event_id, '_wpeg_ticket_mail' ) ) {
		return wpeg_send_ticket_mail( $attendee_id, 'new' );
	}

	$note = wpeg_yes( $event_id, '_wpeg_generate_qr' )
		? __( 'You will receive your name badge at the registration desk on the day of the event.', 'kapiyo' )
		: __( 'On the day of the event, just give your name at the registration desk.', 'kapiyo' );

	$body = '<p style="margin:0 0 12px;">' . esc_html__( 'Your registration for the event has been received.', 'kapiyo' ) . '</p>'
		. '<p style="margin:0;color:#5B6478;">' . esc_html( $note ) . '</p>';
	$cal  = wpeg_calendar_link( $event_id );

	$html = wpeg_mail_layout(
		$event_id,
		wpeg_mail_greeting( $post->post_title ),
		$body,
		$cal ? array(
			'label' => __( 'Add to my calendar', 'kapiyo' ),
			'url'   => $cal,
		) : array()
	);
	$html = apply_filters( 'wpeg_registration_mail_html', $html, $attendee_id );

	/* translators: %s: event title */
	$subject = sprintf( __( '%s – Your registration has been received', 'kapiyo' ), get_the_title( $event_id ) );
	$sent    = wpeg_send_mail( $email, $subject, $html );
	wpeg_log(
		'mail_reg',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $attendee_id,
			'result'      => $sent ? 'ok' : 'error',
			'source'      => 'system',
			'message'     => $sent ? __( 'Sent.', 'kapiyo' ) : __( 'Not sent (wp_mail failed).', 'kapiyo' ),
		)
	);
	return $sent;
}

/**
 * Certificate email. With $force = false it is not sent again if it was already sent.
 */
function wpeg_send_certificate_mail( $attendee_id, $force = false ) {
	$post = wpeg_get_attendee_post( $attendee_id );
	if ( ! $post || 'trash' === $post->post_status ) {
		return false;
	}
	if ( ! $force && get_post_meta( $attendee_id, '_wpeg_cert_sent', true ) ) {
		return false;
	}
	if ( get_post_meta( $attendee_id, '_wpeg_status', true ) !== 'checked_in' ) {
		return false;
	}
	$event_id = (int) get_post_meta( $attendee_id, '_wpeg_event_id', true );
	if ( ! $event_id || ! wpeg_yes( $event_id, '_wpeg_generate_cert' ) ) {
		return false;
	}
	$email = get_post_meta( $attendee_id, '_wpeg_email', true );
	if ( ! is_email( $email ) ) {
		return false;
	}

	$body = '<p style="margin:0 0 20px;">' . esc_html__( 'Your attendance has been recorded. You can view and download your certificate of attendance from the link below.', 'kapiyo' ) . '</p>';
	$html = wpeg_mail_layout(
		$event_id,
		wpeg_mail_greeting( $post->post_title ),
		$body,
		array(
			'label' => __( 'View my certificate', 'kapiyo' ),
			'url'   => wpeg_cert_url( $attendee_id ),
		)
	);
	$html = apply_filters( 'wpeg_certificate_mail_html', $html, $attendee_id );

	/* translators: %s: event title */
	$subject = sprintf( __( 'Your certificate of attendance – %s', 'kapiyo' ), get_the_title( $event_id ) );
	$sent    = wpeg_send_mail( $email, $subject, $html );
	wpeg_log(
		'mail_cert',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $attendee_id,
			'result'      => $sent ? 'ok' : 'error',
			'source'      => 'system',
			'message'     => $sent ? __( 'Sent.', 'kapiyo' ) : __( 'Not sent (wp_mail failed).', 'kapiyo' ),
		)
	);
	if ( $sent ) {
		update_post_meta( $attendee_id, '_wpeg_cert_sent', 1 );
	}
	return $sent;
}

/**
 * After a check-in the certificate email is sent in the background, so the door scan never
 * waits for SMTP. Turn it off with the 'wpeg_async_cert_mail' filter.
 */
add_action(
	'wpeg_attendee_checked_in',
	function ( $attendee_id ) {
		if ( apply_filters( 'wpeg_async_cert_mail', true ) ) {
			wp_schedule_single_event( time(), 'wpeg_cert_mail_event', array( (int) $attendee_id ) );
		} else {
			wpeg_send_certificate_mail( $attendee_id );
		}
	}
);
add_action( 'wpeg_cert_mail_event', 'wpeg_send_certificate_mail' );

/** Queue for bulk emails: sent with WP-Cron in batches of 20. */
function wpeg_queue_mail( $type, array $ids ) {
	$chunks = array_chunk( array_values( array_map( 'intval', $ids ) ), 20 );
	foreach ( $chunks as $i => $chunk ) {
		wp_schedule_single_event( time() + $i * 30, 'wpeg_mail_batch_event', array( $type, $chunk ) );
	}
	return count( $ids );
}

add_action(
	'wpeg_mail_batch_event',
	function ( $type, $ids ) {
		foreach ( (array) $ids as $id ) {
			if ( 'cert' === $type ) {
				wpeg_send_certificate_mail( $id, true );
			} else {
				wpeg_send_registration_mail( $id );
			}
		}
	},
	10,
	2
);
