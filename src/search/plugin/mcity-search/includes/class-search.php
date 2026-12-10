<?php
/**
 * שאילתת חיפוש על FULLTEXT של InnoDB במצב BOOLEAN (docs/11, סעיף 6).
 *
 * מבנה: שתי טבלאות. experts (מומחים ומעגלים, כמה מאות שורות) ו-content (כתבות, עשרות אלפים).
 * חיפוש FULLTEXT ב-InnoDB עולה לפי מספר המסמכים שמכילים את המילה (כ-40 מיקרו-שניות למסמך), ולכן מילה נפוצה
 * ("מודיעין" ב-16 אלף כתבות) עולה כשנייה. בכתבות מחפשים בשכבות ועוצרים כשיש מספיק תוצאות:
 *   א. כל המילים בכותרת (אינדקס קטן ומהיר).
 *   ב. כל המילים בכל מקום (AND).
 *   ג. לפחות מילה אחת (OR), רק אם אין שום תוצאה מ-ב.
 * בתוך שכבה הדירוג הוא 10*כותרת + 5*מטא + 3*פתיח + 1*הכול. נראות נבדקת בזמן השאילתה (is_visible, visible_until).
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Search {

	const W_TITLE = 10;
	const W_META  = 5;
	const W_LEAD  = 3;
	const W_ALL   = 1;
	/** תקרה לציון MATCH אחד. ערכים רגילים הם עד כמה עשרות; באינדקס עם מסמכים מחוקים (ראו MCS_Index) InnoDB עלול להחזיר ערך שמציף. */
	const MATCH_CAP = 1000;

	/** קבוצות (מרופדות) ← +(a b) +(c): AND בין קבוצות, OR בתוך קבוצה. */
	public static function boolean_and( array $groups ) {
		$parts = array();
		foreach ( $groups as $g ) {
			$parts[] = '+(' . implode( ' ', $g ) . ')';
		}
		return implode( ' ', $parts );
	}

	/** כל המילים, OR. */
	public static function boolean_or( array $groups ) {
		$all = array();
		foreach ( $groups as $g ) {
			foreach ( $g as $t ) {
				$all[ $t ] = true;
			}
		}
		return implode( ' ', array_keys( $all ) );
	}

	/**
	 * @param object $db
	 * @param string $q
	 * @param array  $args type (expert|circle|article, ריק = שניהם), city, limit (1-50), offset, mode (auto|and|or), as_of (Y-m-d)
	 * @return array results (שטוח: מומחים ואז כתבות), groups (experts, articles), fallback, terms
	 */
	public static function search( $db, $q, array $args = array() ) {
		$groups = MCS_Normalize::ft_query_groups( (string) $q );
		$out    = array( 'results' => array(), 'groups' => array( 'experts' => array(), 'articles' => array() ), 'fallback' => false, 'terms' => $groups );
		if ( ! $groups ) {
			return $out;
		}
		$type = (string) ( $args['type'] ?? '' );
		if ( '' === $type || in_array( $type, array( 'expert', 'circle' ), true ) ) {
			$a = $args;
			if ( '' !== $type ) {
				$a['type'] = $type;
			}
			$r = self::search_table( $db, 'experts', $groups, $a );
			$out['groups']['experts'] = $r['rows'];
			$out['fallback'] = $out['fallback'] || $r['fallback'];
		}
		if ( '' === $type || ! in_array( $type, array( 'expert', 'circle' ), true ) ) {
			$a = $args;
			if ( '' !== $type && 'article' !== $type ) {
				$a['type'] = $type;
			} else {
				unset( $a['type'] );
			}
			$r = self::search_table( $db, 'content', $groups, $a );
			$out['groups']['articles'] = $r['rows'];
			$out['fallback'] = $out['fallback'] || $r['fallback'];
		}
		$out['results'] = array_merge( $out['groups']['experts'], $out['groups']['articles'] );
		return $out;
	}

	private static function search_table( $db, $kind, array $groups, array $args ) {
		$mode   = $args['mode'] ?? 'auto';
		$cap    = isset( $args['_cap'] ) ? max( 50, (int) $args['_cap'] ) : 50; // _cap: לבדיקות בלבד, לא נחשף ב-REST
		$limit  = max( 1, min( $cap, (int) ( $args['limit'] ?? 10 ) ) );
		$off    = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$need   = $off + $limit;
		$rank   = self::boolean_or( $groups );
		$and    = self::boolean_and( $groups );
		$rows   = array();
		$seen   = array();

		$add = function ( $new ) use ( &$rows, &$seen ) {
			foreach ( $new as $r ) {
				if ( ! isset( $seen[ $r['obj_key'] ] ) ) {
					$seen[ $r['obj_key'] ] = true;
					$rows[]                = $r;
				}
			}
		};
		$fallback = false;
		if ( 'or' !== $mode ) {
			if ( 'content' === $kind ) { // שכבה א: כותרת בלבד (מהירה)
				$add( self::run( $db, $kind, 'title', $and, $rank, $args, $need ) );
			}
			if ( count( $rows ) < $need ) { // שכבה ב: AND בכל מקום
				$add( self::run( $db, $kind, 'all', $and, $rank, $args, $need + count( $rows ) ) );
			}
		}
		if ( ! $rows && 'and' !== $mode && ( 'or' === $mode || count( $groups ) > 1 ) ) { // שכבה ג: OR
			$fallback = 'or' !== $mode;
			$add( self::run( $db, $kind, 'all', $rank, $rank, $args, $need ) );
		}
		return array( 'rows' => array_slice( $rows, $off, $limit ), 'fallback' => $fallback );
	}

	/** שאילתה אחת. $scope: title (MATCH על title_n) או all (MATCH על כל העמודות). */
	private static function run( $db, $kind, $scope, $filter, $rank, array $args, $limit ) {
		$t     = MCS_Schema::table( $db, $kind );
		$as_of = $args['as_of'] ?? gmdate( 'Y-m-d' );
		if ( 'title' === $scope ) {
			$c     = self::MATCH_CAP;
			$score = sprintf( "(%d*LEAST(MATCH(title_n) AGAINST (%%s IN BOOLEAN MODE),$c) + %d*LEAST(MATCH(lead_n) AGAINST (%%s IN BOOLEAN MODE),$c))", self::W_TITLE, self::W_LEAD );
			$where = 'MATCH(title_n) AGAINST (%s IN BOOLEAN MODE)';
			$vals  = array( $rank, $rank, $filter );
		} else {
			$c     = self::MATCH_CAP;
			$score = sprintf(
				"(%d*LEAST(MATCH(title_n) AGAINST (%%s IN BOOLEAN MODE),$c) + %d*LEAST(MATCH(meta_n) AGAINST (%%s IN BOOLEAN MODE),$c)"
				. " + %d*LEAST(MATCH(lead_n) AGAINST (%%s IN BOOLEAN MODE),$c) + %d*LEAST(MATCH(title_n, meta_n, lead_n, body_n) AGAINST (%%s IN BOOLEAN MODE),$c))",
				self::W_TITLE, self::W_META, self::W_LEAD, self::W_ALL
			);
			$where = 'MATCH(title_n, meta_n, lead_n, body_n) AGAINST (%s IN BOOLEAN MODE)';
			$vals  = array( $rank, $rank, $rank, $rank, $filter );
		}
		$sql   = "SELECT obj_key, type, area, obj_id, title, slug, author_name, cities, published_at, snippet, $score AS score FROM `$t`"
			. " WHERE $where AND is_visible = 1 AND (visible_until IS NULL OR visible_until >= %s)";
		$vals[] = $as_of;
		if ( ! empty( $args['type'] ) ) {
			$sql   .= ' AND type = %s';
			$vals[] = (string) $args['type'];
		}
		if ( ! empty( $args['city'] ) ) {
			$sql   .= ' AND cities LIKE %s';
			$vals[] = '%,' . preg_replace( '~[^a-z0-9-]~', '', strtolower( (string) $args['city'] ) ) . ',%';
		}
		$sql   .= ' ORDER BY score DESC, published_at DESC LIMIT %d';
		$vals[] = max( 1, (int) $limit );
		$rows   = $db->get_results( $db->prepare( $sql, $vals ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}
}
