<?php
/**
 * Plugin Name: MCity Importer (draft)
 * Description: מריץ ייבוא ובדיקות (probe, t2, משתמשים, כתבות) ממסך הניהול, לשרת בלי WP-CLI. טיוטה. להתקנה בעותק בלבד. כתיבה אמיתית חסומה עד MCITY_RUNNER_ALLOW_COMMIT ב-wp-config.php.
 * Version: 0.1.0
 * Author: modalix ai
 * Requires PHP: 7.4
 *
 * עטיפה של mcity-web-runner.php כתוסף רגיל, להתקנה דרך תוספים ← הוספה ← העלאה (בלי גישת קבצים).
 * הסרה: ביטול הפעלה ומחיקה במסך התוספים.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mcity-web-runner.php';
