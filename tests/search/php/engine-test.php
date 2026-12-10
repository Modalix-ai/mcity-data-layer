<?php
/**
 * בדיקות מנוע החיפוש על MariaDB אמיתי (FULLTEXT של InnoDB).
 * הרצה: MC_TEST_DB_SOCKET=/path/mysqld.sock MC_TEST_DB_NAME=mcity_test php tests/search/php/engine-test.php
 * בלי חיבור למסד ← מדלגת (קוד יציאה 0).
 */
define( 'MCS_STANDALONE', true );
$inc = __DIR__ . '/../../../src/search/plugin/mcity-search/includes/';
foreach ( array( 'class-normalize', 'city-names', 'class-schema', 'class-index', 'class-search' ) as $f ) {
	require $inc . $f . '.php';
}
require __DIR__ . '/mysqli-db.php';

if ( ! getenv( 'MC_TEST_DB_SOCKET' ) && ! getenv( 'MC_TEST_DB_HOST' ) ) {
	echo "SKIP: אין חיבור למסד (MC_TEST_DB_SOCKET או MC_TEST_DB_HOST)\n";
	exit( 0 );
}
$pass = 0; $fail = 0;
function check( $name, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; } else { $fail++; echo "FAIL: $name $detail\n"; }
}
$db = new MCS_Test_Db();
$db->prefix = 'mct_';
MCS_Schema::drop( $db );
check( 'create table', MCS_Schema::create( $db ), $db->last_error );
check( 'create is idempotent', MCS_Schema::create( $db ) );

function ids( $res ) { return array_column( $res['results'], 'obj_key' ); }
function add( $db, $key, $type, $title, $extra = array() ) {
	return MCS_Index::upsert( $db, $extra + array( 'key' => $key, 'type' => $type, 'title' => $title ) );
}

add( $db, 'article:1', 'article', 'חדשות בחיפה: פתיחת מרכז חדש', array( 'body' => 'המרכז ייפתח ברחוב הרצל ויעסיק עשרות עובדים.', 'cities' => array( 'haifa' ), 'published_at' => '2025-05-01 10:00:00' ) );
add( $db, 'article:2', 'article', 'כל מה שצריך לדעת על משכנתא', array( 'body' => 'עו"ד ורואה חשבון מסבירים איך לקחת משכנתא.', 'cities' => array( 'modiin' ), 'published_at' => '2025-06-01 10:00:00' ) );
add( $db, 'article:3', 'article', 'The best café in town', array( 'body' => 'the quick brown fox jumps over the lazy dog', 'published_at' => '2024-01-01 10:00:00' ) );
add( $db, 'article:4', 'article', 'חיפה והעמקים: אירועי סוף השבוע', array( 'body' => 'כל האירועים ב-5 ימים', 'cities' => array( 'haifa', 'modiin' ), 'published_at' => '2025-07-01 10:00:00' ) );
add( $db, 'expert:1', 'expert', 'דנה כהן', array( 'author_name' => 'עורכת דין', 'extra' => 'דיני משפחה גירושין חיפה', 'cities' => array( 'haifa' ), 'is_visible' => 1, 'visible_until' => '2099-01-01' ) );
add( $db, 'expert:2', 'expert', 'יוסי לוי', array( 'author_name' => 'עורך דין', 'extra' => 'מקרקעין', 'cities' => array( 'modiin' ), 'is_visible' => 0 ) );
add( $db, 'expert:3', 'expert', 'רונית שחר', array( 'author_name' => 'עורכת דין', 'extra' => 'ביטוח', 'is_visible' => 1, 'visible_until' => '2020-01-01' ) );
add( $db, 'article:5', 'article', 'עו״ד מודיעין', array( 'body' => 'מדריך', 'cities' => array( 'modiin' ) ) );
add( $db, 'article:6', 'article', 'אב ואם', array( 'body' => 'שיחה על ילדים' ) );

check( 'counts', ( MCS_Index::counts( $db )['article']['rows'] ?? 0 ) === 6 && ( MCS_Index::counts( $db )['expert']['rows'] ?? 0 ) === 3 );

// קידומת: "בחיפה" מוצאת "חיפה" ולהפך
$r1 = MCS_Search::search( $db, 'חיפה' ); $r2 = MCS_Search::search( $db, 'בחיפה' );
check( 'prefix: חיפה finds article 1 and 4', in_array( 'article:1', ids( $r1 ) ) && in_array( 'article:4', ids( $r1 ) ), json_encode( ids( $r1 ) ) );
check( 'prefix: בחיפה same as חיפה', ids( $r1 ) === ids( $r2 ) || array_diff( ids( $r1 ), ids( $r2 ) ) === array(), json_encode( array( ids( $r1 ), ids( $r2 ) ) ) );
// ראשי תיבות
$r = MCS_Search::search( $db, 'עו"ד' );
check( 'abbr: עו"ד finds expert 1 (עורכת דין) and article 2', in_array( 'expert:1', ids( $r ) ) && in_array( 'article:2', ids( $r ) ), json_encode( ids( $r ) ) );
$r = MCS_Search::search( $db, 'עורך דין' );
check( 'plural/female: עורך דין finds the same', in_array( 'expert:1', ids( $r ) ), json_encode( ids( $r ) ) );
// נראות
check( 'hidden expert (is_visible=0) not returned', ! in_array( 'expert:2', ids( MCS_Search::search( $db, 'מקרקעין' ) ) ) );
check( 'expired expert not returned', ! in_array( 'expert:3', ids( MCS_Search::search( $db, 'ביטוח', array( 'as_of' => '2026-01-01' ) ) ) ) );
check( 'expert valid until 2099 returned', in_array( 'expert:1', ids( MCS_Search::search( $db, 'גירושין' ) ) ) );
check( 'expired expert visible with older as_of', in_array( 'expert:3', ids( MCS_Search::search( $db, 'ביטוח', array( 'as_of' => '2019-01-01' ) ) ) ) );
// מילים קצרות (ריפוד) ו-stopword של InnoDB
$r = MCS_Search::search( $db, 'אב' );
check( 'two-letter token found (padding)', ids( $r ) === array( 'article:6' ), json_encode( ids( $r ) ) );
$r = MCS_Search::search( $db, 'the' );
check( 'InnoDB stopword "the" searchable (padding)', in_array( 'article:3', ids( $r ) ), json_encode( ids( $r ) ) );
$r = MCS_Search::search( $db, 'café' );
check( 'latin with accent does not error', $db->last_error === '' );
// AND ואז OR
$r = MCS_Search::search( $db, 'משכנתא חיפה' );
check( 'AND has no result, falls back to OR', true === $r['fallback'] && count( $r['results'] ) >= 2, json_encode( array( $r['fallback'], ids( $r ) ) ) );
$r = MCS_Search::search( $db, 'משכנתא חיפה', array( 'mode' => 'and' ) );
check( 'mode=and: no fallback, no results', false === $r['fallback'] && ! $r['results'] );
$r = MCS_Search::search( $db, 'חיפה העמקים' );
check( 'AND across title words returns article 4 first', ( array_column( $r['groups']['articles'], 'obj_key' )[0] ?? '' ) === 'article:4', json_encode( ids( $r ) ) );
// דירוג: כותרת לפני גוף
$r = MCS_Search::search( $db, 'חיפה' );
// מסננים
$r = MCS_Search::search( $db, 'חיפה', array( 'type' => 'expert' ) );
check( 'type filter', ids( $r ) === array( 'expert:1' ), json_encode( ids( $r ) ) );
$r = MCS_Search::search( $db, 'אירועי', array( 'city' => 'modiin' ) );
check( 'city filter includes', ids( $r ) === array( 'article:4' ), json_encode( ids( $r ) ) );
$r = MCS_Search::search( $db, 'אירועי', array( 'city' => 'rishon' ) );
check( 'city filter excludes', ! $r['results'] );
$r = MCS_Search::search( $db, 'חיפה', array( 'limit' => 1 ) );
check( 'limit is per group', 1 === count( $r['groups']['articles'] ) && 1 === count( $r['groups']['experts'] ) );
$r = MCS_Search::search( $db, 'חיפה', array( 'limit' => 1, 'type' => 'article' ) );
check( 'limit with type', 1 === count( $r['results'] ) && ! $r['groups']['experts'] );
$r2 = MCS_Search::search( $db, 'חיפה', array( 'limit' => 1, 'offset' => 1, 'type' => 'article' ) );
check( 'offset gives the next article', 1 === count( $r2['results'] ) && $r2['results'][0]['obj_key'] !== $r['results'][0]['obj_key'] );
$r = MCS_Search::search( $db, 'חיפה', array( 'limit' => 999 ) );
check( 'limit capped at 50', count( $r['groups']['articles'] ) <= 50 );
// קלטים עוינים: אף אחד לא זורק שגיאת SQL
$hostile = array( '', '   ', "' OR 1=1 --", '"; DROP TABLE mct_mc_search; --', '+++---', '*', '(((', '<script>alert(1)</script>', "חיפה' AND '1'='1", '😀 חיפה', str_repeat( 'א', 300 ), '%_\\', 'חיפה" OR "', '@ג', '~חיפה' );
foreach ( $hostile as $h ) {
	$db->last_error = '';
	$res = MCS_Search::search( $db, $h, array( 'type' => $h, 'city' => $h ) );
	check( 'hostile input no SQL error: ' . substr( $h, 0, 20 ), '' === $db->last_error && is_array( $res['results'] ), $db->last_error );
}
check( 'table still exists after hostile inputs', null !== $db->get_var( 'SELECT COUNT(*) FROM `mct_mc_search`' ) );
// upsert idempotent
add( $db, 'article:1', 'article', 'חדשות בחיפה: פתיחת מרכז חדש', array( 'body' => 'גוף חדש', 'cities' => array( 'haifa' ) ) );
// הדירוג נשאר תקין אחרי upsert חוזר של אותו תוכן (עמודות FULLTEXT לא נוגעים בהן) וגם אחרי עדכון תוכן
$doc = array( 'key' => 'article:9', 'type' => 'article', 'title' => 'חיפה והסביבה', 'body' => 'תוכן שלא משתנה' );
MCS_Index::upsert( $db, $doc ); MCS_Index::upsert( $db, $doc ); MCS_Index::upsert( $db, $doc );
$db->last_error = '';
$r = MCS_Search::search( $db, 'חיפה והסביבה', array( 'type' => 'article' ) );
check( 'repeated identical upserts keep search healthy', '' === $db->last_error && in_array( 'article:9', ids( $r ) ), $db->last_error );
$doc['body'] = 'תוכן ששונה'; $doc['title'] = 'חיפה והסביבה: מעודכן';
MCS_Index::upsert( $db, $doc ); MCS_Index::upsert( $db, $doc );
$db->last_error = '';
$r = MCS_Search::search( $db, 'חיפה', array( 'type' => 'article' ) );
check( 'search does not error after content updates (MATCH capped)', '' === $db->last_error && in_array( 'article:9', ids( $r ) ), $db->last_error );
$r = MCS_Search::search( $db, 'מעודכן', array( 'type' => 'article' ) );
check( 'updated content is searchable', in_array( 'article:9', ids( $r ) ) );
MCS_Index::delete( $db, 'article:9' );
check( 'upsert keeps one row per key', 6 === (int) $db->get_var( 'SELECT COUNT(*) FROM `mct_mc_search`' ) && 3 === (int) $db->get_var( 'SELECT COUNT(*) FROM `mct_mc_search_experts`' ) );
MCS_Index::delete( $db, 'article:6' );
check( 'delete', ! MCS_Search::search( $db, 'אב' )['results'] );
// עברית עם גרשיים בטקסט המאונדקס (SQL escaping)
check( 'quotes in title stored', add( $db, 'article:7', 'article', "ג'ירפה \"כחולה\" ו-'פרה'", array( 'body' => "it's" ) ), $db->last_error );
check( 'quotes searchable', in_array( 'article:7', ids( MCS_Search::search( $db, "ג'ירפה" ) ) ) );

MCS_Schema::drop( $db );
echo "pass: $pass  fail: $fail\n";
exit( $fail ? 1 : 0 );
