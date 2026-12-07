<?php
/**
 * Certificate, certificate verification page and name badges.
 *
 * Without Dompdf, certificates and badges open as print-ready pages that can be saved
 * as PDF from the browser. With Dompdf available (for example from an add-on), they are
 * served as PDF files.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_post_wpeg_view_cert', 'wpeg_handle_certificate' );
add_action( 'admin_post_nopriv_wpeg_view_cert', 'wpeg_handle_certificate' );
add_action( 'admin_post_wpeg_verify_cert', 'wpeg_handle_verify' );
add_action( 'admin_post_nopriv_wpeg_verify_cert', 'wpeg_handle_verify' );
add_action( 'admin_post_wpeg_download_badge', 'wpeg_handle_badges' );

/** Is Dompdf available? Without it badges and certificates open as print pages. */
function wpeg_has_dompdf() {
	return class_exists( 'Dompdf\Dompdf' );
}

/**
 * Name badges open as a print preview first. With Dompdf, ?format=pdf downloads
 * the PDF file (one badge per A6 page); the preview links to it.
 */
function wpeg_badges_want_pdf() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only.
	return wpeg_has_dompdf() && isset( $_GET['format'] ) && 'pdf' === $_GET['format'];
}

/** ?format=print asks for the print page even when Dompdf is available. */
function wpeg_wants_print() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only.
	return ! wpeg_has_dompdf() || ( isset( $_GET['format'] ) && 'print' === $_GET['format'] );
}

/**
 * Download file name. On print pages it is used as the <title>, which the browser
 * uses as the file name for "Save as PDF".
 */
function wpeg_clean_filename( $text ) {
	$text = preg_replace( '~[\\\\/:*?"<>|#%{}\~&]+~u', ' ', wp_strip_all_tags( (string) $text ) );
	return trim( preg_replace( '/\s+/u', ' ', $text ), ' .-' );
}

/** ASCII file name for Dompdf downloads (non-ASCII characters can break Content-Disposition). */
function wpeg_ascii_filename( $title ) {
	$t = remove_accents( str_replace( array( 'ı', 'İ' ), array( 'i', 'I' ), $title ) );
	$t = preg_replace( '/[^A-Za-z0-9.]+/', '-', $t );
	return trim( $t, '-' ) . '.pdf';
}

function wpeg_badge_file_title( array $posts ) {
	$posts  = array_values( $posts );
	$events = array_unique(
		array_map(
			function ( $p ) {
				return (int) get_post_meta( $p->ID, '_wpeg_event_id', true );
			},
			$posts
		)
	);
	$event  = 1 === count( $events ) ? get_the_title( reset( $events ) ) : __( 'Several events', 'kapiyo' );

	if ( 1 === count( $posts ) ) {
		/* translators: 1: attendee name, 2: event title */
		$title = sprintf( __( 'Name badge - %1$s - %2$s', 'kapiyo' ), $posts[0]->post_title, $event );
	} else {
		/* translators: 1: event title, 2: number of people, 3: date and time */
		$title = sprintf( __( 'Name badges - %1$s - %2$d people - %3$s', 'kapiyo' ), $event, count( $posts ), current_time( 'Y-m-d H.i' ) );
	}
	return wpeg_clean_filename( $title );
}

function wpeg_cert_file_title( $post, $event_id ) {
	/* translators: 1: attendee name, 2: event title */
	return wpeg_clean_filename( sprintf( __( 'Certificate of attendance - %1$s - %2$s', 'kapiyo' ), $post->post_title, get_the_title( $event_id ) ) );
}

function wpeg_dompdf() {
	$options = new \Dompdf\Options();
	$options->set( 'isRemoteEnabled', false ); // No remote resources: no SSRF surface.
	$options->set( 'isHtml5ParserEnabled', true );
	$options->set( 'defaultFont', 'DejaVu Sans' );
	$options->set( 'chroot', (array) apply_filters( 'wpeg_dompdf_chroot', array( WPEG_DIR ) ) );
	return new \Dompdf\Dompdf( $options );
}

/** Finds the attendee from a certificate link. */
function wpeg_resolve_cert_request() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public link with a secret token.
	if ( ! empty( $_GET['t'] ) ) {
		return wpeg_find_attendee_by_cert_token( sanitize_text_field( wp_unslash( $_GET['t'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	return null;
}

function wpeg_handle_certificate() {
	$post = wpeg_resolve_cert_request();
	if ( ! $post ) {
		wp_die( esc_html__( 'Certificate not found. Make sure the link was copied completely.', 'kapiyo' ), esc_html__( 'Certificate', 'kapiyo' ), array( 'response' => 404 ) );
	}
	$event_id = (int) get_post_meta( $post->ID, '_wpeg_event_id', true );
	if ( ! wpeg_yes( $event_id, '_wpeg_generate_cert' ) ) {
		wp_die( esc_html__( 'This event does not issue certificates.', 'kapiyo' ), esc_html__( 'Certificate', 'kapiyo' ), array( 'response' => 403 ) );
	}
	if ( get_post_meta( $post->ID, '_wpeg_status', true ) !== 'checked_in' ) {
		wp_die( esc_html__( 'The certificate cannot be created because there is no attendance record.', 'kapiyo' ), esc_html__( 'Certificate', 'kapiyo' ), array( 'response' => 403 ) );
	}

	nocache_headers();
	if ( wpeg_wants_print() ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo wpeg_certificate_html( $post, $event_id, 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		exit;
	}

	$dompdf = wpeg_dompdf();
	$dompdf->loadHtml( wpeg_certificate_html( $post, $event_id ) );
	$dompdf->setPaper( 'A4', 'landscape' );
	$dompdf->render();
	nocache_headers();
	$dompdf->stream( wpeg_ascii_filename( wpeg_cert_file_title( $post, $event_id ) ), array( 'Attachment' => false ) );
	exit;
}

/** Short, human-readable certificate number derived from the secret token. */
function wpeg_cert_number( $attendee_id ) {
	$token = wpeg_cert_token( $attendee_id );
	return strtoupper( substr( $token, 0, 4 ) . '-' . substr( $token, 4, 4 ) );
}

/** Certificate date: the event date, or the check-in date if the event has none. */
function wpeg_cert_date( $post, $event_id ) {
	$date = wpeg_format_date( get_post_meta( $event_id, '_wpeg_event_date', true ), get_option( 'date_format' ) );
	if ( ! $date ) {
		$when = get_post_meta( $post->ID, '_wpeg_checkin_time', true );
		$date = $when ? mysql2date( get_option( 'date_format' ), $when ) : '';
	}
	return $date;
}

/** The print page script (see wpeg_print_page_script()) as a string, for documents built as strings. */
function wpeg_print_fit_script() {
	ob_start();
	wpeg_print_page_script();
	return (string) ob_get_clean();
}

function wpeg_certificate_html( $post, $event_id, $mode = 'pdf' ) {
	$print = 'print' === $mode;

	/**
	 * Short-circuits the certificate HTML, for example to use a designed template.
	 *
	 * @param string|null $html     Return a string to replace the default certificate.
	 * @param WP_Post     $post     Attendee.
	 * @param int         $event_id Event ID.
	 * @param bool        $print    Print page (true) or Dompdf (false).
	 */
	$pre = apply_filters( 'wpeg_pre_certificate_html', null, $post, $event_id, $print );
	if ( is_string( $pre ) ) {
		return $pre;
	}

	$d         = wpeg_default_settings();
	$primary   = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	$accent    = wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] );
	$org       = (string) wpeg_settings( 'org_name' );
	$event     = get_the_title( $event_id );
	$date      = wpeg_cert_date( $post, $event_id );
	$sig_title = get_post_meta( $event_id, '_wpeg_event_signature', true );
	$sig_title = $sig_title ? $sig_title : __( 'Organizing Committee Chair', 'kapiyo' );
	$signer    = (string) get_post_meta( $event_id, '_wpeg_event_signer', true );
	$doc_no    = wpeg_cert_number( $post->ID );
	$host      = wp_parse_url( home_url(), PHP_URL_HOST );

	// The translated sentence is escaped; only the bold tag around the event title is added as HTML.
	$sentence = $date
		/* translators: 1: event title (bold), 2: event date */
		? sprintf( esc_html__( 'attended %1$s on %2$s.', 'kapiyo' ), '<b>' . esc_html( $event ) . '</b>', esc_html( $date ) )
		/* translators: %s: event title (bold) */
		: sprintf( esc_html__( 'attended %s.', 'kapiyo' ), '<b>' . esc_html( $event ) . '</b>' );

	// The verification QR is independent of the door code; it is on the certificate even when the event does not use QR codes.
	$qr = $print
		? '<div class="qr">' . WPEG_QR::svg( wpeg_verify_url( $post->ID ), array( 'margin' => 1 ) ) . '</div>'
		: '<img class="qr" src="' . WPEG_QR::data_uri(
			wpeg_verify_url( $post->ID ),
			array(
				'margin' => 1,
				'scale'  => 6,
			)
		) . '">';

	$name      = $post->post_title;
	$name_size = mb_strlen( $name ) > 28 ? 34 : ( mb_strlen( $name ) > 20 ? 40 : 46 );
	$serif     = $print ? '"Iowan Old Style", "Palatino Linotype", Palatino, "Book Antiqua", Georgia, serif' : '"DejaVu Serif", serif';
	$sans      = $print ? '-apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif' : '"DejaVu Sans", sans-serif';

	ob_start();
	?>
<!DOCTYPE html><html <?php language_attributes(); ?>><head><meta charset="utf-8">
	<?php if ( $print ) : ?>
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title><?php echo esc_html( wpeg_cert_file_title( $post, $event_id ) ); ?></title>
	<?php endif; ?>
	<?php ob_start(); ?>
@page { margin: 0;<?php echo $print ? ' size: A4 landscape;' : ''; ?> }
body { margin: 0; font-family: <?php echo $sans; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant. ?>; color: #1B2232; background: #FBFAF6; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.frame { position: absolute; top: 14mm; left: 14mm; right: 14mm; bottom: 14mm; border: 1.2pt solid <?php echo esc_html( $primary ); ?>; }
.inner { position: absolute; top: 2.5mm; left: 2.5mm; right: 2.5mm; bottom: 2.5mm; border: 0.5pt solid <?php echo esc_html( $accent ); ?>; }
.org { position: absolute; top: 20mm; left: 0; right: 0; text-align: center; font-size: 10pt; letter-spacing: 2pt; color: #5B6478; }
.title { position: absolute; top: 30mm; left: 0; right: 0; text-align: center; font-family: <?php echo $serif; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant. ?>; font-size: 30pt; color: <?php echo esc_html( $primary ); ?>; }
.rule { position: absolute; top: 50mm; left: 50%; margin-left: -12mm; width: 24mm; border-top: 1.5pt solid <?php echo esc_html( $accent ); ?>; }
.lead { position: absolute; top: 62mm; left: 0; right: 0; text-align: center; font-size: 11pt; color: #5B6478; }
.name { position: absolute; top: 72mm; left: 30mm; right: 30mm; text-align: center; font-family: <?php echo $serif; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant. ?>; font-size: <?php echo (int) $name_size; ?>pt; color: <?php echo esc_html( $primary ); ?>; line-height: 1.15; }
.text { position: absolute; top: 102mm; left: 45mm; right: 45mm; text-align: center; font-size: 13pt; line-height: 1.6; color: #2B3345; }
.sig { position: absolute; bottom: 30mm; left: 32mm; width: 70mm; text-align: center; }
.sig .line { border-top: 0.75pt solid #2B3345; margin-bottom: 2.5mm; }
.sig .who { font-size: 11pt; font-weight: bold; }
.sig .role { font-size: 9.5pt; color: #5B6478; margin-top: 1mm; }
.verify { position: absolute; bottom: 26mm; right: 30mm; width: 60mm; text-align: right; }
.verify .qr { display: inline-block; width: 22mm; height: 22mm; }
.verify .qr svg { width: 100%; height: 100%; display: block; }
.verify .meta { font-size: 7.5pt; color: #5B6478; margin-top: 1.5mm; line-height: 1.5; }
	<?php if ( $print ) : ?>
.page { position: relative; width: 297mm; height: 210mm; overflow: hidden; background: #FBFAF6; }
		<?php echo wpeg_print_toolbar_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant CSS. ?>
@media screen {
	body { background: #E9EBEF; }
	.stage { padding: 24px 24px 40px; }
	.page { margin: 0 auto; box-shadow: 0 2px 4px rgba(16,24,40,.06), 0 16px 40px rgba(16,24,40,.12); transform-origin: top left; }
}
@media print { .stage { padding: 0; } .page { transform: none !important; margin: 0 !important; } }
	<?php endif; ?>
	<?php wpeg_print_doc_style( ob_get_clean() ); ?>
</head><body>
	<?php if ( $print ) : ?>
		<?php echo wpeg_print_toolbar( __( 'Certificate of attendance', 'kapiyo' ), __( 'Save as PDF', 'kapiyo' ), __( 'In the dialog that opens, choose "Save as PDF" as the destination.', 'kapiyo' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
<div class="stage"><div class="page" data-fit>
	<?php endif; ?>
<div class="frame"><div class="inner"></div></div>
<div class="org"><?php echo esc_html( $org ); ?></div>
<div class="title"><?php esc_html_e( 'Certificate of Attendance', 'kapiyo' ); ?></div>
<div class="rule"></div>
<div class="lead"><?php esc_html_e( 'This is to certify that', 'kapiyo' ); ?></div>
<div class="name"><?php echo esc_html( $name ); ?></div>
<div class="text"><?php echo wp_kses( $sentence, array( 'b' => array() ) ); ?></div>
<div class="sig"><div class="line"></div>
	<?php if ( $signer ) : ?>
		<div class="who"><?php echo esc_html( $signer ); ?></div>
	<?php endif; ?>
<div class="role"><?php echo esc_html( $sig_title ); ?></div></div>
<div class="verify"><?php echo $qr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated QR. ?><div class="meta">
	<?php
	/* translators: %s: certificate number */
	echo esc_html( sprintf( __( 'Certificate no: %s', 'kapiyo' ), $doc_no ) );
	?>
<br>
	<?php
	/* translators: %s: site domain */
	echo esc_html( sprintf( __( 'Verify at: %s', 'kapiyo' ), $host ) );
	?>
</div></div>
	<?php if ( $print ) : ?>
</div></div>
		<?php wpeg_print_page_script(); ?>
	<?php endif; ?>
</body></html>
	<?php
	return ob_get_clean();
}

/** Toolbar on print pages (shown on screen only, never printed). */
function wpeg_print_toolbar( $title, $button, $hint, $extra = '' ) {
	return '<header class="wpeg-pt"><div class="wpeg-pt__in"><div class="wpeg-pt__text"><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $hint ) . '</span></div>'
		. $extra . '<button type="button" class="wpeg-pt__btn" data-wpeg-print>' . esc_html( $button ) . '</button></div></header>';
}

function wpeg_print_toolbar_css() {
	$d       = wpeg_default_settings();
	$primary = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	return '.wpeg-pt{position:sticky;top:0;z-index:10;background:#fff;border-bottom:1px solid #DDE1E8;font:14px/1.4 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#1B2232}'
		. '.wpeg-pt__in{display:flex;align-items:center;gap:16px;max-width:1100px;margin:0 auto;padding:12px 20px;flex-wrap:wrap}'
		. '.wpeg-pt__text{flex:1;min-width:200px;display:grid}.wpeg-pt__text strong{font-size:15px}.wpeg-pt__text span{color:#5B6478;font-size:13px}'
		. '.wpeg-pt__btn{appearance:none;border:0;border-radius:8px;background:' . $primary . ';color:#fff;font:600 15px/1 inherit;padding:12px 20px;cursor:pointer;font-family:inherit}'
		. '.wpeg-pt__btn:focus-visible{outline:3px solid #B8892B;outline-offset:2px}'
		. '.wpeg-pt__opts{display:flex;gap:6px;background:#F1F3F6;border-radius:8px;padding:4px}'
		. '.wpeg-pt__opts label{display:flex;align-items:center;gap:6px;padding:7px 12px;border-radius:6px;cursor:pointer;font-size:13px;color:#2B3345}'
		. '.wpeg-pt__opts input{margin:0;accent-color:' . $primary . '}'
		. '.wpeg-pt__opts label:has(input:checked){background:#fff;box-shadow:0 1px 2px rgba(16,24,40,.12)}'
		. '.wpeg-pt__btn--alt{display:inline-flex;align-items:center;background:#fff;color:' . $primary . ';box-shadow:inset 0 0 0 1px #C9CFDC;text-decoration:none}'
		. '.wpeg-pt__btn--alt:hover{background:#F1F3F6}'
		. '@media print{.wpeg-pt{display:none}}';
}

function wpeg_handle_verify() {
	$post  = wpeg_resolve_cert_request();
	$valid = $post && get_post_meta( $post->ID, '_wpeg_status', true ) === 'checked_in';

	$d       = wpeg_default_settings();
	$primary = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	$accent  = wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] );

	status_header( $valid ? 200 : 404 );
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex' );

	$rows = array();
	if ( $valid ) {
		$event_id = (int) get_post_meta( $post->ID, '_wpeg_event_id', true );
		$rows     = array(
			__( 'Attendee', 'kapiyo' )       => $post->post_title,
			__( 'Event', 'kapiyo' )          => get_the_title( $event_id ),
			__( 'Date', 'kapiyo' )           => wpeg_cert_date( $post, $event_id ),
			__( 'Certificate no', 'kapiyo' ) => wpeg_cert_number( $post->ID ),
		);
	}
	$heading = $valid ? __( 'Certificate verified', 'kapiyo' ) : __( 'Certificate not found', 'kapiyo' );
	?>
<!DOCTYPE html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?php echo esc_html( $heading . ' – ' . wpeg_settings( 'org_name' ) ); ?></title>
<?php ob_start(); ?>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#F2F4F7;font:16px/1.5 -apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#1B2232;padding:24px;box-sizing:border-box}
.card{background:#fff;max-width:440px;width:100%;border-radius:12px;overflow:hidden;box-shadow:0 1px 2px rgba(16,24,40,.06),0 8px 24px rgba(16,24,40,.06)}
.bar{height:6px;background:<?php echo esc_html( $valid ? $accent : '#B42318' ); ?>}
.in{padding:28px 28px 24px}
.org{font-size:13px;color:#5B6478}
h1{font:400 26px/1.25 Georgia,"Times New Roman",serif;color:<?php echo esc_html( $primary ); ?>;margin:6px 0 20px}
dl{margin:0;display:grid;grid-template-columns:auto 1fr;gap:10px 18px;border-top:1px solid #E3E7EE;padding-top:18px}
dt{color:#5B6478;font-size:14px}dd{margin:0;font-weight:600}
p{margin:0;color:#5B6478}
<?php wpeg_print_doc_style( ob_get_clean() ); ?>
</head><body><main class="card"><div class="bar"></div><div class="in">
<div class="org"><?php echo esc_html( wpeg_settings( 'org_name' ) ); ?></div>
	<?php if ( $valid ) : ?>
<h1><?php esc_html_e( 'This certificate is valid', 'kapiyo' ); ?></h1>
<dl>
		<?php foreach ( $rows as $k => $v ) : ?>
	<dt><?php echo esc_html( $k ); ?></dt><dd><?php echo esc_html( $v ); ?></dd>
		<?php endforeach; ?>
</dl>
	<?php else : ?>
<h1><?php esc_html_e( 'Certificate not found', 'kapiyo' ); ?></h1>
<p><?php esc_html_e( 'There is no valid certificate of attendance for this link. Make sure the link is complete, or contact the organizers who issued it.', 'kapiyo' ); ?></p>
	<?php endif; ?>
</div></main></body></html>
	<?php
	exit;
}

/* ---------------------------------------------------------------------
 * Name badges
 * ------------------------------------------------------------------- */

function wpeg_handle_badges() {
	if ( ! wpeg_can_manage() ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'kapiyo' ), esc_html__( 'Name badge', 'kapiyo' ), array( 'response' => 403 ) );
	}
	check_admin_referer( 'wpeg_badges' );

	$ids = array();
	if ( ! empty( $_REQUEST['ids'] ) ) {
		$ids = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_REQUEST['ids'] ) ) ) ) );
	} elseif ( ! empty( $_REQUEST['event'] ) ) {
		$ids = get_posts(
			array(
				'post_type'      => 'wpeg_attendee',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'meta_key'       => '_wpeg_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => absint( $_REQUEST['event'] ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	$posts = array_filter( array_map( 'wpeg_get_attendee_post', $ids ) );
	if ( ! $posts ) {
		wp_die( esc_html__( 'No attendees were selected for badge printing.', 'kapiyo' ), esc_html__( 'Name badge', 'kapiyo' ), array( 'response' => 400 ) );
	}

	wpeg_log(
		'badge_download',
		array(
			'event_id'    => ! empty( $_REQUEST['event'] ) ? absint( $_REQUEST['event'] ) : 0,
			'attendee_id' => 1 === count( $posts ) ? reset( $posts )->ID : 0,
			'source'      => 'panel',
			/* translators: %d: number of badges */
			'message'     => sprintf( _n( '%d badge', '%d badges', count( $posts ), 'kapiyo' ), count( $posts ) ),
		)
	);

	/**
	 * Fires before name badges are generated, for example to raise the time limit for long PDF jobs.
	 *
	 * @param WP_Post[] $posts Attendees.
	 */
	do_action( 'wpeg_before_badges', $posts );

	nocache_headers();
	if ( ! wpeg_badges_want_pdf() ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		echo wpeg_badges_html( $posts, 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		exit;
	}

	$dompdf = wpeg_dompdf();
	$dompdf->loadHtml( wpeg_badges_html( $posts ) );
	$dompdf->setPaper( array( 0, 0, 297.64, 420.94 ), 'portrait' ); // A6: 105 × 148.5 mm.
	$dompdf->render();
	nocache_headers();
	$dompdf->stream( wpeg_ascii_filename( wpeg_badge_file_title( $posts ) ), array( 'Attachment' => true ) );
	exit;
}

/**
 * Badge parts that add-ons can fill in for an event (images are URLs on print pages and
 * data URIs for Dompdf).
 */
function wpeg_badge_parts( $event_id, $print ) {
	$parts = array(
		'logos' => '', // Image across the white top strip (logo strip).
		'logo'  => '', // Event logo under the strip.
		'mark'  => '', // Faint background mark.
		'url'   => '', // Small text above the bottom band.
		'date'  => '', // Date line under the event logo/title.
	);
	/**
	 * Filters the optional parts of the name badge for an event.
	 *
	 * @param array $parts    Parts.
	 * @param int   $event_id Event ID.
	 * @param bool  $print    Print page (true) or Dompdf (false).
	 */
	return wp_parse_args( (array) apply_filters( 'wpeg_badge_parts', $parts, $event_id, $print ), $parts );
}

function wpeg_badges_html( array $posts, $mode = 'pdf' ) {
	$print   = 'print' === $mode;
	$d       = wpeg_default_settings();
	$primary = wpeg_hex( wpeg_settings( 'color_primary' ), $d['color_primary'] );
	$accent  = wpeg_hex( wpeg_settings( 'color_accent' ), $d['color_accent'] );
	$org     = (string) wpeg_settings( 'org_name' );
	$serif   = $print ? '"Iowan Old Style","Palatino Linotype",Palatino,"Book Antiqua",Georgia,serif' : '"DejaVu Serif",serif';
	$sans    = $print ? '-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif' : '"DejaVu Sans",sans-serif';
	$mono    = $print ? 'ui-monospace,Menlo,Consolas,monospace' : '"DejaVu Sans Mono",monospace';

	// Badge: A6 portrait (105 × 148.5 mm; fits A4 exactly 2 × 2). Same sizes in both modes.
	$lav  = '#C9CEE8';
	$css  = 'body{margin:0;font-family:' . $sans . ';color:#1B2232;-webkit-print-color-adjust:exact;print-color-adjust:exact}';
	$css .= '.badge{position:relative;width:105mm;height:148.5mm;overflow:hidden;background:' . $primary . ';color:#fff}';
	$css .= '.b-top{position:absolute;top:0;left:0;right:0;height:23mm;background:#fff;text-align:center}';
	$css .= '.b-top img{position:absolute;top:3mm;left:7mm;width:91mm;height:18mm;object-fit:contain}';
	$css .= '.b-org{position:absolute;top:9mm;left:8mm;right:8mm;font-size:9pt;font-weight:bold;letter-spacing:.6pt;color:' . $primary . '}';
	$css .= '.b-line{position:absolute;top:23mm;left:0;right:0;height:1.4mm;background:' . $accent . '}';
	$css .= '.b-mark{position:absolute;left:-14mm;top:5mm;width:132mm;height:132mm;opacity:.07}';
	$css .= '.b-logo{position:absolute;top:27mm;left:12mm;width:81mm;height:19mm;object-fit:contain;object-position:center}';
	$css .= '.b-ev{position:absolute;top:32mm;left:10mm;right:10mm;text-align:center;font-family:' . $serif . ';font-size:13pt;line-height:1.2;color:#fff}';
	$css .= '.b-date{position:absolute;top:47mm;left:8mm;right:8mm;text-align:center;font-size:8.5pt;font-weight:bold;letter-spacing:1.2pt;color:' . $accent . '}';
	$css .= '.b-ev .b-date-in{display:block;margin-top:1.4mm;font-family:' . $sans . ';font-size:8.5pt;font-weight:bold;letter-spacing:1.2pt;color:' . $accent . '}';
	$css .= '.b-who{position:absolute;top:55mm;left:8mm;right:8mm;height:23mm;overflow:hidden;text-align:center}';
	$css .= '.b-name{font-family:' . $serif . ';font-weight:bold;line-height:1.1;color:#fff}';
	$css .= '.b-title{margin-top:1.6mm;font-size:8pt;line-height:1.3;color:' . $lav . '}';
	$css .= '.b-org-name{margin-top:.6mm;font-size:8pt;line-height:1.3;color:' . $lav . ';opacity:.8}';
	$css .= '.b-qr{position:absolute;top:80mm;left:35.5mm;width:34mm;height:34mm;padding:1mm;box-sizing:border-box;background:#fff;border-radius:3mm}';
	$css .= '.b-qr svg,.b-qr img{display:block;width:100%;height:100%}';
	$css .= '.b-code{position:absolute;top:115.5mm;left:0;right:0;text-align:center;font-family:' . $mono . ';font-size:6.5pt;letter-spacing:.6pt;color:' . $lav . '}';
	$css .= '.b-noqr{position:absolute;top:96mm;left:12mm;right:12mm;text-align:center;font-size:8.5pt;line-height:1.4;color:' . $lav . '}';
	$css .= '.b-url{position:absolute;top:127.8mm;left:0;right:0;text-align:center;font-size:7pt;letter-spacing:.4pt;color:#fff;opacity:.75}';
	$css .= '.b-label{position:absolute;left:0;right:0;bottom:0;height:13mm;line-height:13mm;background:' . $accent . ';color:' . $primary . ';text-align:center;font-size:12pt;font-weight:bold;letter-spacing:3pt}';

	if ( $print ) {
		// A4: 2 × 2 badges per page with no margins; a thin cut line along the badge edges.
		$css .= '@page{size:A4;margin:0}';
		$css .= '@page card{size:105mm 148.5mm;margin:0}';
		$css .= '.sheet{display:grid;grid-template-columns:105mm 105mm;grid-auto-rows:148.5mm;width:210mm;height:297mm;break-after:page;overflow:hidden}';
		$css .= '.sheet:last-child{break-after:auto}';
		$css .= '.badge{outline:.2mm dashed rgba(128,128,140,.6);outline-offset:-.1mm}';
		// Card printer: one badge per page.
		$css .= '.is-card .sheet{display:contents}.is-card .badge{page:card;break-after:page;outline:0}.is-card .badge:last-child{break-after:auto}';
		$css .= wpeg_print_toolbar_css();
		$css .= '@media screen{body{background:#E9EBEF}.stage{padding:24px 16px 40px;display:grid;gap:24px;justify-content:safe center;overflow-x:auto}';
		$css .= '.sheet{background:#fff;box-shadow:0 2px 4px rgba(16,24,40,.06),0 16px 40px rgba(16,24,40,.12)}';
		$css .= '.is-card .stage{grid-template-columns:repeat(auto-fill,105mm);max-width:1100px;margin:0 auto}';
		$css .= '.is-card .badge{box-shadow:0 2px 4px rgba(16,24,40,.06),0 12px 28px rgba(16,24,40,.12)}}';
		$css .= '@media print{.stage{padding:0}}';
	} else {
		$css .= '@page{margin:0}.badge{page-break-after:always}.badge.last{page-break-after:auto}';
		// Dompdf rounds a box exactly as tall as the page onto a second page. The card is 0.5 mm
		// shorter; the label keeps its place, and the page shows the label colour in the gap.
		$css .= 'html,body{background:' . $accent . '}.badge{height:148mm}';
		// Dompdf does not centre text with line-height; padding places the label text in the middle of the strip.
		$css .= '.b-label{bottom:auto;top:135.5mm;height:auto;line-height:1;padding:4.4mm 0 4.6mm}';
	}

	$titles = array();
	$parts  = array();
	$cards  = array();
	foreach ( array_values( $posts ) as $post ) {
		$event_id = (int) get_post_meta( $post->ID, '_wpeg_event_id', true );
		if ( ! isset( $titles[ $event_id ] ) ) {
			$titles[ $event_id ] = $event_id ? get_the_title( $event_id ) : '';
			$parts[ $event_id ]  = wpeg_badge_parts( $event_id, $print );
		}
		$im    = $parts[ $event_id ];
		$label = get_post_meta( $event_id, '_wpeg_badge_label', true );
		$label = $label ? $label : __( 'ATTENDEE', 'kapiyo' );
		$name  = $post->post_title;
		$len   = mb_strlen( $name );
		$size  = $len > 26 ? 14 : ( $len > 18 ? 17 : 20 );
		$orgn  = (string) get_post_meta( $post->ID, '_wpeg_organization', true );
		$title = (string) get_post_meta( $post->ID, '_wpeg_job_title', true );
		$code  = (string) get_post_meta( $post->ID, '_wpeg_code', true );

		$h  = '<div class="b-top">' . ( $im['logos'] ? '<img src="' . esc_attr( $im['logos'] ) . '" alt="">' : '<div class="b-org">' . esc_html( wpeg_upper( $org ) ) . '</div>' ) . '</div>';
		$h .= '<div class="b-line"></div>';
		$h .= $im['mark'] ? '<img class="b-mark" src="' . esc_attr( $im['mark'] ) . '" alt="">' : '';
		if ( $im['logo'] ) {
			$h .= '<img class="b-logo" src="' . esc_attr( $im['logo'] ) . '" alt="">';
			$h .= $im['date'] ? '<div class="b-date">' . esc_html( $im['date'] ) . '</div>' : '';
		} else {
			$h .= '<div class="b-ev">' . esc_html( $titles[ $event_id ] ) . ( $im['date'] ? '<span class="b-date-in">' . esc_html( $im['date'] ) . '</span>' : '' ) . '</div>';
		}
		$h .= '<div class="b-who"><div class="b-name" style="font-size:' . (int) $size . 'pt">' . esc_html( $name ) . '</div>';
		$h .= $title ? '<div class="b-title">' . esc_html( $title ) . '</div>' : '';
		$h .= $orgn ? '<div class="b-org-name">' . esc_html( $orgn ) . '</div>' : '';
		$h .= '</div>';
		if ( $code && wpeg_yes( $event_id, '_wpeg_generate_qr' ) ) {
			$h .= $print
				? '<div class="b-qr">' . WPEG_QR::svg(
					$code,
					array(
						'margin' => 2,
						'dark'   => '#0B0829',
					)
				) . '</div>'
				: '<div class="b-qr"><img src="' . WPEG_QR::data_uri(
					$code,
					array(
						'margin' => 2,
						'scale'  => 8,
					)
				) . '"></div>';
			$h .= '<div class="b-code">' . esc_html( $code ) . '</div>';
		} else {
			$h .= '<div class="b-noqr">' . esc_html__( 'Give your name at the registration desk.', 'kapiyo' ) . '</div>';
		}
		$h      .= $im['url'] ? '<div class="b-url">' . esc_html( $im['url'] ) . '</div>' : '';
		$h      .= '<div class="b-label">' . esc_html( wpeg_upper( $label ) ) . '</div>';
		$cards[] = $h;
	}

	if ( ! $print ) {
		$html = '<!DOCTYPE html><html><head><meta charset="utf-8">' . wpeg_doc_style( $css ) . '</head><body>';
		$last = count( $cards ) - 1;
		foreach ( $cards as $i => $c ) {
			$html .= '<div class="badge' . ( $i === $last ? ' last' : '' ) . '">' . $c . '</div>';
		}
		return $html . '</body></html>';
	}

	$count = count( $cards );
	$opts  = '<div class="wpeg-pt__opts" role="radiogroup" aria-label="' . esc_attr__( 'Paper', 'kapiyo' ) . '">'
		. '<label><input type="radio" name="wpeg-layout" value="a4" checked> ' . esc_html__( 'A4, 4 badges per page (A6)', 'kapiyo' ) . '</label>'
		. '<label><input type="radio" name="wpeg-layout" value="card"> ' . esc_html__( 'Card printer', 'kapiyo' ) . '</label></div>';
	if ( wpeg_has_dompdf() ) {
		$opts .= '<a class="wpeg-pt__btn wpeg-pt__btn--alt" href="' . esc_url( add_query_arg( 'format', 'pdf' ) ) . '">' . esc_html__( 'Download PDF', 'kapiyo' ) . '</a>';
	}

	$html  = '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">';
	$html .= '<title>' . esc_html( wpeg_badge_file_title( $posts ) ) . '</title>' . wpeg_doc_style( $css ) . '</head><body>';
	$html .= wpeg_print_toolbar(
		/* translators: %d: number of badges */
		sprintf( _n( '%d name badge', '%d name badges', $count, 'kapiyo' ), $count ),
		__( 'Print', 'kapiyo' ),
		wpeg_has_dompdf()
			? __( 'Download PDF gives one badge per A6 page. To print on A4, use Print at 100% scale.', 'kapiyo' )
			: __( 'For a PDF file, choose "Save as PDF" in the print dialog. Scale must be 100%.', 'kapiyo' ),
		$opts
	);
	$html .= '<main class="stage">';
	foreach ( array_chunk( $cards, 4 ) as $sheet ) {
		$html .= '<section class="sheet">';
		foreach ( $sheet as $c ) {
			$html .= '<div class="badge">' . $c . '</div>';
		}
		$html .= '</section>';
	}
	$html .= '</main>' . wpeg_print_fit_script();
	return $html . '</body></html>';
}

/**
 * Image source for printable documents: a URL on print pages, embedded data for Dompdf.
 *
 * @return string '' when there is no usable image.
 */
function wpeg_image_src( $id, $print ) {
	if ( ! $id || ! wp_attachment_is_image( $id ) ) {
		return '';
	}
	if ( $print ) {
		return (string) wp_get_attachment_image_url( $id, 'full' );
	}
	$file = get_attached_file( $id );
	if ( ! $file || ! is_readable( $file ) || filesize( $file ) > 5 * MB_IN_BYTES ) {
		return '';
	}
	$type = wp_check_filetype( $file );
	return 'data:' . ( $type['type'] ? $type['type'] : 'image/png' ) . ';base64,' . base64_encode( file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}
