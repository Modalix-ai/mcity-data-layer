<?php
/**
 * מסך ניהול: Tools → "MCity חיפוש". סטטוס האינדקס, בדיקת חיפוש, ובנייה מקבצי JSONL בתיקיית הייבוא
 * (אותו עיקרון כמו מריץ הייבוא: קבצים נבחרים מרשימה בלבד, בלי נתיב חופשי, באצוות של עד 20 שניות).
 * בנייה כותבת רק לשתי טבלאות החיפוש שלנו, ודורשת define( 'MCITY_SEARCH_ALLOW_BUILD', true ) ב-wp-config.php.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_ajax_mcs_build', array( __CLASS__, 'ajax_build' ) );
		add_action( 'wp_ajax_mcs_search', array( __CLASS__, 'ajax_search' ) );
	}

	public static function import_dir() {
		if ( defined( 'MCITY_IMPORT_DIR' ) ) {
			return rtrim( MCITY_IMPORT_DIR, '/\\' );
		}
		$outside = dirname( rtrim( ABSPATH, '/\\' ) ) . '/mcity-import';
		return is_dir( $outside ) ? $outside : rtrim( WP_CONTENT_DIR, '/\\' ) . '/mcity-import';
	}

	public static function list_files() {
		$out = array();
		foreach ( (array) glob( self::import_dir() . '/*.jsonl' ) as $f ) {
			$out[ basename( $f ) ] = (int) filesize( $f );
		}
		ksort( $out );
		return $out;
	}

	public static function build_allowed() {
		return defined( 'MCITY_SEARCH_ALLOW_BUILD' ) && MCITY_SEARCH_ALLOW_BUILD;
	}

	/** רק שם קובץ מהרשימה. */
	private static function pick( $name ) {
		$files = self::list_files();
		$name  = basename( (string) $name );
		return isset( $files[ $name ] ) ? self::import_dir() . '/' . $name : null;
	}

	/**
	 * אצווה אחת של בנייה. לא תלוי ב-HTTP (נבדק בבדיקות).
	 *
	 * @param object $db
	 * @param array  $p step (users|articles), users_file, articles_file, offset, max_seconds, truncate, as_of, include_held
	 * @return array ok, error, counts, next_offset, finished, seconds
	 */
	public static function build_chunk( $db, array $p ) {
		if ( ! self::build_allowed() ) {
			return array( 'ok' => false, 'error' => "בנייה חסומה. כדי לאפשר: define( 'MCITY_SEARCH_ALLOW_BUILD', true ); ב-wp-config.php (כותב רק לטבלאות החיפוש)." );
		}
		$step   = ( $p['step'] ?? '' );
		$upath  = self::pick( $p['users_file'] ?? '' );
		if ( ! $upath ) {
			return array( 'ok' => false, 'error' => 'קובץ המשתמשים לא נמצא בתיקיית הייבוא.' );
		}
		$t0     = microtime( true );
		$max    = max( 5, min( 25, (int) ( $p['max_seconds'] ?? 20 ) ) );
		MCS_Schema::create( $db );
		$users  = MCS_Source_Jsonl::load_users( $upath );
		$counts = array( 'expert' => 0, 'circle' => 0, 'article' => 0, 'skipped' => 0 );

		if ( 'users' === $step ) {
			if ( ! empty( $p['truncate'] ) ) {
				MCS_Schema::truncate( $db );
			}
			foreach ( $users as $u ) {
				$d = MCS_Source_Jsonl::user_doc( $u );
				if ( ! $d ) {
					$counts['skipped']++;
					continue;
				}
				MCS_Index::upsert( $db, $d );
				$counts[ $d['type'] ]++;
			}
			return array( 'ok' => true, 'counts' => $counts, 'next_offset' => 0, 'finished' => true, 'seconds' => round( microtime( true ) - $t0, 1 ) );
		}
		if ( 'articles' !== $step ) {
			return array( 'ok' => false, 'error' => 'step לא מוכר.' );
		}
		$apath = self::pick( $p['articles_file'] ?? '' );
		if ( ! $apath ) {
			return array( 'ok' => false, 'error' => 'קובץ הכתבות לא נמצא בתיקיית הייבוא.' );
		}
		$offset   = max( 0, (int) ( $p['offset'] ?? 0 ) );
		$last     = $offset;
		$finished = true;
		$n        = 0;
		$db->query( 'START TRANSACTION' );
		foreach ( MCS_Source_Jsonl::iterate( $apath, $offset ) as $row ) {
			if ( microtime( true ) - $t0 > $max ) {
				$finished = false;
				break;
			}
			$last = $row['line'];
			$d    = MCS_Source_Jsonl::article_doc( $row['rec'], $users, ! empty( $p['include_held'] ) );
			if ( ! $d ) {
				$counts['skipped']++;
				continue;
			}
			MCS_Index::upsert( $db, $d );
			$counts['article']++;
			if ( 0 === ++$n % 200 ) {
				$db->query( 'COMMIT' );
				$db->query( 'START TRANSACTION' );
			}
		}
		$db->query( 'COMMIT' );
		return array( 'ok' => true, 'counts' => $counts, 'next_offset' => $last, 'finished' => $finished, 'seconds' => round( microtime( true ) - $t0, 1 ) );
	}

	public static function ajax_build() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'אין הרשאה.' ), 403 );
		}
		check_ajax_referer( 'mcs_admin', 'nonce' );
		if ( get_transient( 'mcs_build_lock' ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'בנייה אחרת רצה כרגע. אם נתקעה, תוך שתי דקות הנעילה תפוג.' ) );
		}
		set_transient( 'mcs_build_lock', 1, 120 );
		$p = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$r = self::build_chunk( $wpdb, is_array( $p ) ? $p : array() );
		delete_transient( 'mcs_build_lock' );
		wp_send_json( $r );
	}

	public static function ajax_search() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( array( 'ok' => false, 'error' => 'אין הרשאה.' ), 403 );
		}
		check_ajax_referer( 'mcs_admin', 'nonce' );
		$p    = MCS_Rest::clean_args( wp_unslash( $_POST['q'] ?? '' ), (string) wp_unslash( $_POST['type'] ?? '' ), (string) wp_unslash( $_POST['city'] ?? '' ), 10, 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$t0   = microtime( true );
		$r    = MCS_Search::search( $wpdb, $p['q'], $p['args'] );
		$r['ok']      = true;
		$r['ms']      = round( ( microtime( true ) - $t0 ) * 1000, 1 );
		$r['results'] = array();
		wp_send_json( $r );
	}

	public static function menu() {
		add_management_page( 'MCity חיפוש', 'MCity חיפוש', 'manage_options', 'mcity-search', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		global $wpdb;
		$files  = self::list_files();
		$counts = MCS_Index::counts( $wpdb );
		$nonce  = wp_create_nonce( 'mcs_admin' );
		$opts   = function ( $default ) use ( $files ) {
			$h = '';
			foreach ( $files as $n => $sz ) {
				$h .= '<option value="' . esc_attr( $n ) . '"' . ( $n === $default ? ' selected' : '' ) . '>' . esc_html( $n . ' (' . round( $sz / 1048576, 1 ) . 'MB)' ) . '</option>';
			}
			return $h ?: '<option value="">אין קבצי jsonl ב-' . esc_html( self::import_dir() ) . '</option>';
		};
		?>
		<div class="wrap" dir="rtl">
			<h1>MCity חיפוש</h1>
			<h2>סטטוס האינדקס</h2>
			<table class="widefat" style="max-width:520px"><thead><tr><th>סוג</th><th>שורות</th><th>גלויות</th></tr></thead><tbody>
			<?php foreach ( $counts as $t => $c ) : ?>
				<tr><td><?php echo esc_html( $t ); ?></td><td><?php echo (int) $c['rows']; ?></td><td><?php echo (int) $c['visible']; ?></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $counts ) : ?><tr><td colspan="3">האינדקס ריק.</td></tr><?php endif; ?>
			</tbody></table>

			<h2>בדיקת חיפוש</h2>
			<p><input id="mcs-q" type="text" class="regular-text" placeholder="לדוגמה: עו&quot;ד בחיפה"> <button class="button" id="mcs-go">חפש</button></p>
			<pre id="mcs-res" style="background:#fff;border:1px solid #ccd0d4;padding:8px;max-width:900px;min-height:40px;white-space:pre-wrap"></pre>

			<h2>בנייה מקבצי JSONL</h2>
			<?php if ( ! self::build_allowed() ) : ?>
				<div class="notice notice-warning inline"><p>הבנייה חסומה. כדי לאפשר, להוסיף ל-<code>wp-config.php</code>: <code>define( 'MCITY_SEARCH_ALLOW_BUILD', true );</code>. הבנייה כותבת רק לטבלאות החיפוש (<code><?php echo esc_html( $wpdb->prefix ); ?>mc_search</code>, <code><?php echo esc_html( $wpdb->prefix ); ?>mc_search_experts</code>).</p></div>
			<?php endif; ?>
			<p>תיקיית ייבוא: <code><?php echo esc_html( self::import_dir() ); ?></code></p>
			<p>משתמשים: <select id="mcs-users"><?php echo $opts( 'users.jsonl' ); // phpcs:ignore ?></select>
			   כתבות: <select id="mcs-articles"><?php echo $opts( 'articles.jsonl' ); // phpcs:ignore ?></select></p>
			<p><label><input type="checkbox" id="mcs-trunc" checked> לרוקן את האינדקס לפני הבנייה</label></p>
			<p><button class="button button-primary" id="mcs-build" <?php disabled( ! self::build_allowed() ); ?>>בנה אינדקס</button></p>
			<pre id="mcs-out" style="background:#fff;border:1px solid #ccd0d4;padding:8px;max-width:900px;min-height:60px;white-space:pre-wrap"></pre>
		</div>
		<script>
		(function(){
			var $ = function(id){ return document.getElementById(id); }, nonce = <?php echo wp_json_encode( $nonce ); ?>, url = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			function post(action, data){ var b = new URLSearchParams(Object.assign({action: action, nonce: nonce}, data)); return fetch(url, {method:'POST', body:b}).then(function(r){ return r.json(); }); }
			function row(x){ return '- [' + x.type + '] ' + x.title + (x.author_name ? ' | ' + x.author_name : '') + (x.cities ? ' | ' + x.cities.replace(/^,|,$/g,'') : ''); }
			$('mcs-go').onclick = function(){
				post('mcs_search', {q: $('mcs-q').value}).then(function(r){
					if(!r.ok){ $('mcs-res').textContent = r.error || 'שגיאה'; return; }
					$('mcs-res').textContent = r.ms + ' ms' + (r.fallback ? ' (לפחות מילה אחת)' : '') + '\nמומחים:\n' + (r.groups.experts.map(row).join('\n') || '-') + '\nכתבות:\n' + (r.groups.articles.map(row).join('\n') || '-');
				});
			};
			$('mcs-build').onclick = async function(){
				var out = [], tot = {expert:0, circle:0, article:0, skipped:0}, say = function(t){ out.push(t); $('mcs-out').textContent = out.join('\n'); };
				var base = {users_file: $('mcs-users').value, articles_file: $('mcs-articles').value};
				say('משתמשים...');
				var r = await post('mcs_build', Object.assign({step:'users', truncate: $('mcs-trunc').checked ? 1 : 0}, base));
				if(!r.ok){ say('שגיאה: ' + r.error); return; }
				say('מומחים ' + r.counts.expert + ', מעגלים ' + r.counts.circle + ', דולגו ' + r.counts.skipped);
				var off = 0;
				while(true){
					r = await post('mcs_build', Object.assign({step:'articles', offset: off}, base));
					if(!r.ok){ say('שגיאה: ' + r.error); return; }
					tot.article += r.counts.article; tot.skipped += r.counts.skipped; off = r.next_offset;
					say('כתבות: ' + tot.article + ' (דולגו ' + tot.skipped + '), שורה ' + off + ', ' + r.seconds + 's');
					if(r.finished){ break; }
				}
				say('הסתיים.');
			};
		})();
		</script>
		<?php
	}
}
