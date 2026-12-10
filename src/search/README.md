# חיפוש גלובלי (Q0 ו-Q2)

שני חלקים בתיקייה:

1. **`plugin/mcity-search/`**: תוסף וורדפרס (PHP) עם מנוע החיפוש האמיתי, מעל MariaDB FULLTEXT. זה מה שיעלה לעותק.
2. **`mcsearch/`**: אב-טיפוס בפייתון (SQLite FTS5) שהוכיח את הנרמול והדירוג (Q0). נשאר כנקודת ייחוס: הבדיקות מוודאות שהנרמול ב-PHP זהה לו בדיוק.

## התוסף (`plugin/mcity-search`)
| קובץ | תפקיד |
|---|---|
| `mcity-search.php` | כותרת התוסף, טעינה, יצירת טבלאות בהפעלה, רישום REST ואדמין |
| `includes/class-normalize.php` | `MCS_Normalize`: ניקוי, ניקוד, גרשיים, אותיות סופיות, מילות עצר, וריאנטים (קידומות, ריבוי, נקבה, ראשי תיבות, נרדפות). מוסיפים וריאנטים ולעולם לא מחליפים מילה. מרפד מילים קצרות (פחות מ-3 תווים) ומילות עצר של InnoDB ב-`qq` באינדקס ובשאילתה |
| `includes/class-schema.php` | שתי טבלאות InnoDB: `{prefix}mc_search` (כתבות ועוד) ו-`{prefix}mc_search_experts` (מומחים ומעגלים), עם מפתחות FULLTEXT |
| `includes/class-index.php` | `upsert`, `delete`, `counts`. עמודות הטקסט מתעדכנות רק אם התוכן השתנה (`content_hash`), ראו "מלכודת InnoDB" |
| `includes/class-search.php` | השאילתה: שלוש דרגות לתוכן (כותרת בלבד AND, הכול AND, OR), טבלת מומחים נפרדת, נראות בזמן השאילתה |
| `includes/class-source-jsonl.php`, `city-names.php` | קריאת פלט ההגירה (`articles.jsonl`, `users.jsonl`) ובניית מסמכים |
| `includes/class-rest.php` | `GET /wp-json/mcity/v1/search`, הגבלת קצב (60 לדקה ל-IP), מטמון 60 שניות |
| `includes/class-admin.php` | מסך "כלים" לבנייה בחתיכות ולחיפוש ניסיון |

**הגנות:** בנייה חסומה אלא אם הוגדר `define( 'MCITY_SEARCH_ALLOW_BUILD', true );` ב-`wp-config.php`. היא כותבת רק לשתי טבלאות החיפוש, וקוראת רק קבצים מרשימה בתיקיית הייבוא. התוסף לא נוגע בטבלאות של וורדפרס.

## בדיקות (דורשות MariaDB/MySQL מקומי)
```
export MC_TEST_DB_SOCKET=/path/to/mysqld.sock MC_TEST_DB_NAME=mcity_test   # או MC_TEST_DB_HOST/USER/PASS
php tests/search/php/engine-test.php         # מנוע: נרמול, דרגות, נראות, סינון, מלכודות InnoDB (47)
php tests/search/php/plugin-test.php         # תוסף עם stubs של וורדפרס: בנייה, REST, מטמון, קצב (28)
MC_EQUIV_JSON=search-equiv.json php tests/search/php/equivalence-test.php   # PHP מול פייתון, 5,838 מקרים
MC_ARTICLES_JSONL=... MC_USERS_JSONL=... MC_AS_OF=YYYY-MM-DD MC_REPORT_OUT=report.md php tests/search/php/realdata-report.php
```
בדיקות הפייתון: `python3 -W ignore -m unittest discover -s tests/search` (מהשורש). הדוח על נתונים אמיתיים כותב מסד זמני ולא נוגע בעותק.

## מלכודת InnoDB (חשוב)
עדכון עמודה שיש עליה FULLTEXT ב-InnoDB מוחק ויוצר מחדש את המסמך באינדקס, והמחוקים נשארים עד `OPTIMIZE`. בטבלה קטנה, אחרי כמה עדכונים, `MATCH` החזיר ערך שהציף (`DOUBLE value is out of range`) והחיפוש החזיר ריק. התיקון: (1) `upsert` לא נוגע בעמודות הטקסט כשה-`content_hash` זהה; (2) כל `MATCH` בציון עטוף ב-`LEAST(…,1000)`. יש על כך בדיקות רגרסיה ב-`engine-test.php`.

## פתוח
החלטות X7c (משקלים, הנמכת תוכן שיווקי, כתבות של מומחים לא פעילים, שם עיר בציון), חיבור לפוסטים ומשתמשים אמיתיים בוורדפרס (`mcity_search_sources` והוקים), שורטקודים ודף תוצאות (שלב ב), עמודים סטטיים (א2). כתיבה אמיתית לעותק רק באישור מפורש.
