<?php

namespace WG_CFP\Customer_Reviews;

const ADMIN_PAGE = 'cfp-customer-reviews';

function register_admin_page(): void {
	add_submenu_page(
		review_posts_registered() ? 'edit.php?post_type=reviews' : null,
		'Bewertungsimport und Einstellungen', 'Import und Einstellungen',
		'manage_options', ADMIN_PAGE, __NAMESPACE__ . '\render_admin'
	);
}

function admin_page_url( array $args = [] ): string {
	return add_query_arg( $args + [ 'page' => ADMIN_PAGE ], admin_url( settings()['enabled'] && review_posts_registered() ? 'edit.php?post_type=reviews' : 'admin.php' ) );
}

add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__, 2 ) . '/custom-functionality.php' ), static function ( array $links ): array {
	if ( current_user_can( 'manage_options' ) ) {
		$links[] = '<a href="' . esc_url( admin_page_url() ) . '">Bewertungen</a>';
	}
	return $links;
} );

add_action( 'admin_init', static function (): void {
	global $pagenow;
	if ( ! current_user_can( 'manage_options' ) || ADMIN_PAGE !== input( $_GET, 'page' ) ) {
		return;
	}
	$row_id = absint( input( $_GET, 'edit_review' ) );
	if ( $row_id && review_posts_registered() ) {
		$post = review_post_for_row( $row_id );
		if ( $post ) {
			wp_safe_redirect( get_edit_post_link( $post->ID, 'raw' ) );
			exit;
		}
	}
	if ( 'tools.php' === $pagenow ) {
		wp_safe_redirect( admin_page_url() );
		exit;
	}
} );

function input( array $data, string $key ): string {
	return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? wp_unslash( $data[ $key ] ) : '';
}

function preview_key( string $batch ): string {
	return 'wg_cfp_review_' . get_current_user_id() . '_' . $batch;
}

function allowed_url( string $raw, array $hosts, string $type = '' ): string {
	$url = esc_url_raw( trim( $raw ), [ 'https' ] );
	$parts = wp_parse_url( $url );
	if ( ! $parts || 'https' !== ( $parts['scheme'] ?? '' ) || ! in_array( strtolower( $parts['host'] ?? '' ), $hosts, true )
		|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
		return '';
	}
	if ( 'write' === $type ) {
		$path = $parts['path'] ?? '';
		$query = [];
		parse_str( $parts['query'] ?? '', $query );
		$host = strtolower( $parts['host'] );
		if ( 'g.page' === $host && preg_match( '~^/r/[^/]+/review/?$|^/[^/]+/review/?$~D', $path ) ) {
			return $url;
		}
		if ( in_array( $host, [ 'search.google.com', 'www.google.com' ], true ) && '/local/writereview' === $path
			&& is_string( $query['placeid'] ?? null ) && preg_match( '/^[A-Za-z0-9_-]+$/D', $query['placeid'] ) ) {
			return $url;
		}
		return '';
	}
	return $url;
}

function review_source_links(): array {
	return [
		'manual' => [ wp_parse_url( home_url(), PHP_URL_HOST ) ],
		'google' => [ 'g.page', 'google.com', 'www.google.com', 'maps.google.com', 'www.google.de', 'maps.app.goo.gl', 'share.google' ],
		'provenexpert' => [ 'provenexpert.com', 'www.provenexpert.com' ],
	];
}

function review_source_and_link( string $source, string $raw_url, bool $manual ): array {
	$hosts = review_source_links();
	if ( ! isset( $hosts[ $source ] ) ) {
		throw new \RuntimeException( 'Bitte wähle eine gültige Bewertungsquelle.' );
	}
	$url = trim( $raw_url );
	$link = allowed_url( $url, $hosts[ $source ] );
	if ( $manual && 'manual' === $source && '' !== $url && '' === $link ) {
		foreach ( [ 'google', 'provenexpert' ] as $platform ) {
			$link = allowed_url( $url, $hosts[ $platform ] );
			if ( '' !== $link ) {
				return [ $platform, $link ];
			}
		}
	}
	if ( '' !== $url && '' === $link ) {
		throw new \RuntimeException( 'Bitte gib einen gültigen HTTPS-Link zur ausgewählten Bewertungsquelle ein.' );
	}
	return [ $source, $link ?: null ];
}

function save_settings(): void {
	persist_review_settings( [
		'enabled' => '1' === input( $_POST, 'enabled' ),
		'archive_noindex' => '1' === input( $_POST, 'archive_noindex' ),
		'source_url' => input( $_POST, 'source_url' ),
		'google_review' => input( $_POST, 'google_review' ),
		'google_profile' => input( $_POST, 'google_profile' ),
		'notification_email' => input( $_POST, 'notification_email' ),
		'google_notification_location' => input( $_POST, 'google_notification_location' ),
	] );
	if ( settings()['enabled'] && isset( $_POST['google_baseline_count'], $_POST['google_baseline_rating'] ) ) {
		save_google_review_baseline( (int) input( $_POST, 'google_baseline_count' ), (float) input( $_POST, 'google_baseline_rating' ) );
		do_action( 'wg_cfp_reviews_visibility_changed' );
	}
}

function persist_review_settings( array $settings ): void {
	$values = [
		'enabled' => $settings['enabled'],
		'archive_noindex' => $settings['archive_noindex'],
		'source_url' => allowed_url( $settings['source_url'], [ 'provenexpert.com', 'www.provenexpert.com' ] ),
		'google_review' => allowed_url( $settings['google_review'], [ 'g.page', 'search.google.com', 'www.google.com' ], 'write' ),
		'google_profile' => allowed_url( $settings['google_profile'], [ 'g.page', 'www.google.com', 'maps.google.com', 'maps.app.goo.gl', 'www.google.de', 'share.google' ] ),
	];
	$email = trim( $settings['notification_email'] ?? '' );
	if ( '' !== $email && ! is_email( $email ) ) {
		throw new \RuntimeException( 'Bitte eine gültige E-Mail-Adresse für Bewertungsbenachrichtigungen angeben.' );
	}
	$values['notification_email'] = $email;
	$location = trim( $settings['google_notification_location'] ?? '' );
	if ( '' !== $location && ! preg_match( '~^locations/[0-9]+$~D', $location ) ) {
		throw new \RuntimeException( 'Bitte eine gültige Google-Standort-ID im Format locations/123 eingeben.' );
	}
	$values['google_notification_location'] = $location;

	foreach ( [ 'source_url', 'google_review', 'google_profile' ] as $key ) {
		if ( '' !== trim( $settings[ $key ] ) && '' === $values[ $key ] ) {
			throw new \RuntimeException( 'Bitte eine gültige ProvenExpert-Profiladresse und einen direkten Google-Rezensionslink verwenden.' );
		}
	}
	if ( $values['enabled'] ) {
		install_schema();
		if ( $location ) {
			register_google_review_reader_role();
		}
	}
	update_option( SETTINGS_OPTION, $values, false );
	schedule_review_automation();
	if ( $values['enabled'] ) {
		register_review_post_type();
		backfill_review_posts();
	}
	do_action( 'wg_cfp_reviews_visibility_changed' );
}

function register_review_settings(): void {
	register_rest_route( 'wg-cfp/v1', '/review-settings', [
		'methods' => 'PUT',
		'permission_callback' => static fn() => current_user_can( 'manage_options' ),
		'args' => [
			'enabled' => [ 'type' => 'boolean' ],
			'archive_noindex' => [ 'type' => 'boolean' ],
			'source_url' => [ 'type' => 'string' ],
			'google_review' => [ 'type' => 'string' ],
			'google_profile' => [ 'type' => 'string' ],
			'notification_email' => [ 'type' => 'string' ],
			'google_notification_location' => [ 'type' => 'string' ],
			'google_baseline_count' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000 ],
			'google_baseline_rating' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 5 ],
		],
		'callback' => static function ( \WP_REST_Request $request ) {
			try {
				persist_review_settings( array_intersect_key( $request->get_params(), settings() ) + settings() );
				$result = settings();
				$result['next_notification_check'] = wp_next_scheduled( REVIEW_NOTIFICATION_HOOK ) ?: null;
				$result['next_provenexpert_check'] = wp_next_scheduled( PE_SYNC_HOOK ) ?: null;
				if ( $result['enabled'] && review_posts_registered() ) {
					if ( $request->has_param( 'google_baseline_count' ) && $request->has_param( 'google_baseline_rating' ) ) {
						save_google_review_baseline( $request['google_baseline_count'], $request['google_baseline_rating'] );
						do_action( 'wg_cfp_reviews_visibility_changed' );
					}
					$result['google_baseline'] = google_review_baseline();
					$result['review_inventory'] = review_totals( true );
					$counts = wp_count_posts( REVIEW_POST_TYPE );
					$result['review_posts'] = [ 'published' => (int) $counts->publish, 'pending' => (int) $counts->pending, 'inactive' => (int) $counts->draft ];
				}
				return rest_ensure_response( $result );
			} catch ( \RuntimeException $error ) {
				return new \WP_Error( 'cfp_review_settings_error', $error->getMessage(), [ 'status' => 400 ] );
			}
		},
	] );
}

function build_preview( array $file, array $settings, bool $keep_names ): array {
	$name = (string) ( $file['name'] ?? '' );
	$path = (string) ( $file['tmp_name'] ?? '' );
	if ( UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_uploaded_file( $path )
		|| filesize( $path ) > MAX_UPLOAD || 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) )
		|| ! in_array( ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $path ), [ 'text/plain', 'text/csv', 'text/tab-separated-values', 'application/csv', 'application/vnd.ms-excel' ], true ) ) {
		throw new \RuntimeException( 'Bitte eine gültige CSV-Datei mit höchstens 1 MB hochladen.' );
	}
	if ( '' === $settings['source_url'] ) {
		throw new \RuntimeException( 'Bitte zuerst die ProvenExpert-Profiladresse speichern.' );
	}
	$preview = read_csv( $path, $settings['source_url'], $keep_names );
	$preview['filename'] = substr( sanitize_file_name( $name ), 0, 191 );
	$preview['checksum'] = hash_file( 'sha256', $path );
	$preview['states'] = classify( $preview['rows'] );
	return $preview;
}

function handle_admin_action(): void {
	if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( 'Zugriff verweigert.', '', [ 'response' => 403 ] );
	}
	$command = sanitize_key( input( $_POST, 'command' ) );
	check_admin_referer( 'wg_cfp_reviews_' . $command );
	$user = get_current_user_id();
	$batch = input( $_POST, 'batch' );
	$redirect = [];
	$return_to = null;
	try {
		if ( 'settings' === $command ) {
			save_settings();
		} else {
			$settings = settings();
			if ( ! $settings['enabled'] ) {
				throw new \RuntimeException( 'Bitte zuerst die Bewertungsverwaltung aktivieren.' );
			}
			install_schema();
			switch ( $command ) {
				case 'preview':
					$preview = build_preview( $_FILES['reviews'] ?? [], $settings, '1' === input( $_POST, 'keep_names' ) );
					$batch = wp_generate_uuid4();
					if ( ! set_transient( preview_key( $batch ), $preview, PREVIEW_TTL ) ) {
						throw new \RuntimeException( 'Die Vorschau konnte nicht gespeichert werden.' );
					}
					$redirect['batch'] = $batch;
					break;
				case 'confirm':
				case 'cancel':
					$preview = wp_is_uuid( $batch, 4 ) ? get_transient( preview_key( $batch ) ) : false;
					if ( ! $preview ) {
						throw new \RuntimeException( 'Die Vorschau ist abgelaufen. Bitte die CSV erneut hochladen.' );
					}
					if ( 'confirm' === $command ) {
						$summary = confirm_import( $batch, $preview );
						set_transient( 'wg_cfp_review_notice_' . $user, [ 'success', summary_text( $summary ) ], MINUTE_IN_SECONDS );
					}
					delete_transient( preview_key( $batch ) );
					break;
				case 'publish':
				case 'deactivate':
				case 'anonymize':
				case 'delete':
					$row_id = absint( input( $_POST, 'review_id' ) );
					$post = review_post_for_row( $row_id );
					$return_to = $post ? get_edit_post_link( $post->ID, 'raw' ) : null;
					if ( in_array( $command, [ 'publish', 'delete' ], true ) && '1' !== input( $_POST, 'acknowledge' ) ) {
						throw new \RuntimeException( 'Bitte die Aktion ausdrücklich bestätigen.' );
					}
					moderate( $row_id, $command );
					if ( 'delete' === $command ) {
						$return_to = admin_url( 'edit.php?post_type=reviews' );
					}
					set_transient( 'wg_cfp_review_notice_' . $user, [ 'success', 'Die Bewertungsaktion wurde ausgeführt.' ], MINUTE_IN_SECONDS );
					do_action( 'wg_cfp_reviews_visibility_changed' );
					break;
				case 'csv':
				case 'json':
					export_reviews( $command );
					break;
				default:
					throw new \RuntimeException( 'Diese Aktion ist nicht verfügbar.' );
			}
		}
	} catch ( \RuntimeException $error ) {
		set_transient( 'wg_cfp_review_notice_' . $user, [ 'error', $error->getMessage() ], MINUTE_IN_SECONDS );
	}
	wp_safe_redirect( $return_to ?: admin_page_url( $redirect ) );
	exit;
}

function summary_text( array $counts ): string {
	return sprintf(
		'%d neu, %d geändert, %d bereits vorhanden, %d zuvor gelöscht, %d fehlerhaft.',
		$counts['new'], $counts['changed'], $counts['duplicate'], $counts['deleted'], $counts['errors']
	);
}

function form_start( string $command, bool $upload = false ): void {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $upload ? ' enctype="multipart/form-data"' : '' ) . '>';
	echo '<input type="hidden" name="action" value="wg_cfp_reviews"><input type="hidden" name="command" value="' . esc_attr( $command ) . '">';
	wp_nonce_field( 'wg_cfp_reviews_' . $command );
}

function form_end( string $label ): void {
	submit_button( $label, 'secondary', 'submit', false );
	echo '</form>';
}

function render_admin(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = settings();
	echo '<div class="wrap"><h1>Bewertungsimport und Einstellungen</h1>';
	form_start( 'settings' );
	echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked( $settings['enabled'], true, false ) . '> Bewertungsverwaltung für diese Website aktivieren</label></p>';
	echo '<p><label><input type="checkbox" name="archive_noindex" value="1" ' . checked( $settings['archive_noindex'], true, false ) . '> Bewertungsarchiv vor der Aufnahme in Suchmaschinen verbergen</label></p>';
	foreach ( [ 'source_url' => 'ProvenExpert-Profiladresse', 'google_review' => 'Direkter Google-Rezensionslink', 'google_profile' => 'Öffentliche Google-Bewertungsansicht' ] as $key => $label ) {
		echo '<p><label>' . esc_html( $label ) . ' <input type="url" class="regular-text" name="' . esc_attr( $key ) . '" value="' . esc_attr( $settings[ $key ] ) . '"></label></p>';
	}
	echo '<p><label>E-Mail für neue Bewertungen <input type="email" class="regular-text" name="notification_email" value="' . esc_attr( $settings['notification_email'] ) . '"></label></p>';
	echo '<p><label>Google-Standort für Bewertungsmeldungen <input type="text" class="regular-text" name="google_notification_location" value="' . esc_attr( $settings['google_notification_location'] ) . '" placeholder="locations/123"></label></p>';
	if ( $settings['enabled'] && review_posts_registered() ) {
		$base = google_review_baseline();
		echo '<fieldset><legend>Externe Google-Basis</legend><p><label>Anzahl <input type="number" min="0" max="1000000" name="google_baseline_count" value="' . esc_attr( (string) $base['count'] ) . '"></label> <label>Durchschnitt <input type="number" min="0" max="5" step="0.01" name="google_baseline_rating" value="' . esc_attr( (string) $base['rating'] ) . '"></label></p></fieldset>';
		$inventory = review_totals( true );
		if ( $inventory && $inventory['count'] ) {
			echo '<p>Bestand einschließlich ausstehender Reviews: ' . esc_html( review_totals_label( $inventory ) ) . '</p>';
		}
	}
	form_end( 'Einstellungen speichern' );
	if ( $settings['enabled'] ) {
		if ( SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
			echo '<p>Bitte die Einstellungen speichern, um die Datenbank einzurichten.</p>';
		} else {
			$sync = get_option( PE_SYNC_STATE, [] );
			if ( 'csv_required' === ( $sync['status'] ?? '' ) ) {
				echo '<div class="notice notice-warning"><p>Der automatische ProvenExpert-Abruf ist pausiert. Bitte unten den manuellen CSV-Import verwenden.</p></div>';
			}
			render_import();
			echo '<hr><h2>Bewertungen exportieren</h2>';
			foreach ( [ 'csv', 'json' ] as $type ) {
				form_start( $type );
				form_end( strtoupper( $type ) . ' herunterladen' );
			}
			render_import_log();
		}
	}
	echo '</div>';
}

function review_edit_row( int $row_id ): array {
	global $wpdb;
	[ $reviews ] = tables();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $reviews WHERE id = %d", $row_id ), ARRAY_A );
	if ( ! $row ) {
		throw new \RuntimeException( 'Diese Bewertung ist nicht mehr verfügbar.' );
	}
	return $row;
}

function review_edit_token( array $row, string $title ): string {
	return hash( 'sha256', serialize( [ $row['id'], $row['status'], $row['source'], $row['review_date'], $row['rating'], $row['reviewer_name'], $row['review_text'], $row['owner_reply'], $row['source_review_url'], $title, review_title( $row ) ] ) );
}

function review_edit_title_value( array $row, \WP_Post $post ): string {
	return trim( $post->post_title ) ?: review_title( $row );
}

function save_review_edit( int $row_id, array $input ): void {
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) || ! settings()['enabled'] || ! review_posts_registered() ) {
		throw new \RuntimeException( 'Die Einzelbearbeitung ist nicht verfügbar.' );
	}
	[ $reviews ] = tables();
	transaction( static function () use ( $wpdb, $reviews, $row_id, $input ) {
		$row = review_edit_row( $row_id );
		$post = review_post_for_row( $row_id );
		if ( ! $post ) {
			throw new \RuntimeException( 'Der Review-Beitrag fehlt.' );
		}
		$old_title = (string) get_post_meta( $post->ID, '_cfp_review_editorial_title', true );
		if ( ! hash_equals( review_edit_token( $row, $old_title ), input( $input, 'edit_token' ) ) ) {
			throw new \RuntimeException( 'Die Bewertung wurde inzwischen geändert. Bitte prüfe die neu geladenen Werte.' );
		}
		$title = '1' === input( $input, 'auto_title' ) ? '' : sanitize_text_field( input( $input, 'review_title' ) );
		$name = sanitize_text_field( input( $input, 'reviewer_name' ) );
		if ( '' === $old_title && $title === sanitize_text_field( review_edit_title_value( $row, $post ) ) ) {
			$title = '';
		}
		if ( '' === $row['reviewer_name'] && 'Anonym' === $name ) {
			$name = '';
		}
		$text = clean_review_text( input( $input, 'review_text' ) );
		$reply = clean_review_text( input( $input, 'owner_reply' ) );
		if ( strlen( $title ) > 640 || strlen( $name ) > 191 || strlen( $text ) > 50000 || strlen( $reply ) > 50000 ) {
			throw new \RuntimeException( 'Ein Bewertungsfeld ist zu lang.' );
		}
		$manual = review_row_is_manual( $row );
		$source = $manual && isset( $input['source'] ) ? input( $input, 'source' ) : $row['source'];
		[ $source, $url ] = review_source_and_link( $source, input( $input, 'source_review_url' ), $manual );

		$changes = [
			'reviewer_name' => $name,
			'review_text' => $text,
			'owner_reply' => $reply,
			'source_review_url' => $url,
		];
		if ( $manual && $source !== $row['source'] ) {
			$changes['source'] = $source;
			$changes['source_review_id'] = 'manual:' . $post->ID;
		}
		if ( $manual && isset( $input['rating'] ) ) {
			$changes['rating'] = manual_review_rating( input( $input, 'rating' ) );
		}
		if ( $manual && isset( $input['review_date'] ) ) {
			$changes['review_date'] = manual_review_date( input( $input, 'review_date' ) );
		}
		if ( $title === $old_title && $post->post_title === ( $title ?: review_title( $changes + $row ) ) && $changes === array_replace( $changes, array_intersect_key( $row, $changes ) ) ) {
			return;
		}
		$changes['updated_at'] = current_time( 'mysql', true );
		must_write( $wpdb->update( $reviews, $changes, [ 'id' => $row_id ] ) );
		sync_review_post( $changes + $row, $title );
		audit( 'edit', [ 'source' => $source, 'identity_key' => $row['identity_key'] ] );
	} );
	do_action( 'wg_cfp_reviews_visibility_changed' );
}

function render_review_notice(): void {
	$screen = get_current_screen();
	if ( ! $screen || ! current_user_can( 'manage_options' ) || ( REVIEW_POST_TYPE !== $screen->post_type && ADMIN_PAGE !== input( $_GET, 'page' ) ) ) {
		return;
	}
	$key = 'wg_cfp_review_notice_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( $notice ) {
		delete_transient( $key );
		wp_admin_notice( $notice[1], [ 'type' => $notice[0], 'dismissible' => true ] );
	}
}
add_action( 'admin_notices', __NAMESPACE__ . '\render_review_notice' );

function render_review_fields_box( \WP_Post $post ): void {
	$new = is_unlinked_review_draft( $post );
	$manual = $new || review_post_is_manual( $post );
	foreach ( REVIEW_FIELDS as $field => [ , $label ] ) {
		$value = (string) get_post_meta( $post->ID, '_cfp_review_' . $field, true );
		if ( $manual && 'source' === $field ) {
			echo '<p><label for="cfp-review-source">Quelle</label><br><select id="cfp-review-source" name="cfp_review_source">';
			foreach ( array_keys( review_source_links() ) as $source ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $source ), selected( $value ?: 'manual', $source, false ), esc_html( source_label( $source ) ) );
			}
			echo '</select></p>';
			continue;
		}
		if ( $manual && 'rating' === $field ) {
			echo '<p><label for="cfp-review-rating">Sterne</label><br><input type="number" id="cfp-review-rating" name="cfp_review_rating" min="1" max="5" step="0.01" value="' . esc_attr( $value ) . '" required></p>';
			continue;
		}
		printf( '<p><label for="cfp-review-%1$s">%2$s</label><br><input type="text" id="cfp-review-%1$s" class="regular-text" value="%3$s" readonly></p>',
			esc_attr( $field ), esc_html( $label ), esc_attr( review_field_display( $field, $value ) )
		);
	}
	echo '<p><label><input type="checkbox" name="cfp_auto_title" value="1"> Titel beim Speichern aus dem Bewertungstext erzeugen</label></p>';
	$name = (string) get_post_meta( $post->ID, '_cfp_review_name', true );
	$reply = (string) get_post_meta( $post->ID, '_cfp_review_reply', true );
	$original = (string) get_post_meta( $post->ID, '_cfp_review_original', true );
	echo '<p><label for="cfp-review-name">Anzeigename</label><br><input type="text" class="regular-text" id="cfp-review-name" name="cfp_review_name" maxlength="191" value="' . esc_attr( '' === $name ? 'Anonym' : $name ) . '"></p>';
	echo '<p><label for="cfp-review-reply">Antwort</label><br><textarea class="large-text" rows="4" id="cfp-review-reply" name="cfp_review_reply">' . esc_textarea( $reply ) . '</textarea></p>';
	echo '<p><label for="cfp-review-original">Original-Link</label><br><input type="url" class="large-text" id="cfp-review-original" name="cfp_review_original" value="' . esc_attr( $original ) . '"></p>';
	$profile = (string) get_post_meta( $post->ID, '_cfp_review_profile', true );
	if ( $profile ) {
		echo '<p><a href="' . esc_url( $profile ) . '">Profil bei der Bewertungsplattform</a></p>';
	}
	$details = get_post_meta( $post->ID, '_cfp_review_csv_details', true );
	if ( is_array( $details ) ) {
		echo '<h3>ProvenExpert-Details</h3>';
		foreach ( [ 'survey' => 'Umfrage', 'recommended' => 'Empfohlen' ] as $key => $label ) {
			if ( ! empty( $details[ $key ] ) ) {
				echo '<p>' . esc_html( $label . ' · ' . $details[ $key ] ) . '</p>';
			}
		}
		if ( ! empty( $details['scores'] ) ) {
			echo '<ul>';
			foreach ( $details['scores'] as [ $label, $score ] ) {
				echo '<li>' . esc_html( $label . ' · ' . $score . ' / 5' ) . '</li>';
			}
			echo '</ul>';
		}
	}
}

function review_moderation_actions( \WP_Post $post ): array {
	$actions = 'publish' === $post->post_status
		? [ 'deactivate' => 'Deaktivieren' ]
		: [ 'publish' => 'Bewertung freigeben' ];
	if ( '' !== get_post_meta( $post->ID, '_cfp_review_name', true ) ) {
		$actions['anonymize'] = 'Anzeigenamen entfernen';
	}
	return $actions + [ 'delete' => 'Bewertung endgültig löschen' ];
}

function render_review_save_box( \WP_Post $post ): void {
	$status = get_post_status_object( $post->post_status );
	$row_id = (int) get_post_meta( $post->ID, '_cfp_review_row', true );
	echo '<div class="submitbox" id="submitpost"><div id="misc-publishing-actions">';
	printf( '<div class="misc-pub-section">Status <strong>%s</strong></div>', esc_html( $status->label ?? '' ) );
	if ( ! $row_id || review_post_is_manual( $post ) ) {
		echo '<fieldset class="misc-pub-section"><legend>Bewertungsdatum</legend><input type="hidden" name="cfp_edit_review_date" value="1"><input type="hidden" name="edit_date" value="1">';
		touch_time( 1, 1, 0, 1 );
		echo '</fieldset>';
	} else {
		printf( '<div class="misc-pub-section">Bewertungsdatum <strong>%s</strong></div>', esc_html( get_the_date( '', $post ) ) );
	}
	echo '</div><div id="major-publishing-actions">';
	if ( ! $row_id ) {
		wp_nonce_field( 'cfp_create_review_' . $post->ID, 'cfp_create_review_nonce' );
		echo '<p>Beim Speichern wird das Review zur Freigabe vorgemerkt. Ein leeres Titelfeld erzeugt automatisch einen Titel.</p>';
		submit_button( 'Zur Freigabe speichern', 'primary', 'save', false, [ 'id' => 'save-post' ] );
		echo '</div></div>';
		return;
	}
	$row = review_edit_row( $row_id );
	$title = (string) get_post_meta( $post->ID, '_cfp_review_editorial_title', true );
	echo '<input type="hidden" name="cfp_native_review_token" value="' . esc_attr( review_edit_token( $row, $title ) ) . '">';
	submit_button( 'Änderungen speichern', 'primary', 'save', false, [ 'id' => 'save-post' ] );
	echo '</div></div>';
	foreach ( review_moderation_actions( $post ) as $action => $label ) {
		$form = 'cfp-moderate-' . $action;
		$confirmation = [
			'publish' => 'Ich habe den gespeicherten Stand zur Veröffentlichung geprüft.',
			'delete' => 'Alle Fassungen endgültig löschen und erneuten Import sperren.',
		][ $action ] ?? '';
		if ( $confirmation ) {
			printf( '<p><label><input required type="checkbox" name="acknowledge" value="1" form="%s"> %s</label></p>', esc_attr( $form ), esc_html( $confirmation ) );
		}
		printf( '<p><button type="submit" class="button" form="%s">%s</button></p>', esc_attr( $form ), esc_html( $label ) );
	}
}

add_action( 'admin_footer-post.php', static function (): void {
	global $post;
	if ( ! $post || REVIEW_POST_TYPE !== $post->post_type || ! review_posts_registered() || ! current_user_can( 'edit_post', $post->ID ) ) {
		return;
	}
	$row_id = (int) get_post_meta( $post->ID, '_cfp_review_row', true );
	if ( ! $row_id ) {
		return;
	}
	foreach ( review_moderation_actions( $post ) as $action => $label ) {
		printf( '<form id="cfp-moderate-%s" method="post" action="%s">', esc_attr( $action ), esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="wg_cfp_reviews"><input type="hidden" name="command" value="%s"><input type="hidden" name="review_id" value="%d">', esc_attr( $action ), $row_id );
		wp_nonce_field( 'wg_cfp_reviews_' . $action );
		echo '</form>';
	}
} );

function is_unlinked_review_draft( \WP_Post $post ): bool {
	return in_array( $post->post_status, [ 'auto-draft', 'draft' ], true ) && ! get_post_meta( $post->ID, '_cfp_review_row', true );
}

function review_post_is_manual( \WP_Post $post ): bool {
	return '1' === get_post_meta( $post->ID, '_cfp_review_manual', true ) || 'manual' === get_post_meta( $post->ID, '_cfp_review_source', true );
}

add_filter( 'map_meta_cap', static function ( array $caps, string $cap, int $user, array $args ): array {
	$post = isset( $args[0] ) && 'edit_post' === $cap ? get_post( (int) $args[0] ) : null;
	if ( $post && REVIEW_POST_TYPE === $post->post_type && review_posts_registered() && ! get_post_meta( $post->ID, '_cfp_review_row', true ) && ( ! is_unlinked_review_draft( $post ) || ( $user !== (int) $post->post_author && ! get_post_meta( $post->ID, GOOGLE_REVIEW_NOTICE_META, true ) ) ) ) {
		return [ 'do_not_allow' ];
	}
	return $caps;
}, 10, 4 );

add_filter( 'wp_insert_post_empty_content', static function ( bool $empty, array $post ): bool {
	return $empty && REVIEW_POST_TYPE === ( $post['post_type'] ?? '' ) && ! empty( $post['ID'] ) && review_posts_registered() ? false : $empty;
}, 10, 2 );

add_filter( 'wp_editor_settings', static function ( array $editor, string $id ): array {
	if ( 'content' === $id && function_exists( 'get_current_screen' ) && REVIEW_POST_TYPE === ( get_current_screen()->post_type ?? '' ) && review_posts_registered() ) {
		$editor['tinymce'] = false;
		$editor['quicktags'] = false;
	}
	return $editor;
}, 10, 2 );

function manual_review_rating( string $value ): string {
	$rating = str_replace( ',', '.', $value );
	if ( ! preg_match( '/^[1-5](?:\.\d{1,2})?$/D', $rating ) || (float) $rating > 5 ) {
		throw new \RuntimeException( 'Bitte gib eine Sternezahl zwischen 1 und 5 ein.' );
	}
	return number_format( (float) $rating, 2, '.', '' );
}

function manual_review_date( string $value ): string {
	$date = normalize_date( $value );
	if ( ! $date ) {
		throw new \RuntimeException( 'Bitte gib ein gültiges Bewertungsdatum ein.' );
	}
	return $date;
}

function create_native_review( \WP_Post $post, array $data ): void {
	global $wpdb;
	if ( ! wp_verify_nonce( input( $_POST, 'cfp_create_review_nonce' ), 'cfp_create_review_' . $post->ID ) ) {
		throw new \RuntimeException( 'Bitte lade den Editor neu und speichere die Bewertung erneut.' );
	}
	$rating = manual_review_rating( input( $_POST, 'cfp_review_rating' ) );
	$date = '1' === input( $_POST, 'cfp_edit_review_date' ) ? manual_review_date( $data['post_date'] ) : current_time( 'mysql' );
	$title = '1' === input( $_POST, 'cfp_auto_title' ) ? '' : sanitize_text_field( wp_unslash( $data['post_title'] ) );
	if ( get_post_meta( $post->ID, GOOGLE_REVIEW_NOTICE_META, true ) && $title === GOOGLE_REVIEW_NOTICE_TITLE ) {
		$title = '';
	}
	$name = sanitize_text_field( input( $_POST, 'cfp_review_name' ) );
	$text = clean_review_text( wp_unslash( $data['post_content'] ) );
	$reply = clean_review_text( input( $_POST, 'cfp_review_reply' ) );
	if ( strlen( $title ) > 640 || strlen( $name ) > 191 || strlen( $text ) > 50000 || strlen( $reply ) > 50000 ) {
		throw new \RuntimeException( 'Ein Bewertungsfeld ist zu lang.' );
	}
	[ $source, $link ] = review_source_and_link( input( $_POST, 'cfp_review_source' ) ?: 'manual', input( $_POST, 'cfp_review_original' ), true );
	$now = current_time( 'mysql', true );
	[ $reviews ] = tables();
	try {
		transaction( static function () use ( $wpdb, $reviews, $post, $title, $name, $text, $reply, $source, $link, $rating, $date, $now ) {
			wp_cache_delete( $post->ID, 'post_meta' );
			if ( get_post_meta( $post->ID, '_cfp_review_row', true ) ) {
				throw new \RuntimeException( 'Die Bewertung wurde bereits gespeichert. Bitte lade den Editor neu.' );
			}
			$key = hash( 'sha256', 'manual:' . $post->ID );
			$row = [
				'source' => $source,
				'source_review_id' => 'manual:' . $post->ID,
				'source_url' => '',
				'source_review_url' => $link,
				'identity_key' => $key,
				'content_hash' => hash( 'sha256', serialize( [ $name, $text, $reply, $rating ] ) ),
				'review_date' => $date,
				'rating' => $rating,
				'reviewer_name' => 'Anonym' === $name ? '' : $name,
				'review_text' => $text,
				'owner_reply' => $reply,
				'import_batch_id' => wp_generate_uuid4(),
				'first_imported_at' => $now,
				'last_seen_at' => $now,
				'status' => 'pending',
				'created_at' => $now,
				'updated_at' => $now,
			];
			must_write( $wpdb->insert( $reviews, $row ) );
			$row['id'] = (int) $wpdb->insert_id;
			must_write( add_post_meta( $post->ID, '_cfp_review_row', $row['id'], true ) );
			sync_review_post( $row, $title );
			queue_review_notification( $row['id'], $source );
			audit( 'create', [ 'source' => $source, 'identity_key' => $key ] );
		} );
	} catch ( \RuntimeException $error ) {
		clean_post_cache( $post->ID );
		throw $error;
	}
}

function save_native_review( array $data, array $post ): array {
	if ( REVIEW_POST_TYPE !== $data['post_type'] || ! review_posts_registered() ) {
		return $data;
	}
	$internal = write_review_post();
	if ( $internal && (int) ( $internal['ID'] ?? 0 ) === (int) ( $post['ID'] ?? 0 ) ) {
		// Core normally turns future-dated posts into scheduled publications.
		$data['post_status'] = $internal['post_status'];
		return $data;
	}

	$current = ! empty( $post['ID'] ) ? get_post( (int) $post['ID'] ) : null;
	$row_id = $current ? (int) get_post_meta( $current->ID, '_cfp_review_row', true ) : 0;
	$action = input( $_POST, 'action' );
	if ( ! $row_id ) {
		if ( ! $current || ! is_unlinked_review_draft( $current ) ) {
			return $data;
		}
		if ( 'editpost' !== $action || ! current_user_can( 'edit_post', $current->ID ) ) {
			if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
				$data['post_status'] = $current->post_status;
			}
			return $data;
		}
		try {
			create_native_review( $current, $data );
			$current = get_post( $current->ID );
		} catch ( \RuntimeException $error ) {
			wp_die( esc_html( $error->getMessage() ), '', [ 'response' => 409, 'back_link' => true ] );
		}
	} elseif ( in_array( $action, [ 'editpost', 'inline-save' ], true ) && current_user_can( 'edit_post', $current->ID ) ) {
		try {
			$row = review_edit_row( $row_id );
			$title = (string) get_post_meta( $current->ID, '_cfp_review_editorial_title', true );
			$is_inline = 'inline-save' === $action;
			$fields = [];
			foreach ( [ 'reviewer_name' => 'cfp_review_name', 'owner_reply' => 'cfp_review_reply', 'source_review_url' => 'cfp_review_original' ] as $key => $field ) {
				$fields[ $key ] = ! $is_inline && isset( $_POST[ $field ] ) ? input( $_POST, $field ) : (string) $row[ $key ];
			}
			if ( ! $is_inline && isset( $_POST['cfp_review_rating'] ) ) {
				$fields['rating'] = input( $_POST, 'cfp_review_rating' );
			}
			if ( ! $is_inline && '1' === input( $_POST, 'cfp_edit_review_date' ) ) {
				$fields['review_date'] = $data['post_date'];
			}
			if ( ! $is_inline && isset( $_POST['cfp_review_source'] ) ) {
				$fields['source'] = input( $_POST, 'cfp_review_source' );
			}
			save_review_edit( $row_id, wp_slash( $fields + [
				'auto_title' => $is_inline ? '' : input( $_POST, 'cfp_auto_title' ),
				'edit_token' => $is_inline ? review_edit_token( $row, $title ) : input( $_POST, 'cfp_native_review_token' ),
				'review_title' => wp_unslash( $data['post_title'] ),
				'review_text' => $is_inline || wp_unslash( $data['post_content'] ) === $current->post_content ? $row['review_text'] : wp_unslash( $data['post_content'] ),
			] ) );
			$current = get_post( $current->ID );
		} catch ( \RuntimeException $error ) {
			wp_die( esc_html( $error->getMessage() ), '', [ 'response' => 409, 'back_link' => ! wp_doing_ajax() ] );
		}
	}

	// Only the CFP import and moderation can change source facts or visibility.
	foreach ( [ 'post_date', 'post_date_gmt', 'post_status', 'post_name', 'post_password', 'post_title', 'post_content' ] as $field ) {
		$data[ $field ] = wp_slash( $current->$field );
	}
	return $data;
}
add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\save_native_review', 90, 2 );

function render_import(): void {
	echo '<hr><h2>ProvenExpert-CSV importieren</h2>';
	form_start( 'preview', true );
	echo '<p><label>CSV-Datei <input required type="file" name="reviews" accept=".csv,text/csv"></label></p>';
	echo '<p><label><input type="checkbox" name="keep_names" value="1"> Bewerternamen übernehmen</label></p>';
	form_end( 'Importvorschau anzeigen' );

	$batch = input( $_GET, 'batch' );
	$preview = wp_is_uuid( $batch, 4 ) ? get_transient( preview_key( $batch ) ) : false;
	if ( ! $preview ) {
		return;
	}
	echo '<h3>Importvorschau</h3><p>' . esc_html( summary_text( import_summary( $preview['states'], $preview['errors'] ) ) ) . '</p>';
	$labels = [ 'new' => 'Neu', 'changed' => 'Geändert', 'duplicate' => 'Bereits vorhanden', 'deleted' => 'Zuvor gelöscht' ];
	echo '<ol>';
	foreach ( $preview['rows'] as $line => $review ) {
		echo '<li value="' . esc_attr( $line ) . '"><strong>' . esc_html( $labels[ $preview['states'][ $line ] ] ) . '</strong>';
		render_admin_review( $review );
		echo '</li>';
	}
	foreach ( $preview['errors'] as $line => $error ) {
		echo '<li value="' . esc_attr( $line ) . '">' . esc_html( $error ) . '</li>';
	}
	echo '</ol>';
	foreach ( [ 'confirm' => 'Import bestätigen', 'cancel' => 'Import abbrechen' ] as $command => $label ) {
		form_start( $command );
		echo '<input type="hidden" name="batch" value="' . esc_attr( $batch ) . '">';
		form_end( $label );
	}
}

function render_admin_review( array $row ): void {
	echo '<p>' . esc_html( $row['review_date'] . ' · ' . $row['rating'] . ' / 5 · ' . ( $row['reviewer_name'] ?: 'Anonym' ) ) . '</p>';
	echo '<p>' . nl2br( esc_html( $row['review_text'] ) ) . '</p>';
	if ( '' !== $row['owner_reply'] ) {
		echo '<p><strong>Antwort</strong> ' . nl2br( esc_html( $row['owner_reply'] ) ) . '</p>';
	}
}

function render_import_log(): void {
	global $wpdb;
	[ , $events ] = tables();
	$rows = $wpdb->get_results( "SELECT action, source_file_name, details, created_at FROM $events WHERE action <> 'lock' ORDER BY id DESC LIMIT 20", ARRAY_A );
	echo '<h2>Letzte 20 Import- und Moderationsvorgänge</h2><ul>';
	foreach ( $rows as $row ) {
		echo '<li>' . esc_html( $row['created_at'] . ' UTC · ' . $row['action'] . ' ' . $row['source_file_name'] );
		$details = json_decode( $row['details'], true );
		if ( isset( $details['counts'] ) ) {
			echo '<p>' . esc_html( summary_text( $details['counts'] ) ) . '</p>';
			foreach ( $details['errors'] as $line => $error ) {
				echo '<p>' . esc_html( 'Datensatz ' . $line . ' · ' . $error ) . '</p>';
			}
		}
		echo '</li>';
	}
	echo '</ul>';
}

function csv_cell( $value ): string {
	$value = (string) $value;
	return preg_match( '/^(?:[\t\r\n]|[\x00-\x20]*[=+@-])/D', $value ) ? "'" . $value : $value;
}

function export_reviews( string $format ): void {
	global $wpdb;
	[ $reviews, $events ] = tables();
	$columns = 'r.id, r.source, r.source_review_id, r.source_url, r.source_review_url, r.review_date, r.rating, r.reviewer_name, r.review_text, r.owner_reply, r.import_batch_id, r.first_imported_at, r.last_seen_at, r.status, r.created_at, r.updated_at, r.content_hash, e.source_file_name, e.source_file_checksum';
	$rows = $wpdb->get_results( "SELECT $columns FROM $reviews r LEFT JOIN $events e ON r.import_batch_id = e.event_key ORDER BY r.id", ARRAY_A );
	if ( $wpdb->last_error ) {
		throw new \RuntimeException( 'Der Export konnte nicht erstellt werden.' );
	}
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="kundenbewertungen.' . $format . '"' );
	if ( 'json' === $format ) {
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $rows, JSON_UNESCAPED_UNICODE );
	} else {
		header( 'Content-Type: text/csv; charset=utf-8' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, explode( ', ', str_replace( [ 'r.', 'e.' ], '', $columns ) ), ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( __NAMESPACE__ . '\csv_cell', $row ), ',', '"', '' );
		}
		fclose( $out );
	}
	exit;
}
