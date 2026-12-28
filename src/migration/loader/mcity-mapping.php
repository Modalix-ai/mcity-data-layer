<?php
/**
 * מיפוי טהור: רשומת JSONL ← מה שנכתב לוורדפרס. אין כאן קריאה או כתיבה לוורדפרס, ולכן אפשר לבדוק אותו עם php בלבד
 * (tests/migration/loader/mapping-test.php). הכתיבה בפועל נמצאת ב-mcity-loader.php.
 *
 * טיוטה, לא רצה באתר. כללים לפי docs/10 סעיף 4 והחלטות 90, 94, 97.
 */

if ( ! defined( 'MCL_FIELD_KEYS' ) ) {
	/** מפתחות שדות ACF מהייצוא של 2026-11-25 (docs/reference/acf-export-2026-11-25.json). כותבים לפי מפתח, לא לפי שם (החלטה 94). */
	define( 'MCL_FIELD_KEYS', array(
		'mc_active'           => 'field_mc_active',
		'mc_subscription_end' => 'field_mc_subscription_end',
		'profession'          => 'field_6ab56a03b892f',
		'phone'               => 'field_6ab56c13bb1a4',
		'address'             => 'field_6ab56c36bb1a5',
		'url_business_card'   => 'field_6ac3edc08d729',
		'author_category'     => 'field_6abaac3d3ca67', // השם בפועל _author_category (קו תחתון)
		'mcity_cities'        => 'field_mcity_cities',
		'post_section'        => 'field_6accb676ef11e',
	) );
}

/** מפתחות usermeta של רשתות חברתיות (Yoast). facebook כבר היה, instagram ו-linkedin ו-youtube נוספו 27.12. */
const MCL_SOCIAL_META = array( 'facebook', 'instagram', 'linkedin', 'youtube' );
/** ימי השבוע בשמות השדות bc_hours_<יום>_from/_to/_closed של אתר הכרטיסים. */
const MCL_HOURS_DAYS = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );

/**
 * @param array $rec  שורה מ-users.jsonl
 * @return array {action: load|skip, reason, user: array, acf: array, meta: array, meta_defaults: array, city_slugs: string[], notes: string[]}
 *   meta_defaults: נכתבים רק אם המפתח עוד לא קיים אצל המשתמש, כדי שהרצה חוזרת לא תדרוס מה שהלקוח מילא בינתיים.
 */
function mcl_plan_user( array $rec ) {
	$plan = array( 'action' => 'skip', 'reason' => '', 'user' => array(), 'acf' => array(), 'meta' => array(), 'meta_defaults' => array(), 'city_slugs' => array(), 'notes' => array() );
	$kind = isset( $rec['kind'] ) ? $rec['kind'] : '';

	if ( ! empty( $rec['hold'] ) ) {
		$plan['reason'] = 'hold:' . implode( ',', (array) $rec['hold'] );
		return $plan;
	}
	if ( 'circle' === $kind ) {
		$plan['reason'] = 'circle_pending_X20'; // החלטה 90: מעגלים לא נכתבים עד שהמעצב יחליט איך הם מיוצגים
		return $plan;
	}
	if ( 'staff' === $kind ) {
		$plan['reason'] = 'staff_mapped_manually'; // חשבון צוות ממופה למשתמש קיים בהחלטה ידנית
		return $plan;
	}
	if ( ! in_array( $kind, array( 'expert', 'contributor' ), true ) ) {
		$plan['reason'] = 'unknown_kind:' . $kind;
		return $plan;
	}
	foreach ( array( 'key', 'login', 'role', 'display_name' ) as $req ) {
		if ( empty( $rec[ $req ] ) ) {
			$plan['reason'] = 'missing_' . $req;
			return $plan;
		}
	}

	$plan['action'] = 'load';
	// כתובת נכתבת אם היא ייחודית, או אם היא alias שהגירה יצרה (החלטה 111: email_alias=true, וה-email הוא expert-<id>@mcity.co.il).
	// בלי התנאי השני מומחה עם אימייל משותף/פגום נכתב בלי אימייל ולא יקבל שאלות (יומן M5 10.12: no_email=10).
	$email_ok = ( isset( $rec['email_status'] ) && 'unique' === $rec['email_status'] ) || ! empty( $rec['email_alias'] );
	$email    = ( $email_ok && ! empty( $rec['email'] ) ) ? strtolower( trim( $rec['email'] ) ) : '';
	if ( 'expert' === $kind && '' === $email ) {
		$plan['notes'][] = 'no_email'; // בלי אימייל: המומחה לא יקבל שאלות (docs/10, החלטה 96)
	}

	$bio  = isset( $rec['bio'] ) ? trim( (string) $rec['bio'] ) : '';
	$desc = '' !== $bio ? $bio : ( isset( $rec['short_description'] ) ? trim( (string) $rec['short_description'] ) : '' );

	// nicename: וורדפרס (sanitize_user במצב strict) מוחק אותיות שאינן ASCII, ובעברית מה שנשאר ריק
	// ו-wp_insert_user נכשל ("empty nicename", יומן M5 10.12). עד החלטת X19 משתמשים בגרסה
	// לטינית יציבה מהשם הטכני, והמקור העברי נשמר ב-meta להפניות 301.
	$nice_in  = isset( $rec['nicename'] ) ? (string) $rec['nicename'] : '';
	$nice_out = $nice_in;
	if ( '' !== $nice_in && ! preg_match( '/^[a-z0-9][a-z0-9._-]*$/', $nice_in ) ) {
		$nice_out        = substr( strtolower( str_replace( '_', '-', $rec['login'] ) ), 0, 50 );
		$plan['notes'][] = 'nicename_ascii_fallback';
	}

	$plan['user'] = array_filter(
		array(
			'user_login'   => $rec['login'],
			'user_email'   => $email,
			'user_nicename' => $nice_out,
			'display_name' => $rec['display_name'],
			'first_name'   => isset( $rec['first_name'] ) ? $rec['first_name'] : '',
			'last_name'    => isset( $rec['last_name'] ) ? $rec['last_name'] : '',
			'role'         => $rec['role'],
			'description'  => $desc,
		),
		static function ( $v ) {
			return '' !== $v && null !== $v;
		}
	);
	// user_email ריק חייב להישלח כריק (לא נשמט) כדי שעדכון ינקה כתובת ישנה
	$plan['user']['user_email'] = $email;

	// מזהים טכניים. מפתח ייחודי כי expert:8 ו-writer:8 הם משתמשים שונים
	$plan['meta']['_mc_legacy_key']  = $rec['key'];
	$plan['meta']['_mc_legacy_kind'] = $kind;
	if ( isset( $rec['legacy_id'] ) ) {
		$plan['meta']['_mc_legacy_id'] = (string) $rec['legacy_id'];
	}
	if ( '' !== $nice_in && $nice_in !== $nice_out ) {
		$plan['meta']['_mc_legacy_nicename'] = $nice_in;
	}

	if ( 'contributor' === $kind ) {
		return $plan;
	}

	// ---- מומחה ----
	$acf = array();
	$acf['mc_active'] = ( isset( $rec['mc_active'] ) && '0' === (string) $rec['mc_active'] ) ? '0' : '1';
	if ( ! empty( $rec['mc_subscription_end'] ) ) {
		if ( preg_match( '/^\d{8}$/', (string) $rec['mc_subscription_end'] ) ) {
			$acf['mc_subscription_end'] = (string) $rec['mc_subscription_end']; // Ymd, כמו return_format בשדה
		} else {
			$plan['notes'][] = 'bad_subscription_end';
		}
	}
	foreach ( array( 'profession', 'address', 'url_business_card' ) as $f ) {
		if ( ! empty( $rec[ $f ] ) ) {
			$acf[ $f ] = (string) $rec[ $f ];
		}
	}
	if ( ! empty( $rec['phone'] ) ) {
		$acf['phone'] = (string) $rec['phone']; // תמיד מחרוזת: השדה number, ואפס מוביל חייב להישמר (T2)
	}
	$plan['acf'] = $acf;

	// רשתות חברתיות: מפתחות usermeta של Yoast (docs/12) ואותם שדות שאתר הכרטיסים קורא. נכתבים רק אם יש ערך: שדה חסר לא חוסם כלום.
	foreach ( MCL_SOCIAL_META as $f ) {
		if ( ! empty( $rec[ $f ] ) ) {
			$plan['meta'][ $f ] = (string) $rec[ $f ];
		}
	}
	if ( ! empty( $rec['tiktok'] ) ) {
		$plan['meta']['bc_tiktok'] = (string) $rec['tiktok'];
	}
	if ( ! empty( $rec['whatsapp'] ) ) {
		$plan['meta']['bc_whatsapp'] = (string) $rec['whatsapp'];
	}
	if ( ! empty( $rec['user_url'] ) ) {
		$plan['user']['user_url'] = (string) $rec['user_url']; // wp_users.user_url, שדה "אתר" בכרטיס
	}

	// שעות פעילות (המעצב, 22.12): אם לא נכתבות בכלל, הכרטיס מציג א'-ה' 09:00-18:00 ו' עד 13:00. אין לנו שעות אמיתיות,
	// ולכן כותבים ערך ריק בכל שדות from ו-to ו-0 ב-closed של שבת, כדי שלא יוצגו שעות שגויות. רק אם עוד לא נכתבו.
	foreach ( MCL_HOURS_DAYS as $day ) {
		$plan['meta_defaults'][ 'bc_hours_' . $day . '_from' ] = '';
		$plan['meta_defaults'][ 'bc_hours_' . $day . '_to' ]   = '';
	}
	$plan['meta_defaults']['bc_hours_sat_closed'] = '0';

	// ערים: slugים. הפיכה למזהי מונחים נעשית בטוען (צריך וורדפרס)
	$cities = isset( $rec['cities'] ) && is_array( $rec['cities'] ) ? array_values( array_unique( $rec['cities'] ) ) : array();
	sort( $cities );
	$plan['city_slugs'] = $cities;
	if ( empty( $cities ) ) {
		$plan['notes'][] = 'no_cities';
	}
	if ( ! empty( $rec['national'] ) ) {
		$plan['notes'][] = 'national';
	}
	if ( ! empty( $rec['author_categories'] ) ) {
		$plan['notes'][] = 'author_category_unmapped'; // טבלת התאמה תחום ישן ← author_category עוד לא נבנתה (docs/10 סעיף 4)
	}

	// נתונים שנשמרים כמטא פרטית עד שיוחלט איך מציגים אותם
	if ( ! empty( $rec['short_description'] ) && '' !== $bio ) {
		$plan['meta']['_mc_legacy_short_description'] = (string) $rec['short_description'];
	}
	if ( ! empty( $rec['avatar_file'] ) ) {
		$plan['meta']['_mc_legacy_avatar_file'] = (string) $rec['avatar_file']; // נשמר כאן; משויך אחר כך על ידי wp mcity assign-images
	}
	if ( ! empty( $rec['minisite'] ) ) {
		$plan['meta']['_mc_legacy_minisite'] = mcl_json( $rec['minisite'] ); // המיניסייטים עוד לא נבנו (X4)
	}
	// באנרי עמוד מומחה (14 שדות חובה) לא נכתבים עד החלטת X23. אין כאן ערך ברירת מחדל מומצא.
	$plan['notes'][] = 'banners_not_written_X23';

	return $plan;
}

/** JSON בעברית בלי בריחה, זהה בוורדפרס ובבדיקה המקומית. */
function mcl_json( $v ) {
	return function_exists( 'wp_json_encode' ) ? wp_json_encode( $v, JSON_UNESCAPED_UNICODE ) : json_encode( $v, JSON_UNESCAPED_UNICODE );
}

/**
 * ערכי mcity_cities: מערך מסודר של מזהי מונחים כמחרוזות (החלטה 94, החוזה סעיף 2), כך ששאילתת LIKE על "5" עם מרכאות לא תופסת 15.
 *
 * @param int[] $term_ids
 * @return string[]
 */
function mcl_city_value( array $term_ids ) {
	$ids = array_values( array_unique( array_map( 'intval', $term_ids ) ) );
	sort( $ids );
	return array_map( 'strval', $ids );
}

/** האם מה שנשמר ב-usermeta (אחרי unserialize) הוא מערך מחרוזות. */
function mcl_is_string_id_array( $stored ) {
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return false;
	}
	foreach ( $stored as $v ) {
		if ( ! is_string( $v ) ) {
			return false;
		}
	}
	return true;
}

// =====================================================================================================================
// כתבות. מיפוי טהור: רשומת articles.jsonl ← מה שנכתב לוורדפרס. אותו עיקרון: בלי קריאה לוורדפרס, ניתן לבדיקה עם php בלבד.
// כללים: docs/10 סעיף 2, החלטות 58 (קטגוריות רק דרך mct_forward), 87 (שדות כתבה לא נדרשים, נשמרים כמטא פרטית),
// 92 (אסור לייבא pending), 99 (נושא ראשי לרדיו post_section).
// =====================================================================================================================

/** סטטוסים שמותר לכתוב. pending אסור: כל מעבר ל-pending שולח מייל למנהל האתר ומנפח את המונה (החלטה 92). */
const MCL_ALLOWED_STATUS = array( 'publish', 'draft' );

/**
 * הערים והנושאים שמופיעים בפלט ההגירה (out_v9, 32,152 כתבות לכתיבה). `mcity probe` בודק שכולם מוכרים ל-mct_cities() ול-mct_topics()
 * של המעצב, כי mct_forward מתעלם בשקט מעיר או נושא שאינם ברשימה שלו (הכתבה מקבלת אז פחות קטגוריות, בלי שגיאה).
 */
const MCL_EXPECTED_CITIES = array( 'ashdod', 'beer-sheva', 'drom-hasharon', 'haifa', 'holon', 'jerusalem', 'modiin', 'north', 'petah-tikva', 'ramat-gan', 'rehovot', 'rishon', 'sharon', 'tel-aviv' );
const MCL_EXPECTED_TOPICS = array( 'news', 'local-consumption', 'body-and-soul', 'culture-and-leisure', 'parents-and-children', 'relationships' );

/**
 * הנושאים שלנו (slug של המונחים) ← המפתחות ש-mct_topics() של המעצב מכיר (probe, 02.12). ארבעה מהשישה שונים, ו-mct_forward מתעלם בשקט
 * ממפתח שאינו מוכר: בלי המיפוי הזה כל הכתבות בצרכנות, גוף ונפש, תרבות והורים וילדים היו מקבלות עיר בלי נושא (56 מתוך 84 שילובים).
 * המונחים עצמם (הרכיב הרביעי ב-mct_topics) זהים ל-slug שלנו, והשוני הוא במפתח בלבד.
 */
const MCL_TOPIC_TO_MCT = array(
	'news'                 => 'news',
	'local-consumption'    => 'consumption',
	'body-and-soul'        => 'body-soul',
	'culture-and-leisure'  => 'culture',
	'parents-and-children' => 'parents-children',
	'relationships'        => 'relationships',
);

/** slugs של נושאים ← מפתחות של mct_topics(). נושא שאינו במיפוי עובר כמו שהוא (ו-probe ידווח עליו). */
function mcl_topic_keys( array $slugs ) {
	$out = array();
	foreach ( $slugs as $s ) {
		$out[] = isset( MCL_TOPIC_TO_MCT[ $s ] ) ? MCL_TOPIC_TO_MCT[ $s ] : $s;
	}
	return array_values( array_unique( $out ) );
}

/**
 * @param array $rec  שורה מ-articles.jsonl
 * @return array {action: load|skip, reason, post: array, modified: array, meta: array, yoast: array, city_slugs, topic_slugs, author_key, notes}
 *   post_author לא כאן: מזהה המשתמש ידוע רק בוורדפרס (הטוען מחפש לפי author_key).
 */
function mcl_plan_article( array $rec ) {
	$plan = array(
		'action' => 'skip', 'reason' => '', 'post' => array(), 'modified' => array(), 'meta' => array(), 'yoast' => array(),
		'city_slugs' => array(), 'topic_slugs' => array(), 'author_key' => '', 'notes' => array(),
	);
	if ( ! empty( $rec['hold'] ) ) {
		$plan['reason'] = 'hold:' . implode( ',', (array) $rec['hold'] );
		return $plan;
	}
	foreach ( array( 'key', 'legacy_id', 'title', 'status', 'post_date', 'post_date_gmt', 'author' ) as $req ) {
		if ( ! isset( $rec[ $req ] ) || '' === $rec[ $req ] ) {
			$plan['reason'] = 'missing_' . $req;
			return $plan;
		}
	}
	if ( ! in_array( $rec['status'], MCL_ALLOWED_STATUS, true ) ) {
		$plan['reason'] = 'bad_status:' . $rec['status']; // מגן: גם אם הפלט ישתנה, pending לא נכתב
		return $plan;
	}
	foreach ( array( 'post_date', 'post_date_gmt' ) as $d ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $rec[ $d ] ) ) {
			$plan['reason'] = 'bad_' . $d;
			return $plan;
		}
	}

	$plan['action']     = 'load';
	$plan['author_key'] = (string) $rec['author'];

	$plan['post'] = array(
		'post_type'    => 'post',
		'post_status'  => $rec['status'],
		'post_title'   => (string) $rec['title'],
		'post_content' => isset( $rec['content'] ) ? (string) $rec['content'] : '',
		'post_excerpt' => ( isset( $rec['excerpt'] ) && null !== $rec['excerpt'] ) ? (string) $rec['excerpt'] : '',
		'post_name'    => isset( $rec['slug'] ) ? (string) $rec['slug'] : '',
		'post_date'    => $rec['post_date'],
		'post_date_gmt' => $rec['post_date_gmt'],
		'ping_status'  => 'closed', // בלי pingback החוצה לקישורים של 32 אלף כתבות
	);
	// wp_insert_post מתעלם מ-post_modified שנשלח לו, ולכן הטוען כותב אותו אחר כך ישירות (T2-12 בודק שזה עובד)
	$plan['modified'] = array(
		'post_modified'     => isset( $rec['post_modified'] ) && '' !== $rec['post_modified'] ? $rec['post_modified'] : $rec['post_date'],
		'post_modified_gmt' => isset( $rec['post_modified_gmt'] ) && '' !== $rec['post_modified_gmt'] ? $rec['post_modified_gmt'] : $rec['post_date_gmt'],
	);
	if ( '' === $plan['post']['post_name'] ) {
		$plan['notes'][] = 'no_slug';
		unset( $plan['post']['post_name'] ); // וורדפרס ייצור מהכותרת
	}

	$cities = isset( $rec['cities'] ) && is_array( $rec['cities'] ) ? array_values( array_unique( $rec['cities'] ) ) : array();
	$topics = isset( $rec['topics'] ) && is_array( $rec['topics'] ) ? array_values( array_unique( $rec['topics'] ) ) : array();
	sort( $cities );
	sort( $topics );
	$plan['city_slugs']  = $cities;
	$plan['topic_slugs'] = $topics;
	if ( ! $cities && ! $topics ) {
		$plan['notes'][] = 'default_category_only'; // "מדורים בלבד": ברירת המחדל של וורדפרס, בלי mct_forward
	}

	// מטא טכני, כל ההיסטוריה נשמרת (החלטה 87: שדות שהאתר החדש לא מציג נשמרים כמטא פרטית)
	$m              = array();
	$m['_mc_legacy_key'] = (string) $rec['key'];
	$m['_mc_legacy_id']  = (string) $rec['legacy_id'];
	if ( isset( $rec['legacy_url'] ) && '' !== (string) $rec['legacy_url'] ) {
		$m['_mc_legacy_url'] = (string) $rec['legacy_url'];
	}
	$m['_mc_legacy_author_source'] = isset( $rec['author_source'] ) ? (string) $rec['author_source'] : '';
	if ( ! empty( $rec['legacy_sections'] ) ) {
		$m['_mc_legacy_sections'] = mcl_json( $rec['legacy_sections'] );
	}
	if ( $topics ) {
		$m['_mc_legacy_topics'] = mcl_json( $topics );
	}
	if ( ! empty( $rec['topic_primary'] ) ) {
		// הכתיבה לשדה post_section (רדיו, טקסונומיה section) תלויה בטבלת התאמה נושא ← מונח מדור שעוד לא קיימת (החלטה 99)
		$m['_mc_legacy_topic_primary'] = (string) $rec['topic_primary'];
		$plan['notes'][]               = 'post_section_not_written';
	}
	if ( ! empty( $rec['image_file'] ) ) {
		$m['_mc_legacy_image_file'] = (string) $rec['image_file']; // נשמר כאן; התמונה הראשית משויכת אחר כך על ידי wp mcity assign-images (אחרי load-images)
		$plan['notes'][]            = 'thumbnail_pending_assign_images';
	}
	if ( ! empty( $rec['image_credit'] ) ) {
		$m['_mc_legacy_image_credit'] = (string) $rec['image_credit'];
	}
	if ( ! empty( $rec['hide_date'] ) ) {
		$m['_mc_legacy_hide_date'] = '1';
	}
	if ( ! empty( $rec['related_legacy_ids'] ) ) {
		$m['_mc_legacy_related'] = mcl_json( array_values( $rec['related_legacy_ids'] ) );
	}
	if ( ! empty( $rec['refs']['youtube'] ) ) {
		$m['_mc_legacy_youtube'] = mcl_json( $rec['refs']['youtube'] );
	}
	if ( ! empty( $rec['refs']['inline_images'] ) ) {
		$plan['notes'][] = 'inline_images_pending_rewrite_bodies'; // הנתיבים נשארים כמו שהם עד wp mcity rewrite-bodies (אחרי load-images)
	}
	if ( ! empty( $rec['marketing_kind'] ) ) {
		$m['_mc_legacy_marketing_kind'] = (string) $rec['marketing_kind'];
	}
	if ( ! empty( $rec['flags'] ) ) {
		$m['_mc_legacy_flags'] = mcl_json( array_values( $rec['flags'] ) );
	}
	$plan['meta'] = $m;

	// Yoast (החלטה 85): כותרת SEO והפתיח כתיאור
	if ( ! empty( $rec['seo_title'] ) ) {
		$plan['yoast']['_yoast_wpseo_title'] = (string) $rec['seo_title'];
	}
	if ( '' !== $plan['post']['post_excerpt'] ) {
		$plan['yoast']['_yoast_wpseo_metadesc'] = $plan['post']['post_excerpt'];
	}
	return $plan;
}

/**
 * מפת חתימות צוות: "staff:mcity=kobi,staff:marketing=12" ← array(key => login או מזהה). בלי ערך מומצא: מפתח חסר = הכתבות שלו מדולגות.
 *
 * @return array|null null אם הפורמט שגוי
 */
function mcl_parse_staff_map( $s ) {
	$out = array();
	$s   = trim( (string) $s );
	if ( '' === $s ) {
		return $out;
	}
	foreach ( explode( ',', $s ) as $pair ) {
		$pair = trim( $pair );
		$pos  = strpos( $pair, '=' );
		if ( false === $pos || 0 === $pos || $pos === strlen( $pair ) - 1 ) {
			return null;
		}
		$k = trim( substr( $pair, 0, $pos ) );
		$v = trim( substr( $pair, $pos + 1 ) );
		if ( 0 !== strpos( $k, 'staff:' ) || '' === $v ) {
			return null;
		}
		$out[ $k ] = $v;
	}
	return $out;
}

/**
 * הופך את מה ש-mct_forward החזיר לרשימת מזהי מונחים לפי טקסונומיה, או null אם הצורה לא מוכרת (אז לא כותבים כלום, כי ניחוש ישבור את התיבה).
 * צורות נתמכות: (א) מערך שטוח של מזהי מונחים, (ב) מערך טקסונומיה ← מזהים או slugs.
 *
 * @param mixed    $res          התוצאה של mct_forward
 * @param callable $tax_of_term  fn(int $term_id): string|null שם הטקסונומיה של מונח
 * @param callable $id_of_slug   fn(string $taxonomy, string $slug): int|null
 * @return array|null array(taxonomy => int[])
 */
function mcl_normalize_forward( $res, callable $tax_of_term, callable $id_of_slug ) {
	if ( ! is_array( $res ) ) {
		return null;
	}
	if ( empty( $res ) ) {
		return array();
	}
	$out     = array();
	$is_list = array_keys( $res ) === range( 0, count( $res ) - 1 );
	if ( $is_list ) {
		foreach ( $res as $v ) {
			if ( ! is_int( $v ) && ! ( is_string( $v ) && ctype_digit( $v ) ) ) {
				return null;
			}
			$tax = $tax_of_term( (int) $v );
			if ( ! $tax ) {
				return null;
			}
			$out[ $tax ][] = (int) $v;
		}
		return $out;
	}
	foreach ( $res as $tax => $vals ) {
		if ( ! is_string( $tax ) || ! is_array( $vals ) ) {
			return null;
		}
		foreach ( $vals as $v ) {
			if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) {
				$out[ $tax ][] = (int) $v;
			} elseif ( is_string( $v ) && '' !== $v ) {
				$id = $id_of_slug( $tax, $v );
				if ( ! $id ) {
					return null;
				}
				$out[ $tax ][] = (int) $id;
			} else {
				return null;
			}
		}
	}
	return $out;
}

/**
 * האם mct_reverse החזיר את אותן ערים ונושאים שהכנסנו. true/false, או null אם הצורה לא מוכרת (לא מכריעים).
 * צורות: array('cities'=>[], 'topics'=>[]) (גם city/topic) או רשימה של שניים.
 */
function mcl_reverse_matches( $back, array $cities, array $topics ) {
	if ( ! is_array( $back ) ) {
		return null;
	}
	$bc = null;
	$bt = null;
	foreach ( array( 'cities', 'city' ) as $k ) {
		if ( isset( $back[ $k ] ) && is_array( $back[ $k ] ) ) {
			$bc = $back[ $k ];
		}
	}
	foreach ( array( 'topics', 'topic' ) as $k ) {
		if ( isset( $back[ $k ] ) && is_array( $back[ $k ] ) ) {
			$bt = $back[ $k ];
		}
	}
	if ( null === $bc && null === $bt && 2 === count( $back ) && isset( $back[0], $back[1] ) && is_array( $back[0] ) && is_array( $back[1] ) ) {
		$bc = $back[0];
		$bt = $back[1];
	}
	if ( null === $bc || null === $bt ) {
		return null;
	}
	$norm = static function ( $a ) {
		$a = array_map( 'strval', array_values( $a ) );
		sort( $a );
		return $a;
	};
	return $norm( $bc ) === $norm( $cities ) && $norm( $bt ) === $norm( $topics );
}

/**
 * סוג השינוי ש-WordPress עשה ב-slug: truncated (נחתך, מה שנשמר הוא תחילית של המבוקש), suffixed (נוסף -N בגלל התנגשות, אחרי חיתוך או בלעדיו),
 * other (כל דבר אחר, למשל ניקוי תווים).
 */
function mcl_slug_change_kind( $wanted, $got ) {
	if ( $got === $wanted ) {
		return 'same';
	}
	if ( preg_match( '/^(.*)-(\d+)$/su', $got, $m ) && ( $m[1] === $wanted || 0 === strpos( $wanted, $m[1] ) ) ) {
		return 'suffixed';
	}
	if ( '' !== $got && 0 === strpos( $wanted, $got ) ) {
		return 'truncated';
	}
	return 'other';
}
