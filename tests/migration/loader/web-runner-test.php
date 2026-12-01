<?php
/**
 * בדיקת מריץ הרשת (mcity-web-runner.php) מול דמה של שרת בלי WP-CLI (MC_WEB=1).
 * הרצה (משורש הפרויקט):  php tests/migration/loader/web-runner-test.php
 */
putenv( 'MC_WEB=1' );
require __DIR__ . '/wp-stubs.php';

// דמה לפונקציות של מסך הניהול ושל האפשרויות
$GLOBALS['OPT'] = array();
function add_action( $h, $cb ) { $GLOBALS['ACTIONS'][ $h ] = $cb; }
function add_option( $k, $v, $d = '', $a = 'yes' ) { if ( array_key_exists( $k, $GLOBALS['OPT'] ) ) { return false; } $GLOBALS['OPT'][ $k ] = $v; return true; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['OPT'] ) ? $GLOBALS['OPT'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['OPT'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['OPT'][ $k ] ); return true; }
function admin_url( $p = '' ) { return 'https://mcityportal.ussl.co.il/wp-admin/' . $p; }
function wp_create_nonce( $a ) { return 'nonce'; }
function current_user_can( $c ) { return ! empty( $GLOBALS['CAN'] ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( $n, $d ); }
function add_management_page() {}
if ( ! function_exists( 'esc_html' ) ) { function esc_html( $s ) { return htmlspecialchars( (string) $s ); } }
if ( ! function_exists( 'esc_attr' ) ) { function esc_attr( $s ) { return htmlspecialchars( (string) $s ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); } }

$dir = sys_get_temp_dir() . '/mcity-web-' . getmypid();
mkdir( $dir );
define( 'MCITY_IMPORT_DIR', $dir );

require __DIR__ . '/../../../src/migration/loader/mcity-web-runner.php';

$fail = 0; $n = 0;
function ok( $c, $m ) { global $fail, $n; $n++; if ( ! $c ) { $fail++; echo "FAIL: $m\n"; } }

ok( defined( 'MCITY_WEB_RUNNER' ) && ! defined( 'WP_CLI' ), 'web mode: no WP_CLI constant, runner constant set' );
ok( isset( $GLOBALS['ACTIONS']['wp_ajax_mcity_run'], $GLOBALS['ACTIONS']['admin_menu'] ), 'hooks registered' );

// קבצי קלט
$users = array(
	array( 'key' => 'expert:1', 'kind' => 'expert', 'legacy_id' => 1, 'login' => 'mc_expert_1', 'role' => 'author', 'display_name' => 'א', 'email' => 'a@x.com', 'email_status' => 'unique', 'hold' => array() ),
	array( 'key' => 'writer:1', 'kind' => 'contributor', 'legacy_id' => 1, 'login' => 'mc_writer_1', 'role' => 'contributor', 'display_name' => 'ב', 'email' => '', 'hold' => array() ),
);
$base = array( 'kind' => 'article', 'status' => 'publish', 'title' => 'כותרת', 'content' => '<p>גוף</p>', 'excerpt' => 'תקציר', 'slug' => 'כותרת',
	'post_date' => '2015-08-27 10:16:15', 'post_date_gmt' => '2015-08-27 07:16:15', 'post_modified' => '2016-01-01 10:00:00', 'post_modified_gmt' => '2016-01-01 08:00:00',
	'cities' => array( 'modiin' ), 'topics' => array( 'news' ), 'topic_primary' => 'news', 'legacy_sections' => array(), 'hold' => array(), 'flags' => array(), 'refs' => array() );
$arts = array();
for ( $i = 1; $i <= 7; $i++ ) { $arts[] = array_merge( $base, array( 'key' => "article:$i", 'legacy_id' => $i, 'author' => 'expert:1' ) ); }
$arts[2]['author'] = 'staff:mcity';
$write = function ( $name, $rows ) use ( $dir ) { file_put_contents( "$dir/$name", implode( "\n", array_map( 'json_encode', $rows ) ) . "\n" ); };
$write( 'users.jsonl', $users );
$write( 'articles.jsonl', $arts );
$H = 'mcityportal.ussl.co.il';

// קלט פסול
ok( ! MCity_Web_Runner::handle( array( 'command' => 'rm -rf' ) )['ok'], 'unknown command rejected' );
foreach ( array( '../users.jsonl', '/etc/passwd.jsonl', 'nope.jsonl', 'users.jsonl.php', "users.jsonl\0" ) as $f ) {
	$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => $f ) );
	ok( ! $r['ok'] && false !== strpos( $r['error'], 'קובץ' ), 'file rejected: ' . json_encode( $f ) );
}
ok( array( 'articles.jsonl' => filesize( "$dir/articles.jsonl" ), 'users.jsonl' => filesize( "$dir/users.jsonl" ) ) === MCity_Web_Runner::list_files(), 'only jsonl files listed' );

// כתיבה אמיתית חסומה כברירת מחדל
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl', 'commit' => '1', 'confirm' => $H ) );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'MCITY_RUNNER_ALLOW_COMMIT' ), 'commit blocked without wp-config constant' );
ok( ! in_array( 'COMMIT', $wpdb->queries, true ), 'nothing committed' );

// ניסיון: מתבטל
$wpdb->queries = array();
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl' ) );
ok( $r['ok'] && 2 === $r['report']['stats']['created'] && in_array( 'ROLLBACK', $wpdb->queries, true ) && ! in_array( 'COMMIT', $wpdb->queries, true ), 'dry-run users: created 2 and rolled back' );
ok( true === $r['finished'] && 2 === $r['next_offset'], 'dry-run users finished, next_offset 2' );
ok( ! isset( $GLOBALS['OPT'][ MCity_Web_Runner::LOCK ] ), 'lock released' );

// נעילה פעילה
$GLOBALS['OPT'][ MCity_Web_Runner::LOCK ] = time();
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl' ) );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'ריצה אחרת' ), 'concurrent run refused' );
$GLOBALS['OPT'][ MCity_Web_Runner::LOCK ] = time() - 500;
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl' ) );
ok( $r['ok'], 'stale lock (older than 2 minutes) is taken over' );

// פתיחת כתיבה אמיתית
define( 'MCITY_RUNNER_ALLOW_COMMIT', true );
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl', 'commit' => '1', 'confirm' => 'example.com' ) );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'דומיין' ), 'commit needs the site domain typed' );
$wpdb->queries = array();
$GLOBALS['S']['users'] = array(); $GLOBALS['S']['meta'] = array(); // הדמה לא מבטלת ניסיונות קודמים
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl', 'commit' => '1', 'confirm' => strtoupper( $H ) ) );
ok( $r['ok'] && in_array( 'COMMIT', $wpdb->queries, true ) && 2 === $r['report']['stats']['created'], 'commit users with typed domain' );
$r = MCity_Web_Runner::handle( array( 'command' => 'load-users', 'file' => 'users.jsonl', 'commit' => '1', 'confirm' => $H ) );
ok( $r['ok'] && 0 === $r['report']['stats']['created'] && 2 === $r['report']['stats']['updated'], 'users: second commit updates, no duplicates' );

// כתבות בקבוצות של 3: צריך 3 קבוצות (3+3+1), בלי כפילויות, והמשך נכון
$offset = 0; $calls = 0; $created = 0; $trail = array();
do {
	$r = MCity_Web_Runner::handle( array( 'command' => 'load-articles', 'file' => 'articles.jsonl', 'commit' => '1', 'confirm' => $H, 'staff_map' => 'staff:mcity=kobi', 'offset' => $offset, 'limit' => 3, 'skip_terms' => '1' ) );
	ok( $r['ok'], 'articles chunk ok: ' . $r['error'] );
	$created += $r['report']['stats']['created'];
	$trail[]  = $r['next_offset'];
	$offset   = $r['next_offset'];
	$calls++;
} while ( ! $r['finished'] && $calls < 10 );
ok( 3 === $calls && array( 3, 6, 7 ) === $trail, 'chunking: offsets ' . json_encode( $trail ) );
ok( 7 === $created && 7 === count( $GLOBALS['S']['posts'] ), 'chunking: 7 created, no duplicates' );

// הרצה חוזרת על כל הקובץ: כבר קיימות
$r = MCity_Web_Runner::handle( array( 'command' => 'load-articles', 'file' => 'articles.jsonl', 'commit' => '1', 'confirm' => $H, 'staff_map' => 'staff:mcity=kobi', 'limit' => 100, 'skip_terms' => '1' ) );
ok( 0 === $r['report']['stats']['created'] && 7 === $r['report']['stats']['exists_skipped'] && $r['finished'], 'rerun: all exist, finished' );

// ניסיון על כתבות מוגבל ל-200 גם אם ביקשו יותר
$r = MCity_Web_Runner::handle( array( 'command' => 'load-articles', 'file' => 'articles.jsonl', 'limit' => 99999, 'staff_map' => 'staff:mcity=kobi', 'skip_terms' => '1' ) );
ok( $r['ok'] && 200 === $r['report']['args']['limit'], 'dry-run limit capped at 200' );

// probe ו-t2 בלי קובץ
$r = MCity_Web_Runner::handle( array( 'command' => 'probe' ) );
ok( $r['ok'] && false !== strpos( $r['log'], 'קריאה בלבד' ), 'probe runs read-only through the web runner' );

// יומן ביקורת
$j = array_map( 'json_decode', file( "$dir/runner-log.jsonl" ) );
ok( count( $j ) >= 8 && in_array( 'load-articles', array_column( $j, 'command' ), true ) && 'probe' === $j[ count( $j ) - 1 ]->command, 'audit journal written (' . count( $j ) . ' lines)' );
ok( false === strpos( file_get_contents( "$dir/runner-log.jsonl" ), 'a@x.com' ), 'journal holds no personal data' );

// מסך ושיחת AJAX
$GLOBALS['CAN'] = false;
ob_start(); MCity_Web_Runner::page(); $html = ob_get_clean();
ok( '' === $html, 'page renders nothing for non-admin' );
$GLOBALS['CAN'] = true;
ob_start(); MCity_Web_Runner::page(); $html = ob_get_clean();
ok( false !== strpos( $html, 'mcity_run' ) && false !== strpos( $html, 'articles.jsonl' ), 'page renders for admin' );
ok( false !== strpos( $html, 'id="mc-confirm"' ), 'confirm field shown once commit is allowed' );
file_put_contents( "$dir/page.html", $html );
@mkdir( $dir . '/js' );
preg_match( '#<script>(.*)</script>#s', $html, $m );
file_put_contents( "$dir/js/page.js", $m[1] );

echo $fail ? "$fail of $n checks FAILED\n" : "OK: $n checks passed\n";
echo "JS=$dir/js/page.js\n";
exit( $fail ? 1 : 0 );
