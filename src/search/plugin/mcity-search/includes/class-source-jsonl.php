<?php
/**
 * מקור נתונים מפלט ההגירה (users.jsonl, articles.jsonl): אותם כללים כמו src/search/mcsearch/index.py,
 * ובנוסף נראות נשמרת בעמודות (is_visible, visible_until) ונבדקת בזמן השאילתה.
 * כך האינדקס אפשרי לפני שהכתבות נכתבו כפוסטים, וגם בלי WP-CLI.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Source_Jsonl {

	/** קורא שורות JSONL החל משורה $offset (0-based). מחזיר array( 'rec' => ..., 'line' => מספר השורה הבאה ). */
	public static function iterate( $path, $offset = 0 ) {
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			return;
		}
		$line = 0;
		while ( false !== ( $s = fgets( $h ) ) ) {
			$line++;
			if ( $line <= $offset ) {
				continue;
			}
			$s = trim( $s );
			if ( '' === $s ) {
				continue;
			}
			$rec = json_decode( $s, true );
			if ( is_array( $rec ) ) {
				yield array( 'rec' => $rec, 'line' => $line );
			}
		}
		fclose( $h );
	}

	public static function load_users( $path ) {
		$users = array();
		foreach ( self::iterate( $path ) as $r ) {
			$users[ $r['rec']['key'] ] = $r['rec'];
		}
		return $users;
	}

	/** מומחה מופיע רק אם פעיל, לא מוחזק, והמנוי לא פג. */
	public static function expert_visible( array $u, $as_of ) {
		if ( ! empty( $u['hold'] ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $u['mc_active'] ?? '' ), array( '1', 'True', 'true' ), true ) ) {
			return false;
		}
		$end = $u['mc_subscription_end'] ?? '';
		return '' === (string) $end || null === $end || (string) $end >= (string) $as_of;
	}

	private static function listy( $v ) {
		return is_array( $v ) ? $v : array();
	}

	/** מסמך אינדקס ממשתמש מסוג expert או circle, או null אם לא נכנס. */
	public static function user_doc( array $u ) {
		if ( ! in_array( $u['kind'] ?? '', array( 'expert', 'circle' ), true ) ) {
			return null;
		}
		if ( ! empty( $u['hold'] ) ) {
			return null;
		}
		$names = array();
		foreach ( self::listy( $u['author_categories'] ?? null ) as $c ) {
			if ( is_array( $c ) ) {
				$names[] = trim( ( $c['field'] ?? '' ) . ' ' . ( $c['subfield'] ?? '' ) );
			}
		}
		$cities    = self::listy( $u['cities'] ?? null );
		$city_text = implode( ' ', array_map( function ( $c ) {
			return MCS_CITY_NAMES[ $c ] ?? $c;
		}, $cities ) );
		$short = MCS_Normalize::strip_markup( self::str( $u['short_description'] ?? '' ) );
		$end   = (string) ( $u['mc_subscription_end'] ?? '' );
		$until = ( 8 === strlen( $end ) && ctype_digit( $end ) ) ? substr( $end, 0, 4 ) . '-' . substr( $end, 4, 2 ) . '-' . substr( $end, 6, 2 ) : '';
		$active = 'circle' === $u['kind'] ? true : in_array( (string) ( $u['mc_active'] ?? '' ), array( '1', 'True', 'true' ), true );
		return array(
			'key'           => $u['key'],
			'type'          => $u['kind'],
			'area'          => 'experts',
			'title'         => (string) ( $u['display_name'] ?? '' ),
			'slug'          => self::str( $u['nicename'] ?? '' ),
			'author_name'   => self::str( $u['profession'] ?? '' ),
			'cities'        => $cities,
			'is_visible'    => $active ? 1 : 0,
			'visible_until' => 'circle' === $u['kind'] ? '' : $until,
			'snippet'       => mb_substr( $short, 0, 160, 'UTF-8' ),
			'extra'         => trim( implode( ' ', $names ) . ' ' . $city_text ),
			'lead'          => $short,
			'body'          => MCS_Normalize::strip_markup( self::str( $u['bio'] ?? '' ) ),
		);
	}

	/** מסמך אינדקס מכתבה, או null אם לא נכנסת (לא פורסמה, או מוחזקת בלי include_held). */
	public static function article_doc( array $a, array $users, $include_held = false ) {
		if ( 'publish' !== ( $a['status'] ?? '' ) || ( ! empty( $a['hold'] ) && ! $include_held ) ) {
			return null;
		}
		$author_key = (string) ( $a['author'] ?? '' );
		$author     = $users[ $author_key ]['display_name'] ?? '';
		$sections   = implode( ' ', array_map( function ( $s ) {
			return is_array( $s ) ? ( $s['name'] ?? '' ) : '';
		}, self::listy( $a['legacy_sections'] ?? null ) ) );
		$cities     = self::listy( $a['cities'] ?? null );
		$city_text  = implode( ' ', array_map( function ( $c ) {
			return MCS_CITY_NAMES[ $c ] ?? $c;
		}, $cities ) );
		$topics = self::listy( $a['topics'] ?? null );
		$body   = MCS_Normalize::strip_markup( self::str( $a['content'] ?? '' ) );
		$lead   = MCS_Normalize::strip_markup( self::str( $a['excerpt'] ?? '' ) );
		return array(
			'key'          => $a['key'],
			'type'         => 'article',
			'area'         => $cities ? 'city' : 'national',
			'title'        => (string) $a['title'],
			'slug'         => self::str( $a['slug'] ?? '' ),
			'author_key'   => $author_key,
			'author_name'  => (string) $author,
			'cities'       => $cities,
			'topics'       => $topics,
			'published_at' => (string) ( $a['post_date'] ?? '' ),
			'is_visible'   => 1,
			'snippet'      => mb_substr( '' !== $lead ? $lead : $body, 0, 160, 'UTF-8' ),
			'extra'        => $sections . ' ' . $city_text . ' ' . implode( ' ', $topics ),
			'lead'         => $lead,
			'body'         => $body,
		);
	}

	/** ערך מהקובץ שעלול להיות null או המחרוזת 'None' (כך Python כותב ערך ריק) ← מחרוזת. */
	private static function str( $v ) {
		if ( null === $v || 'None' === $v ) {
			return '';
		}
		return is_scalar( $v ) ? (string) $v : '';
	}
}
