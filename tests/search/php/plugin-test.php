<?php
/**
 * בדיקת עטיפת התוסף (REST, מסך הניהול, בנייה מקבצים) עם סטאבים של וורדפרס ומסד MariaDB אמיתי.
 * MC_TEST_DB_SOCKET=... MC_TEST_DB_NAME=... php tests/search/php/plugin-test.php   (בלי מסד: מדלגת)
 */
if ( ! getenv( 'MC_TEST_DB_SOCKET' ) && ! getenv( 'MC_TEST_DB_HOST' ) ) {
	echo "SKIP: אין חיבור למסד\n";
	exit( 0 );
}
define( 'ABSPATH', sys_get_temp_dir() . '/mcs-abspath/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/mcs-abspath/wp-content' );
$GLOBALS['mcs_actions'] = array(); $GLOBALS['mcs_routes'] = array(); $GLOBALS['mcs_tr'] = array();
function add_action( $h, $cb ) { $GLOBALS['mcs_actions'][ $h ][] = $cb; }
function register_activation_hook( $f, $cb ) { $GLOBALS['mcs_activation'] = $cb; }
function is_admin() { return false; }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['mcs_routes'][ $ns . $route ] = $args; }
function get_transient( $k ) { return $GLOBALS['mcs_tr'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['mcs_tr'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['mcs_tr'][ $k ] ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( $s ) ); }
function wp_json_encode( $v ) { return json_encode( $v, JSON_UNESCAPED_UNICODE ); }
function apply_filters( $tag, $value ) { return $value; }
function current_user_can( $c ) { return true; }
function check_ajax_referer( $a, $b ) { return true; }
function wp_unslash( $v ) { return $v; }
class MCS_Json_Exit extends Exception { public $payload; public $status; }
function wp_send_json( $p, $status = 200 ) { $e = new MCS_Json_Exit(); $e->payload = $p; $e->status = $status; throw $e; }
class WP_REST_Response { public $data; public $status; function __construct( $d, $s = 200 ) { $this->data = $d; $this->status = $s; } }
class WP_REST_Request { private $p; function __construct( $p ) { $this->p = $p; } function get_param( $k ) { return $this->p[ $k ] ?? null; } }

require __DIR__ . '/mysqli-db.php';
$wpdb = new MCS_Test_Db();
$wpdb->prefix = 'mcp_';
$pass = 0; $fail = 0;
function check( $n, $c, $d = '' ) { global $pass, $fail; if ( $c ) { $pass++; } else { $fail++; echo "FAIL: $n $d\n"; } }

// קבצי ייבוא מדומים בתיקייה זמנית
$dir = sys_get_temp_dir() . '/mcs-import-' . getmypid();
mkdir( $dir );
$users = array(
	array( 'key' => 'expert:1', 'kind' => 'expert', 'display_name' => 'דנה כהן', 'profession' => 'עורכת דין', 'mc_active' => '1', 'mc_subscription_end' => '20991231', 'cities' => array( 'haifa' ), 'author_categories' => array( array( 'field' => 'משפט', 'subfield' => 'דיני משפחה' ) ), 'short_description' => '<p>גירושין וירושות</p>', 'bio' => null, 'nicename' => 'x', 'hold' => array() ),
	array( 'key' => 'expert:2', 'kind' => 'expert', 'display_name' => 'לא פעיל', 'profession' => 'עורך דין', 'mc_active' => '0', 'cities' => array(), 'hold' => array() ),
	array( 'key' => 'expert:3', 'kind' => 'expert', 'display_name' => 'מוחזק', 'profession' => 'עורך דין', 'mc_active' => '1', 'cities' => array(), 'hold' => array( 'x' ) ),
	array( 'key' => 'circle:1', 'kind' => 'circle', 'display_name' => 'מעגל עורכי דין', 'cities' => array(), 'hold' => array() ),
	array( 'key' => 'staff:mcity', 'kind' => 'staff', 'display_name' => 'צוות', 'hold' => array() ),
);
$arts = array(
	array( 'key' => 'article:1', 'status' => 'publish', 'title' => 'כתבה על חיפה', 'content' => '<p>טקסט <b>על</b> הנמל</p>[gallery ids="1"]', 'excerpt' => null, 'author' => 'expert:1', 'cities' => array( 'haifa' ), 'topics' => array( 'news' ), 'legacy_sections' => array( array( 'name' => 'חדשות' ) ), 'post_date' => '2025-01-01 10:00:00', 'slug' => 's1', 'hold' => array() ),
	array( 'key' => 'article:2', 'status' => 'draft', 'title' => 'טיוטה על חיפה', 'content' => 'x', 'hold' => array() ),
	array( 'key' => 'article:3', 'status' => 'publish', 'title' => 'מוחזקת על חיפה', 'content' => 'x', 'hold' => array( 'x' ) ),
	array( 'key' => 'article:4', 'status' => 'publish', 'title' => 'כתבה שנייה', 'content' => 'משהו אחר לגמרי', 'author' => 'expert:1', 'cities' => array(), 'hold' => array() ),
);
file_put_contents( "$dir/users.jsonl", implode( "\n", array_map( 'wp_json_encode', $users ) ) . "\n" );
file_put_contents( "$dir/articles.jsonl", implode( "\n", array_map( 'wp_json_encode', $arts ) ) . "\n\n" );
define( 'MCITY_IMPORT_DIR', $dir );

require __DIR__ . '/../../../src/search/plugin/mcity-search/mcity-search.php';
MCS_Schema::drop( $wpdb ); // ריצה קודמת שנקטעה עלולה להשאיר טבלאות
check( 'rest route registered on rest_api_init', isset( $GLOBALS['mcs_actions']['rest_api_init'] ) );
MCS_Rest::register();
check( 'route exists', isset( $GLOBALS['mcs_routes']['mcity/v1/search'] ) && '__return_true' === $GLOBALS['mcs_routes']['mcity/v1/search']['permission_callback'] );
( $GLOBALS['mcs_activation'] )();
check( 'activation creates both tables', null !== $wpdb->get_var( 'SELECT COUNT(*) FROM `mcp_mc_search`' ) && null !== $wpdb->get_var( 'SELECT COUNT(*) FROM `mcp_mc_search_experts`' ) );

// בנייה חסומה כברירת מחדל
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'users', 'users_file' => 'users.jsonl' ) );
check( 'build blocked without MCITY_SEARCH_ALLOW_BUILD', false === $r['ok'] && false !== strpos( $r['error'], 'MCITY_SEARCH_ALLOW_BUILD' ) );
check( 'nothing written while blocked', 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `mcp_mc_search_experts`' ) );
define( 'MCITY_SEARCH_ALLOW_BUILD', true );

// קבצים רק מהרשימה
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'users', 'users_file' => '../../etc/passwd' ) );
check( 'path traversal rejected', false === $r['ok'] );
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'users', 'users_file' => 'nope.jsonl' ) );
check( 'unknown file rejected', false === $r['ok'] );
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'x', 'users_file' => 'users.jsonl' ) );
check( 'unknown step rejected', false === $r['ok'] );

$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'users', 'users_file' => 'users.jsonl', 'truncate' => 1 ) );
check( 'users step', $r['ok'] && 2 === $r['counts']['expert'] && 1 === $r['counts']['circle'] && $r['counts']['skipped'] >= 2, json_encode( $r ) );
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'articles', 'users_file' => 'users.jsonl', 'articles_file' => 'articles.jsonl', 'offset' => 0 ) );
check( 'articles step: 2 indexed, draft and held skipped', $r['ok'] && 2 === $r['counts']['article'] && 2 === $r['counts']['skipped'] && $r['finished'], json_encode( $r ) );
$r2 = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'articles', 'users_file' => 'users.jsonl', 'articles_file' => 'articles.jsonl', 'offset' => 3 ) );
check( 'offset resumes after given line', 1 === $r2['counts']['article'], json_encode( $r2 ) );
$r = MCS_Admin::build_chunk( $wpdb, array( 'step' => 'articles', 'users_file' => 'users.jsonl', 'articles_file' => 'articles.jsonl', 'offset' => 0 ) );
check( 'rebuild is idempotent (still 2 articles)', 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `mcp_mc_search` WHERE type='article'" ) );
check( 'status counts', 2 === ( MCS_Index::counts( $wpdb )['article']['rows'] ?? 0 ) );

// REST
function call( $params ) { return MCS_Rest::handle( new WP_REST_Request( $params ) ); }
$res = call( array( 'q' => 'עו"ד בחיפה' ) );
check( 'REST 200', 200 === $res->status );
$ex = array_column( $res->data['groups']['experts'], 'key' ); $ar = array_column( $res->data['groups']['articles'], 'key' );
check( 'REST: expert found by profession+city, inactive/held not', in_array( 'expert:1', $ex ) && ! in_array( 'expert:2', $ex ) && ! in_array( 'expert:3', $ex ), json_encode( $ex ) );
check( 'REST: article found, draft/held not', in_array( 'article:1', $ar ) && ! in_array( 'article:2', $ar ) && ! in_array( 'article:3', $ar ), json_encode( $ar ) );
$item = $res->data['groups']['experts'][0];
check( 'REST item shape has no private fields', array( 'type', 'id', 'key', 'title', 'author', 'snippet', 'cities', 'date', 'url' ) === array_keys( $item ), json_encode( array_keys( $item ) ) );
check( 'REST: content text without tags and shortcode', false === strpos( json_encode( $res->data ), '[gallery' ) );
$res = call( array( 'q' => '   ' ) );
check( 'REST empty query', 200 === $res->status && ! $res->data['groups']['experts'] && ! $res->data['groups']['articles'] );
$res = call( array( 'q' => "' OR 1=1 --", 'type' => "x'", 'city' => "a'b", 'limit' => '99999', 'offset' => '-5' ) );
check( 'REST hostile params: 200 and no SQL error', 200 === $res->status && '' === $wpdb->last_error );
$res = call( array( 'q' => str_repeat( 'א', 5000 ) ) );
check( 'REST long query truncated to 200', 200 === $res->status && mb_strlen( $res->data['query'], 'UTF-8' ) <= 200 );
$p = MCS_Rest::clean_args( 'x', 'article', 'Haifa;DROP', 1000, 9999 );
check( 'clean_args', 50 === $p['args']['limit'] && 500 === $p['args']['offset'] && 'haifadrop' === $p['args']['city'] && 'article' === $p['args']['type'] );
// מטמון וקצב
$k = 'mcs_c_' . md5( wp_json_encode( MCS_Rest::clean_args( 'עורכת', '', '', 10, 0 ) ) );
call( array( 'q' => 'עורכת', 'limit' => 10, 'offset' => 0 ) );
check( 'result cached', is_array( get_transient( $k ) ) );
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
set_transient( 'mcs_rl_' . md5( '203.0.113.9' ), MCS_Rest::RATE_LIMIT );
$res = call( array( 'q' => 'חיפה' ) );
check( 'rate limit returns 429', 429 === $res->status );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
check( 'other IP unaffected', 200 === call( array( 'q' => 'חיפה' ) )->status );

// חיפוש במסך הניהול
try { $_POST = array( 'q' => 'חיפה', 'type' => '', 'city' => '' ); MCS_Admin::ajax_search(); } catch ( MCS_Json_Exit $e ) { check( 'admin search ajax', $e->payload['ok'] && isset( $e->payload['ms'] ) && ! $e->payload['results'] ); }
try { $_POST = array( 'step' => 'users', 'users_file' => 'users.jsonl' ); MCS_Admin::ajax_build(); } catch ( MCS_Json_Exit $e ) { check( 'admin build ajax', $e->payload['ok'] ); }
check( 'lock released after build', false === get_transient( 'mcs_build_lock' ) );

MCS_Schema::drop( $wpdb );
array_map( 'unlink', glob( "$dir/*" ) ); rmdir( $dir );
echo "pass: $pass  fail: $fail\n";
exit( $fail ? 1 : 0 );
