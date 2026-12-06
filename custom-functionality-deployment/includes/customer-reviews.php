<?php

namespace WG_CFP\Customer_Reviews;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/customer-reviews/csv.php';
require_once __DIR__ . '/customer-reviews/store.php';
require_once __DIR__ . '/customer-reviews/admin.php';
require_once __DIR__ . '/customer-reviews/frontend.php';
require_once __DIR__ . '/customer-reviews/review-posts.php';
add_action( 'init', __NAMESPACE__ . '\\register_review_post_type', 20 );
require_once __DIR__ . '/customer-reviews/provenexpert.php';
require_once __DIR__ . '/customer-reviews/automation.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'cfp-reviews provenexpert', __NAMESPACE__ . '\\provenexpert_cli', [
		'synopsis' => '[--apply] [--resume]',
	] );
}

add_action( 'admin_menu', __NAMESPACE__ . '\register_admin_page' );
add_action( 'admin_post_wg_cfp_reviews', __NAMESPACE__ . '\handle_admin_action' );
add_action( 'template_redirect', __NAMESPACE__ . '\protect_archive_cache' );
add_shortcode( 'cfp_customer_reviews', __NAMESPACE__ . '\render_archive' );
add_shortcode( 'cfp_google_review', __NAMESPACE__ . '\render_google_review' );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_review_count' );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_review_settings' );
add_shortcode( 'cfp_review_footer', __NAMESPACE__ . '\render_review_footer' );
