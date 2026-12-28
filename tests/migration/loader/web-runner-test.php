<?php
/**
 * בדיקת עשן למריץ מסך הניהול (mcity-web-runner.php) עם פקודות התמונות והסיום, בלי WP-CLI (כמו בשרת SPD).
 * הרצה (משורש הפרויקט):  php tests/migration/loader/web-runner-test.php
 */

putenv( 'MC_WEB=1' );
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/wp-stubs-media.php';

$GLOBALS['opts'] = array();
function add_action() {}
function add_option( $k, $v, $d = '', $a = 'yes' ) { if ( isset( $GLOBALS['opts'][ $k ] ) ) { return false; } $GLOBALS['opts'][ $k ] = $v; return true; }
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }

define( 'MCITY_IMPORT_DIR', $UP . '/import' );
mkdir( MCITY_IMPORT_DIR . '/images', 0777, true );

require __DIR__ . '/../../../src/migration/loader/mcity-web-runner.php';

$fail = 0; $n = 0;
function ok( $c, $m ) { global $fail, $n; $n++; if ( ! $c ) { $fail++; echo "FAIL: $m\n"; } }

$tiny = base64_decode( 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==' );
file_put_contents( MCITY_IMPORT_DIR . '/images/pic.webp', $tiny );
file_put_contents( MCITY_IMPORT_DIR . '/imgs.csv', "file,dest,status\nPic.jpg,pic.webp,ok\n" );
file_put_contents( MCITY_IMPORT_DIR . '/rules.txt', "א\tב\n" );
file_put_contents( $UP . '/secret.csv', "file,dest,status\nPic.jpg,pic.webp,ok\n" );
$S = &$GLOBALS['S'];
$S['posts'][5001] = array( 'ID' => 5001, 'post_status' => 'publish', 'post_name' => 'first', 'post_content' => '<p><img src="/files_media/Pic.jpg"> א</p>' );
$S['pmeta'][5001] = array( '_mc_legacy_key' => 'article:10', '_mc_legacy_url' => '60973', '_mc_legacy_image_file' => 'Pic.jpg', '_mc_legacy_related' => '[]' );
$S['next_post'] = 6000;

ok( 'פקודה לא מוכרת.' === MCity_Web_Runner::handle( array( 'command' => 'sync-cards' ) )['error'], 'runner: sync-cards (network) is not available from the screen' );
ok( 'פקודה לא מוכרת.' === MCity_Web_Runner::handle( array( 'command' => 'export-redirects' ) )['error'], 'runner: export-redirects not available from the screen' );
ok( '' !== MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => '../secret.csv' ) )['error'], 'runner: path traversal in csv name rejected' );
ok( '' !== MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'missing.csv' ) )['error'], 'runner: csv not in the import dir rejected' );
ok( '' !== MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'imgs.jsonl' ) )['error'], 'runner: wrong extension rejected' );
ok( '' !== MCity_Web_Runner::handle( array( 'command' => 'rewrite-bodies', 'brand_rules' => '../x.txt' ) )['error'], 'runner: brand rules name must come from the dir list' );

$r = MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'imgs.csv' ) );
ok( $r['ok'] && 1 === $r['report']['stats']['would_create'] && 0 === count( glob( "$UP/uploads/*" ) ), 'runner: load-images dry-run reports, copies nothing' );
$r = MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'imgs.csv', 'commit' => '1', 'confirm' => 'mcityportal.ussl.co.il' ) );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'MCITY_RUNNER_ALLOW_COMMIT' ), 'runner: commit blocked without the wp-config constant' );
define( 'MCITY_RUNNER_ALLOW_COMMIT', true );
$r = MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'imgs.csv', 'commit' => '1', 'confirm' => 'wrong.example' ) );
ok( ! $r['ok'] && false !== strpos( $r['error'], 'mcityportal.ussl.co.il' ), 'runner: commit needs the typed domain' );
$r = MCity_Web_Runner::handle( array( 'command' => 'load-images', 'file' => 'imgs.csv', 'commit' => '1', 'confirm' => 'McityPortal.ussl.co.il' ) );
ok( $r['ok'] && 1 === $r['report']['stats']['created'] && true === $r['finished'] && is_file( "$UP/uploads/mcity-legacy/pic.webp" ), 'runner: load-images commit creates the attachment' );
$r = MCity_Web_Runner::handle( array( 'command' => 'assign-images', 'target' => 'articles', 'commit' => '1', 'confirm' => 'mcityportal.ussl.co.il' ) );
ok( $r['ok'] && 1 === $r['report']['stats']['assigned'] && ! empty( $S['pmeta'][5001]['_thumbnail_id'] ), 'runner: assign-images commit' );
$r = MCity_Web_Runner::handle( array( 'command' => 'rewrite-bodies', 'brand_rules' => 'rules.txt', 'commit' => '1', 'confirm' => 'mcityportal.ussl.co.il' ) );
ok( $r['ok'] && 1 === $r['report']['stats']['changed'] && false !== strpos( $S['posts'][5001]['post_content'], '/wp-content/uploads/mcity-legacy/pic.webp' ) && false !== strpos( $S['posts'][5001]['post_content'], 'ב' ), 'runner: rewrite-bodies with a brand rule file from the list' );
$r = MCity_Web_Runner::handle( array( 'command' => 'link-related', 'commit' => '1', 'confirm' => 'mcityportal.ussl.co.il' ) );
ok( $r['ok'] && true === $r['finished'], 'runner: link-related runs' );
ok( ! isset( $GLOBALS['opts'][ MCity_Web_Runner::LOCK ] ), 'runner: lock released after each run' );
$log = file( MCITY_IMPORT_DIR . '/runner-log.jsonl', FILE_IGNORE_NEW_LINES );
ok( $log && false === strpos( implode( '', $log ), 'secret' ) && false === strpos( implode( '', $log ), 'Pic.jpg' ), 'runner: journal keeps no file contents or image names' );

foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $UP, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ) { $f->isDir() ? rmdir( $f ) : unlink( $f ); }
rmdir( $UP );
echo $fail ? "FAILED: $fail of $n checks\n" : "OK: $n checks passed\n";
exit( $fail ? 1 : 0 );
