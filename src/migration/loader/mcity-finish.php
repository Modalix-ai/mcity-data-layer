<?php
/**
 * שלבי הסיום של ההגירה (M7, M9, M10 וסנכרון כרטיסים). נטען מ-mcity-loader.php, לא עומד לבד.
 *
 *   wp mcity link-related     --allow-host=<דומיין> [--commit]                       כתבות קשורות: מזהים ישנים ← מזהי פוסט חדשים
 *   wp mcity export-redirects --allow-host=<דומיין> --out=<תיקייה> [--images]         קובצי CSV להפניות 301 (תוסף Redirection)
 *   wp mcity verify           --allow-host=<דומיין> [--articles=..jsonl] [--users=..jsonl] [--images-csv=..csv]   בדיקת שלמות, קריאה בלבד
 *   wp mcity sync-cards       --allow-host=<דומיין> --cards-url=<כתובת> ...          סנכרון כרטיסים (רשת! רק עם --commit ו-אישורים)
 *
 * link-related, export-redirects ו-verify לא עושים רשת. sync-cards היחידה ששולחת בקשות החוצה, והיא חסומה כברירת מחדל.
 */

if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) && ! defined( 'MCITY_WEB_RUNNER' ) ) {
	return;
}

require_once __DIR__ . '/mcity-media-mapping.php';

/** M7: מתרגם את `_mc_legacy_related` (מזהי כתבה ישנים) לשדה `_mc_related_ids` (מזהי פוסט חדשים). */
class MCity_Related_Command {

	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();
		$o      = MCity_Media_Common::opts( $assoc );
		$commit = $o['commit'];
		if ( ! $commit ) {
			MCity_Media_Common::require_rollback_safe();
		}
		$by_key = MCity_Loader_Common::legacy_map( $wpdb->postmeta, 'post_id' );
		$rows   = (array) $wpdb->get_results( "SELECT post_id AS id, meta_value AS v FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_related' ORDER BY post_id", ARRAY_A ); // phpcs:ignore WordPress.DB
		$total  = count( $rows );
		WP_CLI::log( sprintf( '%d כתבות עם קשורות, %d כתבות נטענו.', $total, count( $by_key ) ) );

		$st        = array( 'seen' => 0, 'written' => 0, 'unchanged' => 0, 'no_related_found' => 0, 'bad_json' => 0, 'related_links' => 0, 'related_missing' => 0 );
		$time_stop = false;
		$in_batch  = 0;
		$i         = $o['offset'];
		MCity_Loader_Common::begin();
		for ( ; $i < $total; $i++ ) {
			if ( $o['limit'] && $st['seen'] >= $o['limit'] ) {
				break;
			}
			if ( $o['deadline'] && microtime( true ) > $o['deadline'] ) {
				$time_stop = true;
				break;
			}
			$st['seen']++;
			$legacy = json_decode( (string) $rows[ $i ]['v'], true );
			if ( ! is_array( $legacy ) ) {
				$st['bad_json']++;
				continue;
			}
			$res = mcl_related_resolve( $legacy, $by_key );
			$st['related_links']   += count( $res['ids'] );
			$st['related_missing'] += count( $res['missing'] );
			$pid = (int) $rows[ $i ]['id'];
			if ( ! $res['ids'] ) {
				$st['no_related_found']++;
				continue;
			}
			$val = wp_json_encode( $res['ids'] );
			if ( (string) get_post_meta( $pid, '_mc_related_ids', true ) === $val ) {
				$st['unchanged']++;
				continue;
			}
			update_post_meta( $pid, '_mc_related_ids', $val );
			$st['written']++;
			if ( $commit && ++$in_batch >= $o['batch'] ) {
				MCity_Loader_Common::end( true );
				MCity_Loader_Common::begin();
				$in_batch = 0;
			}
		}
		MCity_Loader_Common::end( $commit );
		MCity_Media_Common::emit(
			array(
				'mode' => $commit ? 'COMMIT' : 'DRY-RUN (rolled back)', 'next_offset' => $i, 'finished' => ! $time_stop && $i >= $total,
				'args' => array( 'offset' => $o['offset'], 'limit' => $o['limit'], 'total' => $total ), 'stats' => $st,
				'note' => 'נכתב ל-_mc_related_ids (JSON של מזהי פוסט). אין שדה ACF יעד באתר החדש, והתבנית היא שתחליט איך להציג.',
			),
			$assoc
		);
		WP_CLI::success( $commit ? 'נכתב.' : 'ניסיון הסתיים, לא נכתב כלום.' );
	}
}

/** M9: מייצא קובצי CSV להפניות 301. לא כותב לאתר ולא עושה רשת. הקבצים מכילים שמות מומחים: מחוץ לריפו. */
class MCity_Redirects_Command {

	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		$out = isset( $assoc['out'] ) ? rtrim( (string) $assoc['out'], '/\\' ) : '';
		if ( '' === $out || ! is_dir( $out ) || ! is_writable( $out ) ) {
			WP_CLI::error( 'חובה --out=<תיקייה קיימת וניתנת לכתיבה>, מחוץ לריפו ומחוץ לספריית האתר.' );
		}
		$root = realpath( ABSPATH );
		$real = realpath( $out );
		if ( $root && $real && 0 === strpos( $real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR ) ) {
			WP_CLI::warning( 'תיקיית הפלט בתוך ספריית האתר: הקבצים (שמות מומחים) עלולים להיות נגישים מהרשת.' );
		}
		$prefix  = isset( $assoc['expert-prefix'] ) ? (string) $assoc['expert-prefix'] : '/expert/';
		$pattern = isset( $assoc['expert-target'] ) ? (string) $assoc['expert-target'] : ''; // למשל /expert/{nicename}/. ריק = כתובת הארכיון של הכותב
		$st      = array( 'articles' => 0, 'articles_unpublished' => 0, 'experts' => 0, 'experts_skipped' => 0, 'images' => 0 );

		// כתבות: /?id=<legacy_url> ← הכתובת הקבועה
		$fa = fopen( $out . '/redirects-articles.csv', 'w' );
		fwrite( $fa, MCL_REDIRECT_HEADER . "\n" );
		foreach ( (array) $wpdb->get_results( "SELECT post_id AS id, meta_value AS k FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_url' ORDER BY post_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			if ( 'publish' !== get_post_status( (int) $r['id'] ) ) {
				$st['articles_unpublished']++;
				continue;
			}
			fwrite( $fa, mcl_redirect_line( mcl_redirect_article_source( $r['k'] ), mcl_redirect_path( wp_make_link_relative( get_permalink( (int) $r['id'] ) ) ) ) . "\n" );
			$st['articles']++;
		}
		fclose( $fa );

		// מומחים: /expert/<nicename ישן> ← עמוד המומחה
		$fe = fopen( $out . '/redirects-experts.csv', 'w' );
		fwrite( $fe, MCL_REDIRECT_HEADER . "\n" );
		foreach ( (array) $wpdb->get_results( "SELECT user_id AS id FROM {$wpdb->usermeta} WHERE meta_key = '_mc_legacy_kind' AND meta_value = 'expert' ORDER BY user_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$uid = (int) $r['id'];
			$u   = get_userdata( $uid );
			if ( ! $u ) {
				$st['experts_skipped']++;
				continue;
			}
			$old = (string) get_user_meta( $uid, '_mc_legacy_nicename', true );
			if ( '' === $old ) {
				$old = (string) $u->user_nicename;
			}
			$target = '' !== $pattern ? str_replace( '{nicename}', $u->user_nicename, $pattern ) : wp_make_link_relative( get_author_posts_url( $uid ) );
			$src    = mcl_redirect_expert_source( $old, $prefix );
			fwrite( $fe, mcl_redirect_line( $src, mcl_redirect_path( $target ) ) . "\n" );
			$st['experts']++;
		}
		fclose( $fe );

		// תמונות (אופציונלי, אלפי שורות): /files_media/<קובץ> ← הקובץ החדש
		if ( ! empty( $assoc['images'] ) ) {
			$base  = MCity_Media_Common::uploads_url_path();
			$files = MCity_Media_Common::attachment_files();
			$fi = fopen( $out . '/redirects-images.csv', 'w' );
			fwrite( $fi, MCL_REDIRECT_HEADER . "\n" );
			foreach ( (array) $wpdb->get_results( "SELECT m.meta_value AS k, o.meta_value AS o FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} o ON o.post_id = m.post_id AND o.meta_key = '_mc_legacy_image_name' WHERE m.meta_key = '_mc_legacy_image' ORDER BY m.post_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				if ( ! isset( $files[ $r['k'] ] ) ) {
					continue;
				}
				fwrite( $fi, mcl_redirect_line( '/files_media/' . $r['o'], $base . '/' . MCity_Media_Common::encode_path( $files[ $r['k'] ] ) ) . "\n" );
				$st['images']++;
			}
			fclose( $fi );
		}
		MCity_Media_Common::emit(
			array(
				'out' => $out, 'stats' => $st,
				'note' => 'לייבא ב-Redirection (Tools ← Import, או wp redirection import <קובץ> --format=csv). קודם לנסות על קובץ קטן ולוודא שהעמודות נקלטו (source,target,regex,code). הפעלה בפועל רק בעלייה.',
			),
			$assoc
		);
		WP_CLI::success( 'הקבצים נכתבו ל-' . $out );
	}
}

/** M10: בדיקת שלמות לקריאה בלבד. מחזיר דוח עם בדיקות, ומסמן בעיות. */
class MCity_Verify_Command {

	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		$checks = array();
		$add    = static function ( $name, $ok, $detail ) use ( &$checks ) {
			$checks[] = array( 'check' => $name, 'ok' => (bool) $ok, 'detail' => $detail );
		};

		// 1. ספירות מול המקור (מריצים את המיפוי על ה-JSONL בלי לכתוב כלום)
		$users_wp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_mc_legacy_key'" ); // phpcs:ignore WordPress.DB
		$arts_wp  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_key' AND meta_value LIKE 'article:%'" ); // phpcs:ignore WordPress.DB
		if ( ! empty( $assoc['users'] ) ) {
			$exp = 0;
			foreach ( MCity_Loader_Common::iter_jsonl( $assoc['users'] ) as $rec ) {
				$p = mcl_plan_user( $rec );
				if ( 'load' === $p['action'] ) {
					$exp++;
				}
			}
			$add( 'users_vs_source', $users_wp === $exp, array( 'in_wordpress' => $users_wp, 'expected_loadable' => $exp ) );
		} else {
			$add( 'users_count', $users_wp > 0, array( 'in_wordpress' => $users_wp ) );
		}
		if ( ! empty( $assoc['articles'] ) ) {
			$exp = 0;
			foreach ( MCity_Loader_Common::iter_jsonl( $assoc['articles'] ) as $rec ) {
				$p = mcl_plan_article( $rec );
				if ( 'load' === $p['action'] ) {
					$exp++;
				}
			}
			// חסר יכול להיות תקין אם המחבר לא נטען (נספר בדוח הטעינה); יותר ממה שצפוי אינו תקין
			$add( 'articles_vs_source', $arts_wp <= $exp && $arts_wp >= (int) floor( $exp * 0.99 ), array( 'in_wordpress' => $arts_wp, 'expected_at_most' => $exp, 'allowed_gap' => '1%' ) );
		} else {
			$add( 'articles_count', $arts_wp > 0, array( 'in_wordpress' => $arts_wp ) );
		}

		// 2. תמונות
		$att = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_image'" ); // phpcs:ignore WordPress.DB
		if ( ! empty( $assoc['images-csv'] ) ) {
			$csv = mcl_media_read_csv( $assoc['images-csv'] );
			$add( 'images_attachments_vs_csv', $att === count( $csv['by_key'] ), array( 'attachments' => $att, 'csv_importable' => count( $csv['by_key'] ), 'csv_skipped' => $csv['skipped'] ) );
		} else {
			$add( 'images_attachments', $att > 0, array( 'attachments' => $att ) );
		}
		$up      = wp_upload_dir();
		$missing = array();
		foreach ( (array) $wpdb->get_results( "SELECT f.meta_value AS f FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} f ON f.post_id = m.post_id AND f.meta_key = '_wp_attached_file' WHERE m.meta_key = '_mc_legacy_image'", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			if ( ! file_exists( rtrim( $up['basedir'], '/\\' ) . '/' . $r['f'] ) ) {
				$missing[] = $r['f'];
			}
		}
		$add( 'attachment_files_exist', ! $missing, array( 'missing_on_disk' => count( $missing ), 'examples' => array_slice( $missing, 0, 10 ) ) );
		$no_thumb = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT m.post_id) FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->postmeta} t ON t.post_id = m.post_id AND t.meta_key = '_thumbnail_id' WHERE m.meta_key = '_mc_legacy_image_file' AND t.meta_id IS NULL" ); // phpcs:ignore WordPress.DB
		$with_img = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_image_file'" ); // phpcs:ignore WordPress.DB
		$add( 'articles_without_featured_image', true, array( 'articles_with_legacy_image' => $with_img, 'without_featured_image' => $no_thumb, 'note' => 'מידע בלבד. חלק מהתמונות חסרות במקור (images-check).' ) );
		$bodies = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_mc_legacy_key' WHERE p.post_content LIKE '%/files_media/%'" ); // phpcs:ignore WordPress.DB
		$add( 'bodies_still_pointing_to_files_media', 0 === $bodies, array( 'articles' => $bodies, 'note' => 'אחרי rewrite-bodies נשארים רק קישורים שלא נמצאה להם תמונה, או קישורים למסמכים.' ) );

		// 3. איסוף (collation) אחיד בטבלאות
		$coll = (array) $wpdb->get_results( "SELECT table_collation AS c, COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' GROUP BY table_collation", ARRAY_A ); // phpcs:ignore WordPress.DB
		$add( 'table_collation_uniform', count( $coll ) <= 1, array( 'collations' => $coll, 'database_default' => (string) $wpdb->get_var( 'SELECT @@collation_database' ) ) ); // phpcs:ignore WordPress.DB

		// 4. כתבות קשורות
		$rel = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_mc_related_ids'" ); // phpcs:ignore WordPress.DB
		$add( 'related_written', true, array( 'articles_with_related_ids' => $rel, 'note' => 'מידע בלבד. 0 אומר שעוד לא הורץ link-related.' ) );

		$bad = array_values( array_filter( $checks, static function ( $c ) { return ! $c['ok']; } ) );
		MCity_Media_Common::emit( array( 'ok' => ! $bad, 'checks' => $checks, 'problems' => count( $bad ) ), $assoc );
		if ( $bad ) {
			WP_CLI::warning( count( $bad ) . ' בדיקות נכשלו.' );
		} else {
			WP_CLI::success( 'כל הבדיקות עברו.' );
		}
	}
}

/**
 * סנכרון כרטיסי ביקור: שולח /refresh לאתר הכרטיסים לכל מומחה זכאי, כמו שהגשר של המעצב עושה בשמירה.
 * זו הפקודה היחידה שיוצאת לרשת. היא חסומה כברירת מחדל:
 *  - בלי --commit היא רק מדפיסה תוכנית (מי, כמה זמן), בלי שום בקשה.
 *  - עם --commit חובה --cards-site-confirmed: אישור המעצב שאתר הכרטיסים כבר קורא מהאתר הזה (ולא מהמאסטר).
 *  - לפחות 60 שניות בין קריאות. המערכת שולחת קודם circles=1 פעם אחת (--circles).
 */
class MCity_Sync_Cards_Command {

	const MIN_DELAY = 60;

	public function run( $args, $assoc ) {
		MCity_Loader_Common::guard_host( $assoc );
		$url = isset( $assoc['cards-url'] ) ? rtrim( (string) $assoc['cards-url'], '/' ) : ( defined( 'MCB_CARDS_URL' ) ? rtrim( MCB_CARDS_URL, '/' ) : '' );
		if ( ! preg_match( '~^https://[A-Za-z0-9.-]+(?::\d+)?$~', $url ) ) {
			WP_CLI::error( 'חובה --cards-url=https://<דומיין> (בלי נתיב). נוכחי: ' . ( '' === $url ? '(ריק)' : $url ) );
		}
		$commit = ! empty( $assoc['commit'] );
		if ( $commit && empty( $assoc['cards-site-confirmed'] ) ) {
			WP_CLI::error( 'שליחה אמיתית דורשת --cards-site-confirmed: אישור מפורש של המעצב שאתר הכרטיסים כבר קורא מהאתר הזה ולא מהמאסטר (Playbook ב6א).' );
		}
		$delay = isset( $assoc['delay'] ) ? max( self::MIN_DELAY, (int) $assoc['delay'] ) : self::MIN_DELAY;
		$o     = MCity_Media_Common::opts( $assoc, 0 );

		$ids = $this->candidates( $assoc );
		$total = count( $ids );
		$est   = (int) ceil( ( $total + ( ! empty( $assoc['circles'] ) ? 1 : 0 ) ) * $delay / 60 );
		WP_CLI::log( sprintf( 'אתר הכרטיסים: %s. מומחים לסנכרון: %d. הפרש בין קריאות: %d שניות. זמן משוער: כ-%d דקות.', $url, $total, $delay, $est ) );
		if ( ! $commit ) {
			MCity_Media_Common::emit(
				array( 'mode' => 'PLAN (no network)', 'cards_url' => $url, 'experts' => $total, 'delay_seconds' => $delay, 'estimated_minutes' => $est, 'first_ids' => array_slice( $ids, 0, 10 ), 'circles_first' => ! empty( $assoc['circles'] ) ),
				$assoc
			);
			WP_CLI::success( 'תוכנית בלבד. לא נשלחה אף בקשה.' );
			return;
		}

		$results = array();
		$i       = $o['offset'];
		$st      = array( 'sent' => 0, 'created' => 0, 'updated' => 0, 'removed' => 0, 'no_card' => 0, 'queued' => 0, 'failed' => 0, 'other' => 0 );
		$time_stop = false;
		if ( ! empty( $assoc['circles'] ) && 0 === $o['offset'] ) {
			$r = $this->send( $url, array( 'circles' => 1 ) );
			WP_CLI::log( 'circles=1: ' . $r['status'] );
			$results[] = array( 'id' => 'circles', 'status' => $r['status'], 'http' => $r['http'] );
			$this->pause( $delay );
		}
		for ( ; $i < $total; $i++ ) {
			if ( $o['limit'] && $st['sent'] >= $o['limit'] ) {
				break;
			}
			if ( $o['deadline'] && microtime( true ) + $delay > $o['deadline'] ) {
				$time_stop = true;
				break;
			}
			$r = $this->send( $url, array( 'id' => $ids[ $i ] ) );
			$st['sent']++;
			$k = isset( $st[ $r['status'] ] ) ? $r['status'] : 'other';
			$st[ $k ]++;
			$results[] = array( 'id' => $ids[ $i ], 'status' => $r['status'], 'http' => $r['http'] );
			WP_CLI::log( sprintf( '%d/%d id=%d → %s', $i + 1, $total, $ids[ $i ], $r['status'] ) );
			if ( $i + 1 < $total ) {
				$this->pause( $delay );
			}
		}
		MCity_Media_Common::emit(
			array(
				'mode' => 'SENT', 'cards_url' => $url, 'next_offset' => $i, 'finished' => ! $time_stop && $i >= $total,
				'stats' => $st, 'results' => $results, 'resend_only' => 'שולחים שוב רק failed ו-queued: --retry=<קובץ הדוח הזה>',
			),
			$assoc
		);
		WP_CLI::success( 'הסתיים.' );
	}

	/** המתנה בין קריאות (נפרדת, כדי שבדיקות לא ימתינו דקות). */
	protected function pause( $seconds ) {
		sleep( (int) $seconds );
	}

	/** מומחים זכאים לכרטיס. אם הגשר פעיל, משתמשים בפונקציה שלו (mcb_is_expert) כדי לא לסטות ממנה. */
	private function candidates( array $assoc ) {
		global $wpdb;
		if ( ! empty( $assoc['retry'] ) ) {
			$prev = json_decode( (string) @file_get_contents( $assoc['retry'] ), true ); // phpcs:ignore
			if ( ! is_array( $prev ) || empty( $prev['results'] ) ) {
				WP_CLI::error( '--retry: קובץ דוח לא תקין.' );
			}
			$ids = array();
			foreach ( $prev['results'] as $r ) {
				if ( is_int( $r['id'] ) && in_array( $r['status'], array( 'failed', 'queued', 'other' ), true ) ) {
					$ids[] = (int) $r['id'];
				}
			}
			return $ids;
		}
		if ( ! empty( $assoc['ids'] ) && 'all' !== $assoc['ids'] ) {
			return array_values( array_filter( array_map( 'intval', explode( ',', (string) $assoc['ids'] ) ) ) );
		}
		$ids = array();
		foreach ( (array) $wpdb->get_results( "SELECT user_id AS id FROM {$wpdb->usermeta} WHERE meta_key = '_mc_legacy_key' AND meta_value LIKE 'expert:%' ORDER BY user_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$uid = (int) $r['id'];
			if ( function_exists( 'mcb_is_expert' ) ? mcb_is_expert( $uid ) : $this->is_eligible( $uid ) ) {
				$ids[] = $uid;
			}
		}
		return $ids;
	}

	/** העתק של כלל הגשר (גרסה 1.4.3), לשימוש רק כשהגשר לא טעון. */
	private function is_eligible( $uid ) {
		$u = get_userdata( $uid );
		if ( ! $u || ! in_array( 'author', (array) $u->roles, true ) ) {
			return false;
		}
		if ( '0' === get_user_meta( $uid, 'mc_active', true ) || '1' === (string) get_user_meta( $uid, 'mc_networking', true ) ) {
			return false;
		}
		$end = preg_replace( '/\D/', '', (string) get_user_meta( $uid, 'mc_subscription_end', true ) );
		return ! ( 8 === strlen( $end ) && $end < wp_date( 'Ymd' ) );
	}

	/** בקשה אחת (חוסמת, כדי לקרוא את התשובה). מחזיר status (מהגוף: status/result/action) ו-http. */
	private function send( $url, array $body ) {
		$resp = wp_remote_post( $url . '/wp-json/mcity-cards/v1/refresh', array( 'timeout' => 30, 'user-agent' => 'MCITY-Cards/1.0', 'body' => $body ) );
		if ( is_wp_error( $resp ) ) {
			return array( 'status' => 'failed', 'http' => 0 );
		}
		$http = (int) wp_remote_retrieve_response_code( $resp );
		$j    = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$s    = '';
		if ( is_array( $j ) ) {
			foreach ( array( 'status', 'result', 'action' ) as $k ) {
				if ( isset( $j[ $k ] ) && is_string( $j[ $k ] ) ) {
					$s = $j[ $k ];
					break;
				}
			}
		}
		if ( '' === $s ) {
			$s = ( $http >= 200 && $http < 300 ) ? 'other' : 'failed';
		}
		return array( 'status' => $s, 'http' => $http );
	}
}
