<?php
/**
 * מחליף בדיקות ל-$wpdb: אותם מתודות שהתוסף משתמש בהן (prefix, query, prepare, get_results, get_var,
 * get_charset_collate, last_error), מעל mysqli. מתחבר ל-MariaDB אמיתי, כדי שה-FULLTEXT יבדק באמת.
 * משתני סביבה: MC_TEST_DB_SOCKET (או MC_TEST_DB_HOST ו-MC_TEST_DB_PORT), MC_TEST_DB_USER, MC_TEST_DB_PASS, MC_TEST_DB_NAME.
 */
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

class MCS_Test_Db {
	public $prefix = 'wp_';
	public $last_error = '';
	public $queries = 0;
	private $my;

	public function __construct() {
		mysqli_report( MYSQLI_REPORT_OFF );
		$sock = getenv( 'MC_TEST_DB_SOCKET' ) ?: null;
		$this->my = new mysqli(
			$sock ? 'localhost' : ( getenv( 'MC_TEST_DB_HOST' ) ?: '127.0.0.1' ),
			getenv( 'MC_TEST_DB_USER' ) ?: 'root', getenv( 'MC_TEST_DB_PASS' ) ?: '',
			getenv( 'MC_TEST_DB_NAME' ) ?: 'mcity_test', (int) ( getenv( 'MC_TEST_DB_PORT' ) ?: 3306 ), $sock
		);
		if ( $this->my->connect_errno ) {
			throw new RuntimeException( 'DB connect: ' . $this->my->connect_error );
		}
		$this->my->set_charset( 'utf8mb4' );
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	}

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		$out = preg_replace_callback( '/%(%|s|d|f)/', function ( $m ) use ( &$i, $args ) {
			if ( '%' === $m[1] ) {
				return '%';
			}
			$v = $args[ $i++ ] ?? null;
			if ( 'd' === $m[1] ) {
				return (string) (int) $v;
			}
			if ( 'f' === $m[1] ) {
				return (string) (float) $v;
			}
			return "'" . $this->my->real_escape_string( (string) $v ) . "'";
		}, $sql );
		return $out;
	}

	public function esc_like( $s ) {
		return addcslashes( $s, '_%\\' );
	}

	public function query( $sql ) {
		$this->queries++;
		$this->last_error = '';
		$r = $this->my->query( $sql );
		if ( false === $r ) {
			$this->last_error = $this->my->error;
			return false;
		}
		return true === $r ? $this->my->affected_rows : $r->num_rows;
	}

	public function get_results( $sql, $mode = ARRAY_A ) {
		$this->queries++;
		$this->last_error = '';
		$r = $this->my->query( $sql );
		if ( false === $r ) {
			$this->last_error = $this->my->error;
			return null;
		}
		$rows = array();
		while ( $row = $r->fetch_assoc() ) {
			$rows[] = $row;
		}
		return $rows;
	}

	public function get_var( $sql ) {
		$rows = $this->get_results( $sql );
		return $rows ? array_values( $rows[0] )[0] : null;
	}

	public function raw() {
		return $this->my;
	}
}
