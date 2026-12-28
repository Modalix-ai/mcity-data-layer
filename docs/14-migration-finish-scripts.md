# סקריפטי הסיום של ההגירה: תמונות, גוף כתבות, קשורות, הפניות, אימות וכרטיסים

עודכן: 2026-12-28. הקוד ב-`src/migration/loader/`, הבדיקות ב-`tests/migration/loader/`.
**מצב:** נכתב ונבדק מול דמה של וורדפרס (בדיקות עשן). **לא רץ באף אתר.** הבדיקה האמיתית היא ריצת ניסיון בעותק, ואחריה ריצה מלאה.

## סדר ההרצה

| # | פקודה | מה עושה | WP-CLI | מסך הניהול (SPD) |
|---|---|---|---|---|
| 1 | `images-convert` (פייתון, לא בשרת) | ממיר ל-WebP עד 1600px ו-150KB. פלט: תיקיית webp ו-`images-converted.csv` | לא רלוונטי | לא רלוונטי |
| 2 | `load-images` | מעלה את ה-webp ל-`uploads/mcity-legacy/` ויוצר קבצים מצורפים. בלי גדלים נגזרים כברירת מחדל | כן | כן |
| 3 | `load-users`, `load-articles` | קיימים. הייבוא הסופי של כתבות: עם `--update` (בלעדיו כתבות קיימות מדולגות) | כן | כן |
| 4 | `assign-images` | תמונה ראשית לכתבות ו-`rca_user_avatar` למומחים (מזהה קובץ מצורף) | כן | כן |
| 5 | `rewrite-bodies` | נתיבי `/files_media/...` בגוף הכתבה ← נתיבי uploads יחסיים. אופציונלי: `--links`, `--brand-rules` | כן | כן |
| 6 | `link-related` | `_mc_legacy_related` ← `_mc_related_ids` (מזהי פוסט) | כן | כן |
| 7 | `export-redirects` | קובצי CSV להפניות 301 (תוסף Redirection) | כן | לא |
| 8 | `verify` | בדיקת שלמות, קריאה בלבד | כן | לא |
| 9 | `sync-cards` | `/refresh` לאתר הכרטיסים, מומחה אחרי מומחה | כן | **לא (רשת)** |

כל הפקודות: `--allow-host` חובה, ברירת מחדל ניסיון שמתבטל (טרנזקציה), כתיבה רק עם `--commit`, קבוצות עם `--offset/--limit/--max-seconds`, דוח JSON עם `next_offset` ו-`finished`, בלי מחיקות ובלי מייל. `load-images` בניסיון לא מעתיק קבצים. `verify` ו-`export-redirects` לא כותבות לאתר.

## החלטות מימוש

- **תמונות.** שם הקובץ הישן (באותיות קטנות, בלי שאילתה) הוא המפתח: `_mc_legacy_image` על הקובץ המצורף, והנתיב היחסי ב-`_wp_attached_file`. השם המקורי נשמר ב-`_mc_legacy_image_name` (לא ב-`_mc_legacy_image_file`, שהוא של הכתבה: `assign-images` סורק אותו ולא צריך לגעת בקבצים מצורפים).
- **נתיבים יחסיים.** גוף הכתבות מקבל `/wp-content/uploads/...` בלי דומיין, כדי שיישאר נכון כשהדומיין מתחלף.
- **`rewrite-bodies`.** כותבת ישירות ל-`post_content` (בלי לשנות תאריך עדכון, בלי גרסאות). קישורי `?id=N` מוחלפים רק לכתבה שפורסמה. קישורים למסמכים (pdf וכד') לא נוגעים. `src` שבור (iframe בתוך `src`) לא נוגעים, רק סופרים. כללי שם מותג: **כבוי כברירת מחדל** (ההחלטה X7a עדיין פתוחה), רק מקובץ `--brand-rules` ורק בטקסט שבין התגיות.
- **קשורות.** אין שדה יעד באתר החדש, לכן נשמר JSON של מזהי פוסט ב-`_mc_related_ids`. התבנית (המעצב) תחליט איך להציג.
- **הפניות.** כתבה: `/?id=<legacy_url>` (המספר הוא `legacy_url`, לא `legacy_id`) ← הכתובת הקבועה, רק כתבות שפורסמו. מומחה: `/expert/<nicename ישן>` ← עמוד הכותב (או `--expert-target` עם `{nicename}`). תמונות: אופציונלי עם `--images`. הקבצים מכילים שמות מומחים, ולכן נכתבים לתיקייה מחוץ לריפו.
- **`sync-cards`.** בלי `--commit`: תוכנית בלבד, בלי בקשת רשת. עם `--commit` חובה גם `--cards-site-confirmed` (אישור המעצב שאתר הכרטיסים כבר קורא מהאתר הזה ולא מהמאסטר). לפחות 60 שניות בין קריאות. `--circles` שולח קודם `circles=1`. `--retry=<דוח>` שולח שוב רק את מי שנכשל. זכאות: `mcb_is_expert` של הגשר אם הוא טעון, אחרת עותק של הכלל שלו (גרסה 1.4.3).
- **הערות תכנון בטוען.** `thumbnail_not_written` ו-`inline_images_not_rewritten` שונו ל-`thumbnail_pending_assign_images` ו-`inline_images_pending_rewrite_bodies`, כי הן כבר לא "לא נכתב" אלא "ממתין לפקודה הבאה".

## מה לא נכתב

- **טוען שאלות ותשובות (M6d).** חסום: מדיניות המניפסט היא `forum: "exclude"`, ומבנה היעד של `mcity-expert-answers` אצל המעצב לא ידוע. נדרשות החלטת לקוח ומבנה יעד.
- **כלל שם מותג (X7a).** הקוד קיים, הכללים לא.

## הנחות שחייבות אימות בעותק

1. **פורמט הייבוא של Redirection:** `source,target,regex,code`. לייבא קודם קובץ של 3 שורות. לבדוק גם שמקור עם עברית (בציטוטים, עם רווחים) נקלט ושההפניה עובדת.
2. **`rca_user_avatar`** מחזיק מזהה קובץ מצורף (הגשר קורא `wp_get_attachment_image_url((int)$id,'large')`). לאשר מול כרטיס אחד אחרי `assign-images`.
3. **תשובת `/refresh`:** המבנה לא אומת. `sync-cards` קורא את `status`, `result` או `action`. אם השדה שונה, הסטטיסטיקה תופיע כ-`other` והבקשות עצמן נשלחות כרגיל.
4. **`wp_insert_attachment` בגודל אחד:** בדיקת העשן מדמה אותו. לבדוק בעותק שהתמונה נטענת בספריית המדיה ושהכתבה מציגה את התמונה הראשית.
5. **גדלים נגזרים (X2):** ברירת המחדל היא בלי. אם התבניות מבקשות `large`/`medium` ויוצא פיקסול או עיוות, לשקול `--sizes=all` (כבד: 28 אלף קבצים בשרת עם מגבלת דיסק).

## בדיקות

```
php tests/migration/loader/mapping-test.php
php tests/migration/loader/loader-smoke-test.php
php tests/migration/loader/media-mapping-test.php    # 35
php tests/migration/loader/media-smoke-test.php      # 58
php tests/migration/loader/web-runner-test.php       # 15
python3 -m pytest tests/migration                    # 76
```
(`loader-smoke-test.php` מדפיס שורת "T2 stopped": בדמה שאילתת ה-LIKE של T2-3 לא מוצאת כלום, כי אין מסד אמיתי. זה ידוע ולא מכשיל את הבדיקה, שמוודאת ש-T2 מגיע לסוף ותמיד מבטל. ב-T2 בעותק זו בדיקה אמיתית.)
