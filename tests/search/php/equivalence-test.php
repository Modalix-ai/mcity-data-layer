<?php
/**
 * בדיקת שקילות: נרמול PHP (תוסף החיפוש) מול נרמול Python (אב-טיפוס).
 * קלט: קובץ JSON שנוצר מתוך Python על נתונים אמיתיים (מחוץ לריפו, מידע אישי):
 *   MC_EQUIV_JSON=/path/search-equiv.json php tests/search/php/equivalence-test.php
 * ללא הקלט, רצה על קבוצת דוגמאות קטנה מובנית.
 */
define( 'MCS_STANDALONE', true );
require __DIR__ . '/../../../src/search/plugin/mcity-search/includes/class-normalize.php';

$pass = 0; $fail = 0; $examples = array();
function chk( $name, $ok, $detail = '' ) {
	global $pass, $fail, $examples;
	if ( $ok ) { $pass++; return; }
	$fail++;
	if ( count( $examples ) < 12 ) { $examples[] = $name . ' ' . $detail; }
}

$path = getenv( 'MC_EQUIV_JSON' );
if ( $path && is_file( $path ) ) {
	$cases = json_decode( file_get_contents( $path ), true );
} else {
	$cases = array(
		array( 'kind' => 'query', 'in' => 'חיפה', 'groups' => array( array( 'חיפה' ) ), 'index' => 'חיפה' ),
	);
}
$by = array( 'strip' => 0, 'clean' => 0, 'index' => 0, 'groups' => 0 );
foreach ( $cases as $i => $c ) {
	if ( 'text' === $c['kind'] ) {
		$sm = MCS_Normalize::strip_markup( $c['in'] );
		if ( $sm !== $c['strip'] ) { $by['strip']++; }
		chk( "strip#$i", $sm === $c['strip'], substr( json_encode( array( $sm, $c['strip'] ), JSON_UNESCAPED_UNICODE ), 0, 300 ) );
		// מכאן ממשיכים מהטקסט של Python, כדי לבודד כל שלב
		$cl = MCS_Normalize::clean( $c['strip'] );
		if ( $cl !== $c['clean'] ) { $by['clean']++; }
		chk( "clean#$i", $cl === $c['clean'] );
		$ix = MCS_Normalize::index_text( $c['strip'] );
		if ( $ix !== $c['index'] ) { $by['index']++; }
		chk( "index#$i", $ix === $c['index'], substr( $c['strip'], 0, 80 ) );
	} else {
		$g = MCS_Normalize::query_groups( $c['in'] );
		if ( $g !== $c['groups'] ) { $by['groups']++; }
		chk( 'groups:' . $c['in'], $g === $c['groups'], json_encode( array( $g, $c['groups'] ), JSON_UNESCAPED_UNICODE ) );
		chk( 'qindex:' . $c['in'], MCS_Normalize::index_text( $c['in'] ) === $c['index'] );
	}
}
echo 'cases: ' . count( $cases ) . "  pass: $pass  fail: $fail\n";
echo 'mismatches by stage: ' . json_encode( $by ) . "\n";
foreach ( $examples as $e ) { echo "  $e\n"; }
exit( $fail ? 1 : 0 );
