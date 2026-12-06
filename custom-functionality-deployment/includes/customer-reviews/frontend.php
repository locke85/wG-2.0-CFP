<?php

namespace WG_CFP\Customer_Reviews;

function source_label( string $source ): string {
	return [ 'provenexpert' => 'ProvenExpert', 'google' => 'Google', 'manual' => 'Website' ][ $source ] ?? $source;
}

function google_link( string $url, string $label ): void {
	if ( $url ) {
		echo '<a class="cfp-review-external" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label )
			. '<span class="screen-reader-text"> (öffnet in einem neuen Tab)</span></a>';
	}
}

function render_google_review( $attributes = [] ): string {
	$settings = settings();
	if ( ! $settings['enabled'] || ! $settings['google_review'] ) {
		return '';
	}
	$attributes = shortcode_atts( [ 'template' => '', 'anchor' => '' ], $attributes, 'cfp_google_review' );
	$anchor = sanitize_title( $attributes['anchor'] );
	$field = wp_unique_id( 'cfp-review-text-' );
	$default = 'Ich habe das Angebot genutzt. Meine Erfahrung damit: ';
	$template = $attributes['template'] ?: $default;
	enqueue_review_styles();
	$root = dirname( __DIR__, 2 );
	$script = 'assets/customer-reviews/google-review.js';
	wp_enqueue_script( 'wg-cfp-google-review', plugins_url( $script, $root . '/custom-functionality.php' ), [], (string) filemtime( $root . '/' . $script ), true );
	ob_start();
	?>
	<div class="cfp-google-review" data-cfp-google-review<?php if ( $anchor ) : ?> id="<?php echo esc_attr( $anchor ); ?>"<?php endif; ?>>
		<p>Wenn Sie Ihre Erfahrung teilen möchten, schreiben Sie Ihre Bewertung direkt bei Google. Dieser Satzanfang ist freiwillig. Bitte geben Sie keine vertraulichen Angaben ein.</p>
		<p><label for="<?php echo esc_attr( $field ); ?>">Optionaler Satzanfang</label><br>
		<textarea id="<?php echo esc_attr( $field ); ?>" rows="3" cols="32"><?php echo esc_textarea( $template ); ?></textarea></p>
		<p><button type="button" class="button cfp-review-external" hidden>Text kopieren und Google öffnen</button></p>
		<p role="status" aria-live="polite"></p>
		<p data-cfp-review-target><?php google_link( $settings['google_review'], 'Eigenen Text bei Google schreiben' ); ?></p>
	</div>
	<?php
	return ob_get_clean();
}

function protect_archive_cache(): void {
	$page = get_queried_object();
	if ( is_singular() && $page instanceof \WP_Post && has_shortcode( $page->post_content, 'cfp_customer_reviews' ) ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		if ( settings()['archive_noindex'] ) {
			header( 'X-Robots-Tag: noindex, follow', true );
			add_filter( 'wpseo_robots', static fn() => 'noindex, follow', 99 );
			add_filter( 'wp_robots', static function ( array $robots ): array {
				unset( $robots['index'], $robots['nofollow'] );
				return [ 'noindex' => true, 'follow' => true ] + $robots;
			}, 99 );
		}
	}
}

/**
 * Keep the noindex archive out of the default and Yoast page sitemaps.
 */
function exclude_archive_from_sitemap( array $excluded ): array {
	if ( settings()['archive_noindex'] ) {
		$page = get_page_by_path( 'bewertungen' );
		if ( $page && has_shortcode( $page->post_content, 'cfp_customer_reviews' ) ) {
			$excluded[] = (int) $page->ID;
		}
	}
	return $excluded;
}

add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', __NAMESPACE__ . '\exclude_archive_from_sitemap' );
add_filter( 'wp_sitemaps_posts_query_args', static function ( array $args, string $post_type ): array {
	if ( 'page' === $post_type ) {
		$args['post__not_in'] = exclude_archive_from_sitemap( $args['post__not_in'] ?? [] );
	}
	return $args;
}, 10, 2 );

function latest_review_cards(): array {
	global $wpdb;
	if ( ! get_option( REVIEW_POSTS_READY ) ) {
		[ $reviews ] = tables();
		return $wpdb->get_results(
			"SELECT source, source_url, source_review_url, review_date, rating, reviewer_name, review_text, owner_reply FROM $reviews WHERE status = 'published' ORDER BY review_date DESC, id DESC LIMIT 10",
			ARRAY_A
		) ?: [];
	}
	$native_date = get_option( REVIEW_NATIVE_DATE_READY );
	$sort = $native_date ? [ 'orderby' => [ 'date' => 'DESC', 'ID' => 'DESC' ] ] : [
		'meta_key' => '_cfp_review_date',
		'orderby' => [ 'meta_value' => 'DESC', 'ID' => 'DESC' ],
	];
	$posts = get_posts( [
		'post_type' => REVIEW_POST_TYPE,
		'post_status' => 'publish',
		'posts_per_page' => 10,
		'ignore_sticky_posts' => true,
	] + $sort );
	return array_map( static function ( \WP_Post $post ) use ( $native_date ): array {
		$meta = static fn( string $name ): string => (string) get_post_meta( $post->ID, '_cfp_review_' . $name, true );
		return [
			'source' => $meta( 'source' ),
			'source_url' => $meta( 'profile' ),
			'source_review_url' => $meta( 'original' ),
			'review_date' => $native_date ? $post->post_date : $meta( 'date' ),
			'rating' => $meta( 'rating' ),
			'reviewer_name' => $meta( 'name' ),
			'review_text' => $post->post_content,
			'owner_reply' => $meta( 'reply' ),
			'avatar' => get_post_thumbnail_id( $post ),
		];
	}, $posts );
}

function enqueue_review_styles(): void {
	$root = dirname( __DIR__, 2 );
	$style = 'assets/customer-reviews/review-cards.css';
	wp_enqueue_style( 'wg-cfp-review-cards', plugins_url( $style, $root . '/custom-functionality.php' ), [], (string) filemtime( $root . '/' . $style ) );
}

function render_review_rating( float $rating ): void {
	$rating = max( 0, min( 5, $rating ) );
	$label = number_format_i18n( $rating, floor( $rating ) === $rating ? 0 : 2 );
	?>
	<span class="cfp-review-rating">
		<span class="cfp-review-stars" aria-hidden="true">★★★★★<span style="width:<?php echo esc_attr( (string) ( $rating * 20 ) ); ?>%">★★★★★</span></span>
		<span><?php echo esc_html( $label ); ?> von 5 Sternen</span>
	</span>
	<?php
}

function render_archive(): string {
	$settings = settings();
	if ( ! $settings['enabled'] || SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
		return '';
	}
	$rows = latest_review_cards();
	enqueue_review_styles();
	$title_id = wp_unique_id( 'cfp-review-title-' );
	ob_start();
	?>
	<section class="cfp-customer-reviews" aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
		<h2 id="<?php echo esc_attr( $title_id ); ?>">Kundenbewertungen</h2>
		<?php $totals = review_totals(); ?>
		<?php if ( $totals && $totals['count'] ) : ?>
			<p><?php echo esc_html( review_totals_label( $totals ) ); ?></p>
		<?php endif; ?>
		<?php if ( ! $rows ) : ?>
			<p>Hier sind derzeit keine archivierten Bewertungen veröffentlicht.</p>
		<?php endif; ?>
		<?php foreach ( $rows as $row ) : ?>
			<?php
			$date = substr( $row['review_date'], 0, 10 );
			$source = source_label( $row['source'] );
			$name = $row['reviewer_name'] ?: 'Anonym';
			?>
			<article class="cfp-review-card">
				<div class="cfp-review-card-header">
					<?php if ( ! empty( $row['avatar'] ) ) : ?>
						<?php echo wp_get_attachment_image( (int) $row['avatar'], 'thumbnail', false, [ 'class' => 'cfp-review-avatar', 'alt' => '' ] ); ?>
					<?php else : ?>
						<span class="cfp-review-avatar cfp-review-avatar-placeholder" aria-hidden="true"></span>
					<?php endif; ?>
					<div>
						<h3><?php echo esc_html( $name ); ?></h3>
						<p class="cfp-review-source"><?php echo esc_html( $source ); ?> · <time datetime="<?php echo esc_attr( $date ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $date . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) ) ); ?></time></p>
					</div>
				</div>
				<p><?php render_review_rating( (float) $row['rating'] ); ?></p>
				<?php if ( '' !== $row['review_text'] ) : ?>
					<blockquote><?php echo nl2br( esc_html( $row['review_text'] ) ); ?></blockquote>
				<?php endif; ?>
				<?php if ( '' !== $row['owner_reply'] ) : ?>
					<p><strong>Antwort</strong> <?php echo nl2br( esc_html( $row['owner_reply'] ) ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $row['source_review_url'] ) ) : ?>
					<p><a href="<?php echo esc_url( $row['source_review_url'] ); ?>"><?php echo esc_html( 'Originalbewertung auf ' . $source ); ?></a></p>
				<?php elseif ( $row['source_url'] ) : ?>
					<p><a href="<?php echo esc_url( $row['source_url'] ); ?>"><?php echo esc_html( 'Profil auf ' . $source ); ?></a></p>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
		<?php if ( $settings['google_profile'] || $settings['source_url'] || $settings['google_review'] ) : ?>
			<nav aria-label="Weitere Bewertungen">
				<ul>
					<?php if ( $settings['google_profile'] ) : ?>
						<li><?php google_link( $settings['google_profile'], 'Weitere Google-Bewertungen anzeigen' ); ?></li>
					<?php endif; ?>
					<?php if ( $settings['source_url'] ) : ?>
						<li><?php google_link( $settings['source_url'], 'Weitere ProvenExpert-Bewertungen anzeigen' ); ?></li>
					<?php endif; ?>
					<?php if ( $settings['google_review'] ) : ?>
						<li><?php google_link( $settings['google_review'], 'Bei Google bewerten' ); ?></li>
					<?php endif; ?>
				</ul>
			</nav>
		<?php endif; ?>
	</section>
	<?php
	return ob_get_clean();
}

function register_review_count(): void {
	register_rest_route( 'wg-cfp/v1', '/review-count', [
		'methods' => \WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => __NAMESPACE__ . '\review_count_response',
	] );
}

function review_totals( bool $inventory = false ): ?array {
	global $wpdb;
	if ( ! settings()['enabled'] || SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
		return null;
	}
	[ $reviews ] = tables();
	$selection = $inventory
		? "id IN (SELECT COALESCE(MAX(CASE WHEN status = 'published' THEN id END), MAX(id)) FROM $reviews WHERE status IN ('published', 'pending') GROUP BY source, identity_key)"
		: "status = 'published'";
	$rows = $wpdb->get_row( "SELECT COUNT(*) AS items, COALESCE(SUM(rating), 0) AS stars FROM $reviews WHERE $selection", ARRAY_A );
	if ( ! $rows ) {
		return null;
	}
	$baseline = google_review_baseline();
	$count = $baseline['count'] + (int) $rows['items'];
	return [
		'count' => $count,
		'rating' => $count ? round( ( $baseline['count'] * $baseline['rating'] + (float) $rows['stars'] ) / $count, 2 ) : null,
		'google_baseline_count' => $baseline['count'],
		'website_count' => (int) $rows['items'],
	];
}

function review_totals_label( array $totals ): string {
	return sprintf( '%s Bewertungen · %s von 5 Sternen', number_format_i18n( $totals['count'] ), number_format_i18n( $totals['rating'], 2 ) );
}

function review_count_response() {
	if ( ! settings()['enabled'] || SCHEMA_VERSION !== get_option( SCHEMA_OPTION ) ) {
		return new \WP_Error( 'cfp_review_count_unavailable', 'Der Bewertungszähler ist nicht verfügbar.', [ 'status' => 404 ] );
	}
	$totals = review_totals();
	if ( null === $totals ) {
		return new \WP_Error( 'cfp_review_count_unavailable', 'Der Bewertungszähler ist nicht verfügbar.', [ 'status' => 503 ] );
	}
	return new \WP_REST_Response(
		$totals,
		200,
		[ 'Cache-Control' => 'no-store' ]
	);
}

function enqueue_review_count_script(): void {
	$root = dirname( __DIR__, 2 );
	$script = 'assets/customer-reviews/review-count.js';
	wp_enqueue_script( 'wg-cfp-review-count', plugins_url( $script, $root . '/custom-functionality.php' ), [], (string) filemtime( $root . '/' . $script ), true );
}

function render_footer_review_numbers( string $content ): string {
	$count_pattern = '~(<div class="gb-headline gb-headline-4892d2d1 gb-headline-text">)(?:\[cfp_review_footer_count\]|[0-9.,]+)( Bewertungen</div>)~';
	$rating_pattern = '~<span property="ratingValue">(?:\[cfp_review_footer_rating\]|[0-9.,]+)</span>~';
	if ( 1 !== preg_match_all( $count_pattern, $content ) || 1 !== preg_match_all( $rating_pattern, $content ) ) {
		return $content;
	}
	$totals = review_totals();
	if ( ! $totals || null === $totals['rating'] ) {
		return strtr( $content, [ '[cfp_review_footer_count]' => '0', '[cfp_review_footer_rating]' => '–' ] );
	}
	$endpoint = esc_url( rest_url( 'wg-cfp/v1/review-count' ) );
	$content = preg_replace_callback( $count_pattern, static fn( array $node ): string =>
		$node[1] . '<span data-cfp-review-stat="count" data-cfp-review-endpoint="' . $endpoint . '">' .
		esc_html( number_format_i18n( $totals['count'] ) ) . '</span>' . $node[2], $content
	);
	$content = preg_replace_callback( $rating_pattern, static fn(): string =>
		'<span property="ratingValue" data-cfp-review-stat="rating" data-cfp-review-endpoint="' . $endpoint . '" content="' .
		esc_attr( number_format( $totals['rating'], 2, '.', '' ) ) . '">' .
		esc_html( number_format_i18n( $totals['rating'], 2 ) ) . '</span>', $content
	);
	enqueue_review_count_script();
	return $content;
}
add_filter( 'generate_do_block_element_content', __NAMESPACE__ . '\render_footer_review_numbers', 20 );

function enqueue_review_footer_editor(): void {
	$post = get_post();
	if ( ! $post || 'gp_elements' !== $post->post_type || ! str_contains( $post->post_content, '[cfp_review_footer_count]' ) ) {
		return;
	}
	$totals = review_totals();
	if ( ! $totals || null === $totals['rating'] ) {
		return;
	}
	$root = dirname( __DIR__, 2 );
	$script = 'assets/customer-reviews/review-footer-editor.js';
	$handle = 'wg-cfp-review-footer-editor';
	wp_enqueue_script( $handle, plugins_url( $script, $root . '/custom-functionality.php' ), [ 'wp-blocks', 'wp-data', 'wp-element', 'wp-hooks' ], (string) filemtime( $root . '/' . $script ), true );
	wp_add_inline_script( $handle, 'window.cfpReviewFooterEditor = ' . wp_json_encode( [
		'count' => number_format_i18n( $totals['count'] ),
		'rating' => number_format_i18n( $totals['rating'], 2 ),
	] ) . ';', 'before' );
}
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\enqueue_review_footer_editor' );

function render_review_footer(): string {
	$page = get_page_by_path( 'bewertungen' );
	if ( ! settings()['enabled'] || ! $page || 'publish' !== $page->post_status ) {
		return '';
	}
	enqueue_review_count_script();
	$summary = '';
	$totals = review_totals();
	if ( $totals && $totals['count'] ) {
		enqueue_review_styles();
		ob_start();
		render_review_rating( (float) $totals['rating'] );
		$summary = '<div class="cfp-review-footer-rating">' . ob_get_clean() . '</div>';
	}
	return $summary . sprintf(
		'<a href="%s" data-cfp-review-count="%s">Kundenbewertungen<span hidden></span></a>',
		esc_url( get_permalink( $page ) ),
		esc_url( rest_url( 'wg-cfp/v1/review-count' ) )
	);
}
