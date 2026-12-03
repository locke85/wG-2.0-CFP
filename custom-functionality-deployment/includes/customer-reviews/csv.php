<?php

namespace WG_CFP\Customer_Reviews;

const MAX_UPLOAD = 1024 * 1024;
const MAX_ROWS = 1000;

function read_csv( string $path, string $source_url, bool $keep_names ): array {
	$bytes = file_get_contents( $path, false, null, 0, MAX_UPLOAD + 1 );
	if ( false === $bytes || strlen( $bytes ) > MAX_UPLOAD || false !== strpos( $bytes, "\0" ) ) {
		throw new \RuntimeException( 'Die Datei konnte nicht als CSV gelesen werden.' );
	}
	if ( ! preg_match( '//u', $bytes ) ) {
		$bytes = iconv( 'Windows-1252', 'UTF-8', $bytes );
		if ( false === $bytes ) {
			throw new \RuntimeException( 'Die Zeichencodierung der CSV-Datei ist ungültig.' );
		}
	}
	$stream = fopen( 'php://memory', 'w+' );
	fwrite( $stream, preg_replace( '/^\xEF\xBB\xBF/', '', $bytes ) );
	try {
		return parse_csv( $stream, $source_url, $keep_names );
	} finally {
		fclose( $stream );
	}
}

function parse_csv( $stream, string $source_url, bool $keep_names ): array {
	$columns = [
		'date' => [ 'erstellungsdatum', 'bewertungsdatum', 'review_date' ],
		'rating' => [ 'gesamtbewertung', 'rating' ],
		'text' => [ 'erfahrungsbericht', 'review_text' ],
		'name' => [ 'bewerter', 'reviewer_name' ],
		'reply' => [ 'kommentar', 'owner_reply' ],
		'id' => [ 'bewertungs-id', 'source_review_id' ],
		'url' => [ 'bewertungslink', 'source_review_url' ],
		'scores' => [ 'bewertungen' ],
		'recommended' => [ 'empfohlen' ],
		'survey' => [ 'umfrage' ],
	];
	foreach ( [ ';', ',', "\t" ] as $delimiter ) {
		rewind( $stream );
		$header = array_map( static fn( $value ) => strtolower( trim( (string) $value ) ), fgetcsv( $stream, 0, $delimiter, '"', '' ) ?: [] );
		$mapping = [];
		foreach ( $columns as $field => $names ) {
			$matches = array_keys( array_intersect( $header, $names ) );
			if ( count( $matches ) > 1 ) {
				throw new \RuntimeException( 'Die CSV enthält mehrdeutige Spaltenüberschriften.' );
			}
			$mapping[ $field ] = $matches[0] ?? null;
		}
		if ( isset( $mapping['date'], $mapping['rating'], $mapping['text'] ) ) {
			break;
		}
	}
	if ( ! isset( $mapping['date'], $mapping['rating'], $mapping['text'] ) ) {
		throw new \RuntimeException( 'Datum, Gesamtbewertung oder Erfahrungsbericht fehlt in der Kopfzeile.' );
	}

	$rows = [];
	$errors = [];
	for ( $line = 2; false !== ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '' ) ); ++$line ) {
		if ( $line > MAX_ROWS + 1 ) {
			throw new \RuntimeException( 'Die CSV enthält zu viele Datensätze.' );
		}
		if ( [ null ] === $cells ) {
			continue;
		}
		if ( count( $cells ) !== count( $header ) ) {
			$errors[ $line ] = 'Die Spaltenzahl stimmt nicht.';
			continue;
		}
		$value = static fn( string $field ): string => isset( $mapping[ $field ] ) ? trim( (string) $cells[ $mapping[ $field ] ] ) : '';
		$date = normalize_date( $value( 'date' ) );
		$rating = str_replace( ',', '.', $value( 'rating' ) );
		$source_id = sanitize_text_field( $value( 'id' ) );
		if ( ! $date || ! preg_match( '/^[1-5](?:\.\d{1,2})?$/D', $rating ) || (float) $rating > 5 || strlen( $source_id ) > 191 ) {
			$errors[ $line ] = 'Datum, Sterne oder Quell-ID sind ungültig.';
			continue;
		}
		$name = sanitize_text_field( $value( 'name' ) );
		if ( in_array( strtolower( $name ), [ 'anonym', 'anonymous' ], true ) ) {
			$name = '';
		}
		$text = clean_review_text( $value( 'text' ) );
		$reply = clean_review_text( $value( 'reply' ) );
		if ( strlen( $name ) > 191 || strlen( $text ) > 50000 || strlen( $reply ) > 50000 ) {
			$errors[ $line ] = 'Ein Bewertungsfeld ist zu lang.';
			continue;
		}
		$identity = hash( 'sha256', $source_id ? 'id:' . $source_id : 'date:' . $date );
		$row = [
			'source'           => 'provenexpert',
			'source_review_id' => $source_id,
			'source_url'       => $source_url,
			'identity_key'     => $identity,
			'review_date'      => $date,
			'rating'           => number_format( (float) $rating, 2, '.', '' ),
			'reviewer_name'    => $keep_names ? $name : '',
			'review_text'      => $text,
			'owner_reply'      => $reply,
		];
		$row['content_hash'] = hash( 'sha256', serialize( $row ) );
		$details = array_filter( [
			'survey' => sanitize_text_field( $value( 'survey' ) ),
			'recommended' => sanitize_text_field( $value( 'recommended' ) ),
			'scores' => csv_review_scores( $value( 'scores' ) ),
		] );
		if ( $details ) {
			$row['csv_details'] = $details;
		}
		$raw_url = $value( 'url' );
		if ( '' !== $raw_url ) {
			$review_url = allowed_url( $raw_url, [ 'provenexpert.com', 'www.provenexpert.com' ] );
			if ( ! $review_url || untrailingslashit( $review_url ) === untrailingslashit( $source_url ) ) {
				$errors[ $line ] = 'Die Adresse der Einzelbewertung ist ungültig.';
				continue;
			}
			$row['source_review_url'] = $review_url;
		}
		$rows[ $line ] = $row;
	}
	// A timestamp alone cannot disambiguate different reviews in the same export.
	$by_identity = [];
	foreach ( $rows as $line => $row ) {
		if ( '' === $row['source_review_id'] ) {
			$by_identity[ $row['identity_key'] ][ $row['content_hash'] ][] = $line;
		}
	}
	foreach ( $by_identity as $versions ) {
		if ( count( $versions ) < 2 ) {
			continue;
		}
		foreach ( array_merge( ...array_values( $versions ) ) as $line ) {
			unset( $rows[ $line ] );
			$errors[ $line ] = 'Gleicher Zeitpunkt für verschiedene Bewertungen ohne Quell-ID.';
		}
	}
	ksort( $errors );
	return [ 'rows' => $rows, 'errors' => $errors ];
}

function csv_review_scores( string $raw ): array {
	// ProvenExpert omits separators between nested criteria. Read each label and score pair independently.
	preg_match_all( '~\[\s*("(?:[^"\\\\]|\\\\.)*")\s*,\s*"([0-5](?:\.[0-9]{1,2})?)"\s*(?=[,\]])~u', $raw, $matches, PREG_SET_ORDER );
	$scores = [];
	foreach ( $matches as [ , $label, $score ] ) {
		$label = sanitize_text_field( json_decode( $label ) ?? '' );
		if ( '' !== $label && (float) $score <= 5 ) {
			$scores[] = [ $label, (float) $score ];
		}
	}
	return $scores;
}

function normalize_date( string $input ): string {
	foreach ( [ 'd.m.Y H:i', 'd.m.Y', 'Y-m-d H:i:s', 'Y-m-d' ] as $format ) {
		$date = \DateTimeImmutable::createFromFormat( '!' . $format, $input );
		if ( $date && $date->format( $format ) === $input ) {
			return $date->format( 'Y-m-d H:i:s' );
		}
	}
	return '';
}

function clean_review_text( string $text ): string {
	return trim( wp_strip_all_tags( str_replace( [ "\r\n", "\r" ], "\n", $text ) ) );
}
