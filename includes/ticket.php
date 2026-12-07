<?php
/**
 * Entry tickets: a personal page with the attendee's QR code, and the ticket email.
 *
 * The ticket URL contains its own secret token, separate from the door code, so the
 * door code is never exposed in a link that might be forwarded.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_post_wpeg_ticket', 'wpeg_handle_ticket' );
add_action( 'admin_post_nopriv_wpeg_ticket', 'wpeg_handle_ticket' );

function wpeg_ticket_token( $attendee_id ) {
	$t = (string) get_post_meta( $attendee_id, '_wpeg_ticket_token', true );
	if ( strlen( $t ) < 32 ) {
		$t = wp_generate_password( 32, false, false );
		update_post_meta( $attendee_id, '_wpeg_ticket_token', $t );
	}
	return $t;
}

function wpeg_ticket_url( $attendee_id ) {
	return add_query_arg(
		array(
			'action' => 'wpeg_ticket',
			't'      => wpeg_ticket_token( $attendee_id ),
		),
		admin_url( 'admin-post.php' )
	);
}

function wpeg_find_attendee_by_ticket_token( $token ) {
	$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
	if ( strlen( $token ) < 32 ) {
		return null;
	}
	$posts = get_posts(
		array(
			'post_type'      => 'wpeg_attendee',
			'post_status'    => 'publish',
			'meta_key'       => '_wpeg_ticket_token', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery
			'posts_per_page' => 1,
			'no_found_rows'  => true,
		)
	);
	return $posts ? $posts[0] : null;
}

/** QR shown on screen and on the ticket page (PNG data URI; SVG without GD). */
function wpeg_ticket_qr( $code ) {
	return WPEG_QR::data_uri(
		$code,
		array(
			'scale'  => 10,
			'margin' => 3,
		)
	);
}

/** Ticket page: full screen on a phone, with the QR to scan at the door. */
function wpeg_handle_ticket() {
	$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential.
	$post  = wpeg_find_attendee_by_ticket_token( $token );

	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );
	header( 'Referrer-Policy: no-referrer' );
	if ( ! $post ) {
		status_header( 404 );
	}
	echo wpeg_render_ticket_page( $post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	exit;
}

/** Ticket page HTML. "Not found" when $post is null. */
function wpeg_render_ticket_page( $post ) {
	$d       = wpeg_default_settings();
	$primary = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	$accent  = wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] );
	$org     = (string) wpeg_settings( 'org_name' );

	$event_id = $post ? (int) get_post_meta( $post->ID, '_wpeg_event_id', true ) : 0;
	$code     = $post ? (string) get_post_meta( $post->ID, '_wpeg_code', true ) : '';
	$checked  = $post && 'checked_in' === get_post_meta( $post->ID, '_wpeg_status', true );
	$date     = $event_id ? wpeg_format_date( get_post_meta( $event_id, '_wpeg_event_date', true ) ) : '';
	$time     = $event_id ? (string) get_post_meta( $event_id, '_wpeg_event_time', true ) : '';
	$place    = $event_id ? (string) get_post_meta( $event_id, '_wpeg_event_location', true ) : '';
	/* translators: %s: event title */
	$title = $post ? sprintf( __( 'My entry ticket – %s', 'kapiyo' ), get_the_title( $event_id ) ) : __( 'Ticket not found', 'kapiyo' );
	ob_start();
	?>
<!DOCTYPE html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex">
<meta name="theme-color" content="<?php echo esc_attr( $primary ); ?>">
<title><?php echo esc_html( $title ); ?></title>
<?php ob_start(); ?>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;display:grid;place-items:center;background:<?php echo esc_html( $primary ); ?>;font:16px/1.5 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#1B2232;padding:20px 16px calc(20px + env(safe-area-inset-bottom))}
.t{background:#fff;width:100%;max-width:380px;border-radius:16px;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,.25)}
.t__head{padding:22px 24px 18px;border-bottom:2px dashed #DDE1E8;position:relative}
.t__head:before,.t__head:after{content:"";position:absolute;bottom:-11px;width:20px;height:20px;border-radius:50%;background:<?php echo esc_html( $primary ); ?>}
.t__head:before{left:-10px}.t__head:after{right:-10px}
.org{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#5B6478}
h1{font:400 22px/1.25 Georgia,"Times New Roman",serif;color:<?php echo esc_html( $primary ); ?>;margin:6px 0 10px}
.meta{margin:0;font-size:14px;color:#2B3345}
.t__body{padding:22px 24px 24px;text-align:center}
.name{font-size:19px;font-weight:700;margin:0}
.qr{display:block;width:100%;max-width:260px;margin:16px auto 10px;image-rendering:pixelated;aspect-ratio:1}
.code{font:600 18px/1 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:.08em;margin:0}
.hint{margin:16px 0 0;font-size:14px;color:#5B6478}
.ok{display:inline-block;margin-top:14px;background:#E7F6EC;color:#14532D;border-radius:999px;padding:6px 14px;font-size:14px;font-weight:600}
.bar{height:6px;background:<?php echo esc_html( $accent ); ?>}
.empty{padding:28px 24px}.empty p{margin:0;color:#5B6478}
<?php wpeg_print_doc_style( ob_get_clean() ); ?>
</head><body>
<main class="t">
<div class="bar"></div>
	<?php if ( $post ) : ?>
	<div class="t__head">
		<div class="org"><?php echo esc_html( $org ); ?></div>
		<h1><?php echo esc_html( get_the_title( $event_id ) ); ?></h1>
		<?php if ( $date || $place ) : ?>
			<p class="meta"><?php echo esc_html( trim( $date . ( $time ? ', ' . $time : '' ) . ( $place ? ' · ' . $place : '' ), ' ·,' ) ); ?></p>
		<?php endif; ?>
	</div>
	<div class="t__body">
		<p class="name"><?php echo esc_html( $post->post_title ); ?></p>
		<img class="qr" src="<?php echo esc_attr( wpeg_ticket_qr( $code ) ); ?>" alt="<?php esc_attr_e( 'Entry QR code', 'kapiyo' ); ?>" width="260" height="260">
		<p class="code"><?php echo esc_html( $code ); ?></p>
		<?php if ( $checked ) : ?>
			<span class="ok"><?php esc_html_e( 'You have checked in', 'kapiyo' ); ?></span>
		<?php else : ?>
			<p class="hint"><?php esc_html_e( 'Show this code to the staff at the entrance. If it does not scan, turn up your screen brightness.', 'kapiyo' ); ?></p>
		<?php endif; ?>
	</div>
	<?php else : ?>
	<div class="empty">
		<div class="org"><?php echo esc_html( $org ); ?></div>
		<h1><?php esc_html_e( 'Ticket not found', 'kapiyo' ); ?></h1>
		<p><?php esc_html_e( 'Make sure the link is complete. If the problem continues, give your name at the registration desk.', 'kapiyo' ); ?></p>
	</div>
	<?php endif; ?>
</main>
</body></html>
	<?php
	return ob_get_clean();
}

/**
 * Entry ticket email: the code and the ticket link.
 *
 * @param int    $attendee_id Attendee.
 * @param string $reason      'new' (new registration) or 'resend' (another attempt with the same email).
 */
function wpeg_send_ticket_mail( $attendee_id, $reason = 'new' ) {
	$post = wpeg_get_attendee_post( $attendee_id );
	if ( ! $post ) {
		return false;
	}
	$email    = get_post_meta( $attendee_id, '_wpeg_email', true );
	$event_id = (int) get_post_meta( $attendee_id, '_wpeg_event_id', true );
	if ( ! is_email( $email ) || ! $event_id ) {
		return false;
	}
	$code = (string) get_post_meta( $attendee_id, '_wpeg_code', true );

	$intro = 'resend' === $reason
		? __( 'You are already registered for this event with this email address. Your entry ticket is below.', 'kapiyo' )
		: __( 'Your registration for the event has been received. Your entry ticket is below.', 'kapiyo' );
	$body  = '<p style="margin:0 0 12px;">' . esc_html( $intro ) . '</p>'
		. '<p style="margin:0 0 12px;color:#5B6478;">' . esc_html__( 'At the entrance, open the ticket and show the QR code to the staff. If the QR does not scan, staff can type the code below.', 'kapiyo' ) . '</p>'
		. '<p style="margin:0 0 16px;font-family:Menlo,Consolas,monospace;font-size:20px;font-weight:700;letter-spacing:2px;">' . esc_html( $code ) . '</p>';

	$html = wpeg_mail_layout(
		$event_id,
		wpeg_mail_greeting( $post->post_title ),
		$body,
		array(
			'label' => __( 'Open my entry ticket', 'kapiyo' ),
			'url'   => wpeg_ticket_url( $attendee_id ),
		)
	);
	$html = apply_filters( 'wpeg_ticket_mail_html', $html, $attendee_id, $reason );

	/* translators: %s: event title */
	$subject = sprintf( __( '%s – Your entry ticket', 'kapiyo' ), get_the_title( $event_id ) );
	$sent    = wpeg_send_mail( $email, $subject, $html );
	wpeg_log(
		'mail_ticket',
		array(
			'event_id'    => $event_id,
			'attendee_id' => $attendee_id,
			'result'      => $sent ? 'ok' : 'error',
			'source'      => 'system',
			'message'     => ( 'resend' === $reason ? __( 'Resent.', 'kapiyo' ) . ' ' : '' ) . ( $sent ? __( 'Sent.', 'kapiyo' ) : __( 'Not sent (wp_mail failed).', 'kapiyo' ) ),
		)
	);
	return $sent;
}
