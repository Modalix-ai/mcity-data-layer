# טוען WP-CLI (טיוטה)

**סטטוס: טיוטה, לא רצה באף אתר.** נכתבה אחרי ייצוא ה-ACF (החלטה 94) ותשובות המעצב (החלטה 97). מה שנבדק עד עכשיו: תחביר PHP (`php -l`), מיפוי טהור מול הפלט האמיתי של ההגירה, ובדיקת עשן מול דמה של וורדפרס. **הקוד שכותב לוורדפרס לא נבדק עדיין בפועל.** זה בדיוק מה ש-T2 בא לבדוק.

## מה יש
| קובץ | תפקיד |
|---|---|
| `mcity-mapping.php` | מיפוי טהור: שורת `users.jsonl` ← מה שנכתב (משתמש, שדות ACF, meta, ערים). בלי וורדפרס, נבדק מקומית |
| `mcity-loader.php` | פקודות WP-CLI: `mcity probe` (קריאה בלבד), `mcity load-users` ו-`mcity load-articles` (ניסיון או כתיבה), וטעינת T2 |
| `mcity-web-runner.php` | מסך ניהול שמריץ את אותו קוד כשאין SSH ו-WP-CLI (ראו סעיף בסוף) |
| `mcity-t2.php` | `mcity t2`: בדיקות כתיבה בתוך טרנזקציה שמתבטלת תמיד |
| `tests/migration/loader/mapping-test.php` | בדיקות המיפוי: משתמשים וכתבות, מפת חתימות צוות, וצורות התוצאה של `mct_forward` ו-`mct_reverse`. מול הפלט האמיתי (`MC_USERS_JSONL`, `MC_ARTICLES_JSONL`) מעל 100 אלף בדיקות |
| `tests/migration/loader/loader-smoke-test.php` | בדיקת עשן לקוד שכותב, מול דמה של וורדפרס, WP-CLI ו-ACF בזיכרון (48 בדיקות, כולל טוען הכתבות והמשכיות). `tests/migration/loader/wp-stubs.php` הוא הדמה המשותפת, ו-`tests/migration/loader/web-runner-test.php` בודק את מריץ הרשת. תופסת שגיאות ריצה, אבל לא יודעת איך ACF ווורדפרס מתנהגים באמת |

אין התקנת תוסף. הקבצים נשארים בתיקייה, וכל פקודה נטענת עם `--require`.

## כללי בטיחות (בקוד)
1. **ניסיון כברירת מחדל.** הכתיבה בתוך טרנזקציה InnoDB ומתבטלת בסוף. כתיבה אמיתית רק עם `--commit` (ב-`load-users` בלבד, T2 לעולם לא כותב).
2. **`--allow-host` חובה** ונבדק מול דומיין האתר, כדי שלא ירוץ בטעות על האתר של המעצב או על פרודקשן.
3. **לא מוחק כלום.** אין `wp_delete_*` ואין DELETE. רשומות בדיקה נעלמות רק בגלל ה-ROLLBACK.
4. **לא שולח מייל.** `pre_wp_mail` חוסם הכול ומונה ניסיונות. אין מייל ברכה, והסיסמה אקראית.
5. **אידמפוטנטי.** משתמש קיים מזוהה לפי `_mc_legacy_key` (למשל `expert:16`, `writer:8`) ומתעדכן. סיסמה לא נוגעים בה בעדכון.
6. ניסיון או T2 מסרבים לרוץ אם טבלה כלשהי מהרלוונטיות אינה InnoDB.

## איך מריצים (מהמחשב של Chai או המעצב, בעותק בלבד)
הפלט של ההגירה (`users.jsonl`) מכיל מידע אישי ושמור מחוץ לריפו.
```
cd <path>/src/migration/loader   # הפקודות wp, והבדיקות מורצות משורש הפרויקט

# בדיקות מקומיות (בלי וורדפרס). מורצות משורש הפרויקט, והן נמצאות ב-tests/migration/loader
php tests/migration/loader/mapping-test.php
php tests/migration/loader/loader-smoke-test.php
php tests/migration/loader/web-runner-test.php

# 1. קריאה בלבד: גרסאות, FULLTEXT, מנועי טבלאות, הרחבות PHP, טקסונומיות, שדות ACF
wp --require=mcity-loader.php mcity probe --allow-host=mcityportal.ussl.co.il

# 2. T2: בדיקות כתיבה שמתבטלות (שלחו לנו את הפלט המלא)
wp --require=mcity-loader.php mcity t2 --allow-host=mcityportal.ussl.co.il

# 3. ריצת ניסיון על 20 רשומות (מתבטלת). רק אחרי ש-1 ו-2 עברו
wp --require=mcity-loader.php mcity load-users --file=/path/users.jsonl --limit=20 --allow-host=mcityportal.ussl.co.il
```
`probe` עונה בשלב אחד על כל מה ש-Q1 עוד חסר (`innodb_ft_min_token_size`, הרחבות PHP, מנוע הטבלאות), בלי לכתוב.

## מה הטוען כותב ומה לא
**כותב:** משתמשי מומחה וכותבים (721 מתוך פלט 25.11), `user_login`, אימייל (רק אם ייחודי, החלטה 96), שם, תפקיד, תיאור (ביוגרפיה, ואם אין, התיאור הקצר), שדות ACF לפי **מפתח שדה** (`mc_active`, `mc_subscription_end`, `profession`, `phone` כמחרוזת, `address`, `url_business_card`), `mcity_cities` כמערך מחרוזות, `facebook` (Yoast), ומטא פרטית `_mc_legacy_*` (מפתח, מזהה, סוג, מיניסייט, תמונת פרופיל, תיאור קצר).

**מדלג (נספר בדוח):** רשומות hold (11), מעגלים (24, עד X20), חשבונות צוות (4, ממופים ידנית).

**לא כותב בכוונה:** באנרי עמוד מומחה (14 שדות חובה, מחכה להחלטת X23, אין ברירת מחדל מומצאת), `_author_category` (טבלת ההתאמה תחום ישן ← מונח עוד לא נבנתה, מדווח כ-`author_category_unmapped`), תמונות (ממתין לפורמטים), `user_videos`, וכתבות. טוען כתבות (`load-articles`) ייכתב אחרי שתוצאות T2 יבהירו איך שדות המשתמש מתנהגים, כי הוא תלוי ב-`mct_forward`, בטקסונומיית `section` ובמדיניות ה-slug (X19).

## מה T2 בודק
משתמשים בלי אימייל (שניים באותה ריצה), nicename בעברית, `_author_category` (קשרי מונחים מול meta, וקו תחתון בשם), `mcity_cities` (מחרוזות מול מספרים, שאילתת LIKE, התנגשות מזהי משתמש ופוסט), טלפון עם אפס מוביל ואילו פורמטים ה-ACF דוחה, תאריך מנוי `Ymd`, `mc_active`, 14 באנרי החובה, חסימת מייל, שני מדורים על כתבה אחת מול שדה רדיו. כל תוצאה: `PASS`, `FAIL` או `INFO` (מידע למדיניות).

## מגבלות ידועות
- מונה AUTO_INCREMENT לא מתבטל ב-ROLLBACK, ולכן יישאר פער במזהים.
- אם יש מטמון אובייקטים חיצוני, ה-ROLLBACK מלווה ב-`wp_cache_flush()`.
- `MCL_FIELD_KEYS` תלוי בייצוא מ-25.11. אם המעצב משנה שדה, `probe` יציג `MISSING`.

## טוען הכתבות (`mcity load-articles`)

טיוטה, לא רץ באף אתר. נבדק בדמה ובמיפוי מול הפלט האמיתי (32,152 כתבות לכתיבה, 335 hold).

```
# ריצת ניסיון (מוגבלת ל-200 רשומות כברירת מחדל, מתבטלת). משתמשים חייבים להיטען קודם
wp --require=mcity-loader.php mcity load-articles --file=/path/articles.jsonl --limit=20 \
   --allow-host=mcityportal.ussl.co.il --staff-map="staff:mcity=<login או מזהה של משתמש MCITY>"

# כתיבה אמיתית, בקבוצות של 500 כל אחת בטרנזקציה משלה (אפשר להמשיך עם --offset)
wp --require=mcity-loader.php mcity load-articles --file=/path/articles.jsonl --commit --batch=500 ...

# הפרשים מדאמפ חדש בלבד
wp --require=mcity-loader.php mcity load-articles --file=/path/articles.jsonl --since=2026-11-16 --update ...
```

| תחום | מה הטוען עושה |
|---|---|
| **סטטוס** | `publish` או `draft` בלבד. **`pending` אסור** (החלטה 92): הטוען מסרב ובודק זאת גם בקוד המיפוי |
| **מחבר** | `expert:N` ו-`writer:N` נמצאים לפי `_mc_legacy_key` של המשתמש (חייבים להיטען קודם). `staff:*` רק לפי `--staff-map`. **בלי מיפוי הכתבות מדולגות**, ואין משתמש מומצא. המשתמש הממופה (למשל MCITY של קובי) לא נכתב ולא משתנה, רק מזהה שלו משמש לשיוך |
| **קטגוריות** | רק דרך `mct_forward` של המעצב (החלטה 58), ואחר כך בדיקת `mct_reverse`. **ה-slug של ארבעה נושאים מתורגם למפתח של המעצב** (`MCL_TOPIC_TO_MCT`, החלטה 104), כי `mct_forward` מתעלם בשקט ממפתח לא מוכר. אם התוצאה בצורה לא מוכרת, **לא נכתב כלום** ונספר ב-`forward_shape_unknown`. בלי עיר ונושא: קטגוריית ברירת המחדל של וורדפרס |
| **תאריכים** | `post_date` ו-`post_date_gmt` נשמרים. `post_modified` נכתב אחרי ההכנסה, כי `wp_insert_post` מתעלם ממנו |
| **גוף ושדות** | `wp_slash` לפני `wp_insert_post` ו-`update_post_meta`, כי וורדפרס מסיר לוכסנים. `kses_remove_filters()` כדי ש-iframe של יוטיוב ו-style לא יימחקו. `WP_IMPORTING` כדי שלא יישלחו pingback. `ping_status=closed` |
| **Yoast** | `_yoast_wpseo_title` (אם יש כותרת SEO) ו-`_yoast_wpseo_metadesc` מהפתיח |
| **מטא פרטי** | `_mc_legacy_key`, `_id`, `_url`, `_sections`, `_topics`, `_topic_primary`, `_image_file`, `_image_credit`, `_hide_date`, `_related`, `_youtube`, `_marketing_kind`, `_flags` (החלטה 87: מה שהאתר החדש לא מציג נשמר) |
| **קיים כבר** | מדולג. `--update` מרענן. כך לא דורסים עריכות ידניות |
| **ניסיון** | טרנזקציה אחת, ברירת מחדל 200 רשומות, תקרה 5,000 |

**לא נכתב בכוונה:**
- **`post_section` (הרדיו)**: צריך טבלת התאמה `topic_primary` ← מונח בטקסונומיית `section` שעוד לא קיימת. `mcity probe` מדפיס עכשיו את מונחי `section` ו-`cat-2` כדי לבנות אותה. עד אז הנושא הראשי נשמר ב-`_mc_legacy_topic_primary`.
- **תמונה ראשית וקישורי תמונות בגוף**: ממתין לצינור התמונות (M4) ולפורמט מהמעצב.
- **כתבות קשורות**: לא נדרש (החלטה 87).

**מה שמונע כתיבה של חלק מהכתבות (מתוך 32,152):** 14,241 נחתמות `staff:mcity`, 5,421 `staff:marketing`, 267 `staff:unknown` ו-136 `staff:guest`, כלומר **62% תלויות ב-`--staff-map`**. 2,744 תלויות במומחים שנטענו, ו-9,343 בכותבים שנטענו.

**מה שעוד לא ידוע ונחשף רק בריצה על העותק (T2-12 עד T2-16 ו-`probe`):** צורת התוצאה של `mct_forward` ו-`mct_reverse` (`probe` מדפיס את הקוד שלהן), שמירת תאריכי `post_modified`, האם iframe נשמר, חיתוך slug עברי ארוך (X19), ולוכסנים בגוף ובמטא.

## מריץ רשת: כשאין SSH ו-WP-CLI (`mcity-web-runner.php`)

SPD ענו (01.12) שאין SSH ואין WP-CLI, ולכן הפקודות `wp mcity ...` לא ירוצו אצלם. המריץ מוסיף מסך **כלים ← MCity ייבוא** שמריץ את אותו קוד. טיוטה, לא רץ באף אתר, נבדק רק מול דמה (32 בדיקות ב-`tests/migration/loader/web-runner-test.php`).

**התקנה בעותק בלבד, אחרי אישור המעצב:**
1. מעתיקים את ארבעת קבצי ה-php (`mcity-loader.php`, `mcity-mapping.php`, `mcity-t2.php`, `mcity-web-runner.php`) אל `wp-content/mu-plugins/mcity-loader/`.
2. יוצרים ב-`wp-content/mu-plugins/` קובץ `mcity-loader.php` בן שורה אחת: `<?php require __DIR__ . '/mcity-loader/mcity-web-runner.php';`
3. יוצרים תיקייה **מחוץ לספריית האתר** (ברירת מחדל: `mcity-import` ליד התיקייה של האתר), ומעלים אליה את קבצי ה-jsonl ב-FTP או במנהל הקבצים. הקבצים מכילים מידע אישי. אם אי אפשר מחוץ לספרייה, מגדירים `MCITY_IMPORT_DIR` ב-`wp-config.php` והמסך יציג אזהרה, אז יש לחסום גישה לתיקייה.
4. נכנסים כמנהל ל**כלים ← MCity ייבוא**. מריצים `probe`, אחר כך `t2`, ואז `load-users` ו-`load-articles` במצב ניסיון.
5. **כתיבה אמיתית חסומה** עד שמוסיפים ב-`wp-config.php`: `define( 'MCITY_RUNNER_ALLOW_COMMIT', true );`. אז מופיע מצב "כתיבה אמיתית", ושדה להקלדת דומיין האתר. לא מגדירים את זה בפרודקשן בלי אישור.
6. הסרה: מוחקים את שני הקבצים בתיקיית mu-plugins.

**התקנה כתוסף (בלי גישת קבצים):** חבילת `mcity-importer.zip` (התיקייה `mcity-importer/` עם חמשת הקבצים, כולל `mcity-importer.php` שהוא עטיפת תוסף) מועלית דרך **תוספים ← הוספה ← העלאה** ומופעלת. זה מספיק ל-`probe` ול-`t2`. ל-`load-users` ול-`load-articles` צריך עדיין תיקיית ייבוא עם הקבצים.

**איך זה עובד:** כל לחיצה על הרצה שולחת קבוצות. ניסיון רץ קבוצה אחת ומתבטל (עד 200 רשומות). כתיבה אמיתית רצה בלולאה בקבוצות של 100, עד 20 שניות כל אחת, ומתחילה כל קבוצה מ-`next_offset` של הקודמת. אפשר לעצור, וההמשך נעשה בשדה "התחלה משורה". היומן להורדה בסוף, ובנוסף נשמר `runner-log.jsonl` בתיקיית הייבוא.

**מגבלות:**
- הנעילה הפנימית (`mcity_runner_lock` בטבלת האפשרויות) נמחקת בסוף כל קבוצה. אם הדפדפן נסגר באמצע, היא פגה אחרי שתי דקות.
- שרת בלי ממשק אחר: אם המסך מחזיר "תשובה לא תקינה מהשרת", זה בדרך כלל timeout. מקטינים את הקבוצה או מבקשים מ-SPD להעלות את מגבלת הזמן.
- אם אין דרך להעלות קבצים גדולים לשרת, חלופה: להריץ את הייבוא בעותק, ואז להעביר את המסד (דורש מעצב שלא עורך תוכן בזמן החלון).
