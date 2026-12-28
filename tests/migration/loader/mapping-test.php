<?php
/**
 * בדיקת המיפוי הטהור בלי וורדפרס.
 *
 * הרצה (מתוך src/migration/loader):
 *   php tests/migration/loader/mapping-test.php   (משורש הפרויקט)
 *   MC_USERS_JSONL=/path/users.jsonl php tests/migration/loader/mapping-test.php     # כולל ספירות מול פלט ההגירה האמיתי (מחוץ לריפו)
 */

require __DIR__ . '/../../../src/migration/loader/mcity-mapping.php';

$fail = 0;
$n    = 0;
function check( $cond, $msg ) {
	global $fail, $n;
	$n++;
	if ( ! $cond ) {
		$fail++;
		echo "FAIL: $msg\n";
	}
}

$expert = array(
	'key' => 'expert:16', 'kind' => 'expert', 'legacy_id' => 16, 'login' => 'mc_expert_16', 'nicename' => 'אסתר-גנן', 'role' => 'author',
	'display_name' => 'אסתר גנן', 'first_name' => null, 'last_name' => null, 'email' => 'St.Ganan@Gmail.com', 'email_status' => 'unique',
	'phone' => '0528469288', 'profession' => 'קלינאות תקשורת', 'address' => null, 'url_business_card' => null, 'facebook' => 'https://fb.example/x',
	'bio' => null, 'short_description' => 'קלינאית תקשורת', 'mc_active' => '1', 'mc_subscription_end' => '20280830',
	'cities' => array( 'modiin', 'ashdod', 'modiin' ), 'national' => false, 'author_categories' => array( array( 'field' => 'x' ) ),
	'avatar_file' => '/files_media/a.jpg', 'minisite' => array( 'url' => 'מוסדות' ), 'hold' => array(), 'flags' => array(),
);

// 1. מומחה רגיל
$p = mcl_plan_user( $expert );
check( 'load' === $p['action'], 'expert loads' );
check( 'st.ganan@gmail.com' === $p['user']['user_email'], 'email lowercased' );
check( 'mc_expert_16' === $p['user']['user_login'] && 'author' === $p['user']['role'], 'login and role' );
check( '0528469288' === $p['acf']['phone'] && is_string( $p['acf']['phone'] ), 'phone stays a string with leading zero' );
check( '1' === $p['acf']['mc_active'] && '20280830' === $p['acf']['mc_subscription_end'], 'active and subscription' );
check( array( 'ashdod', 'modiin' ) === $p['city_slugs'], 'cities unique and sorted' );
check( 'קלינאית תקשורת' === $p['user']['description'], 'description falls back to short_description when bio is empty' );
check( ! isset( $p['meta']['_mc_legacy_short_description'] ), 'short_description kept in meta only when bio exists' );
check( 'expert:16' === $p['meta']['_mc_legacy_key'] && '16' === $p['meta']['_mc_legacy_id'], 'legacy meta' );
check( isset( $p['meta']['facebook'] ) && isset( $p['meta']['_mc_legacy_minisite'] ) && isset( $p['meta']['_mc_legacy_avatar_file'] ), 'private meta kept' );
check( in_array( 'banners_not_written_X23', $p['notes'], true ) && in_array( 'author_category_unmapped', $p['notes'], true ), 'notes for pending decisions' );
check( ! array_key_exists( 'user_pass', $p['user'] ), 'mapping never sets a password (the loader generates it)' );
foreach ( array_keys( $p['acf'] ) as $name ) {
	check( isset( MCL_FIELD_KEYS[ $name ] ), "acf name $name has a field key" );
}

// 1א. שעות פעילות ריקות ורשתות חברתיות (27.12)
check( '' === $p['meta_defaults']['bc_hours_sun_from'] && '' === $p['meta_defaults']['bc_hours_sat_to'] && 14 + 1 === count( $p['meta_defaults'] ), 'hours: from/to empty for 7 days, plus sat closed' );
check( '0' === $p['meta_defaults']['bc_hours_sat_closed'] && ! isset( $p['meta_defaults']['bc_hours_sun_closed'] ), 'hours: closed=0 only for Saturday' );
check( ! isset( $p['meta']['instagram'] ) && ! isset( $p['meta']['linkedin'] ) && ! isset( $p['meta']['youtube'] ), 'social: missing values are not written' );
$with_social = array_merge( $expert, array( 'instagram' => 'https://www.instagram.com/x/', 'linkedin' => 'https://il.linkedin.com/in/x', 'youtube' => 'https://youtube.com/@x', 'tiktok' => 'https://tiktok.com/@x', 'whatsapp' => '052-1234567', 'user_url' => 'https://x.example' ) );
$ps = mcl_plan_user( $with_social );
check( 'https://www.instagram.com/x/' === $ps['meta']['instagram'] && 'https://il.linkedin.com/in/x' === $ps['meta']['linkedin'] && 'https://youtube.com/@x' === $ps['meta']['youtube'], 'social: instagram, linkedin, youtube written as Yoast usermeta' );
check( 'https://tiktok.com/@x' === $ps['meta']['bc_tiktok'] && '052-1234567' === $ps['meta']['bc_whatsapp'] && 'https://x.example' === $ps['user']['user_url'], 'social: tiktok, whatsapp and user_url' );
$pc = mcl_plan_user( array( 'key' => 'writer:1', 'kind' => 'contributor', 'login' => 'w1', 'role' => 'contributor', 'display_name' => 'כותב', 'hold' => array() ) );
check( empty( $pc['meta_defaults'] ), 'contributors get no card fields' );

// 2. bio קיים: בו משתמשים, ו-short נשמר כמטא
$e2 = $expert;
$e2['bio'] = 'ביוגרפיה ארוכה';
$p = mcl_plan_user( $e2 );
check( 'ביוגרפיה ארוכה' === $p['user']['description'] && isset( $p['meta']['_mc_legacy_short_description'] ), 'bio wins, short kept in meta' );

// 3. אימייל משותף: בלי אימייל
$e3 = $expert;
$e3['email_status'] = 'shared';
$e3['email']        = null;
$p = mcl_plan_user( $e3 );
check( '' === $p['user']['user_email'] && in_array( 'no_email', $p['notes'], true ), 'shared email stays empty with a note' );
$e3['email_status'] = 'shared';
$e3['email']        = 'shared@example.com';
$p = mcl_plan_user( $e3 );
check( '' === $p['user']['user_email'], 'a non-unique email is never written even if present in the record' );

// 4. לא פעיל
$e4 = $expert;
$e4['mc_active'] = '0';
check( '0' === mcl_plan_user( $e4 )['acf']['mc_active'], 'inactive written as 0' );
$e4['mc_active'] = '';
check( '1' === mcl_plan_user( $e4 )['acf']['mc_active'], 'empty active means 1 (docs/10)' );

// 5. תאריך שגוי או חסר
$e5 = $expert;
$e5['mc_subscription_end'] = '2028-08-30';
$p = mcl_plan_user( $e5 );
check( ! isset( $p['acf']['mc_subscription_end'] ) && in_array( 'bad_subscription_end', $p['notes'], true ), 'bad date not written' );
$e5['mc_subscription_end'] = null;
check( ! isset( mcl_plan_user( $e5 )['acf']['mc_subscription_end'] ), 'no date is not invented (docs/10)' );

// 6. דילוגים
$h = $expert;
$h['hold'] = array( 'not_an_expert' );
check( 'skip' === mcl_plan_user( $h )['action'] && 'hold:not_an_expert' === mcl_plan_user( $h )['reason'], 'hold skipped' );
$c = $expert;
$c['kind'] = 'circle';
check( 'circle_pending_X20' === mcl_plan_user( $c )['reason'], 'circle skipped until X20' );
check( 'staff_mapped_manually' === mcl_plan_user( array( 'key' => 'staff:mcity', 'kind' => 'staff', 'hold' => array() ) )['reason'], 'staff skipped' );
check( 'skip' === mcl_plan_user( array( 'kind' => 'expert', 'hold' => array() ) )['action'], 'missing fields skipped' );

// 7. כותב
$w = array( 'key' => 'writer:8', 'kind' => 'contributor', 'legacy_id' => 8, 'login' => 'mc_writer_8', 'role' => 'contributor', 'display_name' => 'גילה עיני', 'email' => '', 'hold' => array() );
$p = mcl_plan_user( $w );
check( 'load' === $p['action'] && 'contributor' === $p['user']['role'] && empty( $p['acf'] ) && '' === $p['user']['user_email'], 'contributor without acf and email' );

// 8. ערכי ערים
check( array( '5', '15' ) === mcl_city_value( array( 15, 5, 5 ) ), 'city value: sorted unique strings' );
check( mcl_is_string_id_array( array( '5', '15' ) ) && ! mcl_is_string_id_array( array( 5, 15 ) ) && ! mcl_is_string_id_array( array() ), 'string id array detector' );

// 10. כתבות
$art = array(
	'key' => 'article:334', 'kind' => 'article', 'legacy_id' => 334, 'legacy_url' => '58884', 'title' => 'כותרת', 'seo_title' => null,
	'excerpt' => 'תקציר', 'content' => '<p>גוף</p>', 'status' => 'publish', 'slug' => 'כותרת', 'author' => 'writer:34', 'author_source' => 'writer',
	'post_date' => '2015-08-27 10:16:15', 'post_date_gmt' => '2015-08-27 07:16:15', 'post_modified' => '2016-01-01 10:00:00', 'post_modified_gmt' => '2016-01-01 08:00:00',
	'cities' => array( 'modiin', 'drom-hasharon', 'modiin' ), 'topics' => array( 'news', 'body-and-soul' ), 'topic_primary' => 'body-and-soul',
	'legacy_sections' => array( array( 'id' => 14, 'kind' => 'news', 'name' => 'חדשות' ) ), 'image_file' => 'a.jpg', 'image_credit' => 'צילום: פלוני',
	'hide_date' => true, 'related_legacy_ids' => array( 5, 6 ), 'refs' => array( 'youtube' => array( 'abc' ), 'inline_images' => array( 'x.jpg' ) ),
	'marketing_kind' => null, 'flags' => array( 'multi_topic' ), 'hold' => array(),
);
$p = mcl_plan_article( $art );
check( 'load' === $p['action'] && 'publish' === $p['post']['post_status'] && 'post' === $p['post']['post_type'], 'article loads as post/publish' );
check( 'closed' === $p['post']['ping_status'], 'pingbacks closed' );
check( 'writer:34' === $p['author_key'], 'author key passed through' );
check( array( 'drom-hasharon', 'modiin' ) === $p['city_slugs'] && array( 'body-and-soul', 'news' ) === $p['topic_slugs'], 'cities and topics unique and sorted' );
check( '2016-01-01 10:00:00' === $p['modified']['post_modified'] && '2016-01-01 08:00:00' === $p['modified']['post_modified_gmt'], 'modified dates kept separately' );
check( 'body-and-soul' === $p['meta']['_mc_legacy_topic_primary'] && '["body-and-soul","news"]' === $p['meta']['_mc_legacy_topics'], 'topic_primary and full topics kept as legacy meta' );
check( 'article:334' === $p['meta']['_mc_legacy_key'] && '334' === $p['meta']['_mc_legacy_id'] && '58884' === $p['meta']['_mc_legacy_url'], 'legacy identifiers' );
check( '1' === $p['meta']['_mc_legacy_hide_date'] && '[5,6]' === $p['meta']['_mc_legacy_related'] && '["abc"]' === $p['meta']['_mc_legacy_youtube'], 'legacy private meta (decision 87)' );
check( 'תקציר' === $p['yoast']['_yoast_wpseo_metadesc'] && ! isset( $p['yoast']['_yoast_wpseo_title'] ), 'yoast description from excerpt, no title when seo_title empty' );
check( in_array( 'post_section_not_written', $p['notes'], true ) && in_array( 'inline_images_pending_rewrite_bodies', $p['notes'], true ) && in_array( 'thumbnail_pending_assign_images', $p['notes'], true ), 'notes for what is not written yet' );
$a2 = $art; $a2['seo_title'] = 'כותרת SEO';
check( 'כותרת SEO' === mcl_plan_article( $a2 )['yoast']['_yoast_wpseo_title'], 'seo_title goes to yoast' );
foreach ( array( 'pending', 'future', 'private', 'trash', '' ) as $bad ) {
	$a3 = $art; $a3['status'] = $bad;
	$p3 = mcl_plan_article( $a3 );
	check( 'skip' === $p3['action'], 'status "' . $bad . '" is refused (decision 92: never pending)' );
}
$a3 = $art; $a3['status'] = 'draft';
check( 'draft' === mcl_plan_article( $a3 )['post']['post_status'], 'draft allowed' );
$a3 = $art; $a3['hold'] = array( 'section_excluded' );
check( 'hold:section_excluded' === mcl_plan_article( $a3 )['reason'], 'held article skipped' );
$a3 = $art; $a3['post_date'] = '2015-08-27';
check( 'bad_post_date' === mcl_plan_article( $a3 )['reason'], 'bad date refused' );
$a3 = $art; $a3['cities'] = array(); $a3['topics'] = array();
check( in_array( 'default_category_only', mcl_plan_article( $a3 )['notes'], true ), 'no city and no topic = default category' );
$a3 = $art; $a3['slug'] = '';
$p3 = mcl_plan_article( $a3 );
check( ! isset( $p3['post']['post_name'] ) && in_array( 'no_slug', $p3['notes'], true ), 'empty slug is omitted (wordpress derives it)' );
$a3 = $art; unset( $a3['modified'], $a3['post_modified'], $a3['post_modified_gmt'] );
check( '2015-08-27 10:16:15' === mcl_plan_article( $a3 )['modified']['post_modified'], 'modified falls back to post_date' );

// 11. מפת חתימות צוות
check( array() === mcl_parse_staff_map( '' ), 'empty staff map' );
check( array( 'staff:mcity' => 'kobi', 'staff:marketing' => '12' ) === mcl_parse_staff_map( 'staff:mcity=kobi, staff:marketing=12' ), 'staff map parsed' );
foreach ( array( 'mcity=kobi', 'staff:mcity=', '=x', 'staff:mcity', 'staff:a=b,oops' ) as $bad ) {
	check( null === mcl_parse_staff_map( $bad ), 'bad staff map rejected: ' . $bad );
}

// 12. mct_forward: צורות תוצאה
$tax_of = static function ( $id ) { return array( 10 => 'category', 11 => 'category', 20 => 'cat-2' )[ $id ] ?? null; };
$id_of  = static function ( $tax, $slug ) { return array( 'category:modiin' => 10, 'cat-2:news' => 20 )[ $tax . ':' . $slug ] ?? null; };
check( array( 'category' => array( 10, 11 ), 'cat-2' => array( 20 ) ) === mcl_normalize_forward( array( 10, '11', 20 ), $tax_of, $id_of ), 'forward: flat term ids grouped by taxonomy' );
check( array( 'category' => array( 10 ), 'cat-2' => array( 20 ) ) === mcl_normalize_forward( array( 'category' => array( 10 ), 'cat-2' => array( '20' ) ), $tax_of, $id_of ), 'forward: taxonomy => ids' );
check( array( 'category' => array( 10 ), 'cat-2' => array( 20 ) ) === mcl_normalize_forward( array( 'category' => array( 'modiin' ), 'cat-2' => array( 'news' ) ), $tax_of, $id_of ), 'forward: taxonomy => slugs' );
check( array() === mcl_normalize_forward( array(), $tax_of, $id_of ), 'forward: empty result is valid' );
check( null === mcl_normalize_forward( array( 'x' ), $tax_of, $id_of ), 'forward: flat strings are not guessed' );
check( null === mcl_normalize_forward( array( 999 ), $tax_of, $id_of ), 'forward: unknown term id is refused' );
check( null === mcl_normalize_forward( array( 'category' => array( 'nope' ) ), $tax_of, $id_of ), 'forward: unknown slug is refused' );
check( null === mcl_normalize_forward( 'str', $tax_of, $id_of ) && null === mcl_normalize_forward( null, $tax_of, $id_of ), 'forward: non-array refused' );

// 13. mct_reverse: השוואה
check( true === mcl_reverse_matches( array( 'cities' => array( 'b', 'a' ), 'topics' => array( 'x' ) ), array( 'a', 'b' ), array( 'x' ) ), 'reverse: assoc match, order ignored' );
check( false === mcl_reverse_matches( array( 'cities' => array( 'a' ), 'topics' => array( 'x' ) ), array( 'a', 'b' ), array( 'x' ) ), 'reverse: mismatch detected' );
check( true === mcl_reverse_matches( array( array( 'a' ), array( 'x' ) ), array( 'a' ), array( 'x' ) ), 'reverse: two-element list' );
check( true === mcl_reverse_matches( array( 'city' => array( 5 ), 'topic' => array() ), array( '5' ), array() ), 'reverse: city/topic keys and int vs string' );
check( null === mcl_reverse_matches( 'x', array(), array() ) && null === mcl_reverse_matches( array( 'foo' => 1 ), array(), array() ), 'reverse: unknown shape is undecided' );

// 9. פלט אמיתי (אופציונלי)
$path = getenv( 'MC_USERS_JSONL' );
if ( $path && is_readable( $path ) ) {
	$loads = 0; $skips = array(); $logins = array(); $keys = array();
	foreach ( file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		$rec = json_decode( $line, true );
		$pl  = mcl_plan_user( $rec );
		if ( 'load' === $pl['action'] ) {
			$loads++;
			check( empty( $rec['hold'] ), 'loaded record has no hold: ' . $rec['key'] );
			check( ! isset( $logins[ $pl['user']['user_login'] ] ), 'duplicate login ' . $pl['user']['user_login'] );
			check( ! isset( $keys[ $rec['key'] ] ), 'duplicate key ' . $rec['key'] );
			$logins[ $pl['user']['user_login'] ] = true;
			$keys[ $rec['key'] ]                 = true;
			if ( '' !== $pl['user']['user_email'] ) {
				check( filter_var( $pl['user']['user_email'], FILTER_VALIDATE_EMAIL ) !== false, 'invalid email ' . $rec['key'] );
			}
		} else {
			$skips[ preg_replace( '/:.*/', '', $pl['reason'] ) ] = ( $skips[ preg_replace( '/:.*/', '', $pl['reason'] ) ] ?? 0 ) + 1;
		}
	}
	ksort( $skips );
	echo "real output: load=$loads skips=" . json_encode( $skips ) . "\n";
	if ( getenv( 'MC_EXPECT_LOADS' ) ) {
		check( (int) getenv( 'MC_EXPECT_LOADS' ) === $loads, 'expected loads ' . getenv( 'MC_EXPECT_LOADS' ) . ' got ' . $loads );
	}
}

// 14. כתבות מהפלט האמיתי (אופציונלי): MC_ARTICLES_JSONL
$apath = getenv( 'MC_ARTICLES_JSONL' );
if ( $apath && is_readable( $apath ) ) {
	$loads = 0; $skips = array(); $keys = array(); $status = array(); $authors = array(); $multi = 0; $primary_missing = 0;
	$fh = fopen( $apath, 'r' );
	while ( false !== ( $line = fgets( $fh ) ) ) {
		$rec = json_decode( $line, true );
		$pl  = mcl_plan_article( $rec );
		if ( 'load' === $pl['action'] ) {
			$loads++;
			check( ! isset( $keys[ $rec['key'] ] ), 'duplicate article key ' . $rec['key'] );
			$keys[ $rec['key'] ] = true;
			check( in_array( $pl['post']['post_status'], array( 'publish', 'draft' ), true ), 'status ' . $rec['key'] );
			$status[ $pl['post']['post_status'] ] = ( $status[ $pl['post']['post_status'] ] ?? 0 ) + 1;
			$k = 0 === strpos( $pl['author_key'], 'staff:' ) ? $pl['author_key'] : preg_replace( '/:.*/', '', $pl['author_key'] );
			$authors[ $k ] = ( $authors[ $k ] ?? 0 ) + 1;
			if ( count( $rec['topics'] ) > 1 ) {
				$multi++;
				check( ! empty( $rec['topic_primary'] ) && in_array( $rec['topic_primary'], $rec['topics'], true ), 'topic_primary is one of topics ' . $rec['key'] );
				check( 'news' !== $rec['topic_primary'] || array( 'news' ) === $rec['topics'], 'news is never primary when another topic exists ' . $rec['key'] );
			}
			check( ! isset( $pl['post']['post_name'] ) || '' !== $pl['post']['post_name'], 'slug not empty ' . $rec['key'] );
		} else {
			$r = preg_replace( '/:.*/', '', $pl['reason'] );
			$skips[ $r ] = ( $skips[ $r ] ?? 0 ) + 1;
		}
	}
	fclose( $fh );
	ksort( $skips ); ksort( $authors ); ksort( $status );
	echo "real articles: load=$loads status=" . json_encode( $status ) . " multi_topic=$multi skips=" . json_encode( $skips ) . " authors=" . json_encode( $authors, JSON_UNESCAPED_UNICODE ) . "\n";
}

// סיווג שינוי slug
check( 'truncated' === mcl_slug_change_kind( 'abcdef', 'abc' ), 'slug kind: prefix is truncated' );
check( 'suffixed' === mcl_slug_change_kind( 'abc', 'abc-2' ), 'slug kind: -2 is suffixed' );
check( 'suffixed' === mcl_slug_change_kind( 'abcdef', 'abc-2' ), 'slug kind: truncated and suffixed' );
check( 'other' === mcl_slug_change_kind( 'a b', 'ab' ), 'slug kind: anything else is other' );
check( 'same' === mcl_slug_change_kind( 'abc', 'abc' ), 'slug kind: same' );

// מיפוי נושאים ← מפתחות mct_topics (probe 02.12)
check( array( 'consumption', 'body-soul', 'culture', 'parents-children', 'relationships', 'news' ) === mcl_topic_keys( array( 'local-consumption', 'body-and-soul', 'culture-and-leisure', 'parents-and-children', 'relationships', 'news' ) ), 'topic keys: the four differing slugs are translated' );
check( array( 'x-unknown' ) === mcl_topic_keys( array( 'x-unknown' ) ), 'topic keys: unknown slug passes through unchanged' );
check( array( 'news' ) === mcl_topic_keys( array( 'news', 'news' ) ), 'topic keys: duplicates removed' );
check( array_keys( MCL_TOPIC_TO_MCT ) === MCL_EXPECTED_TOPICS, 'topic keys: map covers exactly the six topics of the migration output' );

// nicename עברי: וורדפרס מוחק אותו ל"ריק" ו-wp_insert_user נכשל (יומן M5, 10.12). חייב לצאת ASCII, והמקור נשמר ב-meta
$p_he = mcl_plan_user( $expert );
check( 'mc-expert-16' === $p_he['user']['user_nicename'], 'nicename עברי מוחלף בגרסה לטינית יציבה מהשם הטכני' );
check( 'אסתר-גנן' === $p_he['meta']['_mc_legacy_nicename'], 'nicename המקורי נשמר ב-meta' );
check( in_array( 'nicename_ascii_fallback', $p_he['notes'], true ), 'הערת nicename_ascii_fallback' );
$lat = $expert; $lat['nicename'] = 'esther-ganan';
$p_la = mcl_plan_user( $lat );
check( 'esther-ganan' === $p_la['user']['user_nicename'] && ! isset( $p_la['meta']['_mc_legacy_nicename'] ), 'nicename לטיני נשאר כמו שהוא' );
$mixed = $expert; $mixed['nicename'] = 'אסתר-גנן-0dfcb4';
check( preg_match( '/^[a-z0-9][a-z0-9._-]*$/', mcl_plan_user( $mixed )['user']['user_nicename'] ) === 1, 'nicename מעורב (עברית ואותיות לטיניות) יוצא ASCII בלבד' );
// alias (החלטה 111): מומחה עם אימייל משותף מקבל את כתובת ה-alias, ולא נכתב בלי אימייל
$al = $expert; $al['email_status'] = 'shared'; $al['email'] = 'expert-16@mcity.co.il'; $al['email_alias'] = true;
$p_al = mcl_plan_user( $al );
check( 'expert-16@mcity.co.il' === $p_al['user']['user_email'], 'alias נכתב כאימייל המשתמש' );
check( ! in_array( 'no_email', $p_al['notes'], true ), 'מומחה עם alias לא מסומן no_email' );
$sh = $expert; $sh['email_status'] = 'shared'; $sh['email'] = 'shared@example.com'; $sh['email_alias'] = false;
$p_sh = mcl_plan_user( $sh );
check( '' === $p_sh['user']['user_email'] && in_array( 'no_email', $p_sh['notes'], true ), 'אימייל משותף בלי alias לא נכתב (no_email)' );
echo $fail ? "$fail of $n checks FAILED\n" : "OK: $n checks passed\n";
exit( $fail ? 1 : 0 );
