<?php
/**
 * GET /wp-json/mcity/v1/search?q=&type=&city=&limit=&offset=
 * ציבורי (חיפוש באתר), לכן: אורך שאילתה מוגבל, קצב מוגבל לפי IP, ומטמון קצר.
 * הפלט: groups.experts ו-groups.articles (כל אחד עד limit), fallback (האם נעשה OR), ללא נתונים אישיים.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Rest {

	const RATE_LIMIT = 60;   // בקשות לדקה ל-IP
	const CACHE_TTL  = 60;   // שניות

	public static function register() {
		register_rest_route( 'mcity/v1', '/search', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'handle' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'q'      => array( 'required' => true, 'type' => 'string' ),
				'type'   => array( 'type' => 'string', 'default' => '' ),
				'city'   => array( 'type' => 'string', 'default' => '' ),
				'limit'  => array( 'type' => 'integer', 'default' => 10 ),
				'offset' => array( 'type' => 'integer', 'default' => 0 ),
			),
		) );
	}

	/** מנקה פרמטרים לפני שהם נכנסים למנוע (המנוע בנוסף משתמש ב-prepare). */
	public static function clean_args( $q, $type, $city, $limit, $offset ) {
		$q = trim( mb_substr( wp_strip_all_tags( (string) $q ), 0, 200, 'UTF-8' ) );
		return array(
			'q'    => $q,
			'args' => array(
				'type'   => in_array( $type, array( 'expert', 'circle', 'article' ), true ) ? $type : '',
				'city'   => preg_replace( '~[^a-z0-9-]~', '', strtolower( (string) $city ) ),
				'limit'  => max( 1, min( 50, (int) $limit ) ),
				'offset' => max( 0, min( 500, (int) $offset ) ),
			),
		);
	}

	public static function handle( $request ) {
		global $wpdb;
		$p = self::clean_args( $request->get_param( 'q' ), (string) $request->get_param( 'type' ), (string) $request->get_param( 'city' ), $request->get_param( 'limit' ), $request->get_param( 'offset' ) );
		if ( '' === $p['q'] ) {
			return new WP_REST_Response( array( 'query' => '', 'groups' => array( 'experts' => array(), 'articles' => array() ), 'fallback' => false ), 200 );
		}
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$rk  = 'mcs_rl_' . md5( $ip );
		$cnt = (int) get_transient( $rk );
		if ( $cnt >= self::RATE_LIMIT ) {
			return new WP_REST_Response( array( 'error' => 'rate_limited' ), 429 );
		}
		set_transient( $rk, $cnt + 1, 60 );

		$ck = 'mcs_c_' . md5( wp_json_encode( $p ) );
		$hit = get_transient( $ck );
		if ( is_array( $hit ) ) {
			return new WP_REST_Response( $hit, 200 );
		}
		$r = MCS_Search::search( $wpdb, $p['q'], $p['args'] );
		$out = array(
			'query'    => $p['q'],
			'fallback' => $r['fallback'],
			'groups'   => array(
				'experts'  => array_map( array( __CLASS__, 'shape' ), $r['groups']['experts'] ),
				'articles' => array_map( array( __CLASS__, 'shape' ), $r['groups']['articles'] ),
			),
		);
		set_transient( $ck, $out, self::CACHE_TTL );
		return new WP_REST_Response( $out, 200 );
	}

	/** שורת אינדקס ← פריט תוצאה לציבור. הכתובת נקבעת במסנן (המעצב או אנחנו), כי המבנה עוד לא סופי. */
	public static function shape( array $row ) {
		return array(
			'type'    => $row['type'],
			'id'      => null === $row['obj_id'] ? null : (int) $row['obj_id'],
			'key'     => $row['obj_key'],
			'title'   => $row['title'],
			'author'  => $row['author_name'],
			'snippet' => $row['snippet'],
			'cities'  => array_values( array_filter( explode( ',', (string) $row['cities'] ) ) ),
			'date'    => $row['published_at'],
			'url'     => apply_filters( 'mcity_search_result_url', null, $row ),
		);
	}
}
