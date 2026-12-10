<?php
/**
 * Plugin Name: MCity Search
 * Description: חיפוש גלובלי ל-MCity: אינדקס FULLTEXT משלנו (כתבות, מומחים, מעגלים) עם נרמול עברית, נקודת REST, ומסך ניהול לבנייה ובדיקה.
 * Version: 0.1.0
 * Author: modalix ai
 * Requires PHP: 7.4
 *
 * התקנה על העותק: להעלות את התיקייה mcity-search ל-wp-content/plugins (או zip דרך "הוסף תוסף"), ולהפעיל.
 * ההפעלה יוצרת שתי טבלאות ריקות ({prefix}mc_search, {prefix}mc_search_experts) ולא נוגעת בשום דבר אחר.
 * בנייה מקבצי JSONL דורשת הגדרה מפורשת ב-wp-config.php: define( 'MCITY_SEARCH_ALLOW_BUILD', true );
 * ראו src/search/README.md ו-docs/11-global-search-design.md.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MCS_VERSION', '0.1.0' );
define( 'MCS_DIR', __DIR__ . '/' );

foreach ( array( 'class-normalize', 'city-names', 'class-schema', 'class-index', 'class-search', 'class-source-jsonl', 'class-rest', 'class-admin' ) as $mcs_f ) {
	require_once MCS_DIR . 'includes/' . $mcs_f . '.php';
}

register_activation_hook( __FILE__, function () {
	global $wpdb;
	MCS_Schema::create( $wpdb );
} );

add_action( 'rest_api_init', array( 'MCS_Rest', 'register' ) );
if ( is_admin() ) {
	MCS_Admin::init();
}
