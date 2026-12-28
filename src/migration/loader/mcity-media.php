<?php
/**
 * תמונות וגוף כתבות (M4, M6b, M8): שלוש פקודות WP-CLI (ובמריץ הרשת). נטען מ-mcity-loader.php, לא עומד לבד.
 *
 *   wp mcity load-images    --csv=images-converted.csv --dir=<תיקיית ה-webp> --allow-host=<דומיין> [--commit] [--sizes=none|all]
 *   wp mcity assign-images  --allow-host=<דומיין> [--target=all|articles|experts] [--force] [--commit]
 *   wp mcity rewrite-bodies --allow-host=<דומיין> [--links] [--brand-rules=<קובץ>] [--no-images] [--commit]
 *
 * סדר הרצה: load-images ← assign-images ← rewrite-bodies. כולן אידמפוטנטיות ורצות בקבוצות (--offset, --limit, --max-seconds).
 *
 * עקרונות (כמו בטוענים הקיימים): ברירת מחדל ניסיון שמתבטל (טרנזקציה). הניסיון של load-images לא מעתיק קבצים ולא כותב כלום.
 * --allow-host חובה. לא מוחק כלום (אין unlink, אין wp_delete_*). לא שולח מייל.
 */

if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) && ! defined( 'MCITY_WEB_RUNNER' ) ) {
	return;
}

require_once __DIR__ . '/mcity-media-mapping.php';

/** עזרים משותפים לפקודות התמונות והסיום. */
class MCity_Media_Common {

	/**
	 * @return array commit, offset, limit, deadline (חותמת זמן או 0), time_stop (נקבע בלולאה)
	 */
	public static function opts( array $assoc, $default_dry_limit = 200 ) {
		$commit = ! empty( $assoc['commit'] );
		$o      = array(
			'commit'   => $commit,
			'offset'   => isset( $assoc['offset'] ) ? max( 0, (int) $assoc['offset'] ) : 0,
			'limit'    => isset( $assoc['limit'] ) ? max( 0, (int) $assoc['limit'] ) : 0,
			'deadline' => ! empty( $assoc['max-seconds'] ) ? microtime( true ) + (float) $assoc['max-seconds'] : 0,
			'batch'    => isset( $assoc['batch'] ) ? max( 1, (int) $assoc['batch'] ) : 500,
		);
		if ( ! $commit && $default_dry_limit ) {
			if ( ! $o['limit'] ) {
				$o['limit'] = $default_dry_limit;
				WP_CLI::warning( sprintf( 'ריצת ניסיון בלי --limit: מוגבלת ל-%d רשומות.', $default_dry_limit ) );
			}
			if ( $o['limit'] > 5000 ) {
				WP_CLI::error( 'ריצת ניסיון מוגבלת ל-5000 רשומות. לכתיבה אמיתית השתמשו ב---commit (בקבוצות של --batch).' );
			}
		}
		return $o;
	}

	/** מוודא שאפשר לבטל טרנזקציה בניסיון (טבלאות InnoDB). */
	public static function require_rollback_safe() {
		$bad = MCity_Loader_Common::non_innodb_tables();
		if ( $bad ) {
			WP_CLI::error( 'אי אפשר להריץ ניסיון בטוח, טבלאות שאינן InnoDB: ' . implode( ', ', $bad ) );
		}
	}

	public static function emit( array $report, array $assoc ) {
		$json = wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		WP_CLI::log( $json );
		if ( ! empty( $assoc['report'] ) ) {
			file_put_contents( $assoc['report'], $json ); // phpcs:ignore
		}
	}

	/** מפתח ישן (שם קובץ) ← מזהה קובץ מצורף, שנוצר על ידי load-images. */
	public static function attachment_ids() {
		global $wpdb;
		$map  = array();
		$rows = $wpdb->get_results( "SELECT post_id AS id, meta_value AS k FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_image'", ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $r ) {
			$map[ $r['k'] ] = (int) $r['id'];
		}
		return $map;
	}

	/** מפתח ישן ← הנתיב היחסי של הקובץ בתוך uploads (למשל mcity-legacy/abc.webp). */
	public static function attachment_files() {
		global $wpdb;
		$map  = array();
		$rows = $wpdb->get_results( "SELECT m.meta_value AS k, f.meta_value AS f FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} f ON f.post_id = m.post_id AND f.meta_key = '_wp_attached_file' WHERE m.meta_key = '_mc_legacy_image'", ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $r ) {
			$map[ $r['k'] ] = $r['f'];
		}
		return $map;
	}

	/** נתיב ה-URL של תיקיית uploads (למשל /wp-content/uploads). יחסי לשורש האתר, כדי שיישאר נכון כשהדומיין מתחלף. */
	public static function uploads_url_path() {
		$u = wp_upload_dir();
		return rtrim( (string) wp_parse_url( $u['baseurl'], PHP_URL_PATH ), '/' );
	}

	public static function encode_path( $rel ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	}

	/** מזהי הפוסטים של כתבות שנטענו (מפתח article:N), ממוינים. */
	public static function article_post_ids() {
		global $wpdb;
		$ids = $wpdb->get_results( "SELECT post_id AS id FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_key' AND meta_value LIKE 'article:%' ORDER BY post_id", ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( 'intval', array_column( (array) $ids, 'id' ) );
	}
}

/** M4/M6b: מעלה את קבצי ה-WebP שהומרו, יוצר קבצים מצורפים. לא משייך לכתבות ולמומחים (assign-images). */
class MCity_Images_Command {

	public function run( $args, $assoc ) {
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();
		foreach ( array( 'csv', 'dir' ) as $req ) {
			if ( empty( $assoc[ $req ] ) ) {
				WP_CLI::error( sprintf( 'חובה --%s.', $req ) );
			}
		}
		$csv = (string) $assoc['csv'];
		$dir = rtrim( (string) $assoc['dir'], '/\\' );
		if ( ! is_readable( $csv ) ) {
			WP_CLI::error( 'קובץ ה-CSV לא נקרא: ' . $csv );
		}
		if ( ! is_dir( $dir ) ) {
			WP_CLI::error( 'תיקיית התמונות לא קיימת: ' . $dir );
		}
		$sizes = isset( $assoc['sizes'] ) ? (string) $assoc['sizes'] : 'none';
		if ( ! in_array( $sizes, array( 'none', 'all' ), true ) ) {
			WP_CLI::error( '--sizes חייב להיות none (בלי גדלים נגזרים, ברירת מחדל) או all.' );
		}
		$o      = MCity_Media_Common::opts( $assoc, 0 );
		$commit = $o['commit'];
		$data   = mcl_media_read_csv( $csv );
		$rows   = array_values( $data['by_key'] );
		$total  = count( $rows );
		$up     = wp_upload_dir();
		if ( ! empty( $up['error'] ) ) {
			WP_CLI::error( 'תיקיית uploads לא זמינה: ' . $up['error'] );
		}
		$target = rtrim( $up['basedir'], '/\\' ) . '/mcity-legacy';
		$exist  = MCity_Media_Common::attachment_ids();
		WP_CLI::log( sprintf( 'ב-CSV %d תמונות לייבוא (%d שורות כולל מדולגות), %d כבר קיימות באתר.', $total, count( $data['rows'] ), count( $exist ) ) );

		$st       = array( 'seen' => 0, 'exists' => 0, 'created' => 0, 'would_create' => 0, 'missing_file' => 0, 'not_image' => 0, 'bad_dest' => 0, 'errors' => 0 );
		$errors   = array();
		$in_batch = 0;
		$i        = $o['offset'];
		$time_stop = false;
		if ( $commit ) {
			if ( ! is_dir( $target ) && ! wp_mkdir_p( $target ) ) {
				WP_CLI::error( 'אי אפשר ליצור את התיקייה ' . $target );
			}
			MCity_Loader_Common::begin();
		}
		for ( ; $i < $total; $i++ ) {
			if ( $o['limit'] && $st['seen'] >= $o['limit'] ) {
				break;
			}
			if ( $o['deadline'] && microtime( true ) > $o['deadline'] ) {
				$time_stop = true;
				break;
			}
			$row = $rows[ $i ];
			$st['seen']++;
			$key = mcl_media_key( $row['file'] );
			if ( isset( $exist[ $key ] ) ) {
				$st['exists']++;
				continue;
			}
			if ( ! mcl_media_safe_dest( $row['dest'] ) ) {
				$st['bad_dest']++;
				$errors[] = $row['file'] . ': שם יעד לא חוקי';
				continue;
			}
			$src = $dir . '/' . $row['dest'];
			if ( ! is_file( $src ) ) {
				$st['missing_file']++;
				if ( count( $errors ) < 50 ) {
					$errors[] = $row['file'] . ': קובץ היעד חסר בתיקייה (' . $row['dest'] . ')';
				}
				continue;
			}
			$info = @getimagesize( $src ); // phpcs:ignore
			if ( ! $info || empty( $info[0] ) || empty( $info[1] ) ) {
				$st['not_image']++;
				if ( count( $errors ) < 50 ) {
					$errors[] = $row['file'] . ': הקובץ אינו תמונה תקינה';
				}
				continue;
			}
			if ( ! $commit ) {
				$st['would_create']++; // ניסיון: לא מעתיקים קבצים ולא כותבים כלום
				continue;
			}
			try {
				$id = $this->create( $row, $src, $info, $target, $up, $sizes );
				if ( is_wp_error( $id ) ) {
					$st['errors']++;
					$errors[] = $row['file'] . ': ' . $id->get_error_message();
					continue;
				}
				$exist[ $key ] = $id;
				$st['created']++;
			} catch ( \Throwable $e ) {
				$st['errors']++;
				$errors[] = $row['file'] . ': ' . $e->getMessage();
			}
			if ( ++$in_batch >= $o['batch'] ) {
				MCity_Loader_Common::end( true );
				WP_CLI::log( sprintf( 'נוצרו %d (שגיאות %d)', $st['created'], $st['errors'] ) );
				MCity_Loader_Common::begin();
				$in_batch = 0;
			}
		}
		if ( $commit ) {
			MCity_Loader_Common::end( true );
		}
		$report = array(
			'mode' => $commit ? 'COMMIT' : 'DRY-RUN (no files copied, nothing written)',
			'next_offset' => $i,
			'finished' => ! $time_stop && $i >= $total,
			'args' => array( 'offset' => $o['offset'], 'limit' => $o['limit'], 'sizes' => $sizes, 'total' => $total ),
			'stats' => $st, 'csv_skipped_by_status' => $data['skipped'], 'target_dir' => $target,
			'errors' => array_slice( $errors, 0, 50 ), 'mail_attempts_blocked' => (int) $GLOBALS['mcl_mail_attempts'],
		);
		MCity_Media_Common::emit( $report, $assoc );
		if ( $st['errors'] || $st['missing_file'] || $st['not_image'] || $st['bad_dest'] ) {
			WP_CLI::warning( 'יש בעיות. ראו את הדוח.' );
		} else {
			WP_CLI::success( $commit ? 'נכתב.' : 'ניסיון הסתיים, לא נכתב כלום.' );
		}
	}

	/** מעתיק קובץ אחד ויוצר קובץ מצורף. אף פעם לא דורס קובץ קיים שונה, ולא מוחק. */
	private function create( array $row, $src, array $info, $target, array $up, $sizes ) {
		$dest_abs = $target . '/' . $row['dest'];
		if ( file_exists( $dest_abs ) ) {
			if ( filesize( $dest_abs ) !== filesize( $src ) ) {
				return new WP_Error( 'exists_different', 'בתיקיית היעד כבר יש קובץ בשם הזה, בגודל אחר' );
			}
		} elseif ( ! @copy( $src, $dest_abs ) ) { // phpcs:ignore
			return new WP_Error( 'copy_failed', 'ההעתקה נכשלה' );
		}
		$rel  = 'mcity-legacy/' . $row['dest'];
		$stem = pathinfo( (string) $row['file'], PATHINFO_FILENAME );
		$id   = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/webp',
				'post_title'     => '' !== $stem ? $stem : pathinfo( $row['dest'], PATHINFO_FILENAME ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'guid'           => rtrim( $up['baseurl'], '/' ) . '/' . MCity_Media_Common::encode_path( $rel ),
			),
			$dest_abs,
			0,
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return is_wp_error( $id ) ? $id : new WP_Error( 'insert_failed', 'יצירת הקובץ המצורף נכשלה' );
		}
		update_post_meta( $id, '_wp_attached_file', $rel ); // מפורש: הפקודות האחרות (גוף כתבות, הפניות) מסתמכות על הנתיב היחסי הזה
		update_post_meta( $id, '_mc_legacy_image', mcl_media_key( $row['file'] ) );
		update_post_meta( $id, '_mc_legacy_image_name', (string) $row['file'] ); // לא _mc_legacy_image_file: המפתח הזה שייך לכתבות, ו-assign-images סורק אותו
		if ( 'all' === $sizes ) {
			if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
			$meta = wp_generate_attachment_metadata( $id, $dest_abs );
		} else {
			// בלי גדלים נגזרים: חוסך אלפי קבצים וקצב דיסק. הקובץ עצמו כבר מוקטן (עד 1600px, עד 250KB).
			$meta = array( 'width' => (int) $info[0], 'height' => (int) $info[1], 'file' => $rel, 'filesize' => (int) filesize( $dest_abs ), 'sizes' => array(), 'image_meta' => array() );
		}
		wp_update_attachment_metadata( $id, $meta );
		return (int) $id;
	}
}

/** משייך תמונה ראשית לכתבות ותמונת פרופיל למומחים, לפי הקבצים המצורפים שנוצרו. לא דורס שיוך קיים בלי --force. */
class MCity_Assign_Images_Command {

	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();
		$target = isset( $assoc['target'] ) ? (string) $assoc['target'] : 'all';
		if ( ! in_array( $target, array( 'all', 'articles', 'experts' ), true ) ) {
			WP_CLI::error( '--target חייב להיות all, articles או experts.' );
		}
		$force       = ! empty( $assoc['force'] );
		$avatar_meta = isset( $assoc['avatar-meta'] ) ? (string) $assoc['avatar-meta'] : 'rca_user_avatar';
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $avatar_meta ) ) {
			WP_CLI::error( '--avatar-meta לא תקין.' );
		}
		$o      = MCity_Media_Common::opts( $assoc );
		$commit = $o['commit'];
		if ( ! $commit ) {
			MCity_Media_Common::require_rollback_safe();
		}
		$att   = MCity_Media_Common::attachment_ids();
		$tasks = array();
		if ( 'all' === $target || 'articles' === $target ) {
			foreach ( (array) $wpdb->get_results( "SELECT post_id AS id, meta_value AS v FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_image_file' ORDER BY post_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$tasks[] = array( 'article', (int) $r['id'], (string) $r['v'] );
			}
		}
		if ( 'all' === $target || 'experts' === $target ) {
			foreach ( (array) $wpdb->get_results( "SELECT user_id AS id, meta_value AS v FROM {$wpdb->usermeta} WHERE meta_key = '_mc_legacy_avatar_file' ORDER BY user_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$tasks[] = array( 'expert', (int) $r['id'], (string) $r['v'] );
			}
		}
		$total = count( $tasks );
		WP_CLI::log( sprintf( '%d קבצים מצורפים מוכנים, %d שיוכים לבדיקה.', count( $att ), $total ) );

		$st = array( 'seen' => 0, 'assigned' => 0, 'already' => 0, 'kept_existing' => 0, 'no_attachment' => 0, 'errors' => 0 );
		$by = array( 'article' => 0, 'expert' => 0 );
		$missing = array();
		$errors  = array();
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
			list( $kind, $id, $file ) = $tasks[ $i ];
			$st['seen']++;
			$aid = 0;
			foreach ( mcl_media_key_candidates( $file ) as $k ) {
				if ( isset( $att[ $k ] ) ) {
					$aid = $att[ $k ];
					break;
				}
			}
			if ( ! $aid ) {
				$st['no_attachment']++;
				if ( count( $missing ) < 30 ) {
					$missing[] = $kind . ':' . $id . ' ← ' . mcl_media_key( $file );
				}
				continue;
			}
			try {
				if ( 'article' === $kind ) {
					$cur = (int) get_post_thumbnail_id( $id );
					if ( $cur === $aid ) {
						$st['already']++;
					} elseif ( $cur && ! $force ) {
						$st['kept_existing']++;
					} elseif ( set_post_thumbnail( $id, $aid ) ) {
						$st['assigned']++;
						$by['article']++;
					} else {
						$st['errors']++;
						$errors[] = "article:$id: set_post_thumbnail נכשל";
					}
				} else {
					$cur = (int) get_user_meta( $id, $avatar_meta, true );
					if ( $cur === $aid ) {
						$st['already']++;
					} elseif ( $cur && ! $force ) {
						$st['kept_existing']++;
					} else {
						update_user_meta( $id, $avatar_meta, $aid );
						$st['assigned']++;
						$by['expert']++;
					}
				}
			} catch ( \Throwable $e ) {
				$st['errors']++;
				$errors[] = "$kind:$id: " . $e->getMessage();
			}
			if ( $commit && ++$in_batch >= $o['batch'] ) {
				MCity_Loader_Common::end( true );
				MCity_Loader_Common::begin();
				$in_batch = 0;
			}
		}
		MCity_Loader_Common::end( $commit );
		$report = array(
			'mode' => $commit ? 'COMMIT' : 'DRY-RUN (rolled back)', 'next_offset' => $i, 'finished' => ! $time_stop && $i >= $total,
			'args' => array( 'target' => $target, 'force' => $force, 'avatar_meta' => $avatar_meta, 'offset' => $o['offset'], 'limit' => $o['limit'], 'total' => $total ),
			'stats' => $st, 'assigned_by_kind' => $by, 'no_attachment_examples' => $missing, 'errors' => array_slice( $errors, 0, 50 ),
		);
		MCity_Media_Common::emit( $report, $assoc );
		WP_CLI::success( $commit ? 'נכתב.' : 'ניסיון הסתיים, לא נכתב כלום.' );
	}
}

/** M8: החלפת נתיבי files_media, קישורים פנימיים ושם מותג בגוף הכתבות. כותב ישירות ל-post_content (בלי לשנות תאריך עדכון ובלי גרסאות). */
class MCity_Bodies_Command {

	public function run( $args, $assoc ) {
		global $wpdb;
		MCity_Loader_Common::guard_host( $assoc );
		MCity_Loader_Common::block_mail();
		$do_images = empty( $assoc['no-images'] );
		$do_links  = ! empty( $assoc['links'] );
		$rules     = array();
		if ( ! empty( $assoc['brand-rules'] ) ) {
			if ( ! is_readable( $assoc['brand-rules'] ) ) {
				WP_CLI::error( 'קובץ כללי שם המותג לא נקרא.' );
			}
			$rules = mcl_media_parse_brand_rules( (string) file_get_contents( $assoc['brand-rules'] ) );
			if ( null === $rules ) {
				WP_CLI::error( 'קובץ כללי שם המותג פגום. כל שורה: ישן<TAB>חדש, ושני הצדדים שונים זה מזה.' );
			}
		}
		if ( ! $do_images && ! $do_links && ! $rules ) {
			WP_CLI::error( 'אין מה לעשות: כל ההחלפות כבויות.' );
		}
		$o      = MCity_Media_Common::opts( $assoc );
		$commit = $o['commit'];
		if ( ! $commit ) {
			MCity_Media_Common::require_rollback_safe();
		}

		$files = $do_images ? MCity_Media_Common::attachment_files() : array();
		if ( $do_images && ! $files ) {
			WP_CLI::warning( 'אין קבצים מצורפים עם _mc_legacy_image. הריצו קודם load-images. נתיבי התמונות לא יוחלפו.' );
		}
		$base      = MCity_Media_Common::uploads_url_path();
		$by_url_id = array();
		if ( $do_links ) {
			foreach ( (array) $wpdb->get_results( "SELECT post_id AS id, meta_value AS k FROM {$wpdb->postmeta} WHERE meta_key = '_mc_legacy_url'", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$by_url_id[ (string) $r['k'] ] = (int) $r['id'];
			}
		}
		$resolve_img = static function ( $url ) use ( $files, $base ) {
			foreach ( mcl_media_key_candidates( $url ) as $k ) {
				if ( isset( $files[ $k ] ) ) {
					return $base . '/' . MCity_Media_Common::encode_path( $files[ $k ] );
				}
			}
			return null;
		};
		$perma = array();
		$resolve_link = static function ( $legacy ) use ( $by_url_id, &$perma ) {
			if ( ! isset( $by_url_id[ $legacy ] ) ) {
				return null;
			}
			$pid = $by_url_id[ $legacy ];
			if ( ! array_key_exists( $pid, $perma ) ) {
				$perma[ $pid ] = 'publish' === get_post_status( $pid ) ? wp_make_link_relative( get_permalink( $pid ) ) : null;
			}
			return $perma[ $pid ];
		};

		$ids   = MCity_Media_Common::article_post_ids();
		$total = count( $ids );
		WP_CLI::log( sprintf( '%d כתבות נטענו. תמונות: %s, קישורים: %s, שם מותג: %d כללים.', $total, $do_images ? 'כן' : 'לא', $do_links ? 'כן' : 'לא', count( $rules ) ) );

		$st        = array( 'seen' => 0, 'changed' => 0, 'unchanged' => 0, 'errors' => 0 );
		$sub       = array();
		$unres     = array();
		$errors    = array();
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
			$id = $ids[ $i ];
			$st['seen']++;
			try {
				$html = (string) get_post_field( 'post_content', $id, 'raw' );
				$new  = $html;
				if ( $do_images && $files ) {
					$one = array();
					$new = mcl_media_rewrite_images( $new, $resolve_img, $one );
					foreach ( $one['unresolved'] as $u ) {
						$unres[ mcl_media_key( $u ) ] = $u;
					}
					unset( $one['unresolved'] );
					$this->add( $sub, $one );
				}
				if ( $do_links ) {
					$one = array();
					$new = mcl_media_rewrite_links( $new, $resolve_link, $one );
					$this->add( $sub, $one );
				}
				if ( $rules ) {
					$one = array();
					$new = mcl_media_apply_brand( $new, $rules, $one );
					$this->add( $sub, $one );
				}
				if ( $new === $html ) {
					$st['unchanged']++;
				} else {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $id ) );
					clean_post_cache( $id );
					$st['changed']++;
				}
			} catch ( \Throwable $e ) {
				$st['errors']++;
				$errors[] = "post:$id: " . $e->getMessage();
			}
			if ( $commit && ++$in_batch >= $o['batch'] ) {
				MCity_Loader_Common::end( true );
				MCity_Loader_Common::begin();
				$in_batch = 0;
			}
		}
		MCity_Loader_Common::end( $commit );
		$report = array(
			'mode' => $commit ? 'COMMIT' : 'DRY-RUN (rolled back)', 'next_offset' => $i, 'finished' => ! $time_stop && $i >= $total,
			'args' => array( 'images' => $do_images, 'links' => $do_links, 'brand_rules' => count( $rules ), 'offset' => $o['offset'], 'limit' => $o['limit'], 'total' => $total ),
			'stats' => $st, 'replacements' => $sub, 'unresolved_images_examples' => array_slice( array_values( $unres ), 0, 30 ),
			'unresolved_images_distinct' => count( $unres ), 'errors' => array_slice( $errors, 0, 50 ),
		);
		MCity_Media_Common::emit( $report, $assoc );
		WP_CLI::success( $commit ? 'נכתב.' : 'ניסיון הסתיים, לא נכתב כלום.' );
	}

	private function add( array &$sum, array $one ) {
		foreach ( $one as $k => $v ) {
			if ( is_int( $v ) ) {
				$sum[ $k ] = ( isset( $sum[ $k ] ) ? $sum[ $k ] : 0 ) + $v;
			}
		}
	}
}
