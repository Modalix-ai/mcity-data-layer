<?php
/**
 * בדיקת עשן לקוד שכותב לוורדפרס, מול דמה של וורדפרס, WP-CLI ו-ACF בזיכרון.
 * תופסת שגיאות ריצה (משתנה לא מוגדר, שם פונקציה שגוי, לוגיקת ניסיון/כתיבה). לא תחליף ל-T2: היא לא יודעת איך ACF ווורדפרס מתנהגים באמת.
 *
 * הרצה (משורש הפרויקט):  php tests/migration/loader/loader-smoke-test.php
 */

require __DIR__ . '/wp-stubs.php';

require __DIR__ . '/../../../src/migration/loader/mcity-loader.php';

$fail = 0; $n = 0;
function ok( $c, $m ) { global $fail, $n; $n++; if ( ! $c ) { $fail++; echo "FAIL: $m\n"; } }
function fails( $fn ) { try { $fn(); return false; } catch ( WP_CLI_Fail $e ) { return $e->getMessage(); } }

// קובץ קלט קטן: מומחה, כותב, מעגל, hold
$tmp = tempnam( sys_get_temp_dir(), 'mcl' );
$recs = array(
	array( 'key' => 'expert:1', 'kind' => 'expert', 'legacy_id' => 1, 'bio' => 'say "hi" a\\b', 'login' => 'mc_expert_1', 'role' => 'author', 'display_name' => 'א', 'email' => 'a@x.com', 'email_status' => 'unique', 'phone' => '0501234567', 'mc_active' => '1', 'cities' => array( 'modiin', 'nowhere' ), 'hold' => array(), 'flags' => array() ),
	array( 'key' => 'writer:1', 'kind' => 'contributor', 'legacy_id' => 1, 'login' => 'mc_writer_1', 'role' => 'contributor', 'display_name' => 'ב', 'email' => '', 'hold' => array() ),
	array( 'key' => 'expert:2', 'kind' => 'circle', 'login' => 'mc_expert_2', 'role' => 'author', 'display_name' => 'מעגל', 'hold' => array() ),
	array( 'key' => 'expert:3', 'kind' => 'expert', 'login' => 'mc_expert_3', 'role' => 'author', 'display_name' => 'ג', 'hold' => array( 'not_an_expert' ) ),
);
file_put_contents( $tmp, implode( "\n", array_map( 'json_encode', $recs ) ) . "\n" );
$cli = new MCity_Command();

// מארח שגוי או חסר
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp ) ); } ), 'missing --allow-host stops' );
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'example.com' ) ); } ), 'wrong host stops' );

// ריצת ניסיון: ROLLBACK, והדוח נכון
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il' ) );
$q = $wpdb->queries;
ok( in_array( 'START TRANSACTION', $q, true ) && in_array( 'ROLLBACK', $q, true ) && ! in_array( 'COMMIT', $q, true ), 'dry-run rolls back' );
$report = json_decode( implode( "\n", array_filter( WP_CLI::$log, function ( $l ) { return '{' === ( $l[0] ?? '' ); } ) ), true );
ok( 2 === $report['stats']['created'] && 0 === $report['stats']['errors'], 'created 2 (expert + contributor)' );
$desc_ok = false; foreach ( $GLOBALS['S']['users'] as $u ) { if ( isset( $u['description'] ) && false !== strpos( $u['description'], 'say "hi" a\\b' ) ) { $desc_ok = true; } }
ok( $desc_ok, 'users: description with quotes and backslash survives wp_insert_user (wp_slash)' );
ok( 1 === ( $report['skipped']['circle_pending_X20'] ?? 0 ) && 1 === ( $report['skipped']['hold:not_an_expert'] ?? 0 ), 'skips counted' );
ok( array( 'nowhere' => true ) === $report['city_slugs_missing'], 'missing city slug reported' );
ok( true === ( $GLOBALS['S']['flushed'] ?? false ), 'cache flushed after end' );

// מחרוזות בערים אחרי שה-ACF המיר למספרים
$eid = array_search( 'expert:1', array_column( $GLOBALS['S']['meta'], '_mc_legacy_key' ) );
$ids = array_keys( $GLOBALS['S']['meta'] );
$expert_id = null;
foreach ( $GLOBALS['S']['meta'] as $id => $m ) { if ( ( $m['_mc_legacy_key'] ?? '' ) === 'expert:1' ) { $expert_id = $id; } }
ok( null !== $expert_id && mcl_is_string_id_array( $GLOBALS['S']['meta'][ $expert_id ]['mcity_cities'] ), 'cities forced to strings when ACF casts to int' );
ok( '0501234567' === $GLOBALS['S']['meta'][ $expert_id ]['phone'], 'phone string preserved' );

// כתיבה אמיתית ואז הרצה חוזרת: אידמפוטנטי
$wpdb->queries = array();
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il', 'commit' => true ) );
ok( in_array( 'COMMIT', $wpdb->queries, true ), '--commit commits' );
$cnt = count( $GLOBALS['S']['users'] );
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il', 'commit' => true ) );
ok( count( $GLOBALS['S']['users'] ) === $cnt, 'second run creates no duplicates' );

// שעות פעילות ריקות נכתבות פעם אחת ולא נדרסות בהרצה חוזרת (המעצב: ריק במקום ברירת המחדל של הכרטיס)
ok( '' === $GLOBALS['S']['meta'][ $expert_id ]['bc_hours_mon_from'] && '0' === $GLOBALS['S']['meta'][ $expert_id ]['bc_hours_sat_closed'], 'hours: empty defaults written on create' );
$GLOBALS['S']['meta'][ $expert_id ]['bc_hours_mon_from'] = '08:00:00'; // הלקוח מילא ידנית
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il', 'commit' => true ) );
ok( '08:00:00' === $GLOBALS['S']['meta'][ $expert_id ]['bc_hours_mon_from'], 'hours: a re-run does not overwrite a value filled in by hand' );

// לא InnoDB: ניסיון מסרב
$wpdb->engine = 'MyISAM';
ok( false !== fails( function () use ( $cli, $tmp ) { $cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => 'mcityportal.ussl.co.il' ) ); } ), 'dry-run refuses MyISAM' );
$wpdb->engine = 'InnoDB';

// probe: קורא ולא כותב
$wpdb->queries = array();
$cli->probe( array(), array( 'allow-host' => 'mcityportal.ussl.co.il' ) );
ok( ! array_filter( $wpdb->queries, function ( $x ) { return preg_match( '/^(INSERT|UPDATE|DELETE|START|COMMIT|ROLLBACK)/i', $x ); } ), 'probe issues no write or transaction queries' );
$jl = array_values( array_filter( WP_CLI::$log, function ( $l ) { return '{' === ( $l[0] ?? '' ); } ) );
$probe_json = json_decode( end( $jl ), true );
ok( isset( $probe_json['mct_topics'], $probe_json['forward_coverage'] ) && 84 === $probe_json['forward_coverage']['combinations'], 'probe: dumps mct_cities and mct_topics and checks 14x6 combinations' );
ok( in_array( 'haifa', $probe_json['our_slugs_unknown_to_mct']['cities'], true ) && array() === $probe_json['our_slugs_unknown_to_mct']['topics'], 'probe: reports unknown cities, and all six topics are known after the key mapping' );
ok( 'consumption' === $probe_json['topic_key_map']['local-consumption'], 'probe: prints the topic key map' );
ok( 14 === $probe_json['city_slugs_checked'], 'probe: checks all 14 city slugs without domains.json' );

// T2 על הדמה: חייב לרוץ עד הסוף ולבטל תמיד
$wpdb->queries = array();
try { $cli->t2( array(), array( 'allow-host' => 'mcityportal.ussl.co.il' ) ); } catch ( WP_CLI_Fail $e ) { echo 'T2 stopped: ' . $e->getMessage() . "\n"; }
ok( in_array( 'ROLLBACK', $wpdb->queries, true ) && ! in_array( 'COMMIT', $wpdb->queries, true ), 'T2 always rolls back and never commits' );
$t2log = implode( "\n", WP_CLI::$log );
if ( getenv( 'SHOW_T2' ) ) { echo $t2log, "\n"; }
ok( false !== strpos( $t2log, 'T2-1 users without email' ) && false !== strpos( $t2log, 'T2-8 mail blocked' ), 'T2 reached its last tests' );


// ======================== טוען כתבות ========================
$base = array( 'kind' => 'article', 'status' => 'publish', 'title' => 'כותרת', 'content' => '<p>גוף \"ציטוט\" a\\b</p>', 'excerpt' => 'תקציר', 'slug' => 'כותרת',
	'post_date' => '2015-08-27 10:16:15', 'post_date_gmt' => '2015-08-27 07:16:15', 'post_modified' => '2016-01-01 10:00:00', 'post_modified_gmt' => '2016-01-01 08:00:00',
	'cities' => array( 'modiin' ), 'topics' => array( 'news' ), 'topic_primary' => 'news', 'legacy_sections' => array( array( 'id' => 14, 'kind' => 'news', 'name' => 'חדשות' ) ),
	'hold' => array(), 'flags' => array(), 'refs' => array() );
$arts = array(
	array_merge( $base, array( 'key' => 'article:1', 'legacy_id' => 1, 'author' => 'expert:1' ) ),
	array_merge( $base, array( 'key' => 'article:2', 'legacy_id' => 2, 'author' => 'writer:1', 'status' => 'draft' ) ),
	array_merge( $base, array( 'key' => 'article:3', 'legacy_id' => 3, 'author' => 'staff:mcity' ) ),
	array_merge( $base, array( 'key' => 'article:4', 'legacy_id' => 4, 'author' => 'staff:marketing' ) ),
	array_merge( $base, array( 'key' => 'article:5', 'legacy_id' => 5, 'author' => 'expert:1', 'hold' => array( 'section_excluded' ) ) ),
	array_merge( $base, array( 'key' => 'article:6', 'legacy_id' => 6, 'author' => 'expert:99' ) ),
	array_merge( $base, array( 'key' => 'article:7', 'legacy_id' => 7, 'author' => 'expert:1', 'status' => 'pending' ) ),
);
$atmp = tempnam( sys_get_temp_dir(), 'mca' );
file_put_contents( $atmp, implode( "\n", array_map( 'json_encode', $arts ) ) . "\n" );
$H = 'mcityportal.ussl.co.il';
$last_report = function () { $l = array_values( array_filter( WP_CLI::$log, function ( $x ) { return '{' === ( $x[0] ?? '' ); } ) ); return json_decode( end( $l ), true ); };
$reset_posts = function () { $GLOBALS['S']['posts'] = array(); $GLOBALS['S']['pmeta'] = array(); $GLOBALS['S']['next_post'] = 5000; };
$reset_posts();

ok( false !== fails( function () use ( $cli, $atmp ) { $cli->load_articles( array(), array( 'file' => $atmp ) ); } ), 'articles: missing --allow-host stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'oops' ) ); } ), 'articles: bad --staff-map stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=nobody' ) ); } ), 'articles: unknown staff user stops' );
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'since' => 'yesterday' ) ); } ), 'articles: bad --since stops' );

$wpdb->queries = array();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi' ) );
$r = $last_report();
ok( in_array( 'ROLLBACK', $wpdb->queries, true ) && ! in_array( 'COMMIT', $wpdb->queries, true ), 'articles dry-run rolls back' );
ok( 7 === $r['stats']['seen'] && 3 === $r['stats']['created'] && 0 === $r['stats']['errors'], 'articles: 3 created (expert, writer, mapped staff)' );
ok( 1 === ( $r['skipped']['staff_author_unmapped:staff:marketing'] ?? 0 ) && 1 === ( $r['skipped']['author_user_missing'] ?? 0 ) && 1 === ( $r['skipped']['hold:section_excluded'] ?? 0 ) && 1 === ( $r['skipped']['bad_status:pending'] ?? 0 ), 'articles: skips (unmapped staff, missing author, hold, pending)' );
ok( 3 === $r['terms']['forward_written'] && 3 === $r['terms']['reverse_ok'] && 0 === $r['terms']['reverse_mismatch'], 'articles: terms through mct_forward and round trip ok' );
ok( false === $GLOBALS['S']['kses'], 'articles: kses filters removed' );
ok( defined( 'WP_IMPORTING' ), 'articles: WP_IMPORTING defined' );
ok( array( 'article:6 ← expert:99' ) === $r['author_missing_examples'], 'articles: missing author example listed' );

// תוכן ומטא אחרי הלוך-חזור של לוכסנים, תאריכים, ושהמשתמש של הצוות הוא המשתמש הממופה
$pid1 = array_search( 'article:1', array_column( $GLOBALS['S']['pmeta'], '_mc_legacy_key' ) );
$ids  = array_keys( $GLOBALS['S']['pmeta'] );
$byk  = array(); foreach ( $GLOBALS['S']['pmeta'] as $id => $m ) { $byk[ $m['_mc_legacy_key'] ] = $id; }
ok( $base['content'] === $GLOBALS['S']['posts'][ $byk['article:1'] ]['post_content'], 'articles: content with backslashes survives wp_slash round trip' );
ok( mcl_json( $base['legacy_sections'] ) === $GLOBALS['S']['pmeta'][ $byk['article:1'] ]['_mc_legacy_sections'], 'articles: json meta survives round trip' );
ok( 'תקציר' === $GLOBALS['S']['pmeta'][ $byk['article:1'] ]['_yoast_wpseo_metadesc'], 'articles: yoast description written' );
ok( '2016-01-01 10:00:00' === $GLOBALS['S']['posts'][ $byk['article:1'] ]['post_modified'], 'articles: post_modified rewritten after insert' );
ok( 7 === $GLOBALS['S']['posts'][ $byk['article:3'] ]['post_author'], 'articles: staff:mcity written under the mapped user' );
ok( 'draft' === $GLOBALS['S']['posts'][ $byk['article:2'] ]['post_status'] && ! in_array( 'pending', array_column( $GLOBALS['S']['posts'], 'post_status' ), true ), 'articles: no pending posts' );
ok( 'ping_status' && 'closed' === $GLOBALS['S']['posts'][ $byk['article:1'] ]['ping_status'], 'articles: pingbacks closed' );
ok( array( array( 'modiin' ), array( 'news' ) ) === $GLOBALS['S']['last_forward'], 'articles: mct_forward called with slug lists' );
$mt_arts = array( array_merge( $base, array( 'key' => 'article:20', 'legacy_id' => 20, 'author' => 'expert:1', 'cities' => array( 'modiin', 'ashdod' ), 'topics' => array( 'local-consumption', 'body-and-soul', 'culture-and-leisure', 'parents-and-children', 'relationships', 'news' ), 'topic_primary' => 'local-consumption' ) ) );
$mtmp = tempnam( sys_get_temp_dir(), 'mcm' ); file_put_contents( $mtmp, json_encode( $mt_arts[0] ) . "\n" );
$cli->load_articles( array(), array( 'file' => $mtmp, 'allow-host' => $H ) );
ok( array( 'consumption', 'news', 'parents-children', 'relationships', 'body-soul', 'culture' ) === array_values( array_unique( array_merge( array( 'consumption', 'news', 'parents-children', 'relationships', 'body-soul', 'culture' ) ) ) ) && 6 === count( $GLOBALS['S']['last_forward'][1] ) && ! array_diff( $GLOBALS['S']['last_forward'][1], array( 'consumption', 'news', 'parents-children', 'relationships', 'body-soul', 'culture' ) ), 'articles: our topic slugs are translated to the designer keys before mct_forward' );

// כתיבה אמיתית אחרי "ביטול" (הדמה לא מבטלת, לכן מאפסים), הרצה חוזרת, ו---update
$reset_posts();
$wpdb->queries = array();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true, 'batch' => 2 ) );
ok( in_array( 'COMMIT', $wpdb->queries, true ), 'articles: --commit commits' );
ok( 2 <= count( array_filter( $wpdb->queries, function ( $q ) { return 'COMMIT' === $q; } ) ), 'articles: commits in batches' );
$cnt = count( $GLOBALS['S']['posts'] );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true ) );
$r = $last_report();
ok( $cnt === count( $GLOBALS['S']['posts'] ) && 3 === $r['stats']['exists_skipped'] && 0 === $r['stats']['created'], 'articles: second run creates nothing (idempotent, existing skipped)' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'commit' => true, 'update' => true ) );
$r = $last_report();
ok( $cnt === count( $GLOBALS['S']['posts'] ) && 3 === $r['stats']['updated'], 'articles: --update refreshes existing without duplicates' );

// --since, --offset, --limit
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'since' => '2017-01-01' ) );
ok( 0 === $last_report()['stats']['seen'], 'articles: --since filters old records' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'since' => '2016-01-01' ) );
ok( 7 === $last_report()['stats']['seen'], 'articles: --since keeps records modified on that date' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'offset' => 5, 'limit' => 1 ) );
ok( 1 === $last_report()['stats']['seen'], 'articles: --offset and --limit' );
$reset_posts();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true ) );
ok( 0 === $last_report()['terms']['forward_written'], 'articles: --skip-terms writes no categories' );

// קטגוריות שנכתבות בצורה לא מוכרת: לא כותבים, ומדווחים
$wpdb->queries = array();
$wpdb->engine = 'MyISAM';
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H ) ); } ), 'articles: dry-run refuses MyISAM' );
$wpdb->engine = 'InnoDB';
ok( false !== fails( function () use ( $cli, $atmp, $H ) { $cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'limit' => 9999 ) ); } ), 'articles: dry-run limit above 5000 refused' );

// שלמות: מה שנשמר מול מה שנשלח, וסיווג שינויי slug
$long = str_repeat( 'א', 40 );
$ix = array( array_merge( $base, array( 'key' => 'article:30', 'legacy_id' => 30, 'author' => 'expert:1', 'content' => '<p>MUTATE_ME</p>', 'slug' => $long ) ), array_merge( $base, array( 'key' => 'article:31', 'legacy_id' => 31, 'author' => 'expert:1' ) ) );
$ixf = tempnam( sys_get_temp_dir(), 'mci' ); file_put_contents( $ixf, implode( "\n", array_map( 'json_encode', $ix ) ) . "\n" );
$reset_posts();
$cli->load_articles( array(), array( 'file' => $ixf, 'allow-host' => $H, 'skip-terms' => true ) );
$r = $last_report();
ok( 1 === ( $r['stored_differs_from_sent']['post_content'] ?? 0 ) && 1 === count( $r['stored_differs_examples'] ) && 'article:30' === $r['stored_differs_examples'][0]['key'], 'articles: content changed by a filter is reported with an example' );
ok( 1 === ( $r['slug_changes']['truncated'] ?? 0 ), 'articles: a truncated slug is classified' );
$reset_posts();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true ) );
ok( array() === $last_report()['stored_differs_from_sent'], 'articles: clean articles report no integrity differences' );

// --draft-only: כתיבה אמיתית כטיוטה בלבד
$reset_posts();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true, 'draft-only' => true, 'commit' => true ) );
ok( 3 === count( $GLOBALS['S']['posts'] ) && array( 'draft' ) === array_values( array_unique( array_column( $GLOBALS['S']['posts'], 'post_status' ) ) ), 'articles: --draft-only writes every article as a draft' );
ok( true === $last_report()['args']['draft_only'], 'articles: report shows draft_only' );

// תקציב זמן והמשכיות (למריץ הרשת): עוצר בלי לאבד רשומה, ומחזיר מאיפה להמשיך
$reset_posts();
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'max-seconds' => 0.000001, 'skip-terms' => true ) );
$r = $last_report();
ok( false === $r['finished'] && 0 === $r['stats']['seen'] && 0 === $r['next_offset'], 'articles: time budget stops before reading a record, nothing lost' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true, 'limit' => 3 ) );
$r = $last_report();
ok( false === $r['finished'] && 3 === $r['next_offset'], 'articles: limit reached means not finished, resume from line 3' );
$cli->load_articles( array(), array( 'file' => $atmp, 'allow-host' => $H, 'staff-map' => 'staff:mcity=kobi', 'skip-terms' => true, 'offset' => 3 ) );
$r = $last_report();
ok( true === $r['finished'] && 7 === $r['next_offset'] && 4 === $r['stats']['seen'], 'articles: resume from offset finishes at line 7' );
$cli->load_users( array(), array( 'file' => $tmp, 'allow-host' => $H, 'offset' => 1 ) );
$ur = $last_report();
ok( 3 === $ur['stats']['seen'] && true === $ur['finished'] && 4 === $ur['next_offset'], 'users: --offset skips lines and reports next_offset' );

echo $fail ? "$fail of $n checks FAILED\n" : "OK: $n checks passed\n";
exit( $fail ? 1 : 0 );
