<?php
/**
 * בדיקת עשן לקוד שכותב לוורדפרס, מול דמה של וורדפרס, WP-CLI ו-ACF בזיכרון.
 * תופסת שגיאות ריצה (משתנה לא מוגדר, שם פונקציה שגוי, לוגיקת ניסיון/כתיבה). לא תחליף ל-T2: היא לא יודעת איך ACF ווורדפרס מתנהגים באמת.
 *
 * הרצה (מתוך src/migration/loader):  php tests/loader-smoke-test.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
define( 'WPMU_PLUGIN_DIR', __DIR__ );
define( 'WP_CONTENT_DIR', dirname( __DIR__ ) );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );

// ---------- דמה של WP-CLI ----------
class WP_CLI_Fail extends Exception {}
class WP_CLI {
	public static $log = array();
	public static function log( $m ) { self::$log[] = $m; }
	public static function warning( $m ) { self::$log[] = 'WARNING ' . $m; }
	public static function success( $m ) { self::$log[] = 'SUCCESS ' . $m; }
	public static function error( $m ) { throw new WP_CLI_Fail( $m ); }
	public static function add_command( $n, $c ) { self::$log[] = "ADD $n"; }
}
class WP_Error { public $m; function __construct( $c = '', $m = '' ) { $this->m = $m; } function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }

// ---------- דמה של מסד נתונים ----------
class FakeWpdb {
	public $users = 'rca_users', $usermeta = 'rca_usermeta', $posts = 'rca_posts', $postmeta = 'rca_postmeta', $terms = 'rca_terms',
		$term_taxonomy = 'rca_term_taxonomy', $term_relationships = 'rca_term_relationships', $termmeta = 'rca_termmeta', $options = 'rca_options';
	public $queries = array();
	public $engine = 'InnoDB';
	function query( $q ) { $this->queries[] = $q; return 1; }
	function prepare( $sql, ...$a ) { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $a ); }
	function get_var( $q ) {
		if ( preg_match( '/SELECT post_modified FROM .* WHERE ID = (\d+)/', $q, $m ) ) { return $GLOBALS['S']['posts'][ (int) $m[1] ]['post_modified'] ?? null; }
		return 0;
	}
	function get_row( $q, $t = 'OBJECT' ) {
		if ( preg_match( '/WHERE ID = (\d+)/', $q, $m ) ) { return $GLOBALS['S']['posts'][ (int) $m[1] ] ?? null; }
		return null;
	}
	function update( $table, $data, $where ) {
		if ( $table === $this->posts && isset( $where['ID'] ) ) { $GLOBALS['S']['posts'][ (int) $where['ID'] ] = array_merge( $GLOBALS['S']['posts'][ (int) $where['ID'] ], $data ); return 1; }
		return 0;
	}
	function get_results( $q, $t = 'OBJECT' ) {
		if ( false !== strpos( $q, "meta_key = '_mc_legacy_key'" ) ) {
			$rows = array();
			if ( false !== strpos( $q, 'usermeta' ) ) {
				foreach ( $GLOBALS['S']['meta'] as $id => $m ) { if ( isset( $m['_mc_legacy_key'] ) ) { $rows[] = array( 'id' => $id, 'k' => $m['_mc_legacy_key'] ); } }
			} else {
				foreach ( $GLOBALS['S']['pmeta'] as $id => $m ) { if ( isset( $m['_mc_legacy_key'] ) ) { $rows[] = array( 'id' => $id, 'k' => $m['_mc_legacy_key'] ); } }
			}
			return $rows;
		}
		if ( false !== strpos( $q, 'information_schema' ) ) {
			return array_map( function ( $t ) { return array( 't' => $t, 'e' => $this->engine, 'approx_rows' => 1 ); }, array( 'rca_users', 'rca_usermeta', 'rca_posts' ) );
		}
		return array();
	}
}
$wpdb = new FakeWpdb();

// ---------- דמה של וורדפרס ----------
$GLOBALS['S'] = array( 'users' => array(), 'meta' => array(), 'next' => 100, 'filters' => array(), 'terms_rel' => array(), 'posts' => array(), 'pmeta' => array(), 'kses' => true, 'next_post' => 5000, 'last_forward' => array( array(), array() ) );
function home_url() { return 'https://mcityportal.ussl.co.il'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function esc_sql( $s ) { return addslashes( $s ); }
function add_filter( $tag, $cb, $p = 10 ) { $GLOBALS['S']['filters'][ $tag ][] = $cb; }
function apply_filters_ref( $tag, $v ) { foreach ( $GLOBALS['S']['filters'][ $tag ] ?? array() as $cb ) { $r = $cb( $v ); if ( null !== $r ) { return $r; } } return null; }
function __return_false() { return false; }
function wp_mail( $to, $s, $m ) { $r = apply_filters_ref( 'pre_wp_mail', null ); return null !== $r ? $r : false; }
function wp_cache_flush() { $GLOBALS['S']['flushed'] = true; }
function wp_defer_term_counting( $b ) {}
function wp_generate_password( $n = 12, $s = true, $e = false ) { return str_repeat( 'x', $n ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f | JSON_UNESCAPED_UNICODE ); }
function maybe_unserialize( $v ) { return $v; }
function get_term_by( $f, $slug, $tax ) { return in_array( $slug, array( 'modiin', 'ashdod', 'north', 'beer-sheva' ), true ) ? (object) array( 'term_id' => crc32( $slug ) % 100 + 1 ) : false; }
function get_users( $a ) { foreach ( $GLOBALS['S']['meta'] as $id => $m ) { if ( ( $m[ $a['meta_key'] ] ?? null ) === $a['meta_value'] ) { return array( $id ); } } return array(); }
function wp_insert_user( $d ) {
	$S = &$GLOBALS['S'];
	if ( isset( $d['ID'] ) ) { $id = $d['ID']; $S['users'][ $id ] = array_merge( $S['users'][ $id ], $d ); return $id; }
	if ( empty( $d['user_login'] ) ) { return new WP_Error( 'x', 'empty login' ); }
	foreach ( $S['users'] as $u ) { if ( $u['user_login'] === $d['user_login'] ) { return new WP_Error( 'x', 'login exists' ); } }
	$id = $S['next']++;
	$S['users'][ $id ] = $d;
	$S['meta'][ $id ]  = array();
	return $id;
}
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function update_user_meta( $id, $k, $v ) { $GLOBALS['S']['meta'][ $id ][ $k ] = wp_unslash( $v ); }
function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['S']['meta'][ $id ][ $k ] ?? ''; }
function get_userdata( $id ) { $u = $GLOBALS['S']['users'][ $id ]; return (object) array_merge( array( 'user_nicename' => 'x' ), $u ); }
function update_field( $key, $value, $post ) {
	$names = array_flip( MCL_FIELD_KEYS );
	$name  = $names[ $key ] ?? null;
	if ( 'author_category' === $name ) { $name = '_author_category'; }
	$id = (int) str_replace( 'user_', '', $post );
	if ( 'mcity_cities' === $name ) { $value = array_map( 'intval', $value ); } // מדמה את הסיכון: ACF ממיר למספרים
	$GLOBALS['S']['meta'][ $id ][ $name ] = $value;
	return true;
}
function get_field( $key, $post ) { $names = array_flip( MCL_FIELD_KEYS ); return get_user_meta( (int) str_replace( 'user_', '', $post ), $names[ $key ] ?? '' ); }
function acf_get_field( $k ) { return in_array( $k, MCL_FIELD_KEYS, true ) ? array( 'key' => $k, 'name' => array_flip( MCL_FIELD_KEYS )[ $k ], 'type' => 'text' ) : false; }
function acf_get_fields( $g ) { $o = array(); for ( $i = 0; $i < 14; $i++ ) { $o[] = array( 'key' => 'f' . $i, 'required' => 1 ); } return $o; }
function acf_validate_value( $v, $f, $i ) { return '' !== $v; }
function acf_reset_validation_errors() {}
function acf_get_validation_errors() { return array(); }
function get_terms( $a ) { return 'ids' === ( $a['fields'] ?? '' ) ? array( 11, 12 ) : array( (object) array( 'term_id' => 11, 'slug' => 's11', 'name' => 'n11', 'parent' => 0 ), (object) array( 'term_id' => 12, 'slug' => 's12', 'name' => 'n12', 'parent' => 11 ) ); }
function wp_get_object_terms( $id, $tax, $a = array() ) { return array( 11, 12 ); }
function wp_set_object_terms( $id, $t, $tax ) { return $t; }
function get_objects_in_term( $t, $tax ) { return array(); }
function get_post( $id ) { return null; }
function wp_insert_post( $a, $err = false ) {
	$S = &$GLOBALS['S'];
	$a = wp_unslash( $a ); // כמו וורדפרס: מצפה לנתונים עם לוכסנים ומסיר אותם
	if ( isset( $a['ID'] ) ) { $id = $a['ID']; } else { $id = $S['next_post']++; $S['posts'][ $id ] = array( 'ID' => $id ); $S['pmeta'][ $id ] = array(); }
	if ( ! $S['kses'] && false ) { }
	if ( $S['kses'] && isset( $a['post_content'] ) ) { $a['post_content'] = preg_replace( '#<iframe.*?</iframe>#s', '', $a['post_content'] ); $a['post_content'] = str_replace( ' style="text-align: justify;"', '', $a['post_content'] ); }
	if ( isset( $a['post_name'] ) ) { $a['post_name'] = rawurlencode( $a['post_name'] ); }
	$a['post_modified'] = '2026-12-01 12:00:00'; // וורדפרס מתעלם מ-post_modified שנשלח
	$S['posts'][ $id ] = array_merge( $S['posts'][ $id ], $a );
	return $id;
}
function get_post_field( $f, $id, $ctx = 'display' ) { return $GLOBALS['S']['posts'][ $id ][ $f ] ?? ''; }
function clean_post_cache( $id ) {}
function update_post_meta( $id, $k, $v ) { $GLOBALS['S']['pmeta'][ $id ][ $k ] = wp_unslash( $v ); }
function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['S']['pmeta'][ $id ][ $k ] ?? ''; }
function kses_remove_filters() { $GLOBALS['S']['kses'] = false; }
function kses_init() { $GLOBALS['S']['kses'] = true; }
function wp_defer_comment_counting( $b ) {}
function get_current_user_id() { return 0; }
function get_term( $id ) { $m = array( 10 => 'category', 20 => 'cat-2' ); return isset( $m[ $id ] ) ? (object) array( 'term_id' => $id, 'taxonomy' => $m[ $id ] ) : null; }
function get_user_by( $f, $v ) { return ( 'login' === $f && 'kobi' === $v ) || ( 'id' === $f && 7 === (int) $v ) ? (object) array( 'ID' => 7 ) : false; }
function mct_forward( $cities, $topics ) { $GLOBALS['S']['last_forward'] = array( $cities, $topics ); return array( 'category' => array( 10 ), 'cat-2' => array( 20 ) ); }
function mct_reverse( $id ) { return array( 'cities' => $GLOBALS['S']['last_forward'][0], 'topics' => $GLOBALS['S']['last_forward'][1] ); }
function wp_roles() { return (object) array( 'roles' => array( 'author' => array(), 'contributor' => array(), 'editor' => array() ) ); }
function wp_count_terms( $a ) { return 5; }
function taxonomy_exists( $t ) { return true; }
function count_users() { return array( 'avail_roles' => array( 'author' => 3 ) ); }
function wp_using_ext_object_cache() { return false; }

require __DIR__ . '/../mcity-loader.php';

$fail = 0; $n = 0;
function ok( $c, $m ) { global $fail, $n; $n++; if ( ! $c ) { $fail++; echo "FAIL: $m\n"; } }
function fails( $fn ) { try { $fn(); return false; } catch ( WP_CLI_Fail $e ) { return $e->getMessage(); } }

// קובץ קלט קטן: מומחה, כותב, מעגל, hold
$tmp = tempnam( sys_get_temp_dir(), 'mcl' );
$recs = array(
	array( 'key' => 'expert:1', 'kind' => 'expert', 'legacy_id' => 1, 'login' => 'mc_expert_1', 'role' => 'author', 'display_name' => 'א', 'email' => 'a@x.com', 'email_status' => 'unique', 'phone' => '0501234567', 'mc_active' => '1', 'cities' => array( 'modiin', 'nowhere' ), 'hold' => array(), 'flags' => array() ),
	array( 'key' => 'writer:1', 'kind' => 'contributor', 'legacy_id' => 1, 'login' => 'mc_writer_1', 'role' => 'contributor', 'display_name' => 'ב', 'email' => '', 'hold' => array() ),
	array( 'key' => 'expert:2', 'kind' => 'circle', 'login' => 'mc_expert_2', 'role' => 'author', 'display_name' => 'מעגל', 'hold' => array() ),
	array( 'key' => 'expert:3', 'kind' => 'expert', 'login' => 'mc_expert_3', 'role' => 'author', 'display_name' => 'ג', 'hold' => array( 'not_an_expert' ) ),
);
file_put_contents( $tmp, implode( "\n", array_map( 'json_encode', $recs ) ) . "\n" );
$cli = new MCity_Command();

// מארח שגוי או חסר
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp ) ); } ), 'missing --allow-host stops' );
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'example.com' ) ); } ), 'wrong host stops' );

// ריצת ניסיון: ROLLBACK, והדוח נכון
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il' ) );
$q = $wpdb->queries;
ok( in_array( 'START TRANSACTION', $q, true ) && in_array( 'ROLLBACK', $q, true ) && ! in_array( 'COMMIT', $q, true ), 'dry-run rolls back' );
$report = json_decode( implode( "\n", array_filter( WP_CLI::$log, function ( $l ) { return '{' === ( $l[0] ?? '' ); } ) ), true );
ok( 2 === $report['stats']['created'] && 0 === $report['stats']['errors'], 'created 2 (expert + contributor)' );
ok( 1 === ( $report['skipped']['circle_pending_X20'] ?? 0 ) && 1 === ( $report['skipped']['hold:not_an_expert'] ?? 0 ), 'skips counted' );
ok( array( 'nowhere' => true ) === $report['city_slugs_missing'], 'missing city slug reported' );
ok( true === ( $GLOBALS['S']['flushed'] ?? false ), 'cache flushed after end' );

// מחרוזות בערים אחרי שה-ACF המיר למספרים
$eid = array_search( 'expert:1', array_column( $GLOBALS['S']['meta'], '_mc_legacy_key' ) );
$ids = array_keys( $GLOBALS['S']['meta'] );
$expert_id = null;
foreach ( $GLOBALS['S']['meta'] as $id => $m ) { if ( ( $m['_mc_legacy_key'] ?? '' ) === 'expert:1' ) { $expert_id = $id; } }
ok( null !== $expert_id && mcl_is_string_id_array( $GLOBALS['S']['meta'][ $expert_id ]['mcity_cities'] ), 'cities forced to strings when ACF casts to int' );
ok( '0501234567' === $GLOBALS['S']['meta'][ $expert_id ]['phone'], 'phone string preserved' );

// כתיבה אמיתית ואז הרצה חוזרת: אידמפוטנטי
$wpdb->queries = array();
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il', 'commit' => true ) );
ok( in_array( 'COMMIT', $wpdb->queries, true ), '--commit commits' );
$cnt = count( $GLOBALS['S']['users'] );
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il', 'commit' => true ) );
ok( count( $GLOBALS['S']['users'] ) === $cnt, 'second run creates no duplicates' );

// לא InnoDB: ניסיון מסרב
$wpdb->engine = 'MyISAM';
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il' ) ); } ), 'dry-run refuses MyISAM' );
$wpdb->engine = 'InnoDB';

// probe: קורא ולא כותב
$wpdb->queries = array();
$cli->probe( array(), array( 'allow-host' => 'mcityportal.ussl.co.il' ) );
ok( ! array_filter( $wpdb->queries, function ( $x ) { return preg_match( '/^(INSERT|UPDATE|DELETE|START|COMMIT|ROLLBACK)/i', $x ); } ), 'probe issues no write or transaction queries' );

// T2 על הדמה: חייב לרוץ עד הסוף ולבטל תמיד
$wpdb->queries = array();
try { $cli->t2( array(), array( 'allow-host' => 'mcityportal.ussl.co.il' ) ); } catch ( WP_CLI_Fail $e ) { echo 'T2 stopped: ' . $e->getMessage() . "\n"; }
ok( in_array( 'ROLLBACK', $wpdb->queries, true ) && ! in_array( 'COMMIT', $wpdb->queries, true ), 'T2 always rolls back and never commits' );
$t2log = implode( "\n", WP_CLI::$log );
if ( getenv( 'SHOW_T2' ) ) { echo $t2log, "\n"; }
ok( false !== strpos( $t2log, 'T2-1 users without email' ) && false !== strpos( $t2log, 'T2-8 mail blocked' ), 'T2 reached its last tests' );


// ======================== טוען כתבות ========================
$base = array( 'kind' => 'article', 'status' => 'publish', 'title' => 'כותרת', 'content' => '<p>גוף \"ציטוט\" a\\b</p>', 'excerpt' => 'תקציר', 'slug' => 'כותרת',
	'post_date' => '2015-08-27 10:16:15', 'post_date_gmt' => '2015-08-27 07:16:15', 'post_modified' => '2016-01-01 10:00:00', 'post_modified_gmt' => '2016-01-01 08:00:00',
	'cities' => array( 'modiin' ), 'topics' => array( 'news' ), 'topic_primary' => 'news', 'legacy_sections' => array( array( 'id' => 14, 'kind' => 'news', 'name' => 'חדשות' ) ),
	'hold' => array(), 'flags' => array(), 'refs' => array() );
$arts = array(
	array_merge( $base, array( 'key' => 'article:1', 'legacy_id' => 1, 'author' => 'expert:1' ) ),
	array_merge( $base, array( 'key' => 'article:2', 'legacy_id' => 2, 'author' => 'writer:1', 'status' => 'draft' ) ),
	array_merge( $base, array( 'key' => 'article:3', 'legacy_id' => 3, 'author' => 'staff:mcity' ) ),
	array_merge( $base, array( 'key' => 'article:4', 'legacy_id' => 4, 'author' => 'staff:marketing' ) ),
	array_merge( $base, array( 'key' => 'article:5', 'legacy_id' => 5, 'author' => 'expert:1', 'hold' => array( 'section_excluded' ) ) ),
	array_merge( $base, array( 'key' => 'article:6', 'legacy_id' => 6, 'author' => 'expert:99' ) ),
	array_merge( $base, array( 'key' => 'article:7', 'legacy_id' => 7, 'author' => 'expert:1', 'status' => 'pending' ) ),
);
$atmp = tempnam( sys_get_temp_dir(), 'mca' );
file_put_contents( $atmp, implode( "\n", array_map( 'json_encode', $arts ) ) . "\n" );
$H = 'mcityportal.ussl.co.il';
$last_report = function () { $l = array_values( array_filter( WP_CLI::$log, function ( $x ) { return '{' === ( $x[0] ?? '' ); } ) ); return json_decode( end( $l ), true ); };
$reset_posts = function () { $GLOBALS['S']['posts'] = array(); $GLOBALS['S']['pmeta'] = array(); $GLOBALS['S']['next_post'] = 5000; };
$reset_posts();

ok( false !== fails( function () use ( $cli, $atmp ) { $cli->load_articles( array(), array( 'file' => $atmp ) ); } ), 'articles: missing --allow-host stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'oops' ) ); } ), 'articles: bad --staff-map stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=nobody' ) ); } ), 'articles: unknown staff user stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'since' => 'yesterday' ) ); } ), 'articles: bad --since stops' );

$wpdb->queries = array();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi' ) );
$r = $last_report();
ok( in_array( 'ROLLBACK', $wpdb->queries, true ) && ! in_array( 'COMMIT', $wpdb->queries, true ), 'articles dry-run rolls back' );
ok( 7 === $r['stats']['seen'] && 3 === $r['stats']['created'] && 0 === $r['stats']['errors'], 'articles: 3 created (expert, writer, mapped staff)' );
ok( 1 === ( $r['skipped']['staff_author_unmapped:staff:marketing'] ?? 0 ) && 1 === ( $r['skipped']['author_user_missing'] ?? 0 ) && 1 === ( $r['skipped']['hold:section_excluded'] ?? 0 ) && 1 === ( $r['skipped']['bad_status:pending'] ?? 0 ), 'articles: skips (unmapped staff, missing author, hold, pending)' );
ok( 3 === $r['terms']['forward_written'] && 3 === $r['terms']['reverse_ok'] && 0 === $r['terms']['reverse_mismatch'], 'articles: terms through mct_forward and round trip ok' );
ok( false === $GLOBALS['S']['kses'], 'articles: kses filters removed' );
ok( defined( 'WP_IMPORTING' ), 'articles: WP_IMPORTING defined' );
ok( array( 'article:6 ← expert:99' ) === $r['author_missing_examples'], 'articles: missing author example listed' );

// תוכן ומטא אחרי הלוך-חזור של לוכסנים, תאריכים, ושהמשתמש של הצוות הוא המשתמש הממופה
$pid1 = array_search( 'article:1', array_column( $GLOBALS['S']['pmeta'], '_mc_legacy_key' ) );
$ids  = array_keys( $GLOBALS['S']['pmeta'] );
$byk  = array(); foreach ( $GLOBALS['S']['pmeta'] as $id => $m ) { $byk[ $m['_mc_legacy_key'] ] = $id; }
ok( $base['content'] === $GLOBALS['S']['posts'][ $byk['article:1'] ]['post_content'], 'articles: content with backslashes survives wp_slash round trip' );
ok( mcl_json( $base['legacy_sections'] ) === $GLOBALS['S']['pmeta'][ $byk['article:1'] ]['_mc_legacy_sections'], 'articles: json meta survives round trip' );
ok( 'תקציר' === $GLOBALS['S']['pmeta'][ $byk['article:1'] ]['_yoast_wpseo_metadesc'], 'articles: yoast description written' );
ok( '2016-01-01 10:00:00' === $GLOBALS['S']['posts'][ $byk['article:1'] ]['post_modified'], 'articles: post_modified rewritten after insert' );
ok( 7 === $GLOBALS['S']['posts'][ $byk['article:3'] ]['post_author'], 'articles: staff:mcity written under the mapped user' );
ok( 'draft' === $GLOBALS['S']['posts'][ $byk['article:2'] ]['post_status'] && ! in_array( 'pending', array_column( $GLOBALS['S']['posts'], 'post_status' ), true ), 'articles: no pending posts' );
ok( 'ping_status' && 'closed' === $GLOBALS['S']['posts'][ $byk['article:1'] ]['ping_status'], 'articles: pingbacks closed' );
ok( array( array( 'modiin' ), array( 'news' ) ) === $GLOBALS['S']['last_forward'], 'articles: mct_forward called with slug lists' );

// כתיבה אמיתית אחרי "ביטול" (הדמה לא מבטלת, לכן מאפסים), הרצה חוזרת, ו---update
$reset_posts();
$wpdb->queries = array();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true, 'batch' => 2 ) );
ok( in_array( 'COMMIT', $wpdb->queries, true ), 'articles: --commit commits' );
ok( 2 <= count( array_filter( $wpdb->queries, function ( $q ) { return 'COMMIT' === $q; } ) ), 'articles: commits in batches' );
$cnt = count( $GLOBALS['S']['posts'] );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true ) );
$r = $last_report();
ok( $cnt === count( $GLOBALS['S']['posts'] ) && 3 === $r['stats']['exists_skipped'] && 0 === $r['stats']['created'], 'articles: second run creates nothing (idempotent, existing skipped)' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true, 'update' => true ) );
$r = $last_report();
ok( $cnt === count( $GLOBALS['S']['posts'] ) && 3 === $r['stats']['updated'], 'articles: --update refreshes existing without duplicates' );

// --since, --offset, --limit
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'since' => '2017-01-01' ) );
ok( 0 === $last_report()['stats']['seen'], 'articles: --since filters old records' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'since' => '2016-01-01' ) );
ok( 7 === $last_report()['stats']['seen'], 'articles: --since keeps records modified on that date' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'offset' => 5, 'limit' => 1 ) );
ok( 1 === $last_report()['stats']['seen'], 'articles: --offset and --limit' );
$reset_posts();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true ) );
ok( 0 === $last_report()['terms']['forward_written'], 'articles: --skip-terms writes no categories' );

// קטגוריות שנכתבות בצורה לא מוכרת: לא כותבים, ומדווחים
$wpdb->queries = array();
$wpdb->engine = 'MyISAM';
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H ) ); } ), 'articles: dry-run refuses MyISAM' );
$wpdb->engine = 'InnoDB';
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'limit' => 9999 ) ); } ), 'articles: dry-run limit above 5000 refused' );

echo $fail ? "$fail of $n checks FAILED\n" : "OK: $n checks passed\n";
exit( $fail ? 1 : 0 );
