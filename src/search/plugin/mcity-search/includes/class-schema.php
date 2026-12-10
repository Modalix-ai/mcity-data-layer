<?php
/** הטבלה {prefix}mc_search (docs/11, סעיף 5.1). InnoDB עם FULLTEXT. */
if ( ! defined( 'ABSPATH' ) && ! defined( 'MCS_STANDALONE' ) ) {
	return;
}

class MCS_Schema {

	/** טבלאות: content (כתבות ועמודים, גדולה) ו-experts (מומחים ומעגלים, קטנה). חיפוש במומחים תמיד מהיר. */
	public static function table( $db, $kind = 'content' ) {
		return $db->prefix . ( 'experts' === $kind ? 'mc_search_experts' : 'mc_search' );
	}

	/** לאיזו טבלה שייך סוג. */
	public static function kind_of( $type ) {
		return in_array( $type, array( 'expert', 'circle' ), true ) ? 'experts' : 'content';
	}

	/**
	 * יוצר את הטבלה אם אינה קיימת (idempotent). ארבעה אינדקסי FULLTEXT:
	 *  - ft_all: לסינון (כל המילים בכל עמודה) ולציון הבסיס.
	 *  - ft_title, ft_meta, ft_lead: רק לדירוג (משקל לפי עמודה). MATCH דורש אינדקס שמכסה בדיוק את העמודות שבו.
	 */
	public static function create( $db ) {
		$ok = true;
		foreach ( array( 'content', 'experts' ) as $kind ) {
			$ok = self::create_one( $db, $kind ) && $ok;
		}
		return $ok;
	}

	private static function create_one( $db, $kind ) {
		$t       = self::table( $db, $kind );
		$collate = method_exists( $db, 'get_charset_collate' ) ? $db->get_charset_collate() : 'DEFAULT CHARSET=utf8mb4';
		$sql     = "CREATE TABLE IF NOT EXISTS `$t` (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			obj_key VARCHAR(64) NOT NULL,
			type VARCHAR(20) NOT NULL,
			area VARCHAR(20) NOT NULL DEFAULT '',
			obj_id BIGINT UNSIGNED NULL,
			title VARCHAR(500) NOT NULL DEFAULT '',
			slug VARCHAR(255) NOT NULL DEFAULT '',
			author_key VARCHAR(64) NOT NULL DEFAULT '',
			author_name VARCHAR(255) NOT NULL DEFAULT '',
			cities VARCHAR(255) NOT NULL DEFAULT '',
			topics VARCHAR(255) NOT NULL DEFAULT '',
			published_at DATETIME NULL,
			visible_until DATE NULL,
			is_visible TINYINT(1) NOT NULL DEFAULT 1,
			snippet VARCHAR(400) NOT NULL DEFAULT '',
			content_hash CHAR(32) NOT NULL DEFAULT '',
			title_n TEXT NOT NULL,
			meta_n TEXT NOT NULL,
			lead_n TEXT NOT NULL,
			body_n MEDIUMTEXT NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY obj_key (obj_key),
			KEY type_vis (type, is_visible),
			KEY published (published_at),
			FULLTEXT KEY ft_all (title_n, meta_n, lead_n, body_n),
			FULLTEXT KEY ft_title (title_n),
			FULLTEXT KEY ft_meta (meta_n),
			FULLTEXT KEY ft_lead (lead_n)
		) ENGINE=InnoDB $collate";
		$db->query( $sql );
		return '' === (string) $db->last_error;
	}

	public static function drop( $db ) {
		foreach ( array( 'content', 'experts' ) as $kind ) {
			$db->query( 'DROP TABLE IF EXISTS `' . self::table( $db, $kind ) . '`' );
		}
	}

	public static function truncate( $db ) {
		foreach ( array( 'content', 'experts' ) as $kind ) {
			$db->query( 'TRUNCATE TABLE `' . self::table( $db, $kind ) . '`' );
		}
	}
}
