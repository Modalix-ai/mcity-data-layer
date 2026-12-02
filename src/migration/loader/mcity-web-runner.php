<?php
/**
 * מריץ מתוך מסך הניהול של וורדפרס, לשרת בלי SSH ובלי WP-CLI (תשובת SPD, 2026-12-01). טיוטה, לא רץ באף אתר.
 *
 * אותו קוד בדיוק כמו ב-WP-CLI (mcity-loader.php, mcity-mapping.php, mcity-t2.php), כך שמה שנבדק בעותק הוא מה שירוץ.
 * ההבדל: במקום פקודה בטרמינל יש מסך "כלים ← MCity ייבוא", והריצה נעשית בקבוצות קטנות (כל בקשה עד כ-20 שניות),
 * כי לשרת מגבלת ריצה של 30 שניות. המסך ממשיך לבד מהמקום שבו נעצר.
 *
 * התקנה (בעותק בלבד, ורק אחרי אישור המעצב): להעתיק את התיקייה loader (ארבעת קבצי ה-php) ל-wp-content/mu-plugins/mcity-loader/
 * ולהוסיף ל-wp-content/mu-plugins/ קובץ בן שורה אחת: <?php require __DIR__ . '/mcity-loader/mcity-web-runner.php';
 * (קובץ בתוך תיקייה לא נטען אוטומטית כ-mu-plugin, לכן שורת ה-require). הסרה: מחיקת שני אלה.
 *
 * כללי בטיחות (בקוד, בנוסף לאלה של הטוען):
 *  1. רק מנהל (manage_options) ועם nonce. בקשה בלי אלה נדחית.
 *  2. הקבצים נבחרים מרשימה בתיקייה אחת בלבד (MCITY_IMPORT_DIR). אין נתיב חופשי, אין העלאה דרך הדפדפן.
 *     ברירת מחדל: תיקייה אחות של ספריית האתר (mcity-import), מחוץ לרשת; אם היא לא קיימת, wp-content/mcity-import. כשהתיקייה בתוך ספריית האתר יוצג אזהרה, כי users.jsonl מכיל מידע אישי (קובץ כתבות הוא תוכן ציבורי).
 *  3. כתיבה אמיתית (commit) חסומה אלא אם הוגדר בקובץ wp-config.php: define( 'MCITY_RUNNER_ALLOW_COMMIT', true );
 *     ואז גם נדרש להקליד את דומיין האתר. בלי זה המסך מריץ רק ניסיון שמתבטל.
 *  4. --allow-host נבדק כמו ב-CLI (מוזן אוטומטית מדומיין האתר הנוכחי, לכן מסך בעותק לא יכתוב באתר אחר גם אם הועתק).
 *  5. לא מוחק כלום ולא שולח מייל (כמו הטוען). נעילה אחת בכל רגע, כדי שלא יפעלו שתי ריצות במקביל.
 *  6. כל קבוצה נרשמת ביומן runner-log.jsonl בתיקיית הייבוא (סטטיסטיקה ומפתחות בלבד, בלי תוכן).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	return; // ב-WP-CLI משתמשים בפקודות
}

define( 'MCITY_WEB_RUNNER', true );

if ( ! class_exists( 'MCity_Web_Exit' ) ) {
	/** נזרק במקום WP_CLI::error (שבשרת רגיל היה עוצר את הבקשה). */
	class MCity_Web_Exit extends Exception {}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/** דמה מינימלית של WP_CLI, כדי שאותו קוד ירוץ. הפלט נאסף ומוחזר למסך. */
	class WP_CLI {
		public static $out = array();
		public static function log( $m ) {
			self::$out[] = (string) $m;
		}
		public static function warning( $m ) {
			self::$out[] = 'אזהרה: ' . $m;
		}
		public static function success( $m ) {
			self::$out[] = 'הצלחה: ' . $m;
		}
		public static function error( $m ) {
			throw new MCity_Web_Exit( (string) $m );
		}
		public static function add_command( $name, $cb = null, $args = array() ) {}
	}
}

require_once __DIR__ . '/mcity-loader.php';

class MCity_Web_Runner {

	const LOCK = 'mcity_runner_lock';

	private static $commands = array(
		'probe'         => 'probe',
		't2'            => 't2',
		'load-users'    => 'load_users',
		'load-articles' => 'load_articles',
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_ajax_mcity_run', array( __CLASS__, 'ajax' ) );
	}

	public static function import_dir() {
		if ( defined( 'MCITY_IMPORT_DIR' ) ) {
			return rtrim( MCITY_IMPORT_DIR, '/\\' );
		}
		$outside = dirname( rtrim( ABSPATH, '/\\' ) ) . '/mcity-import';
		if ( is_dir( $outside ) ) {
			return $outside;
		}
		// אין תיקייה מחוץ לספריית האתר (למשל כשיש רק מנהל קבצים בתוך וורדפרס): חלופה בתוך wp-content. מתאים לקבצי כתבות (תוכן ציבורי), לא ל-users.jsonl.
		return rtrim( WP_CONTENT_DIR, '/\\' ) . '/mcity-import';
	}

	public static function dir_in_webroot() {
		$dir = realpath( self::import_dir() );
		$root = realpath( ABSPATH );
		return $dir && $root && 0 === strpos( $dir . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR );
	}

	public static function list_files() {
		$out = array();
		foreach ( (array) glob( self::import_dir() . '/*.jsonl' ) as $f ) {
			$out[ basename( $f ) ] = (int) filesize( $f );
		}
		ksort( $out );
		return $out;
	}

	public static function commit_allowed() {
		return defined( 'MCITY_RUNNER_ALLOW_COMMIT' ) && MCITY_RUNNER_ALLOW_COMMIT;
	}

	public static function site_host() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * מריץ קבוצה אחת. לא תלוי ב-HTTP (נבדק בבדיקת העשן).
	 *
	 * @param array $p command, file, staff_map, offset, limit, since, update, skip_terms, commit, confirm
	 * @return array ok, error, log, report, next_offset, finished
	 */
	public static function handle( array $p ) {
		$res = array( 'ok' => false, 'error' => '', 'log' => '', 'report' => null, 'next_offset' => null, 'finished' => true );
		$cmd = isset( $p['command'] ) ? (string) $p['command'] : '';
		if ( ! isset( self::$commands[ $cmd ] ) ) {
			$res['error'] = 'פקודה לא מוכרת.';
			return $res;
		}
		$assoc = array( 'allow-host' => self::site_host() );

		if ( 'load-users' === $cmd || 'load-articles' === $cmd ) {
			$file = isset( $p['file'] ) ? (string) $p['file'] : '';
			if ( ! preg_match( '/^[A-Za-z0-9._-]+\.jsonl$/', $file ) || ! array_key_exists( $file, self::list_files() ) ) {
				$res['error'] = 'קובץ לא ברשימה של תיקיית הייבוא.';
				return $res;
			}
			$assoc['file'] = self::import_dir() . '/' . $file;
			$commit        = ! empty( $p['commit'] );
			if ( $commit ) {
				if ( ! self::commit_allowed() ) {
					$res['error'] = 'כתיבה אמיתית חסומה. ב-wp-config.php צריך להגדיר MCITY_RUNNER_ALLOW_COMMIT (רק אחרי אישור).';
					return $res;
				}
				if ( ! isset( $p['confirm'] ) || strtolower( trim( (string) $p['confirm'] ) ) !== strtolower( self::site_host() ) ) {
					$res['error'] = 'לכתיבה אמיתית יש להקליד את דומיין האתר: ' . self::site_host();
					return $res;
				}
				$assoc['commit'] = true;
			}
			$assoc['offset'] = isset( $p['offset'] ) ? max( 0, (int) $p['offset'] ) : 0;
			$limit           = isset( $p['limit'] ) ? max( 0, (int) $p['limit'] ) : 0;
			$assoc['limit']  = $commit ? ( $limit ? min( $limit, 2000 ) : 100 ) : ( $limit ? min( $limit, 200 ) : 20 );
			$assoc['batch']  = 50;
			if ( ! empty( $p['staff_map'] ) ) {
				$assoc['staff-map'] = (string) $p['staff_map'];
			}
			foreach ( array( 'since' ) as $k ) {
				if ( ! empty( $p[ $k ] ) ) {
					$assoc[ $k ] = (string) $p[ $k ];
				}
			}
			foreach ( array( 'update' => 'update', 'skip_terms' => 'skip-terms' ) as $from => $to ) {
				if ( ! empty( $p[ $from ] ) ) {
					$assoc[ $to ] = true;
				}
			}
			$max = (int) ini_get( 'max_execution_time' );
			$assoc['max-seconds'] = $max > 0 ? max( 5, min( 20, $max - 10 ) ) : 20;
		}

		if ( ! self::lock() ) {
			$res['error'] = 'ריצה אחרת פעילה (או נעצרה לפני פחות מ-2 דקות). נסו שוב בעוד רגע.';
			return $res;
		}
		WP_CLI::$out = array();
		@set_time_limit( 60 ); // phpcs:ignore
		try {
			$cli = new MCity_Command();
			$cli->{ self::$commands[ $cmd ] }( array(), $assoc );
			$res['ok'] = true;
		} catch ( MCity_Web_Exit $e ) {
			$res['error'] = $e->getMessage();
		} catch ( \Throwable $e ) {
			$res['error'] = get_class( $e ) . ': ' . $e->getMessage();
		}
		self::unlock();
		$res['log'] = implode( "\n", WP_CLI::$out );
		foreach ( WP_CLI::$out as $line ) {
			if ( '{' === substr( ltrim( $line ), 0, 1 ) ) {
				$d = json_decode( $line, true );
				if ( is_array( $d ) ) {
					$res['report'] = $d;
				}
			}
		}
		if ( is_array( $res['report'] ) ) {
			$res['next_offset'] = isset( $res['report']['next_offset'] ) ? (int) $res['report']['next_offset'] : null;
			$res['finished']    = isset( $res['report']['finished'] ) ? (bool) $res['report']['finished'] : true;
			self::journal( $cmd, $assoc, $res['report'] );
		}
		return $res;
	}

	private static function lock() {
		$now = time();
		if ( add_option( self::LOCK, $now, '', 'no' ) ) {
			return true;
		}
		if ( $now - (int) get_option( self::LOCK, 0 ) > 120 ) {
			update_option( self::LOCK, $now, 'no' );
			return true;
		}
		return false;
	}

	private static function unlock() {
		delete_option( self::LOCK ); // נעילה פנימית שלנו, לא תוכן האתר
	}

	/** יומן ביקורת: מה רץ ומתי. בלי תוכן כתבות ובלי פרטי משתמשים. */
	private static function journal( $cmd, array $assoc, array $report ) {
		$line = array(
			'at'      => gmdate( 'c' ),
			'user'    => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			'command' => $cmd,
			'file'    => isset( $assoc['file'] ) ? basename( $assoc['file'] ) : '',
			'mode'    => isset( $report['mode'] ) ? $report['mode'] : '',
			'from'    => isset( $assoc['offset'] ) ? $assoc['offset'] : 0,
			'to'      => isset( $report['next_offset'] ) ? $report['next_offset'] : null,
			'stats'   => isset( $report['stats'] ) ? $report['stats'] : null,
			'errors'  => isset( $report['errors'] ) ? count( (array) $report['errors'] ) : 0,
		);
		$dir = self::import_dir();
		if ( is_dir( $dir ) && is_writable( $dir ) ) {
			@file_put_contents( $dir . '/runner-log.jsonl', wp_json_encode( $line, JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND ); // phpcs:ignore
		}
	}

	public static function ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'אין הרשאה.' ), 403 );
		}
		check_ajax_referer( 'mcity_run', 'nonce' );
		$p = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json( self::handle( is_array( $p ) ? $p : array() ) );
	}

	public static function menu() {
		add_management_page( 'MCity ייבוא', 'MCity ייבוא', 'manage_options', 'mcity-import', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$files = self::list_files();
		$cfg   = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'mcity_run' ),
			'host'    => self::site_host(),
			'commit'  => self::commit_allowed(),
		);
		?>
		<div class="wrap" dir="rtl" style="max-width:900px">
			<h1>MCity ייבוא (טיוטה)</h1>
			<p>אתר: <code dir="ltr"><?php echo esc_html( $cfg['host'] ); ?></code>. תיקיית הקבצים: <code dir="ltr"><?php echo esc_html( self::import_dir() ); ?></code></p>
			<?php if ( self::dir_in_webroot() ) : ?>
				<div class="notice notice-error"><p><strong>אזהרה:</strong> תיקיית הייבוא נמצאת בתוך ספריית האתר, ולכן הקבצים עשויים להיות נגישים מהרשת. הם מכילים מידע אישי. העבירו אותה אל מחוץ לספריית האתר (MCITY_IMPORT_DIR) או חסמו גישה.</p></div>
			<?php endif; ?>
			<?php if ( ! $cfg['commit'] ) : ?>
				<div class="notice notice-info"><p>כתיבה אמיתית חסומה (MCITY_RUNNER_ALLOW_COMMIT לא מוגדר). המסך מריץ רק ניסיון שמתבטל.</p></div>
			<?php endif; ?>
			<table class="form-table">
				<tr><th>פעולה</th><td><select id="mc-cmd">
					<option value="probe">probe: בדיקת סביבה, קריאה בלבד</option>
					<option value="t2">t2: בדיקות כתיבה שמתבטלות</option>
					<option value="load-users">load-users: משתמשים</option>
					<option value="load-articles">load-articles: כתבות</option>
				</select></td></tr>
				<tr class="mc-f"><th>קובץ</th><td><select id="mc-file"><?php foreach ( $files as $n => $sz ) : ?><option value="<?php echo esc_attr( $n ); ?>"><?php echo esc_html( $n . ' (' . number_format_i18n( $sz / 1048576, 1 ) . ' MB)' ); ?></option><?php endforeach; ?></select><?php echo $files ? '' : ' אין קבצי jsonl בתיקייה'; ?></td></tr>
				<tr class="mc-f"><th>חתימות צוות</th><td><input id="mc-staff" class="regular-text" dir="ltr" placeholder="staff:mcity=login,staff:marketing=12"> (כתבות בלבד)</td></tr>
				<tr class="mc-f"><th>גודל ניסיון</th><td><input id="mc-limit" type="number" value="20" min="1" max="200" style="width:6em"> רשומות (ניסיון רץ קבוצה אחת ומתבטל)</td></tr>
				<tr class="mc-f"><th>התחלה משורה</th><td><input id="mc-offset" type="number" value="0" min="0" style="width:8em"> (נמשך אוטומטית אחרי כל קבוצה)</td></tr>
				<tr class="mc-f"><th>אפשרויות</th><td><label><input type="checkbox" id="mc-update"> לעדכן קיימים</label> &nbsp; <label><input type="checkbox" id="mc-skipterms"> בלי קטגוריות</label> &nbsp; מתאריך: <input id="mc-since" dir="ltr" placeholder="YYYY-MM-DD" style="width:9em"></td></tr>
				<tr class="mc-f"><th>מצב</th><td>
					<label><input type="radio" name="mc-mode" value="dry" checked> ניסיון (מתבטל)</label>
					<?php if ( $cfg['commit'] ) : ?><br><label><input type="radio" name="mc-mode" value="commit"> <strong>כתיבה אמיתית</strong></label> דומיין לאישור: <input id="mc-confirm" dir="ltr" style="width:18em"><?php endif; ?>
				</td></tr>
			</table>
			<p><button class="button button-primary" id="mc-run">הרצה</button> <button class="button" id="mc-stop" disabled>עצירה</button> <button class="button" id="mc-dl" disabled>הורדת היומן</button> <span id="mc-status"></span></p>
			<pre id="mc-out" dir="ltr" style="background:#fff;border:1px solid #ccd0d4;padding:10px;max-height:420px;overflow:auto;white-space:pre-wrap"></pre>
		</div>
		<script>
		(function(){
			var C = <?php echo wp_json_encode( $cfg ); ?>, $ = function(i){return document.getElementById(i);}, stop = false, log = [], tot = {};
			function sync(){ var c = $('mc-cmd').value, f = c.indexOf('load-') === 0; document.querySelectorAll('.mc-f').forEach(function(r){ r.style.display = f ? '' : 'none'; }); }
			$('mc-cmd').onchange = sync; sync();
			function say(t){ log.push(t); $('mc-out').textContent = log.join('\n'); $('mc-out').scrollTop = 1e9; }
			function addStats(s){ for (var k in s) { tot[k] = (tot[k]||0) + s[k]; } }
			async function call(off){
				var fd = new FormData(), mode = (document.querySelector('input[name=mc-mode]:checked')||{}).value;
				fd.append('action','mcity_run'); fd.append('nonce',C.nonce); fd.append('command',$('mc-cmd').value);
				fd.append('file',$('mc-file')?$('mc-file').value:''); fd.append('staff_map',$('mc-staff').value);
				fd.append('offset',off); fd.append('limit', mode==='commit' ? 100 : $('mc-limit').value);
				fd.append('since',$('mc-since').value); if ($('mc-update').checked) fd.append('update','1'); if ($('mc-skipterms').checked) fd.append('skip_terms','1');
				if (mode==='commit') { fd.append('commit','1'); fd.append('confirm',$('mc-confirm').value); }
				var r = await fetch(C.ajax,{method:'POST',body:fd,credentials:'same-origin'});
				var t = await r.text(); try { return JSON.parse(t); } catch(e){ return {ok:false,error:'תשובה לא תקינה מהשרת (ייתכן timeout או שגיאת PHP): '+t.slice(0,400)}; }
			}
			$('mc-run').onclick = async function(){
				stop = false; log = []; tot = {}; $('mc-run').disabled = true; $('mc-stop').disabled = false; $('mc-dl').disabled = true;
				var cmd = $('mc-cmd').value, mode = (document.querySelector('input[name=mc-mode]:checked')||{}).value, off = parseInt($('mc-offset').value||'0',10), n = 0;
				if (mode==='commit' && !confirm('כתיבה אמיתית לאתר '+C.host+'. להמשיך?')) { $('mc-run').disabled=false; $('mc-stop').disabled=true; return; }
				while (true) {
					n++; $('mc-status').textContent = 'קבוצה '+n+' (מתחילה משורה '+off+')...'; var t0 = Date.now();
					var j = await call(off); var sec = ((Date.now()-t0)/1000).toFixed(1);
					if (!j.ok) { say('שגיאה: '+j.error+(j.log?'\n'+j.log:'')); break; }
					if (!j.report) { say(j.log); break; }
					if (!j.report.stats) { say('הסתיים ב-'+sec+' שניות\n'+JSON.stringify(j.report,null,1)); break; }
					addStats(j.report.stats||{}); say('קבוצה '+n+': '+sec+' שניות, '+JSON.stringify(j.report.stats)+' נקרא עד שורה '+j.next_offset+(j.report.errors&&j.report.errors.length?'\nשגיאות: '+j.report.errors.slice(0,5).join(' | '):''));
					if (mode!=='commit' || j.finished || stop || j.next_offset===null || j.next_offset<=off) { say('\nדוח אחרון:\n'+JSON.stringify(j.report,null,1)); say('\nסך הכול: '+JSON.stringify(tot)+(j.finished?' (הסתיים)':' (נעצר, ממשיכים משורה '+j.next_offset+')')); $('mc-offset').value = j.next_offset; break; }
					off = j.next_offset; $('mc-offset').value = off;
				}
				$('mc-status').textContent = ''; $('mc-run').disabled = false; $('mc-stop').disabled = true; $('mc-dl').disabled = false;
			};
			$('mc-stop').onclick = function(){ stop = true; $('mc-status').textContent = 'עוצר בסוף הקבוצה...'; };
			$('mc-dl').onclick = function(){ var a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([log.join('\n')],{type:'text/plain'})); a.download = 'mcity-import-log.txt'; a.click(); };
		})();
		</script>
		<?php
	}
}

MCity_Web_Runner::init();
