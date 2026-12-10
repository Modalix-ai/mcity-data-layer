<?php
/** כתיבה לאינדקס: upsert לפי obj_key. */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Index {

	/**
	 * @param object $db   אובייקט בסגנון $wpdb
	 * @param array  $doc  key, type, area, obj_id, title, slug, author_key, author_name, cities[], topics[], published_at,
	 *                     visible_until (Y-m-d או ''), is_visible, snippet, extra, lead, body (טקסט פשוט, לא HTML)
	 */
	public static function upsert( $db, array $doc ) {
		$t = MCS_Schema::table( $db, MCS_Schema::kind_of( $doc['type'] ) );
		$d = $doc + array(
			'area' => '', 'obj_id' => null, 'slug' => '', 'author_key' => '', 'author_name' => '', 'cities' => array(),
			'topics' => array(), 'published_at' => '', 'visible_until' => '', 'is_visible' => 1, 'snippet' => '',
			'extra' => '', 'lead' => '', 'body' => '',
		);
		$cities = $d['cities'] ? ',' . implode( ',', $d['cities'] ) . ',' : '';
		$topics = $d['topics'] ? ',' . implode( ',', $d['topics'] ) . ',' : '';
		$title_n = MCS_Normalize::ft_index_text( $d['title'] );
		$meta_n  = MCS_Normalize::ft_index_text( $d['author_name'] . ' ' . $d['extra'] );
		$lead_n  = MCS_Normalize::ft_index_text( $d['lead'] );
		$body_n  = MCS_Normalize::ft_index_text( $d['body'] );
		// עדכון של עמודת FULLTEXT ב-InnoDB מוחק ויוצר מחדש את המסמך באינדקס, ומסמכים מחוקים נשארים שם עד OPTIMIZE.
		// הם מעוותים את חישוב הדירוג (ובמקרה קיצוני MATCH מחזיר ערך מחוץ לטווח). לכן לא נוגעים בעמודות הטקסט אם התוכן לא השתנה.
		$hash = md5( $title_n . "\x01" . $meta_n . "\x01" . $lead_n . "\x01" . $body_n );
		$cols = array(
			'obj_key' => $d['key'], 'type' => $d['type'], 'area' => $d['area'], 'title' => mb_substr( $d['title'], 0, 500, 'UTF-8' ),
			'slug' => mb_substr( (string) $d['slug'], 0, 255, 'UTF-8' ), 'author_key' => $d['author_key'],
			'author_name' => mb_substr( $d['author_name'], 0, 255, 'UTF-8' ), 'cities' => mb_substr( $cities, 0, 255, 'UTF-8' ),
			'topics' => mb_substr( $topics, 0, 255, 'UTF-8' ), 'is_visible' => (int) $d['is_visible'],
			'snippet' => mb_substr( $d['snippet'], 0, 400, 'UTF-8' ), 'title_n' => $title_n, 'meta_n' => $meta_n,
			'lead_n' => $lead_n, 'body_n' => $body_n, 'content_hash' => $hash,
		);
		$sql_cols = array();
		$sql_vals = array();
		$args     = array();
		foreach ( $cols as $k => $v ) {
			$sql_cols[] = "`$k`";
			$sql_vals[] = is_int( $v ) ? '%d' : '%s';
			$args[]     = $v;
		}
		// עמודות שיכולות להיות NULL
		foreach ( array( 'obj_id' => $d['obj_id'], 'published_at' => $d['published_at'] ?: null, 'visible_until' => $d['visible_until'] ?: null ) as $k => $v ) {
			$sql_cols[] = "`$k`";
			if ( null === $v ) {
				$sql_vals[] = 'NULL';
			} else {
				$sql_vals[] = ( 'obj_id' === $k ) ? '%d' : '%s';
				$args[]     = $v;
			}
		}
		$upd = array();
		$ft  = array( '`title_n`', '`meta_n`', '`lead_n`', '`body_n`' );
		foreach ( $sql_cols as $c ) {
			if ( '`obj_key`' === $c || '`content_hash`' === $c ) {
				continue;
			}
			$upd[] = in_array( $c, $ft, true ) ? "$c=IF(content_hash<>VALUES(content_hash),VALUES($c),$c)" : "$c=VALUES($c)";
		}
		$upd[] = 'content_hash=VALUES(content_hash)'; // אחרון: ההשוואות למעלה קוראות את הערך הישן
		$sql = "INSERT INTO `$t` (" . implode( ',', $sql_cols ) . ') VALUES (' . implode( ',', $sql_vals ) . ') ON DUPLICATE KEY UPDATE ' . implode( ',', $upd );
		$db->query( $db->prepare( $sql, $args ) );
		return '' === (string) $db->last_error;
	}

	public static function delete( $db, $key ) {
		foreach ( array( 'content', 'experts' ) as $kind ) {
			$db->query( $db->prepare( 'DELETE FROM `' . MCS_Schema::table( $db, $kind ) . '` WHERE obj_key = %s', $key ) );
		}
	}

	/** ספירה לפי סוג (type) ← מספר. */
	public static function counts( $db ) {
		$out = array();
		foreach ( array( 'content', 'experts' ) as $kind ) {
			$rows = $db->get_results( 'SELECT type, COUNT(*) AS n, SUM(is_visible) AS vis FROM `' . MCS_Schema::table( $db, $kind ) . '` GROUP BY type', ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ $r['type'] ] = array( 'rows' => (int) $r['n'], 'visible' => (int) $r['vis'] );
			}
		}
		return $out;
	}
}
