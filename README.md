# MCity, שכבת הנתונים (modalix ai)

שחזור הפורטל mcity.co.il (PHP/MySQL) על וורדפרס (Elementor Pro, ACF חינמי) שבונה המעצב. **התחום שלנו:** שכבת הנתונים (שדות ACF, שאילתות, כתובות, לידים, באנרים), חיפוש גלובלי, והגירה מהאתר הישן.

## מבנה
- `docs/` מסמכי העבודה (`02-decision-log.md` הוא יומן ההחלטות, `12-acf-fixes-and-new-fields.md` מסמך השדות החדשים), וגם טיוטת חוזה הנתונים מול המעצב (`data-contract-draft.md`).
- `tests/` כל הבדיקות, בעץ שמשקף את `src/`: `tests/mcx-experts-list`, `tests/migration` (פייתון) ו-`tests/migration/loader` (PHP), `tests/search`. מריצים משורש הפרויקט (הפקודות בכל README של מודול).
- `src/mcx-experts-list/` תוסף רשימת מומחים פעילים (כולל בלי כתבות). טיוטה, טרם הותקן. ראה ה-README שבתוכו.

## כללים
- שדות חדשים רק בקבוצות ACF נפרדות, בקידומת `mcx_`. לא משנים שדות קיימים של המעצב.
- עובדים על העותק שלנו (`mcityportal.ussl.co.il`). האתר של המעצב (`portalmcity.ussl.nl`) לקריאה בלבד.
- לא מכניסים ל-git דאמפים, צילומי מסך, PDF של המעצב או נתונים אישיים (ראה `.gitignore`).
