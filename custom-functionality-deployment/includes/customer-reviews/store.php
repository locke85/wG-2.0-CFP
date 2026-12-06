<?php

namespace WG_CFP\Customer_Reviews;

const SCHEMA_VERSION = '2';
const SCHEMA_OPTION = 'wg_cfp_reviews_schema';
const SETTINGS_OPTION = 'wg_cfp_reviews_settings';
const PREVIEW_TTL = 15 * MINUTE_IN_SECONDS;

function tables(): array {
	global $wpdb;
	return [ $wpdb->prefix . 'cfp_reviews', $wpdb->prefix . 'cfp_review_events' ];
}

function settings(): array {
	return (array) get_option( SETTINGS_OPTION, [] ) + [ 'enabled' => false, 'archive_noindex' => false, 'source_url' => '', 'google_review' => '', 'google_profile' => '', 'notification_email' => '', 'google_notification_location' => '' ];
}

function claim_option_lock( string $lock ): string {
	global $wpdb;
	$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $lock ) );
	if ( $current && (int) $current < time() - 300 ) {
		$wpdb->delete( $wpdb->options, [ 'option_name' => $lock, 'option_value' => $current ] );
	}
	$token = time() . ':' . wp_generate_uuid4();
	$claimed = $wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
		$lock, $token
	) );
	return 1 === $claimed ? $token : '';
}

function release_option_lock( string $lock, string $token ): void {
	global $wpdb;
	$wpdb->delete( $wpdb->options, [ 'option_name' => $lock, 'option_value' => $token ] );
}

function install_schema(): void {
	global $wpdb;
	if ( SCHEMA_VERSION === get_option( SCHEMA_OPTION ) ) {
		return;
	}
	$lock = SCHEMA_OPTION . '_lock';
	$token = claim_option_lock( $lock );
	if ( ! $token ) {
		throw new \RuntimeException( 'Die Bewertungsdatenbank wird gerade eingerichtet. Bitte erneut versuchen.' );
	}
	try {
		if ( SCHEMA_VERSION === get_option( SCHEMA_OPTION ) ) {
			return;
		}
		[ $reviews, $events ] = tables();
		$collation = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE $reviews (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			source varchar(32) NOT NULL,
			source_review_id varchar(191) NOT NULL DEFAULT '',
			source_url text NOT NULL,
			source_review_url text DEFAULT NULL,
			identity_key char(64) NOT NULL,
			content_hash char(64) NOT NULL,
			review_date datetime NOT NULL,
			rating decimal(3,2) NOT NULL,
			reviewer_name varchar(191) NOT NULL DEFAULT '',
			review_text text NOT NULL,
			owner_reply text NOT NULL,
			import_batch_id char(36) NOT NULL,
			first_imported_at datetime NOT NULL,
			last_seen_at datetime NOT NULL,
			status varchar(16) NOT NULL,
			live_identity char(64) DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY revision (source,identity_key,content_hash),
			UNIQUE KEY live_review (source,live_identity),
			KEY archive (status,source,review_date)
		) ENGINE=InnoDB $collation;" );
		dbDelta( "CREATE TABLE $events (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			event_key varchar(72) NOT NULL,
			action varchar(16) NOT NULL,
			source varchar(32) NOT NULL DEFAULT '',
			identity_key char(64) NOT NULL DEFAULT '',
			source_file_name varchar(191) NOT NULL DEFAULT '',
			source_file_checksum char(64) NOT NULL DEFAULT '',
			details longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_key (event_key),
			KEY review_event (source,identity_key,action)
		) ENGINE=InnoDB $collation;" );
		foreach ( [ $reviews, $events ] as $table ) {
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM $table" );
			if ( ! $columns || ( $table === $reviews && ! in_array( 'source_review_url', $columns, true ) ) ) {
				throw new \RuntimeException( 'Die Bewertungsdatenbank konnte nicht eingerichtet werden.' );
			}
		}
		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO $events (event_key, action, details, created_at) VALUES (%s, 'lock', '', %s)",
			'write-lock', current_time( 'mysql', true )
		) );
		if ( ! $wpdb->get_var( "SELECT id FROM $events WHERE event_key = 'write-lock'" ) ) {
			throw new \RuntimeException( 'Die Importsperre konnte nicht eingerichtet werden.' );
		}
		update_option( SCHEMA_OPTION, SCHEMA_VERSION, false );
	} finally {
		release_option_lock( $lock, $token );
	}
}

function must_write( $result ): void {
	if ( false === $result ) {
		throw new \RuntimeException( 'Die Datenbank konnte die Änderung nicht speichern. Bitte die Vorschau erneut prüfen.' );
	}
}

function transaction( callable $operation ) {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors( true );
	try {
		must_write( $wpdb->query( 'START TRANSACTION' ) );
		[ , $events ] = tables();
		// Serialize writers before any snapshot reads, including deletion and re-import.
		must_write( $wpdb->update( $events, [ 'created_at' => current_time( 'mysql', true ) ], [ 'event_key' => 'write-lock' ] ) );
		$result = $operation();
		must_write( $wpdb->query( 'COMMIT' ) );
		return $result;
	} catch ( \Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		throw $error;
	} finally {
		$wpdb->suppress_errors( $suppressed );
	}
}

function audit( string $action, array $fields = [] ): void {
	global $wpdb;
	[ , $events ] = tables();
	must_write( $wpdb->insert( $events, $fields + [
		'event_key' => wp_generate_uuid4(),
		'action' => $action,
		'details' => '',
		'created_at' => current_time( 'mysql', true ),
	] ) );
}

function classify( array $rows ): array {
	global $wpdb;
	[ $reviews, $events ] = tables();
	$seen = [];
	$classifications = [];
	foreach ( $rows as $line => $row ) {
		$identity = $row['identity_key'];
		$hash = $row['content_hash'];
		$deleted = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM $events WHERE source = %s AND identity_key = %s AND action = 'delete'",
			$row['source'], $identity
		) );
		$versions = $wpdb->get_col( $wpdb->prepare(
			"SELECT content_hash FROM $reviews WHERE source = %s AND identity_key = %s",
			$row['source'], $identity
		) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Die Vorschau konnte nicht mit dem Datenbestand abgeglichen werden.' );
		}
		if ( $deleted ) {
			$classifications[ $line ] = 'deleted';
		} elseif ( ! $versions && '' === $row['source_review_id'] && csv_overlaps_scraped_review( $row ) ) {
			throw new \RuntimeException( 'An diesem Datum liegt bereits ein ProvenExpert-Entwurf oder eine gelöschte Bewertung vor. Bitte die Quell-ID vor dem CSV-Import abgleichen.' );
		} elseif ( in_array( $hash, $versions, true ) || isset( $seen[ $identity ][ $hash ] ) ) {
			$classifications[ $line ] = 'duplicate';
		} else {
			$classifications[ $line ] = $versions || isset( $seen[ $identity ] ) ? 'changed' : 'new';
		}
		$seen[ $identity ][ $hash ] = true;
	}
	return $classifications;
}

function csv_overlaps_scraped_review( array $row ): bool {
	global $wpdb;
	[ $reviews, $events ] = tables();
	$date = substr( $row['review_date'], 0, 10 );
	$overlap = $wpdb->get_var( $wpdb->prepare(
		"SELECT r.id FROM $reviews r JOIN $events e ON r.import_batch_id = e.event_key
		 WHERE r.source = %s AND e.action = 'scrape' AND r.review_date BETWEEN %s AND %s
		 UNION ALL SELECT id FROM $events WHERE source = %s AND action = 'delete' AND details = %s LIMIT 1",
		$row['source'], $date . ' 00:00:00', $date . ' 23:59:59', $row['source'], $date
	) );
	if ( $wpdb->last_error ) {
		throw new \RuntimeException( 'Der Abgleich mit bereits importierten Bewertungen konnte nicht abgeschlossen werden.' );
	}
	return (bool) $overlap;
}

function import_summary( array $states, array $errors ): array {
	$counts = array_count_values( $states ) + [ 'new' => 0, 'changed' => 0, 'duplicate' => 0, 'deleted' => 0 ];
	$counts['errors'] = count( $errors );
	return $counts;
}

function confirm_import( string $batch, array $preview ): array {
	global $wpdb;
	[ $reviews ] = tables();
	return transaction( static function () use ( $wpdb, $reviews, $batch, $preview ) {
		// Inserting the unique batch key first makes repeat confirmation atomic.
		audit( 'import', [
			'event_key' => $batch,
			'source' => 'provenexpert',
			'source_file_name' => $preview['filename'],
			'source_file_checksum' => $preview['checksum'],
		] );
		$states = classify( $preview['rows'] );
		if ( $preview['states'] !== $states ) {
			throw new \RuntimeException( 'Der Bewertungsbestand hat sich geändert. Bitte eine neue Vorschau erstellen.' );
		}
		$now = current_time( 'mysql', true );
		foreach ( $preview['rows'] as $line => $row ) {
			$state = $states[ $line ];
			if ( 'deleted' === $state ) {
				continue;
			}
			if ( 'duplicate' === $state ) {
				$metadata = [ 'last_seen_at' => $now ];
				if ( ! empty( $row['source_review_url'] ) ) {
					$metadata['source_review_url'] = $row['source_review_url'];
				}
				must_write( $wpdb->update( $reviews, $metadata, [
					'source' => $row['source'], 'identity_key' => $row['identity_key'], 'content_hash' => $row['content_hash'],
				] ) );
				if ( isset( $metadata['source_review_url'] ) ) {
					sync_review_identity( $row );
				}
				if ( isset( $row['csv_details'] ) ) {
					$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $reviews WHERE source = %s AND identity_key = %s AND content_hash = %s", $row['source'], $row['identity_key'], $row['content_hash'] ) );
					save_review_csv_details( (int) $id, $row['csv_details'] );
				}
				continue;
			}
			insert_pending_review( $row, $batch, $now, 'new' === $state );
		}
		$summary = import_summary( $states, $preview['errors'] );
		[ , $events ] = tables();
		must_write( $wpdb->update( $events, [
			'details' => wp_json_encode( [ 'counts' => $summary, 'errors' => $preview['errors'] ] ),
		], [ 'event_key' => $batch ] ) );
		return $summary;
	} );
}

function insert_pending_review( array $row, string $batch, string $now, bool $is_new = true ): void {
	global $wpdb;
	[ $reviews ] = tables();
	$details = $row['csv_details'] ?? [];
	unset( $row['csv_details'] );
	must_write( $wpdb->insert( $reviews, $row + [
		'import_batch_id' => $batch,
		'first_imported_at' => $now,
		'last_seen_at' => $now,
		'status' => 'pending',
		'created_at' => $now,
		'updated_at' => $now,
	] ) );
	$id = (int) $wpdb->insert_id;
	sync_review_identity( $row );
	if ( $is_new ) {
		queue_review_notification( $id, $row['source'] );
	}
	if ( $details ) {
		save_review_csv_details( $id, $details );
	}
}

function save_review_csv_details( int $row_id, array $details ): void {
	$post = review_posts_registered() ? review_post_for_row( $row_id ) : null;
	if ( $post && $details !== get_post_meta( $post->ID, '_cfp_review_csv_details', true ) ) {
		must_write( update_post_meta( $post->ID, '_cfp_review_csv_details', wp_slash( $details ) ) );
	}
}

function moderate( int $id, string $action ): void {
	global $wpdb;
	[ $reviews ] = tables();
	transaction( static function () use ( $wpdb, $reviews, $id, $action ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $reviews WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			throw new \RuntimeException( 'Diese Bewertung ist nicht mehr verfügbar.' );
		}
		$identity = [ 'source' => $row['source'], 'identity_key' => $row['identity_key'] ];
		$now = current_time( 'mysql', true );
		if ( 'delete' === $action ) {
			if ( review_posts_registered() ) {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $reviews WHERE source = %s AND identity_key = %s", $identity['source'], $identity['identity_key'] ) );
				if ( $wpdb->last_error ) {
					throw new \RuntimeException( 'Die Review-Beiträge konnten nicht gelesen werden.' );
				}
				foreach ( $ids as $row_id ) {
					$post = review_post_for_row( (int) $row_id );
					if ( $post && ! wp_delete_post( $post->ID, true ) ) {
						throw new \RuntimeException( 'Der Review-Beitrag konnte nicht gelöscht werden.' );
					}
				}
			}
			must_write( $wpdb->delete( $reviews, $identity ) );
		} elseif ( 'anonymize' === $action && '' !== $row['reviewer_name'] ) {
			must_write( $wpdb->update( $reviews, [ 'reviewer_name' => '', 'updated_at' => $now ], $identity ) );
		} elseif ( 'deactivate' === $action && 'published' === $row['status'] ) {
			must_write( $wpdb->update( $reviews, [ 'status' => 'inactive', 'live_identity' => null, 'updated_at' => $now ], [ 'id' => $id ] ) );
		} elseif ( 'publish' === $action && in_array( $row['status'], [ 'pending', 'inactive' ], true ) ) {
			must_write( $wpdb->update(
				$reviews, [ 'status' => 'inactive', 'live_identity' => null, 'updated_at' => $now ],
				[ 'source' => $row['source'], 'live_identity' => $row['identity_key'] ]
			) );
			must_write( $wpdb->update( $reviews, [ 'status' => 'published', 'live_identity' => $row['identity_key'], 'updated_at' => $now ], [ 'id' => $id ] ) );
		} else {
			throw new \RuntimeException( 'Diese Aktion ist für den aktuellen Status nicht verfügbar.' );
		}
		if ( 'delete' === $action && 'provenexpert' === $row['source'] && ! review_row_is_manual( $row ) ) {
			$identity['details'] = substr( $row['review_date'], 0, 10 );
		}
		if ( 'delete' !== $action ) {
			sync_review_identity( $identity );
		}
		audit( $action, $identity );
	} );
}
