<?php
/**
 * בנייה ומדידה על הנתונים האמיתיים (פלט ההגירה), מול MariaDB אמיתי. לא קובעת "עבר/נכשל" על איכות,
 * אלא מדפיסה דוח: זמן בנייה, גודל, זמני שאילתה, ותוצאות לשאילתות הדוגמה (queries.json).
 * MC_ARTICLES_JSONL, MC_USERS_JSONL, MC_TEST_DB_SOCKET, MC_TEST_DB_NAME [MC_REPORT_OUT=קובץ markdown]
 */
define( 'MCS_STANDALONE', true );
$inc = __DIR__ . '/../../../src/search/plugin/mcity-search/includes/';
foreach ( array( 'class-normalize', 'city-names', 'class-schema', 'class-index', 'class-search', 'class-source-jsonl' ) as $f ) {
	require $inc . $f . '.php';
}
require __DIR__ . '/mysqli-db.php';
ini_set( 'memory_limit', '1024M' );

$ap = getenv( 'MC_ARTICLES_JSONL' ); $up = getenv( 'MC_USERS_JSONL' );
if ( ! $ap || ! $up || ! is_file( $ap ) || ! is_file( $up ) ) {
	echo "SKIP: MC_ARTICLES_JSONL ו-MC_USERS_JSONL לא הוגדרו\n";
	exit( 0 );
}
$as_of = getenv( 'MC_AS_OF' ) ?: gmdate( 'Y-m-d' );
$db = new MCS_Test_Db();
$db->prefix = 'mcr_';
$skip = (bool) getenv( 'MC_SKIP_BUILD' ); // להריץ שוב את השאילתות על אינדקס קיים (MC_KEEP_TABLE=1 בריצה הקודמת)
if ( ! $skip ) {
	MCS_Schema::drop( $db );
	MCS_Schema::create( $db );
}

$t0 = microtime( true );
$users = MCS_Source_Jsonl::load_users( $up );
if ( ! $skip ) {
$cnt = array( 'article' => 0, 'expert' => 0, 'circle' => 0, 'skipped' => 0 );
$db->query( 'SET autocommit=0' );
foreach ( $users as $u ) {
	$d = MCS_Source_Jsonl::user_doc( $u );
	if ( ! $d ) { $cnt['skipped']++; continue; }
	MCS_Index::upsert( $db, $d ); $cnt[ $d['type'] ]++;
}
$db->query( 'COMMIT' );
$n = 0;
foreach ( MCS_Source_Jsonl::iterate( $ap ) as $row ) {
	$d = MCS_Source_Jsonl::article_doc( $row['rec'], $users );
	if ( ! $d ) { $cnt['skipped']++; continue; }
	MCS_Index::upsert( $db, $d ); $cnt['article']++;
	if ( ++$n % 500 === 0 ) { $db->query( 'COMMIT' ); }
}
$db->query( 'COMMIT' );
$db->query( 'SET autocommit=1' );
}
$build = microtime( true ) - $t0;
$size = $db->get_results( "SELECT ROUND(SUM(data_length)/1048576,1) AS data_mb, ROUND(SUM(index_length)/1048576,1) AS index_mb FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'mcr\\_mc\\_search%'", ARRAY_A );
$out = array();
$out[] = '# דוח חיפוש על נתונים אמיתיים (MariaDB 10.11)';
$out[] = '';
$out[] = sprintf( 'בנייה: %.1f שניות. נכנסו %d כתבות, %d מומחים, %d מעגלים; דולגו %d. גודל: נתונים %s MB, אינדקסים %s MB.', $build, $cnt['article'], $cnt['expert'], $cnt['circle'], $cnt['skipped'], $size[0]['data_mb'], $size[0]['index_mb'] );
$out[] = sprintf( 'זיכרון שיא: %.0f MB. תאריך נראות (as_of): %s.', memory_get_peak_usage( true ) / 1048576, $as_of );
$out[] = '';

$q = json_decode( file_get_contents( __DIR__ . '/../../../src/search/mcsearch/queries.json' ), true );
$times = array(); $errors = 0;
$out[] = '| שאילתה | תוצאות | fallback | ms | שלוש ראשונות |';
$out[] = '|---|---|---|---|---|';
foreach ( $q['lists'] as $s ) {
	$t = microtime( true );
	$r = MCS_Search::search( $db, $s, array( 'limit' => 10, 'as_of' => $as_of ) );
	$ms = ( microtime( true ) - $t ) * 1000;
	$times[] = $ms;
	if ( '' !== $db->last_error ) { $errors++; }
	$top = array();
	foreach ( array_slice( $r['results'], 0, 3 ) as $x ) { $top[] = $x['type'][0] . ':' . mb_substr( $x['title'], 0, 28, 'UTF-8' ); }
	$out[] = sprintf( '| %s | %d | %s | %.1f | %s |', str_replace( '|', '/', $s ), count( $r['results'] ), $r['fallback'] ? 'כן' : 'לא', $ms, implode( ' ; ', $top ) );
}
sort( $times );
$p = function ( $x ) use ( $times ) { return $times[ (int) floor( ( count( $times ) - 1 ) * $x ) ]; };
$out[] = '';
$out[] = sprintf( 'זמני שאילתה (%d שאילתות, מטמון קר או חם כפי שיצא): חציון %.1f ms, אחוזון 95 %.1f ms, מקסימום %.1f ms. שגיאות SQL: %d.', count( $times ), $p( 0.5 ), $p( 0.95 ), end( $times ), $errors );

// שקילות: זוגות שצריכים להחזיר אותה קבוצת מסמכים. בודקים את כל ההתאמות (לא 50 ראשונות: הדירוג תלוי בשאילתה המדויקת).
$out[] = '';
$out[] = '| זוג שקילות | חפיפה בכתבות (כל ההתאמות) | חפיפה במומחים |';
$out[] = '|---|---|---|';
$overlap = function ( $x, $y ) {
	$x = array_column( $x, 'obj_key' ); $y = array_column( $y, 'obj_key' );
	if ( ! $x && ! $y ) { return null; }
	$u = count( array_unique( array_merge( $x, $y ) ) );
	return $u ? count( array_intersect( $x, $y ) ) / $u : 1.0;
};
$low = 0;
foreach ( $q['pairs'] as $pair ) {
	$a = MCS_Search::search( $db, $pair['a'], array( 'limit' => 100000, '_cap' => 100000, 'as_of' => $as_of ) );
	$b = MCS_Search::search( $db, $pair['b'], array( 'limit' => 100000, '_cap' => 100000, 'as_of' => $as_of ) );
	$oa = $overlap( $a['groups']['articles'], $b['groups']['articles'] );
	$oe = $overlap( $a['groups']['experts'], $b['groups']['experts'] );
	foreach ( array( $oa, $oe ) as $o ) { if ( null !== $o && $o < 0.5 ) { $low++; } }
	$fmt = function ( $o ) { return null === $o ? 'אין תוצאות' : sprintf( '%.0f%%', $o * 100 ); };
	$out[] = sprintf( '| %s / %s | %s | %s |', str_replace( '|', '/', $pair['a'] ), str_replace( '|', '/', $pair['b'] ), $fmt( $oa ), $fmt( $oe ) );
}
$out[] = $low ? "שים לב: $low חפיפות מתחת ל-50%." : 'כל החפיפות לפחות 50%.';

$txt = implode( "\n", $out ) . "\n";
echo $txt;
if ( getenv( 'MC_REPORT_OUT' ) ) { file_put_contents( getenv( 'MC_REPORT_OUT' ), $txt ); }
if ( ! getenv( 'MC_KEEP_TABLE' ) ) { MCS_Schema::drop( $db ); }
