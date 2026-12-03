<?php
/**
 * Run with wp eval-file against a disposable WordPress site.
 * The test uses synthetic reviews and removes only its own records.
 */

use WG_CFP\Customer_Reviews as Reviews;

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Use an isolated local WordPress installation.' );
}

function cfp_reviews_expect( $actual, $expected, string $label ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label );
	}
}

function cfp_reviews_parse_fixture( string $data ): array {
	$stream = fopen( 'php://memory', 'w+' );
	fwrite( $stream, $data );
	$result = Reviews\parse_csv( $stream, 'https://www.provenexpert.com/test/', false );
	fclose( $stream );
	return $result;
}

function cfp_reviews_preview_fixture( string $data ): array {
	$preview = cfp_reviews_parse_fixture( $data );
	return $preview + [
		'states' => Reviews\classify( $preview['rows'] ),
		'filename' => 'fictional.csv',
		'checksum' => hash( 'sha256', $data ),
	];
}

global $wpdb;
Reviews\install_schema();
[ $reviews, $events ] = Reviews\tables();
$fixture_id = wp_generate_uuid4();
$identity = hash( 'sha256', 'id:' . $fixture_id );
$batches = [];
$old_settings = get_option( Reviews\SETTINGS_OPTION, false );
$header = "Erstellungsdatum;Gesamtbewertung;Erfahrungsbericht;Bewerter;Kommentar;Bewertungs-ID;E-Mail\n";
$record = "02.12.2026 10:28;4,75;\"Ältere <b>Fassung</b><script>void(0)</script>\nZeile zwei\";Fiktiver Name;;$fixture_id;fixture@example.test\n";
$invalid = "31.11.2026;5.01;Ungültige Zeile;;;;\n";
try {
	Reviews\persist_review_settings( [ 'enabled' => true ] + Reviews\settings() );
	$preview = cfp_reviews_preview_fixture( $header . $record . $invalid );
	cfp_reviews_expect( $preview['states'], [ 2 => 'new' ], 'Preview must classify a new review.' );
	cfp_reviews_expect( count( $preview['errors'] ), 1, 'Invalid date/score must be rejected.' );
	$row = $preview['rows'][2];
	cfp_reviews_expect( $row['rating'], '4.75', 'Decimal rating was lost.' );
	cfp_reviews_expect( $row['review_text'], "Ältere Fassung\nZeile zwei", 'Only HTML and active script text should be removed.' );
	cfp_reviews_expect( $row['reviewer_name'], '', 'Names must be absent on default import.' );
	cfp_reviews_expect( strpos( serialize( $row ), 'fixture@example.test' ), false, 'Unneeded fields must not survive parsing.' );
	cfp_reviews_expect( Reviews\csv_cell( '  =1+1' ), "'  =1+1", 'CSV formula guard failed.' );
	cfp_reviews_expect( Reviews\allowed_url( 'https://www.google.com/url?q=https://example.test', [ 'www.google.com' ], 'write' ), '', 'Generic redirects must not pass as review links.' );

	$batch = wp_generate_uuid4();
	$batches[] = $batch;
	$summary = Reviews\confirm_import( $batch, $preview );
	cfp_reviews_expect( $summary['new'], 1, 'Initial import must write one review.' );
	$repeat_rejected = false;
	try {
		Reviews\confirm_import( $batch, $preview );
	} catch ( RuntimeException $error ) {
		$repeat_rejected = true;
	}
	cfp_reviews_expect( $repeat_rejected, true, 'A batch must not be confirmed twice.' );

	$get = static fn( string $status ): array => (array) $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM $reviews WHERE identity_key = %s AND status = %s", $identity, $status
	), ARRAY_A );
	$original = $get( 'pending' );
	cfp_reviews_expect( $original['review_text'], $row['review_text'], 'Review must remain pending.' );
	$count_before = rest_do_request( '/wg-cfp/v1/review-count' )->get_data()['count'];
	cfp_reviews_expect( strpos( Reviews\render_archive(), 'Ältere Fassung' ), false, 'Pending review leaked.' );
	Reviews\moderate( (int) $original['id'], 'publish' );
	cfp_reviews_expect( strpos( Reviews\render_archive(), 'Ältere Fassung' ) !== false, true, 'Published review missing.' );
	$count = rest_do_request( '/wg-cfp/v1/review-count' );
	cfp_reviews_expect( $count->get_data()['count'], $count_before + 1, 'Footer count must reflect publication.' );
	cfp_reviews_expect( $count->get_headers()['Cache-Control'], 'no-store', 'Count must avoid a stale cache.' );

	$link = 'https://www.provenexpert.com/test/?review=fixture';
	$linked = cfp_reviews_preview_fixture( rtrim( $header ) . ";Bewertungslink\n" . rtrim( $record ) . ";$link\n" );
	cfp_reviews_expect( $linked['states'], [ 2 => 'duplicate' ], 'Adding the original link must not create another version.' );
	$batches[] = wp_generate_uuid4();
	Reviews\confirm_import( end( $batches ), $linked );
	cfp_reviews_expect( $get( 'published' )['source_review_url'], $link, 'The original URL was not attached.' );
	cfp_reviews_expect( strpos( Reviews\render_archive(), 'Originalbewertung auf ProvenExpert' ) !== false, true, 'The original review link is missing from the archive.' );

	$duplicate = cfp_reviews_preview_fixture( $header . $record );
	cfp_reviews_expect( $duplicate['states'], [ 2 => 'duplicate' ], 'Second export must recognize the duplicate.' );
	$batches[] = wp_generate_uuid4();
	cfp_reviews_expect( Reviews\confirm_import( end( $batches ), $duplicate )['duplicate'], 1, 'Confirmed duplicate must be counted.' );
	$changed = cfp_reviews_preview_fixture( $header . str_replace( 'Ältere', 'Neuere', $record ) );
	cfp_reviews_expect( $changed['states'], [ 2 => 'changed' ], 'Edited source review not recognized.' );
	$batches[] = wp_generate_uuid4();
	Reviews\confirm_import( end( $batches ), $changed );
	cfp_reviews_expect( (string) $get( 'published' )['id'], (string) $original['id'], 'An unmoderated revision displaced the live review.' );
	$updated = $get( 'pending' );
	Reviews\moderate( (int) $updated['id'], 'publish' );
	cfp_reviews_expect( (string) $get( 'published' )['id'], (string) $updated['id'], 'Approved revision did not replace the live review.' );

	Reviews\moderate( (int) $updated['id'], 'deactivate' );
	cfp_reviews_expect( $get( 'published' ), [], 'Deactivation did not remove the review.' );
	cfp_reviews_expect( rest_do_request( '/wg-cfp/v1/review-count' )->get_data()['count'], $count_before, 'Deactivation must lower the count.' );
	Reviews\moderate( (int) $updated['id'], 'publish' );
	Reviews\moderate( (int) $updated['id'], 'delete' );
	cfp_reviews_expect( $get( 'published' ), [], 'Deletion did not remove the live review.' );
	cfp_reviews_expect( $get( 'inactive' ), [], 'Deletion did not remove review history.' );
	cfp_reviews_expect( cfp_reviews_preview_fixture( $header . $record )['states'], [ 2 => 'deleted' ], 'Re-import must preserve deletion.' );

	echo "Customer reviews integration checks passed.\n";
} finally {
	$remaining = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $reviews WHERE identity_key = %s LIMIT 1", $identity ) );
	if ( $remaining ) {
		Reviews\moderate( (int) $remaining, 'delete' );
	}
	$wpdb->delete( $events, [ 'identity_key' => $identity ] );
	foreach ( $batches as $batch ) {
		$wpdb->delete( $events, [ 'event_key' => $batch ] );
	}
	if ( false === $old_settings ) {
		delete_option( Reviews\SETTINGS_OPTION );
	} else {
		update_option( Reviews\SETTINGS_OPTION, $old_settings );
	}
}
