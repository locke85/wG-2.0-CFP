<?php

namespace WG_CFP\Customer_Reviews;

const PE_SYNC_STATE = 'wg_cfp_pe_sync_state';
const PE_MAX_HTML = 1000000;

function provenexpert_settings(): array {
	$config = defined( 'WG_CFP_PROVENEXPERT_SYNC' ) && is_array( WG_CFP_PROVENEXPERT_SYNC )
		? ( WG_CFP_PROVENEXPERT_SYNC[ home_url( '/' ) ] ?? [] ) : [];
	$profile = settings()['source_url'];
	if ( ! settings()['enabled'] || ! preg_match( '~^https://www\.provenexpert\.com/de-de/[a-z0-9][a-z0-9-]*/$~D', $profile ) ) {
		throw new \RuntimeException( 'profile_not_configured' );
	}
	$cutoff = $config['csv_through'] ?? '';
	if ( ( $config['profile'] ?? '' ) !== $profile || empty( $config['approval_ref'] )
		|| ! is_string( $cutoff ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $cutoff )
		|| ! normalize_date( $cutoff ) || $cutoff > current_time( 'Y-m-d' ) ) {
		throw new \RuntimeException( 'approval_or_csv_baseline_missing' );
	}
	return [ $profile, $cutoff ];
}

function provenexpert_fetch( string $profile ): string {
	$response = wp_safe_remote_get( $profile, [
		'redirection' => 0,
		'timeout' => 12,
		'limit_response_size' => PE_MAX_HTML + 1,
		'user-agent' => 'webGefaehrte CFP ProvenExpert Sync',
		'cookies' => [],
		'headers' => [ 'Accept' => 'text/html' ],
	] );
	if ( is_wp_error( $response ) ) {
		throw new \RuntimeException( 'transport_error' );
	}
	$status = wp_remote_retrieve_response_code( $response );
	if ( 200 !== $status ) {
		throw new \RuntimeException( 'http_' . (int) $status );
	}
	$body = wp_remote_retrieve_body( $response );
	if ( 0 !== stripos( wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' )
		|| '' === $body || strlen( $body ) > PE_MAX_HTML ) {
		throw new \RuntimeException( 'unexpected_response' );
	}
	return $body;
}

function provenexpert_parse( string $html, string $profile, string $cutoff ): array {
	$document = new \DOMDocument();
	if ( ! $document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
		throw new \RuntimeException( 'unexpected_markup' );
	}
	$xpath = new \DOMXPath( $document );
	$canonical = $xpath->query( '//link[@rel="canonical"]' );
	$blocks = $xpath->query( '//div[@data-ratingid and @data-ratinguuid]' );
	$headings = $xpath->query( '//h2[contains(normalize-space(.), "auf ProvenExpert.com")]' );
	if ( 1 !== $canonical->length || $profile !== $canonical->item( 0 )->getAttribute( 'href' )
		|| 1 !== $headings->length || ! preg_match( '/^(\d+) Bewertung(?:en)? auf ProvenExpert\.com$/uD', trim( $headings->item( 0 )->textContent ), $count )
		|| ! $blocks->length || (int) $count[1] !== $blocks->length || $blocks->length > MAX_ROWS ) {
		throw new \RuntimeException( 'profile_or_completeness_check_failed' );
	}

	$seen = [];
	$rows = [];
	foreach ( $blocks as $block ) {
		$id = strtolower( $block->getAttribute( 'data-ratinguuid' ) );
		$card = $xpath->query( 'ancestor::div[contains(concat(" ", normalize-space(@class), " "), " peRatingItem ")][1]', $block )->item( 0 );
		if ( ! $card || 1 !== $xpath->query( './/div[@data-ratingid and @data-ratinguuid]', $card )->length ) {
			throw new \RuntimeException( 'unexpected_review_card' );
		}
		$day_node = $xpath->query( './/span[contains(concat(" ", normalize-space(@class), " "), " ratingAuthor ")]/preceding-sibling::span[1]', $card );
		$day = 1 === $day_node->length ? normalize_date( trim( $day_node->item( 0 )->textContent ) ) : '';
		if ( ! wp_is_uuid( $id ) || isset( $seen[ $id ] ) || ! $day ) {
			throw new \RuntimeException( 'invalid_identity_or_date' );
		}
		$seen[ $id ] = true;
		$date = substr( $day, 0, 10 );
		if ( $date <= $cutoff ) {
			continue;
		}
		if ( $date > current_time( 'Y-m-d' ) ) {
			throw new \RuntimeException( 'future_date' );
		}
		$stars = $xpath->query( './/div[contains(concat(" ", normalize-space(@class), " "), " mobileMt10 ") and contains(concat(" ", normalize-space(@class), " "), " goldText ")]', $card );
		$score = 1 === $stars->length ? trim( $stars->item( 0 )->textContent ) : '';
		if ( ! preg_match( '/^([1-5](?:[.,]\d{1,2})?)\s+von\s+5$/uD', $score, $match ) || (float) str_replace( ',', '.', $match[1] ) > 5 ) {
			throw new \RuntimeException( 'invalid_rating' );
		}
		$rating = str_replace( ',', '.', $match[1] );
		$row = [
			'source' => 'provenexpert',
			'source_review_id' => $id,
			'source_url' => $profile,
			'identity_key' => hash( 'sha256', 'id:' . $id ),
			'review_date' => $day,
			'rating' => number_format( (float) $rating, 2, '.', '' ),
			'reviewer_name' => '',
			'review_text' => '',
			'owner_reply' => '',
		];
		$row['content_hash'] = hash( 'sha256', serialize( $row ) );
		$source_key = $block->getAttribute( 'data-ratingid' );
		if ( preg_match( '/^[A-Za-z0-9]{12,80}$/D', $source_key ) ) {
			$anchor = 'ratingA_' . $source_key;
			if ( 1 === $xpath->query( 'preceding-sibling::a[1][@id="' . $anchor . '"]', $card )->length ) {
				$row['source_review_url'] = $profile . '#' . $anchor;
			}
		}
		$rows[] = $row;
	}
	return $rows;
}

function provenexpert_commit( array $rows, bool $resume ): int {
	global $wpdb;
	[ $reviews, $events ] = tables();
	return transaction( static function () use ( $wpdb, $reviews, $events, $rows, $resume ) {
		if ( ! $resume && 'csv_required' === ( get_option( PE_SYNC_STATE, [] )['status'] ?? '' ) ) {
			throw new \RuntimeException( 'paused' );
		}
		$new = [];
		foreach ( $rows as $row ) {
			$key = $row['identity_key'];
			$known = $wpdb->get_var( $wpdb->prepare(
				"SELECT identity_key FROM $reviews WHERE source = 'provenexpert' AND identity_key = %s
				UNION ALL SELECT identity_key FROM $events WHERE source = 'provenexpert' AND action = 'delete' AND identity_key = %s LIMIT 1",
				$key, $key
			) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'identity_lookup_failed' );
			}
			if ( $known ) {
				continue;
			}
			$start = $row['review_date'];
			$end = substr( $start, 0, 10 ) . ' 23:59:59';
			$legacy = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM $reviews WHERE source = 'provenexpert' AND source_review_id = '' AND review_date BETWEEN %s AND %s
				 UNION ALL SELECT id FROM $events WHERE source = 'provenexpert' AND action = 'delete' AND details = %s LIMIT 1",
				$start, $end, substr( $start, 0, 10 )
			) );
			if ( $wpdb->last_error || $legacy ) {
				throw new \RuntimeException( 'ambiguous_csv_overlap' );
			}
			$new[] = $row;
		}
		if ( ! $new ) {
			return 0;
		}
		$batch = wp_generate_uuid4();
		foreach ( $new as $row ) {
			insert_pending_review( $row, $batch, current_time( 'mysql', true ) );
		}
		audit( 'scrape', [
			'event_key' => $batch,
			'source' => 'provenexpert',
			'details' => wp_json_encode( [ 'new' => count( $new ) ] ),
		] );
		return count( $new );
	} );
}

function provenexpert_run( bool $preview, bool $resume = false ): array {
	if ( $preview ) {
		return provenexpert_run_unlocked( true, false );
	}
	$lock = PE_SYNC_STATE . '_lock';
	$token = claim_option_lock( $lock );
	if ( ! $token ) {
		return [ 'status' => 'busy' ];
	}
	try {
		return provenexpert_run_unlocked( false, $resume );
	} finally {
		release_option_lock( $lock, $token );
	}
}

function provenexpert_run_unlocked( bool $preview, bool $resume ): array {
	$state = get_option( PE_SYNC_STATE, [] );
	if ( ! $preview && ! $resume && 'csv_required' === ( $state['status'] ?? '' ) ) {
		return $state;
	}
	try {
		[ $profile, $cutoff ] = provenexpert_settings();
		if ( SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
			throw new \RuntimeException( 'schema_unavailable' );
		}
		$rows = provenexpert_parse( provenexpert_fetch( $profile ), $profile, $cutoff );
		if ( $preview ) {
			return [ 'status' => 'preview', 'candidates' => count( $rows ) ];
		}
		$state = [ 'status' => 'ok', 'new' => provenexpert_commit( $rows, $resume ) ];
	} catch ( \Throwable $error ) {
		$reason = $error instanceof \RuntimeException && preg_match( '/^[a-z0-9_]+$/D', $error->getMessage() )
			? $error->getMessage() : 'processing_error';
		$state = [ 'status' => 'csv_required', 'reason' => $reason ];
	}
	$state['checked_at_utc'] = current_time( 'mysql', true );
	if ( ! $preview ) {
		update_option( PE_SYNC_STATE, $state, false );
	}
	return $state;
}

function provenexpert_cli( array $args, array $options ): void {
	if ( isset( $options['apply'], $options['resume'] ) ) {
		\WP_CLI::error( 'Use either --apply or --resume.' );
	}
	$resume = isset( $options['resume'] );
	$result = provenexpert_run( ! $resume && ! isset( $options['apply'] ), $resume );
	\WP_CLI::line( wp_json_encode( $result ) );
	if ( 'csv_required' === $result['status'] ) {
		\WP_CLI::halt( 1 );
	}
}
