<?php

namespace WG_CFP\Customer_Reviews;

const REVIEW_POST_TYPE = 'reviews';
const REVIEW_POSTS_READY = 'wg_cfp_reviews_cpt_ready';
const REVIEW_TITLES_READY = 'wg_cfp_reviews_titles_ready';
const REVIEW_FIELDS_READY = 'wg_cfp_reviews_fields_ready';
const REVIEW_SHORT_TITLES_READY = 'wg_cfp_reviews_short_titles_ready';
const REVIEW_NATIVE_DATE_READY = 'wg_cfp_reviews_native_date_ready';
const REVIEW_CORE_CATEGORIES_READY = 'wg_cfp_reviews_core_categories_ready';
const REVIEW_BASELINE_STATUS = 'cfp-baseline';
const REVIEW_FIELDS = [
	'source' => [ 'source', 'Quelle', 'string' ],
	'rating' => [ 'rating', 'Sterne', 'number' ],
];

function register_review_post_type(): void {
	if ( ! settings()['enabled'] || post_type_exists( REVIEW_POST_TYPE ) ) {
		return;
	}
	register_post_type( REVIEW_POST_TYPE, [
		'labels' => [
			'name' => 'Reviews',
			'singular_name' => 'Review',
			'add_new' => 'Neu hinzufügen',
			'add_new_item' => 'Review hinzufügen',
		],
		'public' => false,
		'show_ui' => true,
		'show_in_rest' => false,
		'rewrite' => false,
		'query_var' => false,
		'menu_icon' => 'dashicons-star-half',
		'supports' => [ 'title', 'editor', 'thumbnail' ],
		'taxonomies' => [ 'category' ],
		'map_meta_cap' => true,
		'capabilities' => [
			'edit_posts' => 'manage_options',
			'edit_others_posts' => 'manage_options',
			'edit_published_posts' => 'manage_options',
			'edit_private_posts' => 'manage_options',
			'read_private_posts' => 'manage_options',
			'publish_posts' => 'do_not_allow',
			'create_posts' => 'manage_options',
			'delete_posts' => 'do_not_allow',
			'delete_others_posts' => 'do_not_allow',
			'delete_published_posts' => 'do_not_allow',
			'delete_private_posts' => 'do_not_allow',
		],
		'register_meta_box_cb' => __NAMESPACE__ . '\review_post_owner',
	] );
	register_post_status( REVIEW_BASELINE_STATUS, [ 'label' => 'Externer Basiswert', 'internal' => true, 'show_in_admin_all_list' => false, 'show_in_admin_status_list' => false ] );
	$fields = REVIEW_FIELDS + [
		'name' => [ 'reviewer_name', 'Anzeigename', 'string' ],
		'reply' => [ 'owner_reply', 'Antwort', 'string' ],
		'original' => [ 'source_review_url', 'Original-Link', 'string' ],
		'profile' => [ 'source_url', 'Quellprofil', 'string' ],
		'csv_details' => [ 'csv_details', 'ProvenExpert-Details', 'object' ],
		'baseline_count' => [ 'baseline_count', 'Bewertungen in der Google-Basis', 'integer' ],
		'baseline_rating' => [ 'baseline_rating', 'Durchschnitt der Google-Basis', 'number' ],
	];
	foreach ( $fields as $key => [ , $label, $type ] ) {
		register_post_meta( REVIEW_POST_TYPE, '_cfp_review_' . $key, [
			'type' => $type,
			'description' => $label,
			'single' => true,
			'show_in_rest' => false,
		] );
	}
}

function google_review_baseline_post(): ?\WP_Post {
	$posts = get_posts( [
		'post_type' => REVIEW_POST_TYPE,
		'post_status' => REVIEW_BASELINE_STATUS,
		'posts_per_page' => 2,
	] );
	if ( count( $posts ) > 1 ) {
		throw new \RuntimeException( 'Mehrere Google-Basiswerte gefunden.' );
	}
	return $posts[0] ?? null;
}

function google_review_baseline(): array {
	$post = google_review_baseline_post();
	return $post ? [
		'count' => (int) get_post_meta( $post->ID, '_cfp_review_baseline_count', true ),
		'rating' => (float) get_post_meta( $post->ID, '_cfp_review_baseline_rating', true ),
	] : [ 'count' => 0, 'rating' => 0.0 ];
}

function save_google_review_baseline( int $count, float $rating ): void {
	if ( $count < 0 || $count > 1000000 || ( $count > 0 && ( ! is_finite( $rating ) || $rating < 1 || $rating > 5 ) ) ) {
		throw new \RuntimeException( 'Bitte gib eine gültige Anzahl und einen Google-Durchschnitt zwischen 1 und 5 ein.' );
	}
	transaction( static function () use ( $count, $rating ) {
		$post = google_review_baseline_post();
		if ( ! $post && ! $count ) {
			return;
		}
		$id = write_review_post( [
			'ID' => $post ? $post->ID : 0,
			'post_type' => REVIEW_POST_TYPE,
			'post_status' => REVIEW_BASELINE_STATUS,
			'post_title' => 'Externer Google-Basiswert',
			'meta_input' => [
				'_cfp_review_baseline_count' => $count,
				'_cfp_review_baseline_rating' => $count ? $rating : 0,
			],
		] );
		if ( is_wp_error( $id ) || ! $id ) {
			throw new \RuntimeException( 'Der Google-Basiswert konnte nicht gespeichert werden.' );
		}
	} );
}

function review_post_owner(): void {
	remove_meta_box( 'submitdiv', REVIEW_POST_TYPE, 'side' );
	add_meta_box( 'cfp-review-fields', 'Bewertungsfelder', __NAMESPACE__ . '\render_review_fields_box', REVIEW_POST_TYPE, 'normal', 'default' );
	add_meta_box( 'cfp-review-save', 'Bewertung speichern', __NAMESPACE__ . '\render_review_save_box', REVIEW_POST_TYPE, 'side', 'high' );
}

function review_posts_registered(): bool {
	$type = get_post_type_object( REVIEW_POST_TYPE );
	return $type && __NAMESPACE__ . '\review_post_owner' === $type->register_meta_box_cb;
}

function review_row_is_manual( array $row ): bool {
	return 'manual' === $row['source'] || str_starts_with( $row['source_review_id'] ?? '', 'manual:' );
}

function review_post_for_row( int $row_id ): ?\WP_Post {
	$posts = get_posts( [
		'post_type' => REVIEW_POST_TYPE,
		'post_status' => [ 'publish', 'pending', 'draft', 'trash', 'auto-draft' ],
		'meta_key' => '_cfp_review_row',
		'meta_value' => $row_id,
		'posts_per_page' => 2,
	] );
	if ( count( $posts ) > 1 ) {
		throw new \RuntimeException( 'Zu dieser Bewertung existiert bereits mehr als ein Review-Beitrag.' );
	}
	return $posts[0] ?? null;
}

function review_title( array $row ): string {
	$text = sanitize_text_field( html_entity_decode( $row['review_text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$text = trim( preg_replace( '/[\s\p{Z}]+/u', ' ', $text ) ?? $text );
	if ( ! preg_match( '/\p{L}/u', $text ) ) {
		$rating = (float) $row['rating'];
		return sprintf( '%s von 5 Sternen', number_format_i18n( $rating, floor( $rating ) === $rating ? 0 : 2 ) );
	}

	// Use neutral topics so praise and criticism about the same topic both fit.
	$topics = [
		'Ernährung im Alltag umsetzen' => '/alltäg|alltag|umsetz|praxisnah|praktisch|tipps|everyday|practical/iu',
		'Erfahrungen mit der Ernährungsumstellung' => '/ernährungsumstellung|essverhalten|essgewohn|umgestellt|ernährungsverhalten|dietary changes/iu',
		'Begleitung beim Umgang mit Gewicht' => '/abnehm|gewichtsabnahme|gewicht|kilo|weight/iu',
		'Erfahrungen mit dem Beratungsangebot' => '/kurs|seminar|workshop|vortrag|programm|course/iu',
		'Verständlichkeit der vermittelten Inhalte' => '/verständlich|kompeten|erklärt|wissen|fachlich|informativ|explained|knowledge/iu',
		'Zeit für Fragen und Anliegen' => '/frag|anliegen|zuhör|offenes ohr|offenes ihr|gehört|question|listen/iu',
		'Erreichbarkeit und Terminabsprachen' => '/erreich|termin|außerhalb|zeitnah|antwort|appointment|availab/iu',
		'Beratung für individuelle Bedürfnisse' => '/individuell|eingegangen|bedürfniss|angepasst|persönlich|maßgeschneid|tailor/iu',
		'Atmosphäre und persönlicher Umgang' => '/(?<!\p{L})wohl|sympath|freundlich|empath|nett|einfühlsam|herzlich|friendly|kindness|comfortable/iu',
		'Entwicklung im Verlauf der Beratung' => '/erfolg|fortschritt|verbessert|geholfen|motiv|veränder|progress|improv/iu',
		'Erfahrung mit der Zusammenarbeit' => '/betreu|begleit|unterstütz|zusammenarbeit|support/iu',
		'Rückmeldung zur persönlichen Empfehlung' => '/empfehl|recommend/iu',
		'Erfahrung aus der Ernährungsberatung' => '/ernähr|lebensmittel|nutrition/iu',
		'Erfahrung aus der Beratung' => '/beratung|gespräch|beraten|coaching|advice/iu',
	];
	foreach ( $topics as $title => $pattern ) {
		if ( preg_match( $pattern, $text ) ) {
			return $title;
		}
	}
	return 'Rückmeldung zur persönlichen Erfahrung';
}

function review_field_display( string $field, string $value ): string {
	if ( '' === $value ) {
		return '';
	}
	if ( 'source' === $field ) {
		return source_label( $value );
	}
	$rating = (float) $value;
	return number_format_i18n( $rating, floor( $rating ) === $rating ? 0 : 2 ) . ' / 5';
}

function refresh_review_post_fields( array $row, \WP_Post $post ): void {
	foreach ( REVIEW_FIELDS as $field => [ $row_key ] ) {
		$key = '_cfp_review_' . $field;
		if ( '' === get_post_meta( $post->ID, $key, true ) ) {
			$value = (string) $row[ $row_key ];
			if ( '' === $value || ! update_post_meta( $post->ID, $key, $value ) ) {
				throw new \RuntimeException( 'Ein Bewertungsfeld konnte nicht ergänzt werden.' );
			}
		}
	}
	$title = (string) get_post_meta( $post->ID, '_cfp_review_editorial_title', true );
	$title = $title ?: review_title( $row );
	$date = $row['review_date'];
	$gmt = get_gmt_from_date( $date );
	if ( $title !== $post->post_title || $date !== $post->post_date || $gmt !== $post->post_date_gmt ) {
		$result = write_review_post( [ 'ID' => $post->ID, 'post_status' => $post->post_status, 'post_title' => $title, 'post_date' => $date, 'post_date_gmt' => $gmt, 'edit_date' => true ] );
		$saved = is_wp_error( $result ) || ! $result ? null : get_post( $result );
		if ( ! $saved || $title !== $saved->post_title || $date !== $saved->post_date || $gmt !== $saved->post_date_gmt || $post->post_status !== $saved->post_status ) {
			throw new \RuntimeException( 'Titel oder Datum konnten nicht übernommen werden.' );
		}
	}
}

function write_review_post( ?array $post = null ) {
	static $writing = null;
	if ( null === $post ) {
		return $writing;
	}
	$previous = $writing;
	$writing = $post;
	try {
		return empty( $post['ID'] ) ? wp_insert_post( wp_slash( $post ), true ) : wp_update_post( wp_slash( $post ), true );
	} finally {
		$writing = $previous;
	}
}

function sync_review_post( array $row, ?string $editorial_title = null ): void {
	if ( ! review_posts_registered() ) {
		return;
	}
	$old = review_post_for_row( (int) $row['id'] );
	$editorial_title = $editorial_title ?? ( $old ? (string) get_post_meta( $old->ID, '_cfp_review_editorial_title', true ) : '' );
	$post = [
		'ID' => $old ? $old->ID : 0,
		'post_type' => REVIEW_POST_TYPE,
		'post_name' => 'cfp-review-' . $row['id'],
		'post_title' => $editorial_title ?: review_title( $row ),
		'post_content' => $row['review_text'],
		'post_date' => $row['review_date'],
		'post_date_gmt' => get_gmt_from_date( $row['review_date'] ),
		'edit_date' => true,
		'post_status' => [ 'published' => 'publish', 'inactive' => 'draft' ][ $row['status'] ] ?? 'pending',
		'comment_status' => 'closed',
		'ping_status' => 'closed',
		'meta_input' => [
			'_cfp_review_row' => (int) $row['id'],
			'_cfp_review_editorial_title' => $editorial_title,
			'_cfp_review_source' => $row['source'],
			'_cfp_review_manual' => review_row_is_manual( $row ) ? '1' : '',
			'_cfp_review_profile' => $row['source_url'],
			'_cfp_review_original' => $row['source_review_url'] ?? '',
			'_cfp_review_rating' => $row['rating'],
			'_cfp_review_name' => $row['reviewer_name'],
			'_cfp_review_reply' => $row['owner_reply'],
		],
	];
	$id = write_review_post( $post );
	if ( is_wp_error( $id ) || ! $id ) {
		throw new \RuntimeException( 'Die Bewertung konnte nicht in Reviews gespeichert werden.' );
	}
}

function sync_review_identity( array $identity ): void {
	global $wpdb;
	if ( ! review_posts_registered() ) {
		return;
	}
	[ $reviews ] = tables();
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM $reviews WHERE source = %s AND identity_key = %s ORDER BY status = 'published', id",
		$identity['source'], $identity['identity_key']
	), ARRAY_A );
	if ( $wpdb->last_error ) {
		throw new \RuntimeException( 'Die Bewertungsdaten konnten nicht gelesen werden.' );
	}
	foreach ( $rows as $row ) {
		sync_review_post( $row );
	}
}

function backfill_review_posts(): void {
	global $wpdb;
	if ( ! review_posts_registered() ) {
		throw new \RuntimeException( 'Der Beitragstyp Reviews ist bereits anderweitig belegt oder nicht verfügbar.' );
	}
	$previous_backfill = get_option( REVIEW_POSTS_READY ) && get_option( REVIEW_TITLES_READY );
	if ( $previous_backfill && get_option( REVIEW_FIELDS_READY ) && get_option( REVIEW_SHORT_TITLES_READY ) && get_option( REVIEW_NATIVE_DATE_READY ) ) {
		migrate_review_categories();
		return;
	}
	[ $reviews ] = tables();
	transaction( static function () use ( $wpdb, $reviews, $previous_backfill ) {
		$rows = $wpdb->get_results( "SELECT * FROM $reviews ORDER BY id", ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Die Bewertungsdaten konnten nicht gelesen werden.' );
		}
		foreach ( $rows as $row ) {
			$post = $previous_backfill ? review_post_for_row( (int) $row['id'] ) : null;
			if ( $post ) {
				refresh_review_post_fields( $row, $post );
			} else {
				sync_review_post( $row );
			}
		}
		$posts = get_posts( [
			'post_type' => REVIEW_POST_TYPE,
			'post_status' => [ 'publish', 'pending', 'draft' ],
			'meta_key' => '_cfp_review_row',
			'numberposts' => -1,
			'fields' => 'ids',
		] );
		if ( count( $rows ) !== count( $posts ) ) {
			throw new \RuntimeException( 'Die Anzahl der Reviews stimmt nach der Übernahme nicht mit dem Archiv überein.' );
		}
	} );
	update_option( REVIEW_POSTS_READY, true, false );
	update_option( REVIEW_TITLES_READY, true, false );
	update_option( REVIEW_FIELDS_READY, true, false );
	update_option( REVIEW_SHORT_TITLES_READY, true, false );
	update_option( REVIEW_NATIVE_DATE_READY, true, false );
	migrate_review_categories();
}

const REVIEW_BULK_PUBLISH = 'cfp_publish_reviews';

function review_can_bulk_publish(): bool {
	return settings()['enabled'] && review_posts_registered() && current_user_can( 'manage_options' );
}

function review_is_releasable( \WP_Post $post ): bool {
	return REVIEW_POST_TYPE === $post->post_type
		&& in_array( $post->post_status, [ 'pending', 'draft' ], true )
		&& (int) get_post_meta( $post->ID, '_cfp_review_row', true ) > 0;
}

add_filter( 'bulk_actions-edit-reviews', static function ( array $actions ): array {
	if ( review_can_bulk_publish() ) {
		$actions[ REVIEW_BULK_PUBLISH ] = 'Ausgewählte Bewertungen freigeben';
	}
	return $actions;
} );

function bulk_publish_reviews( string $redirect, string $action, array $post_ids ): string {
	global $wpdb;
	if ( REVIEW_BULK_PUBLISH !== $action || ! review_can_bulk_publish() ) {
		return $redirect;
	}
	[ $reviews ] = tables();
	$selected = [];
	$skipped = 0;
	foreach ( array_unique( array_map( 'absint', $post_ids ) ) as $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! review_is_releasable( $post ) ) {
			$skipped++;
			continue;
		}
		$row_id = (int) get_post_meta( $post_id, '_cfp_review_row', true );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, source, identity_key FROM $reviews WHERE id = %d AND status IN ('pending', 'inactive')", $row_id ), ARRAY_A );
		if ( ! $row ) {
			$skipped++;
			continue;
		}
		$identity = $row['source'] . ':' . $row['identity_key'];
		if ( isset( $selected[ $identity ] ) ) {
			$skipped++;
		}
		$selected[ $identity ] = max( $selected[ $identity ] ?? 0, (int) $row['id'] );
	}
	$published = 0;
	$failed = 0;
	foreach ( $selected as $row_id ) {
		try {
			moderate( $row_id, 'publish' );
			$published++;
		} catch ( \RuntimeException $error ) {
			$failed++;
		}
	}
	if ( $published ) {
		do_action( 'wg_cfp_reviews_visibility_changed' );
	}
	// The WordPress post-list controller validates the bulk-posts nonce.
	set_transient( 'cfp_review_bulk_' . get_current_user_id(), [ $published, $skipped, $failed ], MINUTE_IN_SECONDS );
	return add_query_arg( 'cfp_review_bulk', '1', $redirect );
}
add_filter( 'handle_bulk_actions-edit-reviews', __NAMESPACE__ . '\bulk_publish_reviews', 10, 3 );

add_action( 'admin_notices', static function () {
	if ( ! review_can_bulk_publish() || 'edit-reviews' !== get_current_screen()->id || '1' !== input( $_GET, 'cfp_review_bulk' ) ) {
		return;
	}
	$key = 'cfp_review_bulk_' . get_current_user_id();
	$result = get_transient( $key );
	if ( is_array( $result ) ) {
		delete_transient( $key );
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			$result[2] ? 'notice-warning' : 'notice-success',
			esc_html( sprintf( 'Freigegeben: %d. Übersprungen: %d. Fehlgeschlagen: %d.', ...$result ) )
		);
	}
} );


add_filter( 'manage_reviews_posts_columns', static function ( array $columns ): array {
	if ( ! review_posts_registered() ) {
		return $columns;
	}
	foreach ( REVIEW_FIELDS as $field => [ , $label ] ) {
		$columns[ 'cfp_review_' . $field ] = $label;
	}
	$columns['date'] = 'Bewertungsdatum';
	return $columns;
} );

add_action( 'manage_reviews_posts_custom_column', static function ( string $column, int $post_id ): void {
	foreach ( REVIEW_FIELDS as $field => [ $key ] ) {
		if ( 'cfp_review_' . $field === $column && review_posts_registered() ) {
			echo esc_html( review_field_display( $field, (string) get_post_meta( $post_id, '_' . $column, true ) ) );
		}
	}
}, 10, 2 );

add_filter( 'post_date_column_status', static fn( string $status, \WP_Post $post ): string =>
	REVIEW_POST_TYPE === $post->post_type && review_posts_registered() ? '' : $status, 10, 2 );
add_filter( 'post_date_column_time', static fn( string $time, \WP_Post $post ): string =>
	REVIEW_POST_TYPE === $post->post_type && review_posts_registered() ? esc_html( get_the_date( '', $post ) ) : $time, 10, 2 );

function standard_review_category( \WP_Term $legacy, array &$mapped ): int {
	if ( isset( $mapped[ $legacy->term_id ] ) ) {
		return $mapped[ $legacy->term_id ];
	}
	$existing = get_term_by( 'slug', $legacy->slug, 'category' );
	if ( $existing ) {
		return $mapped[ $legacy->term_id ] = (int) $existing->term_id;
	}
	$parent = $legacy->parent ? get_term( $legacy->parent, $legacy->taxonomy ) : null;
	$result = wp_insert_term( $legacy->name, 'category', [
		'slug' => $legacy->slug,
		'description' => $legacy->description,
		'parent' => $parent instanceof \WP_Term ? standard_review_category( $parent, $mapped ) : 0,
	] );
	if ( is_wp_error( $result ) ) {
		throw new \RuntimeException( 'Eine Review-Kategorie konnte nicht übernommen werden.' );
	}
	return $mapped[ $legacy->term_id ] = (int) $result['term_id'];
}

function migrate_review_categories(): void {
	if ( get_option( REVIEW_CORE_CATEGORIES_READY ) ) {
		return;
	}
	$legacy = 'cfp_review_category';
	$registered = taxonomy_exists( $legacy );
	if ( ! $registered ) {
		register_taxonomy( $legacy, [], [ 'public' => false, 'hierarchical' => true ] );
	}
	try {
		transaction( static function () use ( $legacy ) {
			$terms = get_terms( [ 'taxonomy' => $legacy, 'hide_empty' => false ] );
			if ( is_wp_error( $terms ) ) {
				throw new \RuntimeException( 'Die bisherigen Review-Kategorien konnten nicht gelesen werden.' );
			}
			$mapped = [];
			foreach ( $terms as $term ) {
				$ids = get_objects_in_term( $term->term_id, $legacy );
				if ( is_wp_error( $ids ) ) {
					throw new \RuntimeException( 'Die Kategoriezuordnungen konnten nicht gelesen werden.' );
				}
				foreach ( array_unique( $ids ) as $post_id ) {
					if ( REVIEW_POST_TYPE !== get_post_type( (int) $post_id ) ) {
						continue;
					}
					$category = standard_review_category( $term, $mapped );
					if ( is_wp_error( wp_set_object_terms( (int) $post_id, $category, 'category', true ) ) ) {
						throw new \RuntimeException( 'Eine Kategoriezuordnung konnte nicht übernommen werden.' );
					}
				}
			}
		} );
		update_option( REVIEW_CORE_CATEGORIES_READY, true, false );
	} finally {
		if ( ! $registered ) {
			unregister_taxonomy( $legacy );
		}
	}
}

add_action( 'admin_head-edit.php', static function (): void {
	if ( 'edit-reviews' === get_current_screen()->id && review_posts_registered() ) {
		echo '<style>.inline-edit-reviews .inline-edit-date,.inline-edit-reviews .inline-edit-status,.bulk-edit-reviews .inline-edit-status{display:none}</style>';
	}
} );
