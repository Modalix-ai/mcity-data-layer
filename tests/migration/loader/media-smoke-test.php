<?php
/**
 * בדיקת עשן לפקודות התמונות, גוף הכתבות, הכתבות הקשורות, ההפניות, האימות וסנכרון הכרטיסים,
 * מול דמה של וורדפרס בזיכרון (אותו דמה כמו loader-smoke-test.php) ותיקיות זמניות אמיתיות.
 * אינה מחליפה ריצת T2 על העותק: היא לא יודעת איך wp_insert_attachment ו-set_post_thumbnail מתנהגים באמת.
 *
 * הרצה (משורש הפרויקט):  php tests/migration/loader/media-smoke-test.php
 */

require __DIR__ . '/wp-stubs.php';

require __DIR__ . '/wp-stubs-media.php';

require __DIR__ . '/../../../src/migration/loader/mcity-loader.php';
class TestSync extends MCity_Sync_Cards_Command {
	protected function pause( $s ) { $GLOBALS['S']['pauses'][] = $s; }
}

$fail = 0; $n = 0;
function ok( $c, $m ) { global $fail, $n; $n++; if ( ! $c ) { $fail++; echo "FAIL: $m\n"; } }
function fails( $fn ) { try { $fn(); return false; } catch ( WP_CLI_Fail $e ) { return $e->getMessage(); } }
function report() { $last = null; foreach ( WP_CLI::$log as $l ) { if ( '{' === ( $l[0] ?? '' ) ) { $last = json_decode( $l, true ); } } return $last; }
function run( $fn ) { WP_CLI::$log = array(); $GLOBALS['wpdb']->queries = array(); $fn(); return report(); }
$H   = 'mcityportal.ussl.co.il';
$cli = new MCity_Command();

// ---------- נתוני בדיקה ----------
$tiny = base64_decode( 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==' );
file_put_contents( "$UP/images/pic-one.webp", $tiny );
file_put_contents( "$UP/images/b.webp", $tiny );
file_put_contents( "$UP/images/notimg.webp", 'not an image' );
$csv = "file,dest,status,src_bytes,out_bytes\n"
	. "Pic One.jpg,pic-one.webp,ok,10,10\n"
	. "b.png,b.webp,above_target,10,10\n"
	. "gone.jpg,gone.webp,ok,10,10\n"
	. "bad.jpg,notimg.webp,ok,10,10\n"
	. "evil.jpg,../evil.webp,ok,10,10\n"
	. "x.svg,x.webp,skipped_svg,10,10\n";
file_put_contents( "$UP/c.csv", $csv );

$S = &$GLOBALS['S'];
// כתבות: 5001 מפורסמת עם תמונה ושני קישורים, 5002 טיוטה
$S['posts'][5001] = array( 'ID' => 5001, 'post_status' => 'publish', 'post_name' => 'first', 'post_content' => '<p><img src="/files_media/Pic%20One.jpg"> <img src="http://www.mcity.co.il/files_media/b.png"> <img src="../../files_media/missing.jpg"> <a href="/files_media/doc.pdf">מסמך</a> <a href="http://www.mcity.co.il/?id=60974">קישור</a> <a href="/?id=60999">אין</a> שם ישן</p>' );
$S['posts'][5002] = array( 'ID' => 5002, 'post_status' => 'draft', 'post_name' => 'second', 'post_content' => '<p><img src="/files_media/b.png"></p>' );
$S['pmeta'][5001] = array( '_mc_legacy_key' => 'article:10', '_mc_legacy_id' => '10', '_mc_legacy_url' => '60973', '_mc_legacy_image_file' => 'Pic One.jpg', '_mc_legacy_related' => '[11,99]' );
$S['pmeta'][5002] = array( '_mc_legacy_key' => 'article:11', '_mc_legacy_id' => '11', '_mc_legacy_url' => '60974', '_mc_legacy_image_file' => 'b.png', '_mc_legacy_related' => '[10]' );
$S['next_post'] = 6000;
// מומחה (משתמש 7) עם תמונת פרופיל, ומומחה שני בלי כרטיס (רשת)
$S['users'][7]  = array( 'user_login' => 'e16', 'user_nicename' => 'dr-cohen', 'roles' => array( 'author' ) );
$S['meta'][7]   = array( '_mc_legacy_key' => 'expert:16', '_mc_legacy_kind' => 'expert', '_mc_legacy_nicename' => 'ד״ר כהן', '_mc_legacy_avatar_file' => '/files_media/b.png' );
$S['users'][8]  = array( 'user_login' => 'e17', 'user_nicename' => 'net', 'roles' => array( 'author' ) );
$S['meta'][8]   = array( '_mc_legacy_key' => 'expert:17', '_mc_legacy_kind' => 'expert', 'mc_networking' => '1' );
$S['users'][9]  = array( 'user_login' => 'e18', 'user_nicename' => 'fail', 'roles' => array( 'author' ) );
$S['meta'][9]   = array( '_mc_legacy_key' => 'expert:18', '_mc_legacy_kind' => 'expert' );

// ---------- load-images ----------
$A = array( 'csv' => "$UP/c.csv", 'dir' => "$UP/images", 'allow-host' => $H );
ok( false !== fails( function () use ( $cli, $A ) { $x = $A; unset( $x['allow-host'] ); $cli->load_images( array(), $x ); } ), 'load-images: missing --allow-host stops' );
ok( false !== fails( function () use ( $cli, $A ) { $x = $A; $x['sizes'] = 'huge'; $cli->load_images( array(), $x ); } ), 'load-images: bad --sizes stops' );
$r = run( function () use ( $cli, $A ) { $cli->load_images( array(), $A ); } );
ok( 2 === $r['stats']['would_create'] && 1 === $r['stats']['missing_file'] && 1 === $r['stats']['not_image'] && 1 === $r['stats']['bad_dest'], 'load-images dry-run: 2 ok, 1 missing, 1 not image, 1 bad dest' );
ok( array( 'skipped_svg' => 1 ) === $r['csv_skipped_by_status'], 'load-images: skipped statuses reported' );
ok( ! is_dir( "$UP/uploads/mcity-legacy" ) && 0 === count( glob( "$UP/uploads/*" ) ), 'load-images dry-run: nothing copied, no dir created' );
ok( ! in_array( 'COMMIT', $GLOBALS['wpdb']->queries, true ), 'load-images dry-run: no commit' );
$r = run( function () use ( $cli, $A ) { $cli->load_images( array(), $A + array( 'commit' => true ) ); } );
ok( 2 === $r['stats']['created'] && 0 === $r['stats']['errors'], 'load-images commit: 2 created' );
ok( is_file( "$UP/uploads/mcity-legacy/pic-one.webp" ) && is_file( "$UP/uploads/mcity-legacy/b.webp" ) && ! file_exists( "$UP/uploads/evil.webp" ) && ! file_exists( "$UP/evil.webp" ), 'load-images commit: files copied, nothing outside target' );
ok( in_array( 'COMMIT', $GLOBALS['wpdb']->queries, true ), 'load-images commit: committed' );
$att = array(); foreach ( $S['pmeta'] as $id => $m ) { if ( isset( $m['_mc_legacy_image'] ) ) { $att[ $m['_mc_legacy_image'] ] = $id; } }
ok( isset( $att['pic one.jpg'] ) && isset( $att['b.png'] ) && 'mcity-legacy/pic-one.webp' === $S['pmeta'][ $att['pic one.jpg'] ]['_wp_attached_file'], 'load-images: attachment meta (lower-case key, relative file)' );
ok( ! isset( $S['pmeta'][ $att['b.png'] ]['_thumbnail_id'] ) && 'b.png' === $S['pmeta'][ $att['b.png'] ]['_mc_legacy_image_name'] && 'image/webp' === $S['posts'][ $att['b.png'] ]['post_mime_type'] && array() === $S['pmeta'][ $att['b.png'] ]['_wp_attachment_metadata']['sizes'], 'load-images: webp mime, --sizes=none writes empty sizes' );
$r = run( function () use ( $cli, $A ) { $cli->load_images( array(), $A + array( 'commit' => true ) ); } );
ok( 0 === $r['stats']['created'] && 2 === $r['stats']['exists'], 'load-images: second run idempotent' );
$cnt = count( glob( "$UP/uploads/mcity-legacy/*" ) );
ok( 2 === $cnt, 'load-images: no extra files after re-run' );

// ---------- assign-images ----------
ok( false !== fails( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H, 'target' => 'nope' ) ); } ), 'assign-images: bad --target stops' );
$r = run( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H ) ); } );
ok( in_array( 'ROLLBACK', $GLOBALS['wpdb']->queries, true ) && ! in_array( 'COMMIT', $GLOBALS['wpdb']->queries, true ), 'assign-images dry-run: ROLLBACK only' );
unset( $S['pmeta'][5001]['_thumbnail_id'] ); unset( $S['pmeta'][5002]['_thumbnail_id'] ); unset( $S['meta'][7]['rca_user_avatar'] ); // הדמה לא מבטל טרנזקציה בפועל
$r = run( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H, 'commit' => true ) ); } );
ok( 3 === $r['stats']['seen'] && 3 === $r['stats']['assigned'] && 2 === $r['assigned_by_kind']['article'] && 1 === $r['assigned_by_kind']['expert'], 'assign-images commit: 2 articles + 1 expert' );
ok( $att['pic one.jpg'] === $S['pmeta'][5001]['_thumbnail_id'] && $att['b.png'] === $S['meta'][7]['rca_user_avatar'], 'assign-images: thumbnail and avatar hold attachment IDs' );
$r = run( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H, 'commit' => true ) ); } );
ok( 0 === $r['stats']['assigned'] && 3 === $r['stats']['already'], 'assign-images: second run idempotent' );
$S['pmeta'][5002]['_thumbnail_id'] = 123456; // שיוך ידני קיים
$r = run( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H, 'commit' => true, 'target' => 'articles' ) ); } );
ok( 1 === $r['stats']['kept_existing'] && 123456 === $S['pmeta'][5002]['_thumbnail_id'], 'assign-images: existing manual assignment kept without --force' );
$r = run( function () use ( $cli, $H ) { $cli->assign_images( array(), array( 'allow-host' => $H, 'commit' => true, 'target' => 'articles', 'force' => true ) ); } );
ok( $att['b.png'] === $S['pmeta'][5002]['_thumbnail_id'], 'assign-images: --force overrides' );

// ---------- rewrite-bodies ----------
ok( false !== fails( function () use ( $cli, $H ) { $cli->rewrite_bodies( array(), array( 'allow-host' => $H, 'no-images' => true ) ); } ), 'rewrite-bodies: nothing to do stops' );
file_put_contents( "$UP/brand.txt", "שם ישן\tשם חדש\n" );
$before = $S['posts'][5001]['post_content'];
$r = run( function () use ( $cli, $H, $UP ) { $cli->rewrite_bodies( array(), array( 'allow-host' => $H, 'links' => true, 'brand-rules' => "$UP/brand.txt" ) ); } );
ok( 2 === $r['stats']['changed'] && 0 === $r['stats']['errors'], 'rewrite-bodies dry-run: reports 2 changed' );
ok( in_array( 'ROLLBACK', $GLOBALS['wpdb']->queries, true ) && ! in_array( 'COMMIT', $GLOBALS['wpdb']->queries, true ), 'rewrite-bodies dry-run: ROLLBACK' );
$S['posts'][5001]['post_content'] = $before; $S['posts'][5002]['post_content'] = '<p><img src="/files_media/b.png"></p>'; // הדמה לא מבטל
$r = run( function () use ( $cli, $H, $UP ) { $cli->rewrite_bodies( array(), array( 'allow-host' => $H, 'links' => true, 'brand-rules' => "$UP/brand.txt", 'commit' => true ) ); } );
$c1 = $S['posts'][5001]['post_content'];
ok( false !== strpos( $c1, 'src="/wp-content/uploads/mcity-legacy/pic-one.webp"' ), 'bodies: encoded legacy src replaced by relative upload path' );
ok( false !== strpos( $c1, 'src="/wp-content/uploads/mcity-legacy/b.webp"' ), 'bodies: absolute old-domain src replaced' );
ok( false !== strpos( $c1, '../../files_media/missing.jpg' ) && 1 === $r['unresolved_images_distinct'], 'bodies: unresolved image left as is and reported' );
ok( false !== strpos( $c1, 'href="/files_media/doc.pdf"' ) && 1 === $r['replacements']['non_image_links'], 'bodies: document link untouched' );
ok( false !== strpos( $c1, 'mcity.co.il/?id=60974' ) && false === strpos( $c1, 'href="/second/"' ) && false !== strpos( $c1, 'href="/?id=60999"' ), 'bodies: link to a draft article is not rewritten (not published yet)' );
ok( false !== strpos( $c1, 'שם חדש' ) && false === strpos( $c1, 'שם ישן' ), 'bodies: brand rule applied in text' );
ok( false !== strpos( $S['posts'][5002]['post_content'], '/wp-content/uploads/mcity-legacy/b.webp' ), 'bodies: second article rewritten' );
ok( ! isset( $S['posts'][5001]['post_modified'] ), 'bodies: modified date untouched (direct update)' );
$r = run( function () use ( $cli, $H, $UP ) { $cli->rewrite_bodies( array(), array( 'allow-host' => $H, 'links' => true, 'brand-rules' => "$UP/brand.txt", 'commit' => true ) ); } );
ok( 0 === $r['stats']['changed'] && 2 === $r['stats']['unchanged'], 'bodies: second run idempotent' );
// קישור לכתבה שפורסמה
$S['posts'][5002]['post_status'] = 'publish';
$r = run( function () use ( $cli, $H ) { $cli->rewrite_bodies( array(), array( 'allow-host' => $H, 'links' => true, 'no-images' => true, 'commit' => true ) ); } );
ok( false !== strpos( $S['posts'][5001]['post_content'], 'href="/second/"' ), 'bodies: internal link rewritten once the target is published' );

// ---------- link-related ----------
$r = run( function () use ( $cli, $H ) { $cli->link_related( array(), array( 'allow-host' => $H, 'commit' => true ) ); } );
ok( 2 === $r['stats']['written'] && 1 === $r['stats']['related_missing'], 'link-related: written, one missing legacy id counted' );
ok( '[5002]' === $S['pmeta'][5001]['_mc_related_ids'] && '[5001]' === $S['pmeta'][5002]['_mc_related_ids'], 'link-related: legacy ids resolved to post IDs' );
$r = run( function () use ( $cli, $H ) { $cli->link_related( array(), array( 'allow-host' => $H, 'commit' => true ) ); } );
ok( 0 === $r['stats']['written'] && 2 === $r['stats']['unchanged'], 'link-related: idempotent' );

// ---------- export-redirects ----------
ok( false !== fails( function () use ( $cli, $H ) { $cli->export_redirects( array(), array( 'allow-host' => $H ) ); } ), 'export-redirects: --out required' );
ok( false !== fails( function () use ( $cli, $H, $UP ) { $cli->export_redirects( array(), array( 'allow-host' => $H, 'out' => "$UP/nope" ) ); } ), 'export-redirects: --out must exist' );
$r = run( function () use ( $cli, $H, $UP ) { $cli->export_redirects( array(), array( 'allow-host' => $H, 'out' => "$UP/out", 'images' => true ) ); } );
$ra = file( "$UP/out/redirects-articles.csv", FILE_IGNORE_NEW_LINES );
ok( 'source,target,regex,code' === $ra[0] && in_array( '/?id=60973,/first/,0,301', $ra, true ) && in_array( '/?id=60974,/second/,0,301', $ra, true ), 'redirects: articles CSV uses legacy_url and relative permalink' );
$S['posts'][5002]['post_status'] = 'draft';
$r = run( function () use ( $cli, $H, $UP ) { $cli->export_redirects( array(), array( 'allow-host' => $H, 'out' => "$UP/out" ) ); } );
$ra = file( "$UP/out/redirects-articles.csv", FILE_IGNORE_NEW_LINES );
ok( 1 === $r['stats']['articles_unpublished'] && ! in_array( '/?id=60974,/second/,0,301', $ra, true ), 'redirects: unpublished articles skipped' );
$re = file( "$UP/out/redirects-experts.csv", FILE_IGNORE_NEW_LINES );
ok( in_array( '"/expert/ד״ר כהן",/author/dr-cohen/,0,301', $re, true ), 'redirects: expert Hebrew nicename to author page (quoted CSV)' );
$ri = file( "$UP/out/redirects-images.csv", FILE_IGNORE_NEW_LINES );
ok( $ri && false !== strpos( implode( "\n", $ri ), '/files_media/b.png,/wp-content/uploads/mcity-legacy/b.webp,0,301' ), 'redirects: images CSV maps old file to new' );

// ---------- verify ----------
$users = "$UP/u.jsonl";
file_put_contents( $users, implode( "\n", array_map( 'json_encode', array(
	array( 'key' => 'expert:16', 'kind' => 'expert', 'legacy_id' => 16, 'login' => 'mc_expert_16', 'role' => 'author', 'display_name' => 'א', 'email' => 'a@x.com', 'email_status' => 'unique', 'phone' => '0501234567', 'mc_active' => '1', 'cities' => array( 'modiin' ), 'hold' => array(), 'flags' => array() ),
	array( 'key' => 'expert:17', 'kind' => 'expert', 'legacy_id' => 17, 'login' => 'mc_expert_17', 'role' => 'author', 'display_name' => 'ב', 'hold' => array() ),
) ) ) . "\n" );
$r = run( function () use ( $cli, $H, $UP, $users ) { $cli->verify( array(), array( 'allow-host' => $H, 'users' => $users, 'images-csv' => "$UP/c.csv" ) ); } );
$by = array(); foreach ( $r['checks'] as $c ) { $by[ $c['check'] ] = $c; }
ok( 2 === $by['images_attachments_vs_csv']['detail']['attachments'] && 5 === $by['images_attachments_vs_csv']['detail']['csv_importable'] && false === $by['images_attachments_vs_csv']['ok'], 'verify: attachments (2) vs CSV importable (5, 3 never loaded) flagged' );
ok( true === $by['attachment_files_exist']['ok'], 'verify: attachment files exist on disk' );
ok( true === $by['table_collation_uniform']['ok'], 'verify: uniform collation passes' );
ok( false === $by['bodies_still_pointing_to_files_media']['ok'] && 1 === $by['bodies_still_pointing_to_files_media']['detail']['articles'], 'verify: body still pointing to /files_media/ (unresolved + pdf) flagged' );
$S['collations'][] = array( 'c' => 'utf8mb4_uca1400_ai_ci', 'n' => 3 );
$r = run( function () use ( $cli, $H ) { $cli->verify( array(), array( 'allow-host' => $H ) ); } );
$by = array(); foreach ( $r['checks'] as $c ) { $by[ $c['check'] ] = $c; }
ok( false === $by['table_collation_uniform']['ok'], 'verify: mixed collations flagged' );
unlink( "$UP/uploads/mcity-legacy/b.webp" );
$r = run( function () use ( $cli, $H ) { $cli->verify( array(), array( 'allow-host' => $H ) ); } );
$by = array(); foreach ( $r['checks'] as $c ) { $by[ $c['check'] ] = $c; }
ok( false === $by['attachment_files_exist']['ok'] && 1 === $by['attachment_files_exist']['detail']['missing_on_disk'], 'verify: missing file on disk flagged' );
file_put_contents( "$UP/uploads/mcity-legacy/b.webp", $tiny );

// ---------- sync-cards ----------
$cards = 'https://cards.example.test';
ok( false !== fails( function () use ( $cli, $H ) { $cli->sync_cards( array(), array( 'allow-host' => $H ) ); } ), 'sync-cards: --cards-url required (no MCB_CARDS_URL)' );
ok( false !== fails( function () use ( $cli, $H ) { $cli->sync_cards( array(), array( 'allow-host' => $H, 'cards-url' => 'http://cards.example.test' ) ); } ), 'sync-cards: http rejected' );
ok( false !== fails( function () use ( $cli, $H ) { $cli->sync_cards( array(), array( 'allow-host' => $H, 'cards-url' => 'https://x.test/path' ) ); } ), 'sync-cards: URL with path rejected' );
$r = run( function () use ( $cli, $H, $cards ) { $cli->sync_cards( array(), array( 'allow-host' => $H, 'cards-url' => $cards, 'circles' => true ) ); } );
ok( 'PLAN (no network)' === $r['mode'] && 2 === $r['experts'] && 0 === count( $S['http'] ), 'sync-cards plan: no requests; eligible = 2 (networking excluded)' );
ok( false !== fails( function () use ( $cli, $H, $cards ) { $cli->sync_cards( array(), array( 'allow-host' => $H, 'cards-url' => $cards, 'commit' => true ) ); } ) && 0 === count( $S['http'] ), 'sync-cards: --commit without --cards-site-confirmed stops, no requests' );
$sync = new TestSync();
$r = run( function () use ( $sync, $H, $cards, $UP ) { $sync->run( array(), array( 'allow-host' => $H, 'cards-url' => $cards, 'commit' => true, 'cards-site-confirmed' => true, 'circles' => true, 'delay' => 5, 'report' => "$UP/sync.json" ) ); } );
ok( 3 === count( $S['http'] ) && 'circles' === ( isset( $S['http'][0]['body']['circles'] ) ? 'circles' : 'id' ) && 7 === $S['http'][1]['body']['id'] && 9 === $S['http'][2]['body']['id'], 'sync-cards: circles first, then each expert id' );
ok( $cards . '/wp-json/mcity-cards/v1/refresh' === $S['http'][1]['url'] && 'MCITY-Cards/1.0' === $S['http'][1]['ua'], 'sync-cards: endpoint and user-agent as the bridge' );
ok( array( 60, 60 ) === array_slice( $S['pauses'], 0, 2 ) && 2 === count( $S['pauses'] ), 'sync-cards: delay clamped to 60s, none after the last call' );
ok( 1 === $r['stats']['created'] && 1 === $r['stats']['failed'] && 2 === $r['stats']['sent'], 'sync-cards: report counts created and failed' );
$S['http'] = array();
$r = run( function () use ( $sync, $H, $cards, $UP ) { $sync->run( array(), array( 'allow-host' => $H, 'cards-url' => $cards, 'commit' => true, 'cards-site-confirmed' => true, 'retry' => "$UP/sync.json" ) ); } );
ok( 1 === count( $S['http'] ) && 9 === $S['http'][0]['body']['id'], 'sync-cards --retry: only the failed id is re-sent' );

// ניקוי
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $UP, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ) { $f->isDir() ? rmdir( $f ) : unlink( $f ); }
rmdir( $UP );

echo $fail ? "FAILED: $fail of $n checks\n" : "OK: $n checks passed\n";
exit( $fail ? 1 : 0 );
