<?php
/**
 * בדיקות למיפוי הטהור של תמונות, קישורים והפניות (mcity-media-mapping.php). php בלבד, בלי וורדפרס.
 *
 * הרצה (משורש הפרויקט):  php tests/migration/loader/media-mapping-test.php
 */
require __DIR__ . '/../../../src/migration/loader/mcity-media-mapping.php';

$fail = 0;
$n    = 0;
function check( $c, $m ) {
	global $fail, $n;
	$n++;
	if ( ! $c ) {
		$fail++;
		echo "FAIL: $m\n";
	}
}

// ---- מפתח קובץ ----
check( 'abc.jpg' === mcl_media_key( '/files_media/ABC.JPG' ), 'key: lower + basename' );
check( 'abc.jpg' === mcl_media_key( 'http://www.mcity.co.il/files_media/abc.jpg?x=1#y' ), 'key: absolute url, query and hash stripped' );
check( 'abc.jpg' === mcl_media_key( '../../../../files_media/abc.jpg' ), 'key: relative path' );
check( 'שלום עולם.png' === mcl_media_key( '/files_media/שלום עולם.png' ), 'key: hebrew name kept' );
check( array( 'a%20b.jpg', 'a b.jpg' ) === mcl_media_key_candidates( '/files_media/a%20b.jpg' ), 'candidates: raw and decoded' );
check( 'png' === mcl_media_ext( '/x/A.PNG?v=1' ) && '' === mcl_media_ext( '/x/noext' ), 'ext' );
check( mcl_media_safe_dest( 'abc.webp' ) && ! mcl_media_safe_dest( '../abc.webp' ) && ! mcl_media_safe_dest( 'a/b.webp' ) && ! mcl_media_safe_dest( 'a.jpg' ) && ! mcl_media_safe_dest( '.hidden.webp' ), 'safe dest' );

// ---- CSV ----
$csv = tempnam( sys_get_temp_dir(), 'mimg' );
file_put_contents( $csv, "\xEF\xBB\xBF" . "file,dest,status,out_w,out_h\n" .
	"A.jpg,A.webp,ok,100,50\n" . "b.png,b.webp,exists,10,10\n" . "c.jpg,c.webp,missing,,\n" . "d.gif,d.webp,skipped_animated,,\n" . "a.JPG,a-2.webp,ok,1,1\n" );
$r = mcl_media_read_csv( $csv );
check( 5 === count( $r['rows'] ), 'csv: 5 rows read (BOM header ok)' );
check( isset( $r['by_key']['a.jpg'] ) && 'A.webp' === $r['by_key']['a.jpg']['dest'], 'csv: by_key first wins, case-insensitive' );
check( isset( $r['by_key']['b.png'] ) && ! isset( $r['by_key']['c.jpg'] ) && ! isset( $r['by_key']['d.gif'] ), 'csv: only importable statuses' );
check( 1 === $r['skipped']['missing'] && 1 === $r['skipped']['skipped_animated'], 'csv: skipped counted by status' );
unlink( $csv );

// ---- החלפת תמונות בגוף ----
$map = array( 'a.jpg' => '/wp-content/uploads/mcity-legacy/a.webp', 'b.png' => '/wp-content/uploads/mcity-legacy/b.webp' );
$resolve = static function ( $url ) use ( $map ) {
	foreach ( mcl_media_key_candidates( $url ) as $k ) {
		if ( isset( $map[ $k ] ) ) {
			return $map[ $k ];
		}
	}
	return null;
};
$html = '<p>x</p><img class="c" src="http://www.mcity.co.il/files_media/A.jpg" alt="a"> <img src=\'/files_media/b.png?v=2\'>'
	. '<a href="/files_media/a.jpg"><img src="/files_media/zzz.jpg"></a> <a href="/files_media/doc.pdf">pdf</a>'
	. '<img src="https://other.example/files_media/a.jpg" data-x="1"> <img src="/files_media/https:/www.youtube.com/embed/abcdefghijk">'
	. '<img src="/files_media/&lt;iframe src=1&gt;">';
$st   = array();
$out  = mcl_media_rewrite_images( $html, $resolve, $st );
check( false !== strpos( $out, 'src="/wp-content/uploads/mcity-legacy/a.webp"' ), 'images: absolute url replaced' );
check( false !== strpos( $out, "src='/wp-content/uploads/mcity-legacy/b.webp'" ), 'images: single quotes kept, query dropped' );
check( false !== strpos( $out, '<a href="/wp-content/uploads/mcity-legacy/a.webp">' ), 'images: link to an image replaced' );
check( false !== strpos( $out, 'href="/files_media/doc.pdf"' ), 'images: pdf link untouched' );
check( false !== strpos( $out, 'src="/files_media/zzz.jpg"' ) && array( '/files_media/zzz.jpg' ) === $st['unresolved'], 'images: unresolved kept and listed' );
check( 4 === $st['replaced'] && 1 === $st['non_image_links'] && 2 === $st['skipped_odd'], 'images: counters (replaced 4: a, b, a-link, other host; pdf; two odd)' );
check( false !== strpos( $out, 'class="c"' ) && false !== strpos( $out, 'alt="a"' ) && false !== strpos( $out, 'data-x="1"' ), 'images: other attributes untouched' );
$st2 = array();
check( $out === mcl_media_rewrite_images( $out, $resolve, $st2 ) && 0 === $st2['replaced'], 'images: idempotent (second run changes nothing)' );
check( 'plain text' === mcl_media_rewrite_images( 'plain text', $resolve, $st2 ), 'images: no match, returned as is' );

// ---- קישורים פנימיים ----
$ids = array( '60973' => '/slug-a/', '81234' => '/slug-b/' );
$lr  = static function ( $i ) use ( $ids ) {
	return isset( $ids[ $i ] ) ? $ids[ $i ] : null;
};
$h   = '<a href="http://www.mcity.co.il/?id=60973">1</a> <a href="/?id=81234&amp;x=1">2</a> <a href="?id=99999">3</a> <a href="https://mcity.co.il/?id=60973#top">4</a> <a href="https://other.com/?id=60973">5</a> <a href="/other?id=60973">6</a>';
$st  = array();
$o   = mcl_media_rewrite_links( $h, $lr, $st );
check( false !== strpos( $o, '<a href="/slug-a/">1</a>' ) && false !== strpos( $o, '<a href="/slug-b/">2</a>' ), 'links: absolute and relative replaced' );
check( false !== strpos( $o, 'href="?id=99999"' ) && 1 === $st['links_unresolved'], 'links: missing target kept and counted' );
check( false !== strpos( $o, '<a href="/slug-a/">4</a>' ), 'links: https host without www and hash replaced' );
check( false !== strpos( $o, 'href="https://other.com/?id=60973"' ) && false !== strpos( $o, 'href="/other?id=60973"' ), 'links: other host and other path untouched' );
check( 3 === $st['links_replaced'], 'links: 3 replaced' );

// ---- שם מותג ----
check( null === mcl_media_parse_brand_rules( "no separator here" ) && null === mcl_media_parse_brand_rules( "a,a" ) && array() === mcl_media_parse_brand_rules( "# comment\n\n" ), 'brand: bad lines rejected, comments skipped' );
$rules = mcl_media_parse_brand_rules( "# x\nמגזין ישן\tMCity\nOldName,NewName\n" );
check( array( 'מגזין ישן' => 'MCity', 'OldName' => 'NewName' ) === $rules, 'brand: tab and comma separators' );
$st = array();
$o  = mcl_media_apply_brand( '<p class="OldName">OldName ו-מגזין ישן</p><a href="/OldName">OldName</a>', $rules, $st );
check( '<p class="OldName">NewName ו-MCity</p><a href="/OldName">NewName</a>' === $o && 3 === $st['brand_replaced'], 'brand: text replaced, tags and urls untouched' );
check( 'x' === mcl_media_apply_brand( 'x', array(), $st ), 'brand: no rules, no change' );

// ---- כתבות קשורות ----
$res = mcl_related_resolve( array( 310, 235, 310, 7 ), array( 'article:310' => 51, 'article:235' => 52 ) );
check( array( 51, 52 ) === $res['ids'] && array( 7 ) === $res['missing'], 'related: resolved, deduped, missing listed' );

// ---- הפניות ----
check( '/?id=60973' === mcl_redirect_article_source( '60973' ) && '/?id=5' === mcl_redirect_article_source( 'id5' ), 'redirect: article source' );
check( '/expert/אסתר-גנן' === mcl_redirect_expert_source( 'אסתר-גנן' ) && '/x/a' === mcl_redirect_expert_source( 'a', '/x' ), 'redirect: expert source' );
check( '/p/' === mcl_redirect_path( 'https://www.mcity.co.il/p/' ) && '/p' === mcl_redirect_path( 'p' ) && '/' === mcl_redirect_path( '' ), 'redirect: path normalised' );
check( '/?id=1,/a/,0,301' === mcl_redirect_line( '/?id=1', '/a/' ), 'redirect: csv line' );
check( '"/a,b",/c/,0,301' === mcl_redirect_line( '/a,b', '/c/' ), 'redirect: csv quoting' );

echo $n . ' checks, ' . $fail . " failed\n";
exit( $fail ? 1 : 0 );
