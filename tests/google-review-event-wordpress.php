<?php

use WG_CFP\Customer_Reviews as Reviews;

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}

global $wpdb;
[ , $events ] = Reviews\tables();
$previous = get_option( Reviews\SETTINGS_OPTION, [] );
$user = wp_get_current_user()->ID;
$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$location = 'locations/101';
$key = hash( 'sha256', wp_generate_uuid4() );
$post_id = 0;
$service_user = 0;
$mail = [];
$assert = static function ( $condition, string $test ) {
	if ( ! $condition ) {
		throw new RuntimeException( $test );
	}
};
$capture_mail = static function ( $value, array $message ) use ( &$mail ) {
	$mail[] = $message;
	return true;
};
$request = static function ( string $target, string $digest ) {
	$request = new WP_REST_Request( 'POST', '/wg-cfp/v1/google-review-event' );
	$request->set_body_params( [ 'location' => $target, 'event_id' => $digest ] );
	return rest_do_request( $request );
};

try {
	Reviews\install_schema();
	update_option( Reviews\SETTINGS_OPTION, array_replace( Reviews\settings(), [
		'enabled' => true,
		'notification_email' => 'review-notice@example.test',
		'google_notification_location' => $location,
	] ) );
	Reviews\register_review_post_type();
	Reviews\register_google_review_reader_role();
	$service_user = wp_insert_user( [
		'user_login' => 'cfp-fixture-' . wp_generate_uuid4(),
		'user_pass' => wp_generate_password( 36 ),
		'role' => 'cfp_google_review_event',
	] );
	$assert( is_int( $service_user ) && ! user_can( $service_user, 'manage_options' ), 'Expected a restricted integration account.' );
	wp_set_current_user( 0 );
	$assert( 401 === $request( $location, $key )->get_status(), 'Unauthorized write accepted.' );
	wp_set_current_user( $service_user );
	$assert( 403 === $request( 'locations/999', $key )->get_status(), 'Different site accepted.' );
	$assert( 400 === $request( $location, 'raw-google-content' )->get_status(), 'Unhashed source data accepted.' );
	$before = Reviews\review_totals();
	$response = $request( $location, $key );
	$post_id = (int) ( $response->get_data()['post_id'] ?? 0 );
	$assert( 201 === $response->get_status() && $response->get_data()['created'], 'Expected new draft.' );
	$post = get_post( $post_id );
	$assert( 'draft' === $post->post_status && Reviews\REVIEW_POST_TYPE === $post->post_type, 'Expected a private review draft.' );
	$assert( '' === $post->post_content && ! get_post_meta( $post_id, '_cfp_review_rating', true ), 'API review content stored.' );
	$assert( ! current_user_can( 'edit_post', $post_id ), 'Intake account can edit posts.' );
	$assert( user_can( $admins[0], 'edit_post', $post_id ), 'Admin cannot open an integration draft.' );
	$response = $request( $location, $key );
	$assert( [ 'created' => false, 'post_id' => $post_id ] === $response->get_data(), 'Retry duplicated the draft.' );
	$assert( Reviews\review_totals() === $before, 'Draft changed the public rating.' );

	add_filter( 'pre_wp_mail', $capture_mail, 10, 2 );
	Reviews\send_review_notifications();
	Reviews\send_review_notifications();
	$assert( 1 === count( $mail ) && 'review-notice@example.test' === $mail[0]['to'], 'Expected exactly one notification.' );
	$assert( str_contains( $mail[0]['message'], 'post=' . $post_id ), 'Missing draft link.' );

	$wpdb->update( $events, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ], [ 'event_key' => 'gbp:' . $key ] );
	Reviews\prune_google_review_event_keys();
	$assert( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $events WHERE event_key = %s", 'gbp:' . $key ) ), 'Expired event key was retained.' );

	echo "Google review event checks passed.\n";
} finally {
	remove_filter( 'pre_wp_mail', $capture_mail, 10 );
	if ( $post_id ) {
		wp_delete_post( $post_id, true );
	}
	if ( is_int( $service_user ) && $service_user ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $service_user );
	}
	$wpdb->delete( $events, [ 'event_key' => 'gbp:' . $key ] );
	update_option( Reviews\SETTINGS_OPTION, $previous );
	wp_set_current_user( $user );
}
