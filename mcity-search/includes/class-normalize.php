<?php
/**
 * נרמול עברית לחיפוש. זהה בכוונה ל-src/search/mcsearch/normalize.py (אב-טיפוס Python):
 * בדיקת שקילות על נתונים אמיתיים נמצאת ב-tests/search/php/equivalence-test.php.
 * אם משנים כלל כאן, משנים גם שם (או להפך) ומריצים את בדיקת השקילות.
 *
 * העיקרון (docs/11, סעיף 5.2): לעולם לא מחליפים מילה, רק מוסיפים וריאנטים.
 * על גבי זה ft_*: התאמה ל-FULLTEXT של InnoDB (אורך מילה מינימלי 3 ורשימת stopwords באנגלית),
 * ראו ft_term().
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Normalize {

	const PREFIX_LETTERS = array( 'ה', 'ו', 'ש', 'כ', 'ל', 'ב', 'מ' );

	/** ראשי תיבות: מורחבים לפני הסרת הגרשיים (כדי ש"עו"ד" לא תהפוך ל"עוד"). */
	const ABBREVIATIONS = array(
		'עו״ד'   => 'עורך דין',
		'עוה״ד'  => 'עורך דין',
		'רו״ח'   => 'רואה חשבון',
		'רופ״א'  => 'רופא',
		'ד״ר'    => 'דוקטור',
		'פרופ׳'  => 'פרופסור',
		'ת״א'    => 'תל אביב',
		'פ״ת'    => 'פתח תקווה',
		'ר״ג'    => 'רמת גן',
		'ב״ש'    => 'באר שבע',
		'ראשל״צ' => 'ראשון לציון',
		'בע״מ'   => '',
	);

	const STOPWORDS_RAW = array(
		'של', 'את', 'על', 'עם', 'או', 'גם', 'כי', 'אל', 'מן', 'זה', 'זו', 'הוא', 'היא', 'הם', 'הן',
		'אני', 'אנו', 'לא', 'כל', 'יש', 'אם', 'מה', 'מי', 'עד', 'בין', 'כך', 'אך', 'רק', 'עוד', 'היה',
	);

	/** ריבוי בלתי סדיר ומילון נרדפות (טבלה קטנה וניתנת לעריכה). */
	const SYNONYMS_RAW = array(
		'עורכי'   => array( 'עורך' ), 'עורכות' => array( 'עורך' ), 'רואי'   => array( 'רואה' ),
		'רופאי'   => array( 'רופא' ), 'רופאות' => array( 'רופא' ), 'רופאה'  => array( 'רופא' ),
		'מורי'    => array( 'מורה' ), 'מורות'  => array( 'מורה' ), 'מטפלי'  => array( 'מטפל' ),
		'מטפלות'  => array( 'מטפל' ), 'יועצי'  => array( 'יועץ' ), 'יועצות' => array( 'יועצת', 'יועץ' ),
		'מתווכי'  => array( 'מתווך' ), 'מתווכים' => array( 'מתווך' ), 'מנהלי'  => array( 'מנהל' ),
		'משכנתא'  => array( 'משכנתה', 'משכנתאות' ), 'משכנתאות' => array( 'משכנתא' ), 'ביטוח' => array( 'ביטוחים' ),
	);

	/** רשימת ה-stopwords המובנית של InnoDB (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD). */
	const INNODB_STOPWORDS = array(
		'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in',
		'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who',
		'will', 'with', 'und', 'www',
	);

	/** סיומת ריפוד למילים קצרות, כדי לעקוף innodb_ft_min_token_size=3. */
	const FT_PAD = 'qq';

	private static $finals       = null;
	private static $stop         = null;
	private static $syn          = null;
	private static $abbr_re      = null;
	private static $variants_memo = array();
	private static $ft_stop      = null;

	private static function init() {
		if ( null !== self::$finals ) {
			return;
		}
		self::$finals = array( 'ך' => 'כ', 'ם' => 'מ', 'ן' => 'נ', 'ף' => 'פ', 'ץ' => 'צ' );
		self::$stop   = array();
		foreach ( self::STOPWORDS_RAW as $w ) {
			self::$stop[ strtr( $w, self::$finals ) ] = true;
		}
		self::$syn = array();
		foreach ( self::SYNONYMS_RAW as $k => $vs ) {
			$out = array();
			foreach ( $vs as $v ) {
				$out[] = strtr( $v, self::$finals );
			}
			self::$syn[ strtr( $k, self::$finals ) ] = $out;
		}
		$keys = array_keys( self::ABBREVIATIONS );
		usort( $keys, function ( $a, $b ) {
			return mb_strlen( $b, 'UTF-8' ) - mb_strlen( $a, 'UTF-8' );
		} );
		self::$abbr_re = '~' . implode( '|', array_map( function ( $k ) {
			return preg_quote( $k, '~' );
		}, $keys ) ) . '~u';
		self::$ft_stop = array_fill_keys( self::INNODB_STOPWORDS, true );
	}

	/** HTML, entities וקודי קיצור ← טקסט פשוט. */
	public static function strip_markup( $text ) {
		if ( null === $text || '' === $text ) {
			return '';
		}
		$t = self::unescape( (string) $text );
		$r = preg_replace( '~<(script|style)\b.*?</\1>|<[^>]+>~isu', ' ', $t );
		if ( null === $r ) { // UTF-8 שבור או חריגה ממגבלת PCRE: ניסיון בלי /u ובלי בלוקי script
			$r = preg_replace( '~<[^>]+>~is', ' ', $t );
			$r = null === $r ? $t : $r;
		}
		$r = preg_replace( '~\[/?[a-z_][^\]]*\]~iu', ' ', $r );
		if ( null === $r ) {
			$r = $t;
		}
		return self::unescape( $r );
	}

	private static function unescape( $s ) {
		return html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** ניקוד, ראשי תיבות, גרשיים, אותיות סופיות ואותיות קטנות ← טקסט מנורמל (עדיין מחרוזת). */
	public static function clean( $text ) {
		self::init();
		$t = self::unescape( (string) $text );
		$t = strtr( $t, array( "\u{05BE}" => ' ', "\u{2010}" => ' ', "\u{2013}" => ' ', "\u{2014}" => ' ' ) );
		$t = preg_replace( '~[\x{0591}-\x{05BD}\x{05BF}-\x{05C7}]~u', '', $t );
		$t = strtr( $t, array(
			'"'        => "\u{05F4}", "'" => "\u{05F3}", "\u{201D}" => "\u{05F4}",
			"\u{201C}" => "\u{05F4}", "\u{2019}" => "\u{05F3}",
		) );
		$t = preg_replace_callback( self::$abbr_re, function ( $m ) {
			return ' ' . self::ABBREVIATIONS[ $m[0] ] . ' ';
		}, $t );
		$t = preg_replace( '~[\x{05F3}\x{05F4}\'"\x{2019}\x{201D}\x{201C}\x{2018}`]~u', '', $t );
		return strtr( mb_strtolower( $t, 'UTF-8' ), self::$finals );
	}

	private static function chars( $s ) {
		return preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
	}

	/** וריאנטים בלי קידומת (ו)(ה/ש/כ/ל/ב/מ)(ה). רק למילים של 4 תווים ומעלה, ושארית של 3 ומעלה. */
	public static function prefix_variants( $tok ) {
		$c = self::chars( $tok );
		$n = count( $c );
		if ( $n < 4 || $c[0] < 'א' || $c[0] > 'ת' ) {
			return array();
		}
		$out = array();
		$i   = 0;
		if ( 'ו' === $c[0] ) {
			$i     = 1;
			$out[] = implode( '', array_slice( $c, $i ) );
		}
		if ( $i < $n && in_array( $c[ $i ], self::PREFIX_LETTERS, true ) ) {
			$out[] = implode( '', array_slice( $c, $i + 1 ) );
			if ( $i + 1 < $n && 'ה' === $c[ $i + 1 ] && 'ה' !== $c[ $i ] ) {
				$out[] = implode( '', array_slice( $c, $i + 2 ) );
			}
		}
		$seen = array();
		$res  = array();
		foreach ( $out as $v ) {
			if ( mb_strlen( $v, 'UTF-8' ) >= 3 && $v !== $tok && ! isset( $seen[ $v ] ) ) {
				$seen[ $v ] = true;
				$res[]      = $v;
			}
		}
		return $res;
	}

	/** ריבוי (ים/ות) ונקבה (ת/ית) ← צורת הבסיס, כוריאנט. */
	public static function suffix_variants( $tok ) {
		$len = mb_strlen( $tok, 'UTF-8' );
		if ( $len >= 5 && ( str_ends_with( $tok, 'ים' ) || str_ends_with( $tok, 'ות' ) ) ) {
			return array( mb_substr( $tok, 0, $len - 2, 'UTF-8' ) );
		}
		if ( $len >= 6 && str_ends_with( $tok, 'ית' ) ) {
			return array( mb_substr( $tok, 0, $len - 2, 'UTF-8' ), mb_substr( $tok, 0, $len - 1, 'UTF-8' ) );
		}
		if ( $len >= 5 && str_ends_with( $tok, 'ת' ) ) {
			return array( mb_substr( $tok, 0, $len - 1, 'UTF-8' ) );
		}
		return array();
	}

	/** כל הוריאנטים של מילה מנורמלת (בלי המילה עצמה). */
	public static function variants( $tok ) {
		if ( isset( self::$variants_memo[ $tok ] ) ) {
			return self::$variants_memo[ $tok ];
		}
		self::init();
		$res = array();
		foreach ( array_merge( self::prefix_variants( $tok ), self::suffix_variants( $tok ), self::$syn[ $tok ] ?? array() ) as $v ) {
			$res[] = $v;
			foreach ( array_merge( self::suffix_variants( $v ), self::$syn[ $v ] ?? array() ) as $w ) {
				$res[] = $w;
			}
		}
		$seen = array( $tok => true );
		$out  = array();
		foreach ( $res as $v ) {
			if ( ! isset( $seen[ $v ] ) ) {
				$seen[ $v ] = true;
				$out[]      = $v;
			}
		}
		if ( count( self::$variants_memo ) > 200000 ) {
			self::$variants_memo = array();
		}
		return self::$variants_memo[ $tok ] = $out;
	}

	/** מילים מנורמלות, בלי וריאנטים. */
	public static function tokens( $text, $drop_stopwords = true ) {
		self::init();
		preg_match_all( '~[0-9A-Za-z\x{05D0}-\x{05EA}]+~u', self::clean( $text ), $m );
		$toks = $m[0];
		if ( $drop_stopwords ) {
			$kept = array();
			foreach ( $toks as $t ) {
				if ( ! isset( self::$stop[ $t ] ) ) {
					$kept[] = $t;
				}
			}
			return $kept ? $kept : $toks;
		}
		return $toks;
	}

	/** הטקסט שנכנס לאינדקס: כל מילה, ואחריה הוריאנטים שלה. */
	public static function index_text( $text ) {
		$out = array();
		foreach ( self::tokens( $text ) as $t ) {
			$out[] = $t;
			foreach ( self::variants( $t ) as $v ) {
				$out[] = $v;
			}
		}
		return implode( ' ', $out );
	}

	/** שאילתה ← רשימת קבוצות. כל קבוצה: המילה ואחריה וריאנטים (OR בתוך קבוצה, AND בין קבוצות). */
	public static function query_groups( $query ) {
		$groups = array();
		foreach ( self::tokens( $query ) as $t ) {
			$groups[] = array_merge( array( $t ), self::variants( $t ) );
		}
		return $groups;
	}

	/* ------------------------------------------------------------------
	 * התאמה ל-FULLTEXT של InnoDB. אותו ריפוד באינדקס ובשאילתה.
	 * ------------------------------------------------------------------ */

	/** מילה קצרה מ-3 תווים או stopword מובנה: מרפדים כדי שתיכנס לאינדקס ותימצא. */
	public static function ft_term( $tok ) {
		self::init();
		if ( mb_strlen( $tok, 'UTF-8' ) < 3 || isset( self::$ft_stop[ $tok ] ) ) {
			return $tok . self::FT_PAD;
		}
		return $tok;
	}

	/** index_text, עם ריפוד, מוכן לעמודת FULLTEXT. */
	public static function ft_index_text( $text ) {
		$out = array();
		foreach ( self::tokens( $text ) as $t ) {
			$out[] = self::ft_term( $t );
			foreach ( self::variants( $t ) as $v ) {
				$out[] = self::ft_term( $v );
			}
		}
		return implode( ' ', $out );
	}

	/** קבוצות שאילתה עם ריפוד (אותו כלל כמו באינדקס). */
	public static function ft_query_groups( $query ) {
		$groups = array();
		foreach ( self::query_groups( $query ) as $g ) {
			$groups[] = array_map( array( __CLASS__, 'ft_term' ), $g );
		}
		return $groups;
	}
}
