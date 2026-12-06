<?php

namespace WG_CFP\Customer_Reviews;

const REVIEW_NOTIFICATION_HOOK = 'wg_cfp_review_notifications';
const REVIEW_NOTIFICATION_META = '_cfp_review_notification';
const PE_SYNC_HOOK = 'wg_cfp_provenexpert_weekly';

function schedule_review_automation(): void {
	$settings = settings();
	if ( $settings['enabled'] && is_email( $settings['notification_email'] ?? '' ) ) {
		if ( ! wp_next_scheduled( REVIEW_NOTIFICATION_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', REVIEW_NOTIFICATION_HOOK );
		}
	} elseif ( wp_next_scheduled( REVIEW_NOTIFICATION_HOOK ) ) {
		wp_clear_scheduled_hook( REVIEW_NOTIFICATION_HOOK );
	}

	try {
		provenexpert_settings();
	} catch ( \RuntimeException $error ) {
		if ( wp_next_scheduled( PE_SYNC_HOOK ) ) {
			wp_clear_scheduled_hook( PE_SYNC_HOOK );
		}
		return;
	}
	if ( ! wp_next_scheduled( PE_SYNC_HOOK ) ) {
		wp_schedule_event( time(), 'weekly', PE_SYNC_HOOK );
	}
}

function queue_review_notification( int $row_id, string $source ): void {
	if ( ! in_array( $source, [ 'google', 'provenexpert' ], true ) || ! is_email( settings()['notification_email'] ?? '' ) ) {
		return;
	}
	$post = review_post_for_row( $row_id );
	if ( $post && ! get_post_meta( $post->ID, REVIEW_NOTIFICATION_META, true ) ) {
		// Commit this marker with the review. The cron worker sends only committed posts.
		must_write( add_post_meta( $post->ID, REVIEW_NOTIFICATION_META, 'queued', true ) );
	}
}

function send_review_notifications(): void {
	$settings = settings();
	$recipient = $settings['notification_email'] ?? '';
	if ( ! $settings['enabled'] || ! is_email( $recipient ) || ! review_posts_registered() ) {
		return;
	}
	$lock = REVIEW_NOTIFICATION_HOOK . '_lock';
	$token = claim_option_lock( $lock );
	if ( ! $token ) {
		return;
	}
	try {
		$posts = get_posts( [
			'post_type' => REVIEW_POST_TYPE,
			'post_status' => [ 'pending', 'publish', 'draft' ],
			'meta_key' => REVIEW_NOTIFICATION_META,
			'meta_value' => 'queued',
			'posts_per_page' => 25,
			'orderby' => 'ID',
			'order' => 'ASC',
		] );
		foreach ( $posts as $post ) {
			$source = source_label( (string) get_post_meta( $post->ID, '_cfp_review_source', true ) );
			$subject = sprintf( 'Neue Bewertung auf %s', $source );
			$message = get_post_meta( $post->ID, GOOGLE_REVIEW_NOTICE_META, true ) && ! get_post_meta( $post->ID, '_cfp_review_row', true )
				? "Google meldet eine neue Bewertung. In WordPress liegt ein Entwurf zur Prüfung bereit.\n\n"
				: "Eine neue Bewertung wurde in WordPress angelegt.\n\n";
			$message .= admin_url( 'post.php?post=' . $post->ID . '&action=edit' );
			if ( ! wp_mail( $recipient, $subject, $message ) ) {
				// Keep the marker for the next run when the mail transport fails.
				break;
			}
			update_post_meta( $post->ID, REVIEW_NOTIFICATION_META, 'sent', 'queued' );
		}
	} finally {
		release_option_lock( $lock, $token );
	}
}

add_action( 'init', __NAMESPACE__ . '\schedule_review_automation', 30 );
add_action( REVIEW_NOTIFICATION_HOOK, __NAMESPACE__ . '\send_review_notifications' );
add_action( PE_SYNC_HOOK, static fn() => provenexpert_run( false ) );

const GOOGLE_REVIEW_NOTICE_META = '_cfp_google_review_notice';
const GOOGLE_REVIEW_NOTICE_TITLE = 'Neue Google-Bewertung prüfen';
const GOOGLE_REVIEW_EVENT_CAPABILITY = 'wg_cfp_ingest_google_review_events';

function register_google_review_reader_role(): void {
	add_role( 'cfp_google_review_event', 'Google-Bewertungsmeldungen', [
		'read' => true,
		GOOGLE_REVIEW_EVENT_CAPABILITY => true,
	] );
}


function create_google_review_notice( \WP_REST_Request $request ) {
	$config = settings();
	if ( ! $config['enabled'] || ! review_posts_registered() || SCHEMA_VERSION !== get_option( SCHEMA_OPTION )
		|| ! is_email( $config['notification_email'] ) ) {
		return new \WP_Error( 'cfp_review_intake_unavailable', 'Bewertungsmeldungen sind für diese Site nicht bereit.', [ 'status' => 503 ] );
	}
	if ( $config['google_notification_location'] !== $request['location'] ) {
		return new \WP_Error( 'cfp_review_location_mismatch', 'Die Meldung gehört zu einem anderen Standort.', [ 'status' => 403 ] );
	}
	try {
		return transaction( static function () use ( $request, $config ) {
			global $wpdb;
			[ , $events ] = tables();
			$key = 'gbp:' . $request['event_id'];
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM $events WHERE event_key = %s", $key ) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException();
			}
			if ( $existing ) {
				return rest_ensure_response( [ 'created' => false, 'post_id' => (int) $existing ] );
			}
			$id = write_review_post( [
				'post_type' => REVIEW_POST_TYPE,
				'post_status' => 'draft',
				'post_title' => GOOGLE_REVIEW_NOTICE_TITLE,
				'comment_status' => 'closed',
				'ping_status' => 'closed',
				'meta_input' => [
					GOOGLE_REVIEW_NOTICE_META => '1',
					'_cfp_review_source' => 'google',
					'_cfp_review_profile' => $config['google_profile'],
					REVIEW_NOTIFICATION_META => 'queued',
				],
			] );
			if ( is_wp_error( $id ) || ! $id ) {
				throw new \RuntimeException();
			}
			audit( 'google_event', [ 'event_key' => $key, 'source' => 'google', 'details' => (string) $id ] );
			return new \WP_REST_Response( [ 'created' => true, 'post_id' => $id ], 201 );
		} );
	} catch ( \RuntimeException $error ) {
		return new \WP_Error( 'cfp_review_intake_failed', 'Der Prüfentwurf konnte nicht gespeichert werden.', [ 'status' => 503 ] );
	}
}

function prune_google_review_event_keys(): void {
	global $wpdb;
	if ( SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
		return;
	}
	[ , $events ] = tables();
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM $events WHERE action = 'google_event' AND created_at < %s",
		gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
	) );
}

add_action( REVIEW_NOTIFICATION_HOOK, __NAMESPACE__ . '\prune_google_review_event_keys' );
add_action( 'rest_api_init', static function (): void {
	register_rest_route( 'wg-cfp/v1', '/google-review-event', [
		'methods' => \WP_REST_Server::CREATABLE,
		'permission_callback' => static fn() => current_user_can( GOOGLE_REVIEW_EVENT_CAPABILITY ) || current_user_can( 'manage_options' ),
		'args' => [
			'location' => [ 'required' => true, 'type' => 'string', 'pattern' => '^locations/[0-9]+$' ],
			'event_id' => [ 'required' => true, 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
		],
		'callback' => __NAMESPACE__ . '\create_google_review_notice',
	] );
} );
