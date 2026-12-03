<?php

use WG_CFP\Customer_Reviews as Reviews;

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}

global $wpdb;
[ $reviews, $events ] = Reviews\tables();
$settings = Reviews\settings();
$original = get_option( Reviews\SETTINGS_OPTION, false );
$fields_ready = get_option( Reviews\REVIEW_FIELDS_READY );
$short_titles_ready = get_option( Reviews\REVIEW_SHORT_TITLES_READY );
$date_ready = get_option( Reviews\REVIEW_NATIVE_DATE_READY );
$categories_ready = get_option( Reviews\REVIEW_CORE_CATEGORIES_READY );
$batch = wp_generate_uuid4();
$identities = [];
$ready_ids = [];
$term_id = 0;
$legacy_term_id = 0;
$manual_post_id = 0;
$baseline_before = null;
$old_user = get_current_user_id();
$expect = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
try {
	Reviews\persist_review_settings( [
		'google_profile' => 'https://www.google.com/maps?cid=1',
		'source_url' => 'https://www.provenexpert.com/de-de/test/',
		'enabled' => true,
	] + $settings );
	$day = current_time( 'Y-m-d' );
	$baseline_before = Reviews\google_review_baseline();
	$before = $wpdb->get_row( "SELECT COUNT(*) AS items, COALESCE(SUM(rating), 0) AS stars FROM $reviews WHERE status = 'published'", ARRAY_A );
	Reviews\save_google_review_baseline( 40, 5.0 );
	$expect( 40 + (int) $before['items'] === Reviews\review_totals()['count'] && 40 === Reviews\review_totals()['google_baseline_count'], 'The single baseline must count as 40 external reviews.' );
	for ( $i = 0; $i < 13; ++$i ) {
		$key = hash( 'sha256', $batch . '-' . $i );
		$source = $i % 2 ? 'google' : 'provenexpert';
		$profile = 'google' === $source ? 'https://www.google.com/maps?cid=1' : 'https://www.provenexpert.com/de-de/test/';
		$row = [
			'source' => $source, 'source_review_id' => '', 'source_url' => $profile, 'source_review_url' => $profile . '#fixture-' . $i,
			'identity_key' => $key, 'content_hash' => $key, 'review_date' => $day . ' 22:00:' . sprintf( '%02d', $i ),
			'rating' => '4.25', 'reviewer_name' => '', 'review_text' => 'CPT-Testtext ' . $i . ' – Größe & Werte: "geprüft".', 'owner_reply' => '',
		];
		$identities[] = [ 'source' => $source, 'identity_key' => $key ];
		Reviews\transaction( static fn() => Reviews\insert_pending_review( $row, $batch, current_time( 'mysql', true ) ) );
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $reviews WHERE identity_key = %s", $key ) );
		$expect( 'pending' === Reviews\review_post_for_row( $id )->post_status, 'Pending review was not stored in the CPT.' );
		if ( $i < 12 ) {
			$ready_ids[] = Reviews\review_post_for_row( $id )->ID;
		}
	}
	$redirect = admin_url( 'edit.php?post_type=reviews' );
	wp_set_current_user( 0 );
	$expect( $redirect === Reviews\bulk_publish_reviews( $redirect, Reviews\REVIEW_BULK_PUBLISH, $ready_ids ), 'Unauthorized user reached bulk publication.' );
	$administrators = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
	wp_set_current_user( (int) $administrators[0] );
	$expect( isset( apply_filters( 'bulk_actions-edit-reviews', [] )[ Reviews\REVIEW_BULK_PUBLISH ] ), 'Bulk menu missing.' );
	$expect( current_user_can( 'edit_post', $ready_ids[0] ) && ! current_user_can( 'delete_post', $ready_ids[0] ), 'Native editing must retain the moderation permissions.' );
	$post = get_post( $ready_ids[0] );
	$row_id = (int) get_post_meta( $post->ID, '_cfp_review_row', true );
	$row = Reviews\review_edit_row( $row_id );
	$expect( 'Rückmeldung zur persönlichen Erfahrung' === $post->post_title, 'The fallback title must not use a raw excerpt.' );
	$title_cases = [
		'Ich hatte&nbsp;viele Fragen, die in Ruhe besprochen wurden.' => 'Zeit für Fragen und Anliegen',
		'Die Inhalte waren für mich schwer verständlich.' => 'Verständlichkeit der vermittelten Inhalte',
		'Die Tipps kann ich im Alltag umsetzen.' => 'Ernährung im Alltag umsetzen',
		'&nbsp;' => number_format_i18n( 4.25, 2 ) . ' von 5 Sternen',
	];
	foreach ( $title_cases as $text => $expected_title ) {
		$generated = Reviews\review_title( [ 'review_text' => $text ] + $row );
		$word_count = count( explode( ' ', $generated ) );
		$expect( $expected_title === $generated && $word_count >= 3 && $word_count <= 5, 'The short title must describe the topic in three to five words.' );
	}
	$fields = get_registered_meta_keys( 'post', Reviews\REVIEW_POST_TYPE );
	$columns = apply_filters( 'manage_reviews_posts_columns', [ 'title' => 'Title' ] );
	foreach ( Reviews\REVIEW_FIELDS as $field => [ $row_key ] ) {
		$key = '_cfp_review_' . $field;
		$expect( isset( $fields[ $key ], $columns[ 'cfp_review_' . $field ] ), 'A review field or its admin column is missing.' );
		$expect( $row[ $row_key ] === get_post_meta( $post->ID, $key, true ), 'Import did not populate review metadata.' );
		delete_post_meta( $post->ID, $key );
	}
	$expect( $post->post_date === $row['review_date'] && '' === get_post_meta( $post->ID, '_cfp_review_date', true ), 'New imports must use the native date.' );
	$wpdb->update( $wpdb->posts, [ 'post_title' => 'CPT-Testtext 0 – Größe & Werte: "geprüft".', 'post_date' => '2000-01-01 01:00:00' ], [ 'ID' => $post->ID ] );
	clean_post_cache( $post->ID );
	delete_option( Reviews\REVIEW_SHORT_TITLES_READY );
	delete_option( Reviews\REVIEW_NATIVE_DATE_READY );
	Reviews\backfill_review_posts();
	foreach ( Reviews\REVIEW_FIELDS as $field => [ $row_key ] ) {
		$expect( $row[ $row_key ] === get_post_meta( $post->ID, '_cfp_review_' . $field, true ), 'Backfill did not restore missing metadata.' );
	}
	$expect( $post->post_title === get_post( $post->ID )->post_title && 'pending' === get_post( $post->ID )->post_status, 'Backfill did not restore the title or preserve the status.' );
	$expect( $row['review_date'] === get_post( $post->ID )->post_date && get_gmt_from_date( $row['review_date'] ) === get_post( $post->ID )->post_date_gmt, 'Backfill did not restore the native date.' );
	ob_start();
	Reviews\render_review_fields_box( get_post( $post->ID ) );
	$form = ob_get_clean();
	foreach ( Reviews\REVIEW_FIELDS as $field => [ $row_key, $label ] ) {
		$expect( str_contains( $form, 'id="cfp-review-' . $field . '" class="regular-text" value="' . esc_attr( Reviews\review_field_display( $field, $row[ $row_key ] ) ) . '" readonly' ), 'The individual editor did not show a populated source field.' );
	}
	$expect( str_contains( $form, 'name="cfp_review_name" maxlength="191" value="Anonym"' ), 'The anonymous display name must populate the field.' );
	$expect( isset( $fields['_cfp_review_name'], $fields['_cfp_review_reply'], $fields['_cfp_review_original'], $fields['_cfp_review_profile'] ), 'Editorial and source fields must be registered CPT metadata.' );
	Reviews\save_review_edit( $row_id, [
		'edit_token' => Reviews\review_edit_token( $row, '' ),
		'review_title' => $post->post_title,
		'reviewer_name' => 'Anonym',
		'review_text' => 'Die Terminabsprachen über das Telefon waren unkompliziert.',
		'owner_reply' => $row['owner_reply'],
		'source_review_url' => $row['source_review_url'],
	] );
	$row = Reviews\review_edit_row( $row_id );
	$expect( '' === $row['reviewer_name'] && 'Erreichbarkeit und Terminabsprachen' === get_post( $post->ID )->post_title, 'Saving the defaults must keep anonymity and automatic titling.' );
	$expect( isset( $columns['title'], $columns['date'] ) && ! isset( $columns['cfp_review_title'], $columns['cfp_review_date'] ), 'The title and date must use native columns.' );
	$expect( str_contains( get_edit_post_link( $post->ID, 'raw' ), 'post.php?post=' ), 'The title must link to the native editor.' );
	$term = wp_insert_term( 'Testkategorie ' . $batch, 'category' );
	$expect( ! is_wp_error( $term ), 'A review category could not be created.' );
	$term_id = (int) $term['term_id'];
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php';
	$review_type = get_post_type_object( Reviews\REVIEW_POST_TYPE );
	$expect( current_user_can( $review_type->cap->create_posts ), 'Administrators must be able to create reviews.' );
	$new = get_default_post_to_edit( Reviews\REVIEW_POST_TYPE, true );
	$manual_post_id = $new->ID;
	$expect( 'auto-draft' === $new->post_status && current_user_can( 'edit_post', $new->ID ), 'The native Add New auto-draft cannot be edited.' );
	foreach ( [ 'manual', 'google', 'provenexpert' ] as $source ) {
		$identities[] = [ 'source' => $source, 'identity_key' => hash( 'sha256', 'manual:' . $new->ID ) ];
	}
	$autosave_args = [
		'post_id' => $new->ID,
		'post_type' => Reviews\REVIEW_POST_TYPE,
		'post_title' => 'Zwischengespeicherter Test',
		'content' => 'Text für WordPress Autosave.',
		'_wpnonce' => wp_create_nonce( 'update-post_' . $new->ID ),
	];
	$expect( $new->ID === wp_autosave( $autosave_args ) && $new->ID === wp_autosave( $autosave_args ), 'Repeated autosave failed on an unlinked review.' );
	$expect( 'auto-draft' === get_post_status( $new->ID ) && ! get_post_meta( $new->ID, '_cfp_review_row', true ), 'Autosave must not enter the moderation queue.' );
	$wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $new->ID ] );
	clean_post_cache( $new->ID );
	$new = get_post( $new->ID );
	$expect( current_user_can( 'edit_post', $new->ID ), 'An earlier autosave draft cannot be recovered.' );
	$global_post = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $new;
	ob_start();
	Reviews\render_review_fields_box( $new );
	Reviews\render_review_save_box( $new );
	$creation_form = ob_get_clean();
	$GLOBALS['post'] = $global_post;
	$expect( str_contains( $creation_form, 'name="cfp_review_source"' ) && str_contains( $creation_form, 'name="cfp_auto_title"' ) && str_contains( $creation_form, 'Zur Freigabe speichern' ), 'The native Add New form does not show the source and title options.' );
	$expect( preg_match( '/id="submitpost".*name="save"/s', $creation_form ) && str_contains( $creation_form, 'name="jj"' ), 'The editor must expose the core submit target and date inputs.' );
	$_POST['action'] = 'editpost';
	$_POST['cfp_create_review_nonce'] = wp_create_nonce( 'cfp_create_review_' . $new->ID );
	$_POST['cfp_review_rating'] = '4,50';
	$_POST['cfp_review_name'] = 'Anonym';
	$_POST['cfp_edit_review_date'] = '1';
	$_POST['cfp_review_source'] = 'manual';
	$google_share = 'https://share.google/tP2jgTGya6oMsQLu7';
	$_POST['cfp_review_original'] = $google_share;
	edit_post( [
		'post_ID' => $new->ID,
		'post_title' => '',
		'content' => 'Die Terminabsprachen über das Telefon waren unkompliziert.',
		'post_status' => 'publish',
		'post_category' => [ $term_id ],
		'edit_date' => '1', 'aa' => '2025', 'mm' => '02', 'jj' => '07', 'hh' => '08', 'mn' => '09', 'ss' => '00',
	] );
	unset( $_POST['action'], $_POST['cfp_create_review_nonce'], $_POST['cfp_review_rating'], $_POST['cfp_review_name'], $_POST['cfp_review_source'], $_POST['cfp_review_original'] );
	$manual_row_id = (int) get_post_meta( $new->ID, '_cfp_review_row', true );
	$manual = Reviews\review_edit_row( $manual_row_id );
	$expect( 'pending' === get_post_status( $new->ID ) && 'pending' === $manual['status'] && 'google' === $manual['source'], 'The Google short link must select Google and enter the pending queue.' );
	$expect( $google_share === $manual['source_review_url'] && $google_share === get_post_meta( $new->ID, '_cfp_review_original', true ) && Reviews\review_post_is_manual( get_post( $new->ID ) ), 'The exact Google share link and manual provenance were not saved.' );
	$expect( '2025-02-07 08:09:00' === $manual['review_date'] && get_post( $new->ID )->post_date === $manual['review_date'], 'Manual creation must use the date entered in the native fields.' );
	$expect( '4.50' === get_post_meta( $new->ID, '_cfp_review_rating', true ) && get_post( $new->ID )->post_title === Reviews\review_title( $manual ) && has_term( $term_id, 'category', $new->ID ), 'Manual creation did not save its rating, title or category.' );
	$expect( $new->ID === Reviews\review_post_for_row( $manual_row_id )->ID && Reviews\review_is_releasable( get_post( $new->ID ) ), 'Manual creation must use its original WordPress post and the same release workflow.' );
	$_POST['action'] = 'editpost';
	$_POST['cfp_native_review_token'] = Reviews\review_edit_token( $manual, '' );
	$_POST['cfp_review_rating'] = '5';
	$_POST['cfp_review_source'] = 'provenexpert';
	$_POST['cfp_review_original'] = 'https://www.provenexpert.com/de-de/test/#fixture';
	$_POST['cfp_auto_title'] = '1';
	edit_post( [
		'post_ID' => $new->ID, 'post_title' => 'Vorläufiger Titel', 'content' => 'Die Hinweise helfen mir, im Alltag zu kochen.',
		'edit_date' => '1', 'aa' => '2025', 'mm' => '02', 'jj' => '10', 'hh' => '08', 'mn' => '09', 'ss' => '00',
	] );
	unset( $_POST['action'], $_POST['cfp_native_review_token'], $_POST['cfp_review_rating'], $_POST['cfp_edit_review_date'], $_POST['cfp_review_source'], $_POST['cfp_review_original'], $_POST['cfp_auto_title'] );
	$expect( '5.00' === get_post_meta( $new->ID, '_cfp_review_rating', true ) && '5' === (string) (float) Reviews\review_edit_row( $manual_row_id )['rating'], 'A manually entered rating should remain editable.' );
	$expect( '2025-02-10 08:09:00' === get_post( $new->ID )->post_date && get_post( $new->ID )->post_date === Reviews\review_edit_row( $manual_row_id )['review_date'], 'An edited manual review date must stay synchronized.' );
	$expect( 'provenexpert' === get_post_meta( $new->ID, '_cfp_review_source', true ) && 'provenexpert' === Reviews\review_edit_row( $manual_row_id )['source'] && 'Ernährung im Alltag umsetzen' === get_post( $new->ID )->post_title, 'The source change or explicit title generation did not persist.' );
	set_current_screen( 'edit-reviews' );
	Reviews\register_admin_page();
	$menus = $GLOBALS['submenu'] ?? [];
	$expect( in_array( Reviews\ADMIN_PAGE, array_column( $menus['edit.php?post_type=reviews'] ?? [], 2 ), true ) && ! in_array( Reviews\ADMIN_PAGE, array_column( $menus['tools.php'] ?? [], 2 ), true ), 'Import must be under Reviews only.' );
	$expect( [ 'category' ] === get_object_taxonomies( Reviews\REVIEW_POST_TYPE ), 'Reviews must use only the standard category taxonomy.' );
	$legacy = 'cfp_review_category';
	register_taxonomy( $legacy, [], [ 'public' => false, 'hierarchical' => true ] );
	$legacy_term = wp_insert_term( get_term( $term_id )->name, $legacy, [ 'slug' => get_term( $term_id )->slug ] );
	$expect( ! is_wp_error( $legacy_term ), 'The legacy category fixture could not be created.' );
	$legacy_term_id = (int) $legacy_term['term_id'];
	wp_set_object_terms( $ready_ids[1], $legacy_term_id, $legacy );
	delete_option( Reviews\REVIEW_CORE_CATEGORIES_READY );
	Reviews\migrate_review_categories();
	$expect( has_term( $term_id, 'category', $ready_ids[1] ), 'A legacy assignment did not migrate to the existing native category.' );
	$table = new WP_Posts_List_Table( [ 'screen' => 'edit-reviews' ] );
	$global_post = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = get_post( $post->ID );
	ob_start();
	$table->single_row( get_post( $post->ID ) );
	$table->inline_edit();
	do_action( 'restrict_manage_posts', Reviews\REVIEW_POST_TYPE, 'top' );
	$list = ob_get_clean();
	$GLOBALS['post'] = $global_post;
	$expect( str_contains( $list, 'editinline' ) && str_contains( $list, 'post.php?post=' . $post->ID ) && ! str_contains( $list, 'Bewertungsdetails' ), 'The native row actions are missing.' );
	$expect( str_contains( $list, 'post_category[]' ), 'The category filter or Quick Edit input is missing.' );
	$_POST['action'] = 'inline-save';
	edit_post( [
		'post_ID' => $post->ID,
		'post_title' => 'Titel aus Quick Edit',
		'post_status' => 'publish',
		'post_category' => [ $term_id ],
	] );
	unset( $_POST['action'] );
	$expect( has_term( $term_id, 'category', $post->ID ), 'Quick Edit did not set the review category.' );
	$expect( 'Titel aus Quick Edit' === get_post( $post->ID )->post_title && 'pending' === get_post_status( $post->ID ), 'Quick Edit could not save a title or allowed publication.' );
	$_POST['action'] = 'editpost';
	$_POST['cfp_native_review_token'] = Reviews\review_edit_token( $row, 'Titel aus Quick Edit' );
	$_POST['cfp_review_name'] = 'Native Testperson';
	$_POST['cfp_review_reply'] = wp_slash( 'Antwort mit "Zitat" und \\ Zeichen' );
	$_POST['cfp_review_original'] = $row['source_review_url'];
	edit_post( [
		'post_ID' => $post->ID,
		'post_title' => 'Neuer Titel im Editor',
		'content' => 'Neuer Inhalt aus dem Editor.',
		'post_status' => 'publish',
		'post_date' => '2000-01-01 00:00:00',
	] );
	unset( $_POST['action'], $_POST['cfp_native_review_token'], $_POST['cfp_review_name'], $_POST['cfp_review_reply'], $_POST['cfp_review_original'] );
	$row = Reviews\review_edit_row( $row_id );
	$expect( 'Native Testperson' === $row['reviewer_name'] && $row['owner_reply'] === 'Antwort mit "Zitat" und \\ Zeichen' && $row['owner_reply'] === get_post_meta( $post->ID, '_cfp_review_reply', true ), 'Native edit did not save review metadata to the post and archive.' );
	$expect( 'Neuer Inhalt aus dem Editor.' === $row['review_text'] && get_post( $post->ID )->post_content === $row['review_text'], 'Native edit did not synchronize the review text.' );
	$expect( $row['review_date'] === get_post( $post->ID )->post_date && has_term( $term_id, 'category', $post->ID ), 'Native edit altered the date or removed the category.' );
	$changes = [
		'edit_token' => Reviews\review_edit_token( $row, 'Neuer Titel im Editor' ),
		'review_title' => 'Individueller Titel',
		'reviewer_name' => 'Testname',
		'review_text' => 'Einzeln bearbeiteter Text.',
		'owner_reply' => 'Antwort zum Test',
		'source_review_url' => $row['source_review_url'],
	];
	Reviews\save_review_edit( $row_id, $changes );
	$edited = Reviews\review_edit_row( $row_id );
	$expect( $edited['review_text'] === $changes['review_text'] && $edited['content_hash'] === $row['content_hash'], 'Edit did not preserve the import identity.' );
	$expect( 'pending' === get_post( $post->ID )->post_status && 'Individueller Titel' === get_post( $post->ID )->post_title, 'Review edit did not preserve pending status or custom title.' );
	ob_start();
	Reviews\render_review_fields_box( get_post( $post->ID ) );
	$edited_form = ob_get_clean();
	$expect( str_contains( $edited_form, 'name="cfp_review_name" maxlength="191" value="Testname"' ), 'The editor did not show the saved display name.' );
	delete_option( Reviews\REVIEW_SHORT_TITLES_READY );
	Reviews\backfill_review_posts();
	$expect( 'Individueller Titel' === get_post( $post->ID )->post_title, 'Backfill overwrote a custom title.' );
	$stale = false;
	try {
		Reviews\save_review_edit( $row_id, $changes );
	} catch ( RuntimeException $error ) {
		$stale = true;
	}
	$expect( $stale, 'A stale form submitted successfully.' );
	$expect( false !== strpos( Reviews\bulk_publish_reviews( $redirect, Reviews\REVIEW_BULK_PUBLISH, $ready_ids ), 'cfp_review_bulk=1' ), 'Bulk result was not registered.' );
	$expect( [ 12, 0, 0 ] === get_transient( 'cfp_review_bulk_' . get_current_user_id() ), 'Bulk outcome was inaccurate.' );
	$totals = Reviews\review_totals();
	$expect( 52 + (int) $before['items'] === $totals['count'] && $totals['rating'] === round( ( 251 + (float) $before['stars'] ) / $totals['count'], 2 ), 'The public weighted average must include only published reviews and the baseline.' );
	$expect( 'Individueller Titel' === get_post( $post->ID )->post_title, 'Bulk publication overwrote the custom title.' );
	$expect( has_term( $term_id, 'category', $post->ID ), 'Moderation removed the review category.' );
	Reviews\bulk_publish_reviews( $redirect, Reviews\REVIEW_BULK_PUBLISH, $ready_ids );
	$expect( [ 0, 12, 0 ] === get_transient( 'cfp_review_bulk_' . get_current_user_id() ), 'Repeated publication was not idempotent.' );
	delete_transient( 'cfp_review_bulk_' . get_current_user_id() );
	$_GET['review_source'] = 'google';
	$_GET['review_page'] = '99';
	$cards = Reviews\latest_review_cards();
	$expect( 10 === count( $cards ), 'Expected exactly ten review cards.' );
	$expect( $cards[0]['review_text'] === 'CPT-Testtext 11 – Größe & Werte: "geprüft".', 'Newest published review not first.' );
	$expect( 'google' === $cards[0]['source'] && 'provenexpert' === $cards[1]['source'], 'Channels must be interleaved by date.' );
	$expect( strpos( $cards[9]['review_text'], 'CPT-Testtext 2 ' ) === 0, 'Tenth entry has the wrong date.' );
	$html = Reviews\render_archive();
	$expect( 10 === substr_count( $html, '<article class="cfp-review-card">' ), 'Wrong number of cards in the frontend.' );
	$expect( strpos( $html, 'cfp-review-avatar-placeholder' ) !== false && strpos( $html, 'cfp-review-stars' ) !== false, 'Avatar fallback or stars missing.' );
	$expect( strpos( $html, 'Weitere Google-Bewertungen anzeigen' ) > strrpos( $html, '</article>' ), 'Google link must follow the reviews.' );
	$expect( strpos( $html, 'Weitere ProvenExpert-Bewertungen anzeigen' ) > strrpos( $html, '</article>' ), 'ProvenExpert link must follow the reviews.' );
	$expect( strpos( $html, 'Originalbewertung auf Google' ) !== false && strpos( $html, 'Originalbewertung auf ProvenExpert' ) !== false, 'Original links missing.' );
	echo "CPT backfill and cross-source latest ten checks passed.\n";
} finally {
	wp_set_current_user( $old_user );
	if ( $legacy_term_id ) {
		wp_delete_term( $legacy_term_id, 'cfp_review_category' );
		unregister_taxonomy( 'cfp_review_category' );
	}
	if ( $term_id ) {
		wp_delete_term( $term_id, 'category' );
	}
	foreach ( $identities as $identity ) {
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $reviews WHERE identity_key = %s", $identity['identity_key'] ) );
		if ( $id ) {
			Reviews\moderate( $id, 'delete' );
			$wpdb->delete( $events, $identity );
		}
	}
	if ( $manual_post_id && get_post( $manual_post_id ) && Reviews\is_unlinked_review_draft( get_post( $manual_post_id ) ) ) {
		wp_delete_post( $manual_post_id, true );
	}
	if ( $baseline_before ) {
		Reviews\save_google_review_baseline( $baseline_before['count'], $baseline_before['rating'] );
	}
	update_option( Reviews\SETTINGS_OPTION, $original, false );
	if ( false === $fields_ready ) {
		delete_option( Reviews\REVIEW_FIELDS_READY );
	} else {
		update_option( Reviews\REVIEW_FIELDS_READY, $fields_ready, false );
	}
	if ( false === $short_titles_ready ) {
		delete_option( Reviews\REVIEW_SHORT_TITLES_READY );
	} else {
		update_option( Reviews\REVIEW_SHORT_TITLES_READY, $short_titles_ready, false );
	}
	if ( false === $date_ready ) {
		delete_option( Reviews\REVIEW_NATIVE_DATE_READY );
	} else {
		update_option( Reviews\REVIEW_NATIVE_DATE_READY, $date_ready, false );
	}
	if ( false === $categories_ready ) {
		delete_option( Reviews\REVIEW_CORE_CATEGORIES_READY );
	} else {
		update_option( Reviews\REVIEW_CORE_CATEGORIES_READY, $categories_ready, false );
	}
}
