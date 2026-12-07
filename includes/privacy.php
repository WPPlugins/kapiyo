<?php
/**
 * Privacy tools: attendee data in Tools > Export Personal Data and Tools > Erase Personal Data,
 * and a suggested text for the site's privacy policy.
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Attendee posts registered with an email address. */
function wpeg_privacy_attendees( $email, $page = 1 ) {
	return get_posts(
		array(
			'post_type'      => 'wpeg_attendee',
			'post_status'    => 'any',
			'posts_per_page' => 50,
			'paged'          => max( 1, (int) $page ),
			'meta_key'       => '_wpeg_email', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => strtolower( (string) $email ), // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
}

add_filter(
	'wp_privacy_personal_data_exporters',
	function ( $exporters ) {
		$exporters['kapiyo'] = array(
			'exporter_friendly_name' => __( 'Event registrations', 'kapiyo' ),
			'callback'               => function ( $email, $page = 1 ) {
				$items = array();
				$posts = wpeg_privacy_attendees( $email, $page );
				foreach ( $posts as $p ) {
					$a    = wpeg_attendee_data( $p );
					$data = array();
					foreach ( wpeg_csv_columns() as $k => $label ) {
						if ( isset( $a[ $k ] ) && '' !== (string) $a[ $k ] && ! is_bool( $a[ $k ] ) ) {
							$data[] = array(
								'name'  => $label,
								'value' => (string) $a[ $k ],
							);
						}
					}
					$items[] = array(
						'group_id'    => 'kapiyo',
						'group_label' => __( 'Event registrations', 'kapiyo' ),
						'item_id'     => 'wpeg-attendee-' . $p->ID,
						'data'        => $data,
					);
				}
				return array(
					'data' => $items,
					'done' => count( $posts ) < 50,
				);
			},
		);
		return $exporters;
	}
);

add_filter(
	'wp_privacy_personal_data_erasers',
	function ( $erasers ) {
		$erasers['kapiyo'] = array(
			'eraser_friendly_name' => __( 'Event registrations', 'kapiyo' ),
			'callback'             => function ( $email, $page = 1 ) {
				$posts   = wpeg_privacy_attendees( $email, 1 );
				$removed = 0;
				foreach ( $posts as $p ) {
					if ( wp_delete_post( $p->ID, true ) ) {
						++$removed;
					}
				}
				return array(
					'items_removed'  => $removed > 0,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => count( $posts ) < 50,
				);
			},
		);
		return $erasers;
	}
);

add_action(
	'admin_init',
	function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'When you register for an event, we store the details you enter in the registration form (such as your name, email address, phone number, organization and job title), the time you gave consent, and the time you checked in at the event. We use them to manage your registration, check you in at the door and send your certificate of attendance.', 'kapiyo' ) . '</p>'
			. '<p>' . esc_html__( 'If bot protection is enabled, the registration form loads Cloudflare Turnstile, which receives your IP address and browser information to tell people from bots.', 'kapiyo' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Kapiyo', 'kapiyo' ), wp_kses_post( $text ) );
	}
);
