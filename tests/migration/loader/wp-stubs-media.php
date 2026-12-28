<?php
/** דמה נוסף לבדיקות התמונות, הגוף, ההפניות, האימות והכרטיסים. נטען אחרי wp-stubs.php ולפני הקוד הנבדק. תיקיית העבודה בתוך $UP (גלובלי). */

// ---------- דמה נוסף: מסד נתונים עם השאילתות החדשות ----------
class MediaWpdb extends FakeWpdb {
	private function store( $table ) { return false !== strpos( $table, 'usermeta' ) ? 'meta' : 'pmeta'; }
	function get_results( $q, $t = 'OBJECT' ) {
		$S = &$GLOBALS['S'];
		if ( false !== strpos( $q, 'table_collation' ) ) { return $S['collations']; }
		if ( false !== strpos( $q, ' JOIN ' ) ) {
			preg_match( "/m\.meta_key = '([^']+)'/", $q, $mk );
			preg_match( "/([fo])\.meta_key = '([^']+)'/", $q, $ok );
			$rows = array();
			foreach ( $S['pmeta'] as $id => $m ) {
				if ( isset( $m[ $mk[1] ] ) && isset( $m[ $ok[2] ] ) ) {
					$row = array();
					if ( false !== strpos( $q, 'm.meta_value AS k' ) ) { $row['k'] = $m[ $mk[1] ]; }
					$row[ $ok[1] ] = $m[ $ok[2] ];
					$rows[] = $row;
				}
			}
			return $rows;
		}
		if ( preg_match( "/SELECT (post_id|user_id) AS id(?:, meta_value AS (k|v))? FROM (\S+) WHERE meta_key = '([^']+)'(?: AND meta_value (LIKE|=) '([^']*)')?/", $q, $m ) ) {
			$st   = $this->store( $m[3] );
			$data = $S[ $st ];
			ksort( $data );
			$rows = array();
			foreach ( $data as $id => $meta ) {
				if ( ! isset( $meta[ $m[4] ] ) ) { continue; }
				$v = (string) $meta[ $m[4] ];
				if ( ! empty( $m[5] ) ) {
					$ok = 'LIKE' === $m[5] ? 0 === strpos( $v, rtrim( $m[6], '%' ) ) : $v === $m[6];
					if ( ! $ok ) { continue; }
				}
				$row = array( 'id' => $id );
				if ( ! empty( $m[2] ) ) { $row[ $m[2] ] = $v; }
				$rows[] = $row;
			}
			return $rows;
		}
		return parent::get_results( $q, $t );
	}
	function get_var( $q ) {
		$S = &$GLOBALS['S'];
		if ( false !== strpos( $q, '@@collation_database' ) ) { return 'utf8mb4_unicode_520_ci'; }
		if ( false !== strpos( $q, 'post_content LIKE' ) ) {
			$n = 0;
			foreach ( $S['posts'] as $id => $p ) { if ( isset( $S['pmeta'][ $id ]['_mc_legacy_key'] ) && false !== strpos( $p['post_content'] ?? '', '/files_media/' ) ) { $n++; } }
			return $n;
		}
		if ( false !== strpos( $q, 'DISTINCT m.post_id' ) ) {
			$n = 0;
			foreach ( $S['pmeta'] as $id => $m ) { if ( isset( $m['_mc_legacy_image_file'] ) && ! isset( $m['_thumbnail_id'] ) ) { $n++; } }
			return $n;
		}
		if ( preg_match( "/FROM (\S+) WHERE meta_key = '([^']+)'(?: AND meta_value LIKE '([^']*)')?/", $q, $m ) && 0 === strpos( $q, 'SELECT COUNT(*)' ) ) {
			$n = 0;
			foreach ( $S[ $this->store( $m[1] ) ] as $meta ) {
				if ( isset( $meta[ $m[2] ] ) && ( empty( $m[3] ) || 0 === strpos( (string) $meta[ $m[2] ], rtrim( $m[3], '%' ) ) ) ) { $n++; }
			}
			return $n;
		}
		return parent::get_var( $q );
	}
}
$wpdb = new MediaWpdb();

$GLOBALS['S']['collations'] = array( array( 'c' => 'utf8mb4_unicode_520_ci', 'n' => 12 ) );
$GLOBALS['S']['http']       = array();
$GLOBALS['S']['pauses']     = array();
$UP = sys_get_temp_dir() . '/mcms_' . getmypid();
mkdir( $UP . '/uploads', 0777, true );
mkdir( $UP . '/images', 0777, true );
mkdir( $UP . '/out', 0777, true );

function wp_upload_dir() { global $UP; return array( 'basedir' => $UP . '/uploads', 'baseurl' => 'https://mcityportal.ussl.co.il/wp-content/uploads', 'error' => false ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_insert_attachment( $a, $file, $parent = 0, $err = false ) {
	$S = &$GLOBALS['S'];
	$id = $S['next_post']++;
	$S['posts'][ $id ] = array_merge( array( 'ID' => $id, 'post_type' => 'attachment', 'file' => $file ), $a );
	$S['pmeta'][ $id ] = array(); // כמו וורדפרס האמיתי, בלי _wp_attached_file: הקוד שלנו כותב אותו במפורש
	return $id;
}
function wp_update_attachment_metadata( $id, $m ) { $GLOBALS['S']['pmeta'][ $id ]['_wp_attachment_metadata'] = $m; return true; }
function get_post_thumbnail_id( $id ) { return (int) ( $GLOBALS['S']['pmeta'][ $id ]['_thumbnail_id'] ?? 0 ); }
function set_post_thumbnail( $id, $aid ) { $GLOBALS['S']['pmeta'][ $id ]['_thumbnail_id'] = $aid; return true; }
function get_post_status( $id ) { return $GLOBALS['S']['posts'][ $id ]['post_status'] ?? false; }
function get_permalink( $id ) { return home_url() . '/' . ( $GLOBALS['S']['posts'][ $id ]['post_name'] ?? 'p' ) . '/'; }
function wp_make_link_relative( $u ) { return preg_replace( '|^https?://[^/]+|i', '', $u ); }
function get_author_posts_url( $id ) { return home_url() . '/author/' . $GLOBALS['S']['users'][ $id ]['user_nicename'] . '/'; }
function wp_date( $f ) { return '20261228'; }
function wp_remote_post( $url, $args ) {
	$GLOBALS['S']['http'][] = array( 'url' => $url, 'body' => $args['body'], 'ua' => $args['user-agent'] );
	$id = $args['body']['id'] ?? 'circles';
	if ( 'circles' === $id ) { return array( 'code' => 200, 'body' => '{"status":"circles_ok"}' ); }
	if ( 9 === (int) $id ) { return new WP_Error( 'http', 'timeout' ); }
	return array( 'code' => 200, 'body' => json_encode( array( 'status' => 'created' ) ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

