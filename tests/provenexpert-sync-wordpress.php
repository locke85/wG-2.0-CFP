<?php

use WG_CFP\Customer_Reviews as Reviews;

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}

global $wpdb;
Reviews\install_schema();
[ $reviews, $events ] = Reviews\tables();
$profile = 'https://www.provenexpert.com/de-de/cfp-fixture/';
$old_settings = get_option( Reviews\SETTINGS_OPTION, false );
$old_state = get_option( Reviews\PE_SYNC_STATE, false );
$latest = new DateTimeImmutable( 'yesterday', wp_timezone() );
$baseline = $latest->modify( '-2 days' );
define( 'WG_CFP_PROVENEXPERT_SYNC', [
	home_url( '/' ) => [ 'profile' => $profile, 'approval_ref' => 'local-fixture', 'csv_through' => $baseline->format( 'Y-m-d' ) ],
] );
$ids = array_map( static fn() => wp_generate_uuid4(), range( 1, 4 ) );
$identity_keys = array_map( static fn( $id ) => hash( 'sha256', 'id:' . $id ), $ids );
$block = static function ( string $id, DateTimeImmutable $day, string $score ): string {
	return '<a id="ratingA_cfpFixturePublicSource"></a><div class="peRatingItem">'
		. '<div class="goldText semibold mobileMt10">' . $score . '</div>'
		. '<div data-ratingid="cfpFixturePublicSource" data-ratinguuid="' . $id . '">Discarded review text</div>'
		. '<div><span>' . $day->format( 'd.m.Y' ) . '</span><span class="ratingAuthor">Discarded name</span></div></div>';
};
$page = static fn( string $content, int $count ): string => '<html><head><link rel="canonical" href="' . $profile
	. '"></head><body><h2>' . $count . ( 1 === $count ? ' Bewertung' : ' Bewertungen' ) . ' auf ProvenExpert.com</h2>' . $content . '</body></html>';
$history = $block( $ids[0], $baseline, '' );
$valid = $page( $history . $block( $ids[1], $latest, '4,75 von 5' ), 2 );
$body = $valid;
$status = 200;
$requests = 0;
$stub = static function ( $preempt, array $args, string $url ) use ( $profile, &$body, &$status, &$requests ) {
	if ( $profile !== $url || 0 !== $args['redirection'] || $args['cookies'] || isset( $args['headers']['Authorization'] ) ) {
		throw new RuntimeException( 'Unexpected HTTP request.' );
	}
	++$requests;
	if ( 0 === $status ) {
		return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
	}
	return [ 'headers' => [ 'content-type' => 'text/html; charset=utf-8' ], 'response' => [ 'code' => $status ], 'body' => $body ];
};
$check = static function ( $actual, $expected, string $label ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label );
	}
};
$lookup = static fn( string $id ): ?array => $wpdb->get_row( $wpdb->prepare(
	"SELECT * FROM $reviews WHERE source_review_id = %s", $id
), ARRAY_A );

add_filter( 'pre_http_request', $stub, 10, 3 );
try {
	update_option( Reviews\SETTINGS_OPTION, [ 'enabled' => true, 'source_url' => $profile ] );
	delete_option( Reviews\PE_SYNC_STATE );
	$count_before = rest_do_request( '/wg-cfp/v1/review-count' )->get_data();
	$check( Reviews\provenexpert_run( true ), [ 'status' => 'preview', 'candidates' => 1 ], 'Read-only preview failed.' );
	$check( $lookup( $ids[1] ), null, 'Preview wrote a draft.' );
	$check( get_option( Reviews\PE_SYNC_STATE, false ), false, 'Preview changed runtime status.' );
	$check( Reviews\provenexpert_run( false )['new'], 1, 'Expected one new draft.' );
	$record = $lookup( $ids[1] );
	$check( $record['status'], 'pending', 'Draft appeared publicly.' );
	$check( (float) $record['rating'], 4.75, 'The decimal rating was lost.' );
	$check( $record['source_review_url'], $profile . '#ratingA_cfpFixturePublicSource', 'Source anchor missing.' );
	$check( $record['review_text'] . $record['reviewer_name'], '', 'Personal content was persisted.' );
	$check( $lookup( $ids[0] ), null, 'Baseline review was imported again.' );
	$check( Reviews\provenexpert_run( false )['new'], 0, 'Repeated pull duplicated a row.' );
	$check( $lookup( $ids[1] ), $record, 'Repeated pull altered an existing row.' );
	$check( rest_do_request( '/wg-cfp/v1/review-count' )->get_data(), $count_before, 'Draft changed the footer count.' );
	$csv_row = $record;
	$csv_row['source_review_id'] = '';
	$check( Reviews\csv_overlaps_scraped_review( $csv_row ), true, 'Underspecified CSV row can duplicate a scraper draft.' );
	$deleted_batch = $record['import_batch_id'];
	Reviews\moderate( (int) $record['id'], 'delete' );
	$check( Reviews\provenexpert_run( false )['new'], 0, 'Deleted review returned.' );
	$check( Reviews\csv_overlaps_scraped_review( $csv_row ), true, 'Deletion date did not prevent an ambiguous CSV import.' );

	$body = $page( $history . $block( $ids[2], $latest->modify( '-1 day' ), '5 von 5' ) . $block( $ids[3], $latest, '' ), 3 );
	$check( Reviews\provenexpert_run( false )['reason'], 'invalid_rating', 'Markup drift did not pause the import.' );
	$check( $lookup( $ids[2] ), null, 'A partial response wrote a valid-looking subset.' );
	$before = $requests;
	$check( Reviews\provenexpert_run( false )['status'], 'csv_required', 'Pause was not latched.' );
	$check( $requests, $before, 'Paused scheduled run contacted the provider.' );
	$body = $page( $history . $block( $ids[2], $latest->modify( '-1 day' ), '5 von 5' ), 3 );
	$check( Reviews\provenexpert_run( false, true )['reason'], 'profile_or_completeness_check_failed', 'Incomplete profile was accepted.' );
	foreach ( [ 302, 403, 429 ] as $status ) {
		$check( Reviews\provenexpert_run( false, true )['reason'], 'http_' . $status, 'Unexpected HTTP response accepted.' );
	}
	$status = 0;
	$check( Reviews\provenexpert_run( false, true )['reason'], 'transport_error', 'Timeout did not trigger CSV fallback.' );
	$status = 200;
	$body = $page( $block( $ids[2], $latest->modify( '-1 day' ), '5 von 5' ), 1 );
	$check( Reviews\provenexpert_run( false, true )['new'], 1, 'Validated resume did not import the new draft.' );
	echo "ProvenExpert sync integration checks passed.\n";
} finally {
	remove_filter( 'pre_http_request', $stub, 10 );
	if ( isset( $deleted_batch ) ) {
		$wpdb->delete( $events, [ 'event_key' => $deleted_batch ] );
	}
	foreach ( $identity_keys as $key ) {
		$batch = $wpdb->get_var( $wpdb->prepare( "SELECT import_batch_id FROM $reviews WHERE identity_key = %s", $key ) );
		$wpdb->delete( $reviews, [ 'identity_key' => $key ] );
		$wpdb->delete( $events, [ 'identity_key' => $key ] );
		if ( $batch ) {
			$wpdb->delete( $events, [ 'event_key' => $batch ] );
		}
	}
	foreach ( [ Reviews\SETTINGS_OPTION => $old_settings, Reviews\PE_SYNC_STATE => $old_state ] as $key => $value ) {
		if ( false === $value ) {
			delete_option( $key );
		} else {
			update_option( $key, $value, false );
		}
	}
}
