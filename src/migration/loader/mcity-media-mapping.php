<?php
/**
 * מיפוי טהור לתמונות, קישורים והפניות (M4, M8, M9, M7). אין כאן קריאה או כתיבה לוורדפרס, ולכן אפשר לבדוק עם php בלבד
 * (tests/migration/loader/media-mapping-test.php). הכתיבה בפועל נמצאת ב-mcity-media.php וב-mcity-finish.php.
 *
 * כל הפונקציות אידמפוטנטיות: הרצה שנייה על תוכן שכבר עבר החלפה לא משנה אותו.
 */

/** סטטוסים של images-converted.csv שמותר לייבא. השאר (missing, failed, skipped_svg, skipped_animated) אין להם קובץ WebP. */
const MCL_MEDIA_IMPORTABLE = array( 'ok', 'above_target', 'over_limit', 'exists' );

/** סיומות שנחשבות קובץ תמונה בקישור (a href) בגוף כתבה. */
const MCL_MEDIA_IMG_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'jfif', 'svg', 'tif', 'tiff' );

/** אותיות קטנות בטוח ל-UTF-8 (במקביל ל-lower() של פייתון שבו נבנו המניפסט וה-CSV). */
function mcl_media_lower( $s ) {
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s, 'UTF-8' ) : strtolower( (string) $s );
}

/**
 * מפתח יציב לקובץ תמונה ישן: שם הקובץ בלבד, בלי נתיב ובלי query, באותיות קטנות.
 * זהה לכלל של mcimport (os.path.basename ואז lower), כך שנתיב כמו /files_media/ABC.JPG?x=1 ו-ABC.jpg נותנים אותו מפתח.
 */
function mcl_media_key( $path ) {
	$p = html_entity_decode( (string) $path, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$p = preg_replace( '/[?#].*$/s', '', $p );
	$p = str_replace( '\\', '/', $p );
	$pos = strrpos( $p, '/' );
	$b   = false === $pos ? $p : substr( $p, $pos + 1 );
	return mcl_media_lower( trim( $b ) );
}

/** מועמדים למפתח: כמו שהוא, ואחרי פענוח %XX (שם עם רווח או עברית). */
function mcl_media_key_candidates( $path ) {
	$k = mcl_media_key( $path );
	$c = array( $k );
	$d = mcl_media_key( rawurldecode( preg_replace( '/[?#].*$/s', '', html_entity_decode( (string) $path, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	if ( $d !== $k ) {
		$c[] = $d;
	}
	return $c;
}

/** האם הנתיב הוא קובץ מתוך files_media (ולא כתובת חיצונית). */
function mcl_media_is_legacy_path( $url ) {
	return false !== stripos( (string) $url, '/files_media/' );
}

/** סיומת באותיות קטנות, בלי query. ריק אם אין. */
function mcl_media_ext( $path ) {
	$k = mcl_media_key( $path );
	$p = strrpos( $k, '.' );
	return false === $p ? '' : substr( $k, $p + 1 );
}

/**
 * קורא את images-converted.csv (פלט images-convert).
 *
 * @return array( 'rows' => רשימת שורות (file, dest, status, out_w, out_h), 'by_key' => מפתח ← שורה מיובאת ראשונה, 'skipped' => ספירה לפי סטטוס שלא מיובא )
 */
function mcl_media_read_csv( $path ) {
	$out = array( 'rows' => array(), 'by_key' => array(), 'skipped' => array() );
	$fh  = fopen( $path, 'r' );
	if ( ! $fh ) {
		return $out;
	}
	$head = fgetcsv( $fh, 0, ',', '"', '' );
	if ( ! is_array( $head ) ) {
		fclose( $fh );
		return $out;
	}
	if ( isset( $head[0] ) ) {
		$head[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $head[0] ); // BOM של Excel
	}
	while ( false !== ( $r = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
		if ( ! $r || ( 1 === count( $r ) && null === $r[0] ) ) {
			continue;
		}
		$row = array();
		foreach ( $head as $i => $name ) {
			$row[ $name ] = isset( $r[ $i ] ) ? $r[ $i ] : '';
		}
		if ( empty( $row['file'] ) ) {
			continue;
		}
		$out['rows'][] = $row;
		$st            = isset( $row['status'] ) ? (string) $row['status'] : '';
		if ( ! in_array( $st, MCL_MEDIA_IMPORTABLE, true ) || empty( $row['dest'] ) ) {
			$out['skipped'][ $st ] = ( isset( $out['skipped'][ $st ] ) ? $out['skipped'][ $st ] : 0 ) + 1;
			continue;
		}
		$k = mcl_media_key( $row['file'] );
		if ( ! isset( $out['by_key'][ $k ] ) ) {
			$out['by_key'][ $k ] = $row;
		}
	}
	fclose( $fh );
	return $out;
}

/** שם יעד חוקי: קובץ webp בלי נתיב. מונע יציאה מהתיקייה. */
function mcl_media_safe_dest( $dest ) {
	$d = (string) $dest;
	return (bool) preg_match( '/^[^\/\\\\\x00]+\.webp$/iu', $d ) && '.' !== $d[0];
}

/**
 * החלפת נתיבי files_media בגוף כתבה (src של תמונה, ו-href של קישור לתמונה).
 *
 * @param callable $resolve  מקבל נתיב ישן ומחזיר כתובת חדשה (נתיב יחסי לשורש האתר), או null אם אין התאמה
 * @param array    $st       נספר: replaced, unresolved (רשימה), non_image_links, skipped_odd
 */
function mcl_media_rewrite_images( $html, callable $resolve, array &$st ) {
	foreach ( array( 'replaced' => 0, 'non_image_links' => 0, 'skipped_odd' => 0 ) as $k => $v ) {
		if ( ! isset( $st[ $k ] ) ) {
			$st[ $k ] = $v;
		}
	}
	if ( ! isset( $st['unresolved'] ) ) {
		$st['unresolved'] = array();
	}
	if ( false === stripos( (string) $html, '/files_media/' ) ) {
		return (string) $html;
	}
	return preg_replace_callback(
		'~(\b(?:src|href)\s*=\s*)(["\'])([^"\']*?/files_media/[^"\']*?)\2~iu',
		static function ( $m ) use ( $resolve, &$st ) {
			$url = $m[3];
			// ערכי src שהם בעצם HTML שנשבר (iframe בתוך src וכד'): לא נוגעים, רק סופרים
			if ( false !== stripos( $url, '&lt;' ) || false !== strpos( $url, '<' ) || false !== stripos( $url, 'youtube' ) ) {
				$st['skipped_odd']++;
				return $m[0];
			}
			$is_href = 0 === stripos( ltrim( $m[1] ), 'href' );
			if ( $is_href && ! in_array( mcl_media_ext( $url ), MCL_MEDIA_IMG_EXT, true ) ) {
				$st['non_image_links']++; // קישור למסמך (pdf וכד'): מחוץ להיקף ההחלפה
				return $m[0];
			}
			$new = $resolve( $url );
			if ( null === $new || '' === $new ) {
				$st['unresolved'][] = $url;
				return $m[0];
			}
			$st['replaced']++;
			return $m[1] . $m[2] . $new . $m[2];
		},
		(string) $html
	);
}

/**
 * החלפת קישורים פנימיים ישנים (?id=N) לכתובת הקבועה החדשה. רק אם הכתבה קיימת באתר החדש.
 *
 * @param callable $resolve מקבל מספר (מחרוזת) ומחזיר נתיב יחסי, או null
 */
function mcl_media_rewrite_links( $html, callable $resolve, array &$st ) {
	foreach ( array( 'links_replaced' => 0, 'links_unresolved' => 0 ) as $k => $v ) {
		if ( ! isset( $st[ $k ] ) ) {
			$st[ $k ] = $v;
		}
	}
	if ( false === strpos( (string) $html, 'id=' ) ) {
		return (string) $html;
	}
	return preg_replace_callback(
		'~(\bhref\s*=\s*)(["\'])((?:https?://(?:www\.)?mcity\.co\.il)?/?\?(?:[^"\'#]*?&(?:amp;)?)?id=(\d{4,18})(?:[&#][^"\']*)?)\2~iu',
		static function ( $m ) use ( $resolve, &$st ) {
			$new = $resolve( $m[4] );
			if ( null === $new || '' === $new ) {
				$st['links_unresolved']++;
				return $m[0];
			}
			$st['links_replaced']++;
			return $m[1] . $m[2] . $new . $m[2];
		},
		(string) $html
	);
}

/**
 * כללי החלפת שם מותג מקובץ טקסט: שורה לכל כלל, "ישן<TAB>חדש" (או פסיק). שורות ריקות והערות (#) מדולגות.
 * החלפה רק בטקסט שבין התגיות, לעולם לא בתוך תגית (כתובות ושמות מאפיינים נשארים). ברירת מחדל: אין כללים, אין שינוי.
 *
 * @return array|null מערך (ישן ← חדש), או null אם יש שורה פגומה
 */
function mcl_media_parse_brand_rules( $text ) {
	$rules = array();
	foreach ( preg_split( '/\R/u', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		$parts = false !== strpos( $line, "\t" ) ? explode( "\t", $line, 2 ) : explode( ',', $line, 2 );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$old = trim( $parts[0] );
		$new = trim( $parts[1] );
		if ( '' === $old || $old === $new ) {
			return null;
		}
		$rules[ $old ] = $new;
	}
	return $rules;
}

function mcl_media_apply_brand( $html, array $rules, array &$st ) {
	if ( ! isset( $st['brand_replaced'] ) ) {
		$st['brand_replaced'] = 0;
	}
	if ( ! $rules ) {
		return (string) $html;
	}
	$parts = preg_split( '/(<[^>]*>)/u', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	foreach ( $parts as $i => $p ) {
		if ( '' === $p || '<' === $p[0] ) {
			continue; // תגית: לא נוגעים
		}
		foreach ( $rules as $old => $new ) {
			$n = 0;
			$p = str_replace( $old, $new, $p, $n );
			$st['brand_replaced'] += $n;
		}
		$parts[ $i ] = $p;
	}
	return implode( '', $parts );
}

/** מזהי כתבות קשורות (מזהים ישנים) ← מזהי פוסט חדשים. מדלג על מי שלא קיים, ומחזיר גם את מה שלא נמצא. */
function mcl_related_resolve( array $legacy_ids, array $post_by_key ) {
	$ids = array();
	$missing = array();
	foreach ( $legacy_ids as $lid ) {
		$k = 'article:' . (int) $lid;
		if ( isset( $post_by_key[ $k ] ) ) {
			$ids[ $post_by_key[ $k ] ] = $post_by_key[ $k ];
		} else {
			$missing[] = (int) $lid;
		}
	}
	return array( 'ids' => array_values( $ids ), 'missing' => $missing );
}

/** נתיב יחסי נקי (בלי דומיין), תמיד מתחיל ב-/. */
function mcl_redirect_path( $url ) {
	$p = (string) $url;
	$p = preg_replace( '~^https?://[^/]+~i', '', $p );
	return '' === $p ? '/' : ( '/' === $p[0] ? $p : '/' . $p );
}

/** שורת CSV בפורמט הייבוא של התוסף Redirection: source,target,regex,code. */
function mcl_redirect_line( $source, $target, $code = 301 ) {
	$h = fopen( 'php://temp', 'w+' );
	fputcsv( $h, array( $source, $target, 0, (int) $code ), ',', '"', '' );
	rewind( $h );
	$s = rtrim( (string) stream_get_contents( $h ), "\n" );
	fclose( $h );
	return $s;
}

const MCL_REDIRECT_HEADER = 'source,target,regex,code';

/** מקור הפניה של כתבה ישנה: /?id=<מספר>. המספר הוא legacy_url (לא legacy_id). */
function mcl_redirect_article_source( $legacy_url ) {
	return '/?id=' . preg_replace( '/\D/', '', (string) $legacy_url );
}

/** מקור הפניה של מומחה ישן: /expert/<nicename>/ (עברית כמו שהיא). */
function mcl_redirect_expert_source( $nicename, $prefix = '/expert/' ) {
	return rtrim( $prefix, '/' ) . '/' . trim( (string) $nicename, '/' );
}
