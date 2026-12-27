<?php
/** דמה משותפת של וורדפרס, ACF ו-WP-CLI לבדיקות הטוען. עם MC_WEB=1 אין WP-CLI (מדמה שרת בלי SSH). */

define( 'ABSPATH', __DIR__ . '/' );
if ( ! getenv( 'MC_WEB' ) ) {
	define( 'WP_CLI', true );
}
define( 'WPMU_PLUGIN_DIR', __DIR__ );
define( 'WP_CONTENT_DIR', dirname( __DIR__, 3 ) . '/src/migration' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );

// ---------- דמה של WP-CLI ----------
class WP_CLI_Fail extends Exception {}
if ( ! getenv( 'MC_WEB' ) ) {
class WP_CLI {
	public static $log = array();
	public static function log( $m ) { self::$log[] = $m; }
	public static function warning( $m ) { self::$log[] = 'WARNING ' . $m; }
	public static function success( $m ) { self::$log[] = 'SUCCESS ' . $m; }
	public static function error( $m ) { throw new WP_CLI_Fail( $m ); }
	public static function add_command( $n, $c ) { self::$log[] = "ADD $n"; }
}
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
	$d = wp_unslash( $d ); // כמו וורדפרס: מצפה לנתונים עם לוכסנים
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
function metadata_exists( $t, $id, $k ) { return isset( $GLOBALS['S']['meta'][ $id ] ) && array_key_exists( $k, $GLOBALS['S']['meta'][ $id ] ); }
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
	if ( isset( $a['post_content'] ) ) { $a['post_content'] = str_replace( 'MUTATE_ME', 'mutated', $a['post_content'] ); } // מדמה מסנן של תוסף ששינה את הגוף
	if ( isset( $a['post_name'] ) ) { $a['post_name'] = rawurlencode( mb_substr( $a['post_name'], 0, 33 ) ); } // מדמה את חיתוך 200 הבתים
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
function mct_cities() { return array( 'modiin', 'ashdod' ); }
function mct_topics() { return array( 'news' => 1, 'consumption' => 1, 'living-better' => 1, 'body-soul' => 1, 'parents-children' => 1, 'relationships' => 1, 'leisure' => 1, 'culture' => 1, 'events' => 1 ); }
function mct_reverse( $id ) { return array( 'cities' => $GLOBALS['S']['last_forward'][0], 'topics' => $GLOBALS['S']['last_forward'][1] ); }
function wp_roles() { return (object) array( 'roles' => array( 'author' => array(), 'contributor' => array(), 'editor' => array() ) ); }
function wp_count_terms( $a ) { return 5; }
function taxonomy_exists( $t ) { return true; }
function count_users() { return array( 'avail_roles' => array( 'author' => 3 ) ); }
function wp_using_ext_object_cache() { return false; }

