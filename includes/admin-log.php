<?php
/**
 * Admin: activity log page and CSV export.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'wpeg-events', __( 'Activity log', 'kapiyo' ), __( 'Activity log', 'kapiyo' ), WPEG_CAP_MANAGE, 'wpeg-log', 'wpeg_render_log_page' );
	},
	20
);

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( false !== strpos( (string) $hook, 'wpeg-log' ) ) {
			wp_enqueue_style( 'wpeg-admin', WPEG_URL . 'assets/css/admin.css', array(), WPEG_VERSION );
		}
	}
);

/** Reads the page filters from the request. */
function wpeg_log_filters_from_request() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
	return array(
		'event'  => isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0,
		'action' => isset( $_GET['log_action'] ) ? sanitize_key( wp_unslash( $_GET['log_action'] ) ) : '',
		'result' => isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '',
		'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
		'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
		'page'   => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
	);
	// phpcs:enable
}

/** Resolves the names in the log rows in one go (no N+1 queries). */
function wpeg_log_names( array $rows ) {
	$post_ids = array();
	$user_ids = array();
	foreach ( $rows as $r ) {
		$post_ids[] = (int) $r->event_id;
		$post_ids[] = (int) $r->attendee_id;
		$user_ids[] = (int) $r->user_id;
	}
	$post_ids = array_filter( array_unique( $post_ids ) );
	$user_ids = array_filter( array_unique( $user_ids ) );
	/* translators: %s: post title */
	$trashed = __( '%s (in trash)', 'kapiyo' );

	$posts = array();
	if ( $post_ids ) {
		$args = array(
			'post_type'      => array( 'wpeg_event', 'wpeg_attendee' ),
			'post__in'       => $post_ids,
			'posts_per_page' => -1,
		);
		foreach ( get_posts( $args + array( 'post_status' => 'any' ) ) as $p ) {
			$posts[ $p->ID ] = $p->post_title;
		}
		// Trashed posts are not included in 'any'.
		foreach ( get_posts( $args + array( 'post_status' => 'trash' ) ) as $p ) {
			$posts[ $p->ID ] = sprintf( $trashed, $p->post_title );
		}
	}
	$users = array();
	if ( $user_ids ) {
		foreach (
			get_users(
				array(
					'include' => $user_ids,
					'fields'  => array( 'ID', 'display_name' ),
				)
			) as $u
		) {
			$users[ (int) $u->ID ] = $u->display_name;
		}
	}
	return array( $posts, $users );
}

function wpeg_log_result_label( $result ) {
	$labels = array(
		'ok'      => __( 'Success', 'kapiyo' ),
		'warning' => __( 'Warning', 'kapiyo' ),
		'error'   => __( 'Error', 'kapiyo' ),
	);
	return $labels[ $result ] ?? $result;
}

function wpeg_log_source_label( $source ) {
	$map = array(
		'door'   => __( 'Door (badge)', 'kapiyo' ),
		'form'   => __( 'Registration form', 'kapiyo' ),
		'panel'  => __( 'Admin', 'kapiyo' ),
		'system' => __( 'System', 'kapiyo' ),
	);
	/**
	 * Filters the labels of activity log sources.
	 *
	 * @param array $map Source => label.
	 */
	$map = (array) apply_filters( 'wpeg_log_source_labels', $map );
	return $map[ $source ] ?? $source;
}

function wpeg_render_log_page() {
	if ( ! wpeg_can_manage() ) {
		return;
	}
	$f                     = wpeg_log_filters_from_request();
	$per                   = 50;
	$data                  = wpeg_log_query( $f + array( 'per_page' => $per ) );
	$rows                  = $data['rows'];
	$total                 = $data['total'];
	$pages                 = max( 1, (int) ceil( $total / $per ) );
	$actions               = wpeg_log_actions();
	list( $names, $users ) = wpeg_log_names( $rows );

	$events = get_posts(
		array(
			'post_type'      => 'wpeg_event',
			'post_status'    => array( 'publish', 'draft', 'private', 'trash' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);

	$base_args = array_filter(
		array(
			'page'       => 'wpeg-log',
			'event'      => $f['event'] ? $f['event'] : null,
			'log_action' => $f['action'] ? $f['action'] : null,
			'result'     => $f['result'] ? $f['result'] : null,
			'from'       => $f['from'] ? $f['from'] : null,
			'to'         => $f['to'] ? $f['to'] : null,
		)
	);
	$csv_url   = wp_nonce_url( add_query_arg( array_merge( $base_args, array( 'action' => 'wpeg_export_log' ) ), admin_url( 'admin-post.php' ) ), 'wpeg_log_csv' );
	/* translators: %s: post title */
	$trashed = __( '%s (in trash)', 'kapiyo' );
	?>
	<div class="wrap wpeg-admin wpeg-log">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Activity log', 'kapiyo' ); ?></h1>
		<hr class="wp-header-end">
		<p class="wpeg-log__note">
			<?php
			/* translators: %d: number of days */
			echo esc_html( sprintf( __( 'Entries are kept for %d days and then deleted automatically. Passwords and full door codes are never stored; only the last 4 characters of scanned codes are kept.', 'kapiyo' ), wpeg_log_retention_days() ) );
			?>
		</p>

		<form method="get" class="wpeg-toolbar">
			<input type="hidden" name="page" value="wpeg-log">
			<label class="screen-reader-text" for="wpeg-log-event"><?php esc_html_e( 'Event', 'kapiyo' ); ?></label>
			<select id="wpeg-log-event" name="event">
				<option value=""><?php esc_html_e( 'All events', 'kapiyo' ); ?></option>
				<?php foreach ( $events as $e ) : ?>
					<option value="<?php echo (int) $e->ID; ?>" <?php selected( $f['event'], $e->ID ); ?>><?php echo esc_html( 'trash' === $e->post_status ? sprintf( $trashed, $e->post_title ) : $e->post_title ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="wpeg-log-action"><?php esc_html_e( 'Action', 'kapiyo' ); ?></label>
			<select id="wpeg-log-action" name="log_action">
				<option value=""><?php esc_html_e( 'All actions', 'kapiyo' ); ?></option>
				<?php foreach ( $actions as $k => $label ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $f['action'], $k ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="wpeg-log-result"><?php esc_html_e( 'Result', 'kapiyo' ); ?></label>
			<select id="wpeg-log-result" name="result">
				<option value=""><?php esc_html_e( 'All results', 'kapiyo' ); ?></option>
				<?php foreach ( array( 'ok', 'warning', 'error' ) as $r ) : ?>
					<option value="<?php echo esc_attr( $r ); ?>" <?php selected( $f['result'], $r ); ?>><?php echo esc_html( wpeg_log_result_label( $r ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="wpeg-log-from"><?php esc_html_e( 'From', 'kapiyo' ); ?></label>
			<input id="wpeg-log-from" type="date" name="from" value="<?php echo esc_attr( $f['from'] ); ?>">
			<label for="wpeg-log-to"><?php esc_html_e( 'To', 'kapiyo' ); ?></label>
			<input id="wpeg-log-to" type="date" name="to" value="<?php echo esc_attr( $f['to'] ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'kapiyo' ); ?></button>
			<?php if ( count( $base_args ) > 1 ) : ?>
				<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=wpeg-log' ) ); ?>"><?php esc_html_e( 'Clear filters', 'kapiyo' ); ?></a>
			<?php endif; ?>
			<span class="wpeg-toolbar__spacer"></span>
			<a class="button" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Download CSV', 'kapiyo' ); ?></a>
		</form>

		<p class="wpeg-log__count">
			<?php
			/* translators: %s: number of entries */
			echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'kapiyo' ), number_format_i18n( $total ) ) );
			?>
		</p>

		<table class="wp-list-table widefat striped wpeg-table wpeg-log__table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Time', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Action', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Attendee', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'By', 'kapiyo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Details', 'kapiyo' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="7" class="wpeg-empty-row"><?php esc_html_e( 'No entries match these filters.', 'kapiyo' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $r ) : ?>
				<?php
				$chip   = 'ok' === $r->result ? 'is-ok' : ( 'warning' === $r->result ? 'is-warn' : 'is-err' );
				$who    = $r->user_id ? ( $users[ (int) $r->user_id ] ?? '#' . (int) $r->user_id ) : wpeg_log_source_label( $r->source );
				$extra  = array();
				if ( $r->code_tail ) {
					/* translators: %s: last characters of the code */
					$extra[] = sprintf( __( 'Code %s', 'kapiyo' ), $r->code_tail );
				}
				if ( $r->duration_ms ) {
					$extra[] = $r->duration_ms . ' ms';
				}
				?>
				<tr>
					<td class="wpeg-log__time"><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' H:i:s', $r->created_at ) ); ?></td>
					<td><?php echo esc_html( $actions[ $r->action ] ?? $r->action ); ?><span class="wpeg-sub"><?php echo esc_html( wpeg_log_source_label( $r->source ) ); ?></span></td>
					<td><span class="wpeg-chip <?php echo esc_attr( $chip ); ?>"><?php echo esc_html( wpeg_log_result_label( $r->result ) ); ?></span></td>
					<td><?php echo $r->event_id ? esc_html( $names[ (int) $r->event_id ] ?? '#' . (int) $r->event_id ) : '<span class="wpeg-sub wpeg-sub--flat">–</span>'; ?></td>
					<td><?php echo $r->attendee_id ? esc_html( $names[ (int) $r->attendee_id ] ?? '#' . (int) $r->attendee_id ) : '<span class="wpeg-sub wpeg-sub--flat">–</span>'; ?></td>
					<td><?php echo esc_html( $who ); ?><?php if ( $r->ip ) : ?><span class="wpeg-sub"><?php echo esc_html( $r->ip ); ?></span><?php endif; ?></td>
					<td class="wpeg-log__msg"><?php echo esc_html( $r->message ); ?>
						<?php if ( $extra ) : ?>
							<span class="wpeg-sub"><?php echo esc_html( implode( ', ', $extra ) ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $pages > 1 ) : ?>
			<div class="tablenav"><div class="tablenav-pages">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg( 'paged', '%#%', add_query_arg( $base_args, admin_url( 'admin.php' ) ) ),
							'format'    => '',
							'current'   => $f['page'],
							'total'     => $pages,
							'prev_text' => __( '‹ Previous', 'kapiyo' ),
							'next_text' => __( 'Next ›', 'kapiyo' ),
						)
					)
				);
				?>
			</div></div>
		<?php endif; ?>
	</div>
	<?php
}

add_action( 'admin_post_wpeg_export_log', 'wpeg_export_log_csv' );
function wpeg_export_log_csv() {
	if ( ! wpeg_can_manage() ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'kapiyo' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'wpeg_log_csv' );

	$f    = wpeg_log_filters_from_request();
	$data = wpeg_log_query(
		$f + array(
			'per_page' => 5000,
			'page'     => 1,
		)
	);
	wpeg_log(
		'export_csv',
		array(
			'event_id' => $f['event'],
			'source'   => 'panel',
			/* translators: %d: number of rows */
			'message'  => sprintf( __( 'Activity log: %d rows', 'kapiyo' ), count( $data['rows'] ) ),
		)
	);
	list( $names, $users ) = wpeg_log_names( $data['rows'] );
	$actions               = wpeg_log_actions();

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="activity-log-' . current_time( 'Y-m-d' ) . '.csv"' );
	$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	fputcsv(
		$out,
		array(
			__( 'Time', 'kapiyo' ),
			__( 'Action', 'kapiyo' ),
			__( 'Source', 'kapiyo' ),
			__( 'Result', 'kapiyo' ),
			__( 'Event', 'kapiyo' ),
			__( 'Attendee', 'kapiyo' ),
			__( 'By', 'kapiyo' ),
			'IP',
			__( 'Code (last 4)', 'kapiyo' ),
			__( 'Duration (ms)', 'kapiyo' ),
			__( 'Details', 'kapiyo' ),
		),
		';'
	);
	foreach ( $data['rows'] as $r ) {
		fputcsv(
			$out,
			array_map(
				'wpeg_csv_safe',
				array(
					$r->created_at,
					$actions[ $r->action ] ?? $r->action,
					wpeg_log_source_label( $r->source ),
					wpeg_log_result_label( $r->result ),
					$r->event_id ? ( $names[ (int) $r->event_id ] ?? '#' . $r->event_id ) : '',
					$r->attendee_id ? ( $names[ (int) $r->attendee_id ] ?? '#' . $r->attendee_id ) : '',
					$r->user_id ? ( $users[ (int) $r->user_id ] ?? '#' . $r->user_id ) : '',
					$r->ip,
					$r->code_tail,
					$r->duration_ms ? $r->duration_ms : '',
					$r->message,
				)
			),
			';'
		);
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}
