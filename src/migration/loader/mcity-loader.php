<?php
/**
 * טוען משתמשים וכתבות ל-MCity (טיוטה, לא רץ עדיין באף אתר). פקודות WP-CLI, בלי התקנת תוסף:
 *
 *   wp --require=/path/to/loader/mcity-loader.php mcity probe
 *   wp --require=/path/to/loader/mcity-loader.php mcity load-users --file=users.jsonl --allow-host=mcityportal.ussl.co.il
 *   wp --require=/path/to/loader/mcity-loader.php mcity t2 --allow-host=mcityportal.ussl.co.il
 *   wp --require=/path/to/loader/mcity-loader.php mcity load-articles --file=articles.jsonl --allow-host=mcityportal.ussl.co.il --staff-map="staff:mcity=<login>"
 *
 * בשרת בלי SSH ובלי WP-CLI (SPD): mcity-web-runner.php מוסיף מסך בניהול שמריץ את אותו קוד. ראו README.
 *
 * עקרונות בטיחות (מחייבים):
 *  - ברירת מחדל: הרצת ניסיון. הכול נכתב בתוך טרנזקציה של InnoDB ומתבטל בסוף (ROLLBACK). כתיבה אמיתית רק עם --commit.
 *  - --allow-host חובה, ומשווה לדומיין של האתר. כך אי אפשר להריץ בטעות על האתר של המעצב או על פרודקשן.
 *  - לא מוחק כלום: אין wp_delete_*, אין DELETE, אין TRUNCATE.
 *  - לא שולח מייל: pre_wp_mail חוסם כל שליחה בזמן הריצה.
 *  - אידמפוטנטי: משתמש קיים מזוהה לפי usermeta _mc_legacy_key ומתעדכן, לא נוצר שוב.
 */

// WP-CLI, או מריץ הרשת (mcity-web-runner.php) כשאין WP-CLI בשרת: הוא מגדיר MCITY_WEB_RUNNER ודמה קטנה של WP_CLI.
if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) && ! defined( 'MCITY_WEB_RUNNER' ) ) {
	return;
}

require_once __DIR__ . '/mcity-mapping.php';

class MCity_Loader_Common {

	/** מספר השורה (בקובץ ה-JSONL) של הרשומה האחרונה ש-iter_jsonl החזיר. משמש לחישוב next_offset נכון גם עם --since. */
	public static $cur_line = 0;

	/** מסרב לרוץ אם הדומיין של האתר שונה מ---allow-host. */
	public static function guard_host( $assoc ) {
		$allow = isset( $assoc['allow-host'] ) ? $assoc['allow-host'] : '';
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $allow ) {
			WP_CLI::error( 'חובה --allow-host=<דומיין האתר>. מדומיין האתר הנוכחי: ' . $host );
		}
		if ( strtolower( $allow ) !== strtolower( (string) $host ) ) {
			WP_CLI::error( sprintf( 'האתר הנוכחי הוא %s ולא %s. לא רץ.', $host, $allow ) );
		}
	}

	/** חוסם כל שליחת מייל, וסופר ניסיונות. */
	public static function block_mail() {
		$GLOBALS['mcl_mail_attempts'] = 0;
		add_filter(
			'pre_wp_mail',
			static function () {
				$GLOBALS['mcl_mail_attempts']++;
				return true;
			},
			PHP_INT_MAX
		);
		add_filter( 'send_password_change_email', '__return_false', PHP_INT_MAX );
		add_filter( 'send_email_change_email', '__return_false', PHP_INT_MAX );
	}

	/** טבלאות שנוגעים בהן ושחייבות להיות InnoDB כדי ש-ROLLBACK יעבוד. מחזיר רשימת טבלאות שאינן InnoDB. */
	public static function non_innodb_tables() {
		global $wpdb;
		$tables = array( $wpdb->users, $wpdb->usermeta, $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->termmeta, $wpdb->options );
		$in     = "'" . implode( "','", array_map( 'esc_sql', $tables ) ) . "'";
		$rows   = $wpdb->get_results( "SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)", ARRAY_A );
		$bad    = array();
		foreach ( $rows as $r ) {
			if ( 'InnoDB' !== $r['e'] ) {
				$bad[] = $r['t'] . '=' . $r['e'];
			}
		}
		return $bad;
	}

	public static function begin() {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
	}

	public static function end( $commit ) {
		global $wpdb;
		$wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' );
		// מטמון אובייקטים (אם יש מטמון חיצוני) עלול להחזיק ערכים שבוטלו
		wp_cache_flush();
	}

	/** slug עיר ← מזהה מונח בקטגוריה. null אם אין. */
	public static function city_term_id( $slug ) {
		$t = get_term_by( 'slug', $slug, 'category' );
		return $t ? (int) $t->term_id : null;
	}

	public static function find_user_by_key( $key ) {
		$ids = get_users( array( 'meta_key' => '_mc_legacy_key', 'meta_value' => $key, 'fields' => 'ID', 'number' => 1 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * קריאה בזרם (generator): קובץ הכתבות גדול, ואסור לטעון אותו כולו לזיכרון.
	 *
	 * @param int    $offset  כמה שורות לדלג בהתחלה
	 * @param int    $limit   מספר רשומות מקסימלי שיוחזרו (0 = כולן)
	 * @param string $since   YYYY-MM-DD: רק רשומות שעודכנו (post_modified_gmt) מתאריך זה ואילך
	 */
	public static function iter_jsonl( $path, $offset = 0, $limit = 0, $since = '' ) {
		if ( ! is_readable( $path ) ) {
			WP_CLI::error( 'הקובץ לא נקרא: ' . $path );
		}
		$fh    = fopen( $path, 'r' );
		$line_no = 0;
		$yielded = 0;
		while ( false !== ( $line = fgets( $fh ) ) ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$line_no++;
			if ( $line_no <= $offset ) {
				continue;
			}
			$rec = json_decode( $line, true );
			if ( ! is_array( $rec ) ) {
				continue;
			}
			if ( '' !== $since && ( ! isset( $rec['post_modified_gmt'] ) || strcmp( (string) $rec['post_modified_gmt'], $since ) < 0 ) ) {
				continue;
			}
			self::$cur_line = $line_no;
			yield $rec;
			$yielded++;
			if ( $limit && $yielded >= $limit ) {
				break;
			}
		}
		fclose( $fh );
	}

	/** מפת _mc_legacy_key ← מזהה, בשאילתה אחת (חיפוש בודד לכל כתבה על 32 אלף כתבות איטי מדי). */
	public static function legacy_map( $table, $id_col ) {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT {$id_col} AS id, meta_value AS k FROM {$table} WHERE meta_key = '_mc_legacy_key'", ARRAY_A ); // phpcs:ignore WordPress.DB
		$map  = array();
		foreach ( (array) $rows as $r ) {
			$map[ $r['k'] ] = (int) $r['id'];
		}
		return $map;
	}

	public static function read_jsonl( $path, $limit = 0, $offset = 0 ) {
		if ( ! is_readable( $path ) ) {
			WP_CLI::error( 'הקובץ לא נקרא: ' . $path );
		}
		$rows = array();
		$fh   = fopen( $path, 'r' );
		$n    = 0;
		while ( false !== ( $line = fgets( $fh ) ) ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ++$n <= $offset ) {
				continue;
			}
			$rows[] = json_decode( $line, true );
			if ( $limit && count( $rows ) >= $limit ) {
				break;
			}
		}
		fclose( $fh );
		return $rows;
	}
}

class MCity_Loader_Command {

	/** טוען משתמשים. ההגדרות של הפקודה (OPTIONS) נמצאות ב-MCity_Command::load_users בסוף הקובץ. */
	public function run( $args, $assoc ) {
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();
		if ( ! function_exists( 'update_field' ) ) {
			WP_CLI::error( 'ACF לא פעיל.' );
		}
		$commit = ! empty( $assoc['commit'] );
		if ( ! $commit ) {
			$bad = MCity_Loader_Common::non_innodb_tables();
			if ( $bad ) {
				WP_CLI::error( 'אי אפשר להריץ ניסיון בטוח, טבלאות שאינן InnoDB: ' . implode( ', ', $bad ) );
			}
		}
		$offset  = isset( $assoc['offset'] ) ? max( 0, (int) $assoc['offset'] ) : 0;
		$rows    = MCity_Loader_Common::read_jsonl( $assoc['file'], isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0, $offset );
		$total_in_chunk = count( $rows );
		$deadline = ! empty( $assoc['max-seconds'] ) ? microtime( true ) + (float) $assoc['max-seconds'] : 0;
		$processed = 0;
		$time_stop = false;

		$st = array( 'seen' => $total_in_chunk, 'created' => 0, 'updated' => 0, 'errors' => 0 );
		$notes = array();
		$skips = array();
		$city_missing = array();
		$errors = array();

		wp_defer_term_counting( true );
		MCity_Loader_Common::begin();
		foreach ( $rows as $rec ) {
			if ( $deadline && microtime( true ) > $deadline ) {
				$time_stop = true;
				break;
			}
			$processed++;
			$plan = mcl_plan_user( $rec );
			if ( 'skip' === $plan['action'] ) {
				$skips[ $plan['reason'] ] = ( isset( $skips[ $plan['reason'] ] ) ? $skips[ $plan['reason'] ] : 0 ) + 1;
				continue;
			}
			foreach ( $plan['notes'] as $n ) {
				$notes[ $n ] = ( isset( $notes[ $n ] ) ? $notes[ $n ] : 0 ) + 1;
			}
			$res = $this->write_one( $plan, $city_missing );
			if ( is_wp_error( $res ) ) {
				$st['errors']++;
				$errors[] = $plan['meta']['_mc_legacy_key'] . ': ' . $res->get_error_message();
				continue;
			}
			$st[ $res['status'] ]++;
		}
		wp_defer_term_counting( false );
		MCity_Loader_Common::end( $commit );

		$limit_n  = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0;
		$finished = ! $time_stop && ( ! $limit_n || $total_in_chunk < $limit_n );
		$report = array( 'mode' => $commit ? 'COMMIT' : 'DRY-RUN (rolled back)', 'next_offset' => $offset + $processed, 'finished' => $finished, 'stats' => $st, 'skipped' => $skips, 'notes' => $notes, 'city_slugs_missing' => $city_missing, 'errors' => array_slice( $errors, 0, 50 ), 'mail_attempts_blocked' => (int) $GLOBALS['mcl_mail_attempts'] );
		WP_CLI::log( wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		if ( ! empty( $assoc['report'] ) ) {
			file_put_contents( $assoc['report'], wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		}
		if ( $st['errors'] ) {
			WP_CLI::warning( $st['errors'] . ' שגיאות. ראו את הדוח.' );
		} else {
			WP_CLI::success( $commit ? 'נכתב.' : 'ריצת ניסיון הסתיימה, לא נכתב כלום.' );
		}
	}

	/** @return array|WP_Error {status: created|updated, id} */
	private function write_one( array $plan, array &$city_missing ) {
		$key      = $plan['meta']['_mc_legacy_key'];
		$existing = MCity_Loader_Common::find_user_by_key( $key );
		$user     = $plan['user'];

		if ( $existing ) {
			$user['ID'] = $existing; // עדכון: בלי user_pass, הסיסמה לא משתנה
			$id         = wp_insert_user( wp_slash( $user ) ); // wp_insert_user מצפה לנתונים עם לוכסנים (T2-16 הוכיח שבלי זה תיאור עם \" נהרס)
			$status     = 'updated';
		} else {
			$user['user_pass'] = wp_generate_password( 24, true, true );
			$id                = wp_insert_user( wp_slash( $user ) );
			$status            = 'created';
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		foreach ( $plan['meta'] as $k => $v ) {
			update_user_meta( $id, $k, wp_slash( $v ) ); // update_metadata מסיר לוכסנים, ולכן JSON עם \" נהרס בלי wp_slash (T2-16 בודק)
		}
		foreach ( $plan['acf'] as $name => $value ) {
			update_field( MCL_FIELD_KEYS[ $name ], $value, 'user_' . $id );
		}
		// ערכי ברירת מחדל (למשל שעות פעילות ריקות): רק אם המפתח עוד לא קיים, כדי שהרצה חוזרת לא תדרוס מה שמולא ידנית
		foreach ( isset( $plan['meta_defaults'] ) ? $plan['meta_defaults'] : array() as $k => $v ) {
			if ( ! metadata_exists( 'user', $id, $k ) ) {
				update_user_meta( $id, $k, $v );
			}
		}

		// ערים
		if ( isset( $plan['city_slugs'] ) && $plan['city_slugs'] ) {
			$ids = array();
			foreach ( $plan['city_slugs'] as $slug ) {
				$tid = MCity_Loader_Common::city_term_id( $slug );
				if ( $tid ) {
					$ids[] = $tid;
				} else {
					$city_missing[ $slug ] = true;
				}
			}
			if ( $ids ) {
				$value = mcl_city_value( $ids );
				update_field( MCL_FIELD_KEYS['mcity_cities'], $value, 'user_' . $id );
				// ACF עלול להמיר למספרים. החוזה דורש מחרוזות (שאילתת LIKE), ולכן מוודאים
				$stored = get_user_meta( $id, 'mcity_cities', true );
				if ( ! mcl_is_string_id_array( maybe_unserialize( $stored ) ) ) {
					update_user_meta( $id, 'mcity_cities', $value );
				}
			}
		}
		return array( 'status' => $status, 'id' => $id );
	}
}

class MCity_Articles_Command {

	private $user_by_key = array();
	private $post_by_key = array();
	private $staff       = array(); // staff:key ← מזהה משתמש
	private $examples    = array();
	private $integrity_examples = array();
	private $draft_only = false; // --draft-only: הכול נכתב כטיוטה (לבדיקה בעותק בלי חשיפה לגולשים)

	/** טוען כתבות. ההגדרות של הפקודה (OPTIONS) ב-MCity_Command::load_articles. */
	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();

		$commit     = ! empty( $assoc['commit'] );
		$update     = ! empty( $assoc['update'] );
		$skip_terms = ! empty( $assoc['skip-terms'] );
		$this->draft_only = ! empty( $assoc['draft-only'] );
		$batch      = isset( $assoc['batch'] ) ? max( 1, (int) $assoc['batch'] ) : 500;
		$offset     = isset( $assoc['offset'] ) ? max( 0, (int) $assoc['offset'] ) : 0;
		$limit      = isset( $assoc['limit'] ) ? max( 0, (int) $assoc['limit'] ) : 0;
		$since      = isset( $assoc['since'] ) ? (string) $assoc['since'] : '';
		$deadline   = ! empty( $assoc['max-seconds'] ) ? microtime( true ) + (float) $assoc['max-seconds'] : 0;
		$time_stop  = false;
		if ( '' !== $since && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ) {
			WP_CLI::error( '--since חייב להיות YYYY-MM-DD.' );
		}
		if ( ! $commit ) {
			$bad = MCity_Loader_Common::non_innodb_tables();
			if ( $bad ) {
				WP_CLI::error( 'אי אפשר להריץ ניסיון בטוח, טבלאות שאינן InnoDB: ' . implode( ', ', $bad ) );
			}
			if ( ! $limit ) {
				$limit = 200;
				WP_CLI::warning( 'ריצת ניסיון בלי --limit: מוגבלת ל-200 רשומות (טרנזקציה אחת גדולה מדי עלולה להיכשל).' );
			}
			if ( $limit > 5000 ) {
				WP_CLI::error( 'ריצת ניסיון מוגבלת ל-5000 רשומות. לכתיבה אמיתית השתמשו ב---commit (בקבוצות של --batch).' );
			}
		}
		if ( ! $skip_terms && ( ! function_exists( 'mct_forward' ) || ! function_exists( 'mct_reverse' ) ) ) {
			WP_CLI::error( 'mct_forward או mct_reverse חסרים (תוסף mcity-tools של המעצב לא פעיל?). קטגוריות נכתבות רק דרכם (החלטה 58). אפשר --skip-terms כדי לדלג, והכתבות יקבלו קטגוריית ברירת מחדל.' );
		}
		$staff_map = mcl_parse_staff_map( isset( $assoc['staff-map'] ) ? $assoc['staff-map'] : '' );
		if ( null === $staff_map ) {
			WP_CLI::error( '--staff-map לא תקין. דוגמה: --staff-map="staff:mcity=<login או מזהה>,staff:marketing=<login או מזהה>"' );
		}
		foreach ( $staff_map as $k => $who ) {
			$u = ctype_digit( $who ) ? get_user_by( 'id', (int) $who ) : get_user_by( 'login', $who );
			if ( ! $u ) {
				WP_CLI::error( sprintf( 'משתמש לחתימה %s לא נמצא: %s', $k, $who ) );
			}
			$this->staff[ $k ] = (int) $u->ID; // רק מזהה. הטוען לא כותב על המשתמש הזה כלום.
		}

		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true ); // בלי pingback ו-enclosure ובלי הודעות של תוספים
		}
		kses_remove_filters(); // בלי זה iframe של יוטיוב ו-style נמחקים מהגוף כשאין משתמש מחובר (T2-13 בודק)
		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );

		$this->user_by_key = MCity_Loader_Common::legacy_map( $wpdb->usermeta, 'user_id' );
		$this->post_by_key = MCity_Loader_Common::legacy_map( $wpdb->postmeta, 'post_id' );
		WP_CLI::log( sprintf( 'נמצאו %d משתמשים ו-%d כתבות עם _mc_legacy_key.', count( $this->user_by_key ), count( $this->post_by_key ) ) );

		$st    = array( 'seen' => 0, 'created' => 0, 'updated' => 0, 'exists_skipped' => 0, 'errors' => 0 );
		$tm    = array( 'forward_written' => 0, 'forward_shape_unknown' => 0, 'default_category' => 0, 'reverse_ok' => 0, 'reverse_mismatch' => 0, 'reverse_unknown' => 0 );
		$skips = array();
		$notes = array();
		$errors = array();
		$slug_changed = 0;
		$slug_kinds   = array();
		$integ        = array();
		$in_batch = 0;
		$done     = 0;
		$last_line = $offset;

		MCity_Loader_Common::begin();
		foreach ( MCity_Loader_Common::iter_jsonl( $assoc['file'], $offset, $limit, $since ) as $rec ) {
			if ( $deadline && microtime( true ) > $deadline ) {
				$time_stop = true;
				break; // ממשיכים מ-next_offset בריצה הבאה (הרשומה שנקראה לא נספרה)
			}
			$st['seen']++;
			$last_line = MCity_Loader_Common::$cur_line;
			try {
				$plan = mcl_plan_article( $rec );
				if ( 'skip' === $plan['action'] ) {
					$skips[ $plan['reason'] ] = ( isset( $skips[ $plan['reason'] ] ) ? $skips[ $plan['reason'] ] : 0 ) + 1;
					continue;
				}
				$key      = $plan['meta']['_mc_legacy_key'];
				$existing = isset( $this->post_by_key[ $key ] ) ? $this->post_by_key[ $key ] : 0;
				if ( $existing && ! $update ) {
					$st['exists_skipped']++;
					continue;
				}
				$author = $this->resolve_author( $plan['author_key'] );
				if ( ! $author ) {
					$reason = 0 === strpos( $plan['author_key'], 'staff:' ) ? 'staff_author_unmapped:' . $plan['author_key'] : 'author_user_missing';
					$skips[ $reason ] = ( isset( $skips[ $reason ] ) ? $skips[ $reason ] : 0 ) + 1;
					if ( 'author_user_missing' === $reason && count( $this->examples ) < 20 ) {
						$this->examples[] = $key . ' ← ' . $plan['author_key'];
					}
					continue;
				}
				foreach ( $plan['notes'] as $n ) {
					$notes[ $n ] = ( isset( $notes[ $n ] ) ? $notes[ $n ] : 0 ) + 1;
				}
				$res = $this->write_one( $plan, $existing, $author, $skip_terms, $tm );
				if ( is_wp_error( $res ) ) {
					$st['errors']++;
					$errors[] = $key . ': ' . $res->get_error_message();
					continue;
				}
				$st[ $res['status'] ]++;
				if ( $res['slug_changed'] ) {
					$slug_changed++;
					$slug_kinds[ $res['slug_kind'] ] = ( isset( $slug_kinds[ $res['slug_kind'] ] ) ? $slug_kinds[ $res['slug_kind'] ] : 0 ) + 1;
				}
				foreach ( $res['integrity'] as $f ) {
					$integ[ $f ] = ( isset( $integ[ $f ] ) ? $integ[ $f ] : 0 ) + 1;
				}
				$this->post_by_key[ $key ] = $res['id'];
			} catch ( \Throwable $e ) {
				$st['errors']++;
				$errors[] = ( isset( $rec['key'] ) ? $rec['key'] : '?' ) . ': ' . $e->getMessage();
			} finally {
				$in_batch++;
				$done++;
			}
			if ( $commit && $in_batch >= $batch ) {
				MCity_Loader_Common::end( true );
				WP_CLI::log( sprintf( 'נכתבו %d (נוצרו %d, עודכנו %d, שגיאות %d)', $done, $st['created'], $st['updated'], $st['errors'] ) );
				MCity_Loader_Common::begin();
				$in_batch = 0;
			}
		}
		wp_defer_term_counting( false );
		wp_defer_comment_counting( false );
		MCity_Loader_Common::end( $commit );

		$report = array(
			'mode' => $commit ? 'COMMIT' : 'DRY-RUN (rolled back)',
			'next_offset' => max( $offset, $last_line ),
			'finished' => ! $time_stop && ( ! $limit || $st['seen'] < $limit ),
			'args' => array( 'offset' => $offset, 'limit' => $limit, 'since' => $since, 'update' => $update, 'skip_terms' => $skip_terms, 'draft_only' => $this->draft_only, 'batch' => $batch ),
			'stats' => $st, 'terms' => $tm, 'slug_changed_by_wordpress' => $slug_changed, 'slug_changes' => $slug_kinds, 'stored_differs_from_sent' => $integ, 'stored_differs_examples' => $this->integrity_examples,
			'skipped' => $skips, 'author_missing_examples' => $this->examples, 'notes' => $notes,
			'shape_examples' => isset( $GLOBALS['mcl_shape_examples'] ) ? $GLOBALS['mcl_shape_examples'] : array(),
			'errors' => array_slice( $errors, 0, 50 ), 'mail_attempts_blocked' => (int) $GLOBALS['mcl_mail_attempts'],
		);
		WP_CLI::log( wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		if ( ! empty( $assoc['report'] ) ) {
			file_put_contents( $assoc['report'], wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		}
		if ( $st['errors'] ) {
			WP_CLI::warning( $st['errors'] . ' שגיאות. ראו את הדוח.' );
		} else {
			WP_CLI::success( $commit ? 'נכתב.' : 'ריצת ניסיון הסתיימה, לא נכתב כלום.' );
		}
	}

	private function resolve_author( $key ) {
		if ( 0 === strpos( $key, 'staff:' ) ) {
			return isset( $this->staff[ $key ] ) ? $this->staff[ $key ] : 0;
		}
		return isset( $this->user_by_key[ $key ] ) ? $this->user_by_key[ $key ] : 0;
	}

	private function remember_shape( $name, $value ) {
		if ( ! isset( $GLOBALS['mcl_shape_examples'][ $name ] ) ) {
			$GLOBALS['mcl_shape_examples'][ $name ] = $value;
		}
	}

	/** @return array|WP_Error {status: created|updated, id, slug_changed} */
	private function write_one( array $plan, $existing, $author, $skip_terms, array &$tm ) {
		global $wpdb;
		$post                = $plan['post'];
		$post['post_author'] = $author;
		if ( $this->draft_only ) {
			$post['post_status'] = 'draft';
		}
		if ( $existing ) {
			$post['ID'] = $existing;
		}
		// wp_insert_post מצפה לנתונים עם לוכסנים (slashed) ומסיר אותם. בלי wp_slash גוף עם \" או \\ נהרס
		$id = wp_insert_post( wp_slash( $post ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		// wp_insert_post מתעלם מ-post_modified שנשלח, לכן כותבים אותו ישירות (T2-12)
		$wpdb->update( $wpdb->posts, $plan['modified'], array( 'ID' => $id ) );
		clean_post_cache( $id );

		foreach ( array_merge( $plan['meta'], $plan['yoast'] ) as $k => $v ) {
			update_post_meta( $id, $k, wp_slash( $v ) );
		}

		$slug_changed = false;
		$slug_kind    = '';
		if ( isset( $plan['post']['post_name'] ) ) {
			$got          = rawurldecode( (string) get_post_field( 'post_name', $id ) );
			$slug_changed = $got !== $plan['post']['post_name'];
			if ( $slug_changed ) {
				$slug_kind = mcl_slug_change_kind( $plan['post']['post_name'], $got );
				$this->remember_shape( 'slug_example_' . $slug_kind, array( 'wanted' => $plan['post']['post_name'], 'got' => $got ) );
			}
		}

		// מה שנשמר בפועל מול מה שנשלח: וורדפרס ותוספים (מסננים, balanceTags) עלולים לשנות גוף, כותרת או תקציר בלי שגיאה
		$integrity = array();
		foreach ( array( 'post_content', 'post_title', 'post_excerpt' ) as $f ) {
			if ( isset( $plan['post'][ $f ] ) && (string) get_post_field( $f, $id, 'raw' ) !== (string) $plan['post'][ $f ] ) {
				$integrity[] = $f;
				if ( count( $this->integrity_examples ) < 5 ) {
					$a = (string) $plan['post'][ $f ];
					$b = (string) get_post_field( $f, $id, 'raw' );
					$n = 0;
					$max = min( strlen( $a ), strlen( $b ) );
					while ( $n < $max && $a[ $n ] === $b[ $n ] ) {
						$n++;
					}
					$this->integrity_examples[] = array( 'key' => $plan['meta']['_mc_legacy_key'], 'field' => $f, 'sent_bytes' => strlen( $a ), 'stored_bytes' => strlen( $b ), 'first_diff_at_byte' => $n, 'sent' => mb_strcut( $a, max( 0, $n - 20 ), 60 ), 'stored' => mb_strcut( $b, max( 0, $n - 20 ), 60 ) );
				}
			}
		}

		if ( ! $skip_terms ) {
			$this->apply_terms( $id, $plan, $tm );
		}
		return array( 'status' => $existing ? 'updated' : 'created', 'id' => (int) $id, 'slug_changed' => $slug_changed, 'slug_kind' => $slug_kind, 'integrity' => $integrity );
	}

	/** קטגוריות דרך mct_forward בלבד. צורה לא מוכרת = לא כותבים כלום ומדווחים (החלטה 58). */
	private function apply_terms( $id, array $plan, array &$tm ) {
		$cities = $plan['city_slugs'];
		$topics = $plan['topic_slugs'];
		if ( ! $cities && ! $topics ) {
			$tm['default_category']++;
			return;
		}
		$topics = mcl_topic_keys( $topics ); // המפתחות של המעצב (probe 02.12): ארבעה מהם שונים מה-slug שלנו, ו-mct_forward מתעלם בשקט מלא מוכר
		$res    = mct_forward( $cities, $topics );
		$this->remember_shape( 'mct_forward_result', $res );
		$by_tax = mcl_normalize_forward(
			$res,
			static function ( $term_id ) {
				$t = get_term( $term_id );
				return ( $t && ! is_wp_error( $t ) ) ? $t->taxonomy : null;
			},
			static function ( $tax, $slug ) {
				$t = get_term_by( 'slug', $slug, $tax );
				return $t ? (int) $t->term_id : null;
			}
		);
		if ( null === $by_tax ) {
			$tm['forward_shape_unknown']++;
			return;
		}
		foreach ( $by_tax as $tax => $ids ) {
			wp_set_object_terms( $id, $ids, $tax, false );
		}
		$tm['forward_written']++;
		$back = mct_reverse( $id );
		$this->remember_shape( 'mct_reverse_result', $back );
		$ok = mcl_reverse_matches( $back, $cities, $topics );
		if ( null === $ok ) {
			$tm['reverse_unknown']++;
		} elseif ( $ok ) {
			$tm['reverse_ok']++;
		} else {
			$tm['reverse_mismatch']++; // התיבה בעורך תציג "נעולה"
			$this->remember_shape( 'reverse_mismatch_example', array( 'post' => $id, 'cities' => $cities, 'topics' => $topics, 'reverse' => $back ) );
		}
	}
}

class MCity_Probe_Command {

	private function describe_function( $fn ) {
		if ( ! function_exists( $fn ) ) {
			return 'MISSING';
		}
		$r    = new ReflectionFunction( $fn );
		$file = (string) $r->getFileName();
		$src  = '';
		if ( is_readable( $file ) ) {
			$lines = file( $file );
			$src   = implode( '', array_slice( $lines, $r->getStartLine() - 1, min( 120, $r->getEndLine() - $r->getStartLine() + 1 ) ) );
		}
		return array(
			'params' => array_map( static function ( $p ) { return $p->getName(); }, $r->getParameters() ),
			'file'   => str_replace( WP_CONTENT_DIR, 'wp-content', $file ),
			'lines'  => $r->getStartLine() . '-' . $r->getEndLine(),
			'source' => $src,
		);
	}

	/** בדיקת סביבה לקריאה בלבד. */
	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		$out = array();

		$out['db_version']         = $wpdb->get_var( 'SELECT VERSION()' );
		$out['sql_mode']           = $wpdb->get_var( 'SELECT @@sql_mode' );
		$out['max_allowed_packet'] = $wpdb->get_var( 'SELECT @@max_allowed_packet' );
		$vars                      = array();
		foreach ( $wpdb->get_results( "SHOW VARIABLES WHERE Variable_name LIKE 'innodb_ft%' OR Variable_name LIKE 'ft_%' OR Variable_name IN ('character_set_server','collation_server')", ARRAY_N ) as $r ) {
			$vars[ $r[0] ] = $r[1];
		}
		$out['fulltext_variables'] = $vars;

		$tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->users, $wpdb->usermeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->options );
		$in     = "'" . implode( "','", array_map( 'esc_sql', $tables ) ) . "'";
		$out['engines'] = $wpdb->get_results( "SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_ROWS AS approx_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)", ARRAY_A );

		$out['php']     = PHP_VERSION;
		$out['php_ext'] = array();
		foreach ( array( 'sqlite3', 'pdo_sqlite', 'mbstring', 'intl', 'imagick', 'gd', 'zip', 'iconv' ) as $e ) {
			$out['php_ext'][ $e ] = extension_loaded( $e );
		}
		$out['php_limits']                = array( 'memory_limit' => ini_get( 'memory_limit' ), 'max_execution_time_cli' => ini_get( 'max_execution_time' ) );
		$out['external_object_cache']     = wp_using_ext_object_cache();

		$out['taxonomies'] = array();
		foreach ( array( 'category', 'section', 'cat-2', 'author_category', 'video_place' ) as $tx ) {
			$out['taxonomies'][ $tx ] = taxonomy_exists( $tx ) ? (int) wp_count_terms( array( 'taxonomy' => $tx, 'hide_empty' => false ) ) : 'missing';
		}
		$slugs = array_fill_keys( MCL_EXPECTED_CITIES, true ); // בלי קובץ domains.json: התוסף לא נושא אותו
		$out['city_slugs_missing_as_category_terms'] = array();
		foreach ( array_keys( $slugs ) as $s ) {
			if ( ! MCity_Loader_Common::city_term_id( $s ) ) {
				$out['city_slugs_missing_as_category_terms'][] = $s;
			}
		}
		$out['city_slugs_checked'] = count( $slugs );

		// mct_forward מתעלם בשקט מעיר או נושא שאינם ב-mct_cities() / mct_topics(). בודקים שכל מה שבפלט ההגירה מוכר, ושכל שילוב עיר+נושא באמת כותב מונח.
		if ( function_exists( 'mct_cities' ) && function_exists( 'mct_topics' ) && function_exists( 'mct_forward' ) ) {
			$mc = (array) mct_cities();
			$mt = (array) mct_topics();
			$out['mct_cities']  = $mc;
			$out['mct_topics']  = $mt;
			$out['topic_key_map'] = MCL_TOPIC_TO_MCT;
			$out['our_slugs_unknown_to_mct'] = array(
				'cities' => array_values( array_diff( MCL_EXPECTED_CITIES, $mc ) ),
				'topics' => array_values( array_diff( mcl_topic_keys( MCL_EXPECTED_TOPICS ), array_keys( $mt ) ) ), // אחרי המיפוי ל-MCL_TOPIC_TO_MCT
			);
			$missing = array();
			$total   = 0;
			foreach ( MCL_EXPECTED_CITIES as $c ) {
				$base = mct_forward( array( $c ), array() );
				foreach ( mcl_topic_keys( MCL_EXPECTED_TOPICS ) as $t ) {
					$total++;
					if ( mct_forward( array( $c ), array( $t ) ) === $base ) {
						$missing[] = $c . '|' . $t; // השילוב לא מוסיף שום מונח: אין עבורו קטגוריה בעותק
					}
				}
			}
			$out['forward_coverage'] = array( 'combinations' => $total, 'adds_no_term' => $missing );
		}

		$out['roles']          = array_keys( wp_roles()->roles );
		$out['users_by_role']  = count_users()['avail_roles'];
		$out['acf_field_keys'] = array();
		if ( function_exists( 'acf_get_field' ) ) {
			foreach ( MCL_FIELD_KEYS as $name => $k ) {
				$f = acf_get_field( $k );
				$out['acf_field_keys'][ $name ] = $f ? $f['name'] . ' (' . $f['type'] . ')' : 'MISSING';
			}
		} else {
			$out['acf_field_keys'] = 'ACF לא פעיל';
		}
		$out['mu_plugin_dir_exists'] = is_dir( WPMU_PLUGIN_DIR );

		// הפונקציות של המעצב שבהן כותבים קטגוריות: חתימה, מיקום וקוד (קריאה בלבד). שלחו את הפלט כדי שנתאים את הטוען
		foreach ( array( 'mct_forward', 'mct_reverse' ) as $fn ) {
			$out[ $fn ] = $this->describe_function( $fn );
		}
		// מונחי מדור וקטגוריות, לבניית טבלת התאמה נושא ← מונח מדור לשדה post_section (החלטה 99)
		foreach ( array( 'section', 'cat-2' ) as $tx ) {
			$list = array();
			if ( taxonomy_exists( $tx ) ) {
				foreach ( (array) get_terms( array( 'taxonomy' => $tx, 'hide_empty' => false, 'number' => 400 ) ) as $t ) {
					$list[] = array( 'id' => $t->term_id, 'slug' => $t->slug, 'name' => $t->name, 'parent' => $t->parent );
				}
			}
			$out[ 'terms_' . str_replace( '-', '_', $tx ) ] = $list;
		}

		WP_CLI::log( wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		WP_CLI::success( 'קריאה בלבד, לא נכתב כלום.' );
	}
}

require_once __DIR__ . '/mcity-t2.php';
require_once __DIR__ . '/mcity-media.php';
require_once __DIR__ . '/mcity-finish.php';

/**
 * פקודת האב `wp mcity`. פקודה אחת עם תתי-פקודות (ולא כמה פקודות נפרדות), כדי שלא תהיה תלות בסדר רישום של פקודת אב.
 */
class MCity_Command {

	/**
	 * בדיקת סביבה לקריאה בלבד: מסד נתונים, FULLTEXT, מנוע טבלאות, הרחבות PHP, טקסונומיות, תפקידים ושדות ACF. לא כותב כלום.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה. דומיין האתר שמותר לרוץ עליו.
	 *
	 * @when after_wp_load
	 */
	public function probe( $args, $assoc ) {
		( new MCity_Probe_Command() )->run( $args, $assoc );
	}

	/**
	 * טוען משתמשים (מומחים וכותבים) מ-users.jsonl. ברירת מחדל: הרצת ניסיון עם ביטול בסוף.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : users.jsonl מפלט ההגירה (מחוץ לריפו).
	 *
	 * --allow-host=<host>
	 * : חובה. דומיין האתר שמותר לרוץ עליו.
	 *
	 * [--limit=<n>]
	 * : מספר רשומות מקסימלי (לבדיקה).
	 *
	 * [--commit]
	 * : כתיבה אמיתית. בלי הדגל, הכול מתבטל בסוף.
	 *
	 * [--report=<path>]
	 * : כתיבת דוח JSON לקובץ (מחוץ לריפו).
	 *
	 * @subcommand load-users
	 * @when after_wp_load
	 */
	public function load_users( $args, $assoc ) {
		( new MCity_Loader_Command() )->run( $args, $assoc );
	}

	/**
	 * טוען כתבות מ-articles.jsonl. ברירת מחדל: הרצת ניסיון (מוגבלת ל-200) עם ביטול בסוף. כתיבה אמיתית רק עם --commit, בקבוצות.
	 * משתמשים (מומחים וכותבים) חייבים להיטען קודם. כתבה שהמחבר שלה לא נמצא, או חתימת צוות שלא מופתה, מדולגת ולא נכתבת.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : articles.jsonl מפלט ההגירה (מחוץ לריפו).
	 *
	 * --allow-host=<host>
	 * : חובה. דומיין האתר שמותר לרוץ עליו.
	 *
	 * [--staff-map=<pairs>]
	 * : חתימות צוות, "staff:mcity=<login או מזהה>,staff:marketing=<login או מזהה>". בלי מיפוי, הכתבות של המפתח מדולגות. הטוען לא משנה את המשתמשים האלה.
	 *
	 * [--limit=<n>]
	 * : מספר רשומות מקסימלי.
	 *
	 * [--offset=<n>]
	 * : כמה שורות לדלג בהתחלה (להמשך אחרי הפסקה).
	 *
	 * [--since=<date>]
	 * : YYYY-MM-DD. רק כתבות שעודכנו מתאריך זה (לייבוא הפרשים מדאמפ חדש).
	 *
	 * [--batch=<n>]
	 * : כמה כתבות בכל טרנזקציה בכתיבה אמיתית. ברירת מחדל 500.
	 *
	 * [--update]
	 * : לעדכן כתבות קיימות. בלי הדגל, כתבה שכבר נטענה מדולגת (כדי לא לדרוס עריכות ידניות).
	 *
	 * [--draft-only]
	 * : לכתוב את כל הכתבות כטיוטה (לבדיקה בעותק, בלי שגולשים יראו אותן).
	 *
	 * [--skip-terms]
	 * : לא לכתוב קטגוריות (לבדיקה בלי תוסף mcity-tools). הכתבות יקבלו קטגוריית ברירת מחדל.
	 *
	 * [--commit]
	 * : כתיבה אמיתית. בלי הדגל, הכול מתבטל בסוף.
	 *
	 * [--report=<path>]
	 * : כתיבת דוח JSON לקובץ (מחוץ לריפו).
	 *
	 * @subcommand load-articles
	 * @when after_wp_load
	 */
	public function load_articles( $args, $assoc ) {
		( new MCity_Articles_Command() )->run( $args, $assoc );
	}

	/**
	 * M4/M6b: מעלה את תמונות ה-WebP שהומרו (images-convert) ויוצר קבצים מצורפים. ניסיון: לא מעתיק קבצים ולא כותב כלום.
	 * לא משייך לכתבות ולמומחים (זה assign-images). אידמפוטנטי לפי שם הקובץ הישן.
	 *
	 * ## OPTIONS
	 *
	 * --csv=<path>
	 * : images-converted.csv מפלט images-convert.
	 *
	 * --dir=<path>
	 * : התיקייה עם קבצי ה-webp (הפלט של images-convert).
	 *
	 * --allow-host=<host>
	 * : חובה. דומיין האתר שמותר לרוץ עליו.
	 *
	 * [--sizes=<none|all>]
	 * : none (ברירת מחדל): בלי גדלים נגזרים. all: וורדפרס יוצר את כל הגדלים (כבד ואיטי בשרת עם מגבלת דיסק).
	 *
	 * [--offset=<n>] [--limit=<n>] [--batch=<n>] [--max-seconds=<n>]
	 * : קבוצות והמשך אחרי הפסקה.
	 *
	 * [--commit]
	 * : כתיבה אמיתית (העתקת קבצים ויצירת קבצים מצורפים).
	 *
	 * [--report=<path>]
	 * : דוח JSON לקובץ (מחוץ לריפו).
	 *
	 * @subcommand load-images
	 * @when after_wp_load
	 */
	public function load_images( $args, $assoc ) {
		( new MCity_Images_Command() )->run( $args, $assoc );
	}

	/**
	 * משייך תמונה ראשית לכתבות ותמונת פרופיל (rca_user_avatar) למומחים, מהקבצים המצורפים שנוצרו. לא דורס שיוך קיים בלי --force.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * [--target=<all|articles|experts>]
	 * : ברירת מחדל all.
	 *
	 * [--avatar-meta=<name>]
	 * : שם ה-usermeta של תמונת המומחה. ברירת מחדל rca_user_avatar (מה שהגשר של המעצב קורא).
	 *
	 * [--force]
	 * : לדרוס שיוך קיים.
	 *
	 * [--offset=<n>] [--limit=<n>] [--batch=<n>] [--max-seconds=<n>] [--commit] [--report=<path>]
	 *
	 * @subcommand assign-images
	 * @when after_wp_load
	 */
	public function assign_images( $args, $assoc ) {
		( new MCity_Assign_Images_Command() )->run( $args, $assoc );
	}

	/**
	 * M8: מחליף בגוף הכתבות נתיבי files_media לקבצים החדשים, ואופציונלית קישורים פנימיים (?id=) ושם מותג. כותב ישירות ל-post_content.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * [--no-images]
	 * : לא להחליף נתיבי תמונות.
	 *
	 * [--links]
	 * : להחליף קישורים פנימיים ישנים (?id=N) לכתובת הקבועה החדשה.
	 *
	 * [--brand-rules=<path>]
	 * : קובץ כללי שם מותג, שורה לכל כלל "ישן<TAB>חדש". בלי הקובץ אין החלפה (הכלל עוד לא הוחלט).
	 *
	 * [--offset=<n>] [--limit=<n>] [--batch=<n>] [--max-seconds=<n>] [--commit] [--report=<path>]
	 *
	 * @subcommand rewrite-bodies
	 * @when after_wp_load
	 */
	public function rewrite_bodies( $args, $assoc ) {
		( new MCity_Bodies_Command() )->run( $args, $assoc );
	}

	/**
	 * M7: כתבות קשורות. מתרגם מזהים ישנים (_mc_legacy_related) למזהי פוסט חדשים (_mc_related_ids). רץ אחרי ייבוא הכתבות.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * [--offset=<n>] [--limit=<n>] [--batch=<n>] [--max-seconds=<n>] [--commit] [--report=<path>]
	 *
	 * @subcommand link-related
	 * @when after_wp_load
	 */
	public function link_related( $args, $assoc ) {
		( new MCity_Related_Command() )->run( $args, $assoc );
	}

	/**
	 * M9: מייצא CSV להפניות 301 (כתבות ?id=N, מומחים, ואופציונלית תמונות) בפורמט של התוסף Redirection. לא כותב לאתר ולא עושה רשת.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * --out=<dir>
	 * : תיקיית פלט קיימת, מחוץ לריפו (הקבצים מכילים שמות מומחים).
	 *
	 * [--expert-prefix=<path>]
	 * : קידומת הכתובת הישנה של מומחה. ברירת מחדל /expert/.
	 *
	 * [--expert-target=<pattern>]
	 * : כתובת היעד של מומחה, עם {nicename}. בלי זה: כתובת הארכיון של הכותב.
	 *
	 * [--images]
	 * : לייצא גם הפניות לקבצי files_media (אלפי שורות).
	 *
	 * @subcommand export-redirects
	 * @when after_wp_load
	 */
	public function export_redirects( $args, $assoc ) {
		( new MCity_Redirects_Command() )->run( $args, $assoc );
	}

	/**
	 * M10: בדיקת שלמות לקריאה בלבד: ספירות מול המקור, תמונות, גוף כתבות, איסוף טבלאות.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * [--users=<path>] [--articles=<path>]
	 * : קובצי JSONL של ההגירה, להשוואת ספירות.
	 *
	 * [--images-csv=<path>]
	 * : images-converted.csv, להשוואת מספר הקבצים המצורפים.
	 *
	 * [--report=<path>]
	 *
	 * @when after_wp_load
	 */
	public function verify( $args, $assoc ) {
		( new MCity_Verify_Command() )->run( $args, $assoc );
	}

	/**
	 * סנכרון כרטיסי ביקור: שולח /refresh לאתר הכרטיסים. הפקודה היחידה שיוצאת לרשת. בלי --commit רק מדפיסה תוכנית.
	 * שליחה אמיתית דורשת --commit וגם --cards-site-confirmed (אישור המעצב שאתר הכרטיסים קורא מהאתר הזה).
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה.
	 *
	 * [--cards-url=<url>]
	 * : https://<דומיין אתר הכרטיסים>. ברירת מחדל: MCB_CARDS_URL של הגשר.
	 *
	 * [--ids=<list|all>]
	 * : מזהי משתמש מופרדים בפסיק, או all (ברירת מחדל: כל המומחים הזכאים).
	 *
	 * [--circles]
	 * : לשלוח קודם circles=1 פעם אחת.
	 *
	 * [--delay=<seconds>]
	 * : הפרש בין קריאות. מינימום 60.
	 *
	 * [--retry=<report.json>]
	 * : לשלוח שוב רק failed ו-queued מדוח קודם.
	 *
	 * [--offset=<n>] [--limit=<n>] [--max-seconds=<n>] [--report=<path>]
	 *
	 * [--cards-site-confirmed]
	 * : חובה עם --commit.
	 *
	 * [--commit]
	 * : שליחה אמיתית.
	 *
	 * @subcommand sync-cards
	 * @when after_wp_load
	 */
	public function sync_cards( $args, $assoc ) {
		( new MCity_Sync_Cards_Command() )->run( $args, $assoc );
	}

	/**
	 * T2: בדיקות כתיבה בתוך טרנזקציה שמתבטלת תמיד. לא משאיר כלום באתר.
	 *
	 * ## OPTIONS
	 *
	 * --allow-host=<host>
	 * : חובה. דומיין האתר שמותר לרוץ עליו.
	 *
	 * @when after_wp_load
	 */
	public function t2( $args, $assoc ) {
		( new MCity_T2_Command() )->run( $args, $assoc );
	}
}

WP_CLI::add_command( 'mcity', 'MCity_Command' );
