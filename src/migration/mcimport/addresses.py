"""נרמול כתובת מומחה לפורמט שאתר הכרטיסים מצפה לו (המעצב, 22.12 ו-27.12).

הכלל: "רחוב מספר, עיר" (העיר אחרי הפסיק האחרון), או שם עיר בלבד. כרטיס הביקור מציג רק את העיר.
כתובת בלי עיר (רחוב בלבד או ריקה): הכרטיס נופל לעיר הראשונה מהערים שסומנו, ולכן אם יש לנו עיר
אחת ברורה אנחנו כותבים אותה במפורש, ואם לא משאירים ריק ומדווחים ללקוח להשלמה.

הנתונים הישנים הם טקסט חופשי: "מודיעין, עמק דותן 29" (עיר קודם), "חרצית 34, 4" (פסיק בתוך הרחוב),
"כל הארץ", רשימות ערים. כל מה שלא מזוהה בביטחון נשאר כמות שהוא ומסומן לבדיקה. שום ערך לא מומצא.
"""
import re

# ערים ויישובים. משמש רק כדי להחליט איזה קטע בכתובת הוא עיר (סדר וסיומת). קטע שלא ברשימה לא משתנה.
_CITIES = """
אבן יהודה;אור יהודה;אור עקיבא;אילת;אלעד;אריאל;אשדוד;אשקלון;באר יעקב;באר שבע;בית שמש;בית שאן;בני ברק;בנימינה;בת ים;
גבעת שמואל;גבעתיים;גדרה;גן יבנה;דימונה;הוד השרון;הרצליה;זכרון יעקב;חדרה;חולון;חיפה;חריש;טבריה;טירת כרמל;טלמון;יבנה;יהוד;
יהוד מונוסון;יקנעם;ירושלים;כוכב יאיר;כפר סבא;כפר דניאל;כפר יונה;כרמיאל;כרכור;לוד;מבשרת ציון;מגדל העמק;מזכרת בתיה;מכבים;מעלה אדומים;
מודיעין;מודיעין עילית;מצפה רמון;נהריה;נס ציונה;נצרת;נצרת עילית;נתניה;נשר;סביון;עכו;עפולה;עמק חפר;פרדס חנה;פרדס חנה כרכור;פתח תקווה;
צפת;קדימה;קיסריה;קציר;קרית אונו;קרית אתא;קרית ביאליק;קרית גת;קרית מוצקין;קרית שמונה;קרית ים;קרית מלאכי;ראש העין;ראשון לציון;
רחובות;רמלה;רמת גן;רמת השרון;רמת אביב;רעננה;שדרות;שוהם;תל אביב;תל אביב יפו;תל מונד;יפו;מבוא מודיעין;שילת;חשמונאים;רמות;
צור יגאל;קלנסווה;טייבה;אום אל פחם;נתיבות;אופקים;עראד;ערד;בית דגן;מזכרת;לפיד;ניצן;גן שורק;כפר ורדים;מגדל;
""".replace("\n", "")

# אזורים ולא ערים: נשארים כפי שהם ומסומנים (אין עיר בכרטיס)
_REGIONS = {"כל הארץ", "שפלה", "השפלה", "נגב", "הנגב", "גוש דן", "צפון", "הצפון", "דרום", "הדרום", "מרכז", "המרכז", "שרון", "השרון",
            "דרום השרון", "אזור בקעת אונו", "ארצי"}

# עיר ברורה אחת לכל דומיין (אזור) ישן. אזורים רחבים (חולון בת-ים, ערי הצפון, ערי השרון, אשקלון-אשדוד, באר שבע והדרום,
# חיפה והעמקים, דרום השרון) לא כאן: אי אפשר לדעת איזו עיר, והלקוח משלים.
SLUG_TO_CITY = {
    "modiin": "מודיעין", "rishon": "ראשון לציון", "petah-tikva": "פתח תקווה", "rehovot": "רחובות",
    "tel-aviv": "תל אביב", "jerusalem": "ירושלים", "ramat-gan": "רמת גן",
}

_STREET_WORDS = re.compile(r"(^|\s)(רחוב|רח'|שד'|שדרות|דרך|סמטת|כיכר|ככר|מול|ליד)(\s|$)")


def _key(s):
    """מפתח השוואה: בלי מקפים, גרשיים ורווחים, 'קריית' = 'קרית'."""
    s = re.sub(r"[\s\-־'\"׳״`.]", "", s or "")
    return s.replace("קריית", "קרית")


_CITY_KEYS = {_key(c) for c in _CITIES.split(";") if c.strip()}
_REGION_KEYS = {_key(r) for r in _REGIONS}


def is_city(seg):
    return _key(seg) in _CITY_KEYS


def _is_region(seg):
    return _key(seg) in _REGION_KEYS


def _split_multi(seg):
    """'חדרה ורמת אביב' -> ['חדרה', 'רמת אביב'] אם כל החלקים ערים. אחרת None."""
    parts = [p.strip() for p in re.split(r"\s+ו(?=\S)", seg) if p.strip()]
    if len(parts) > 1 and all(is_city(p) for p in parts):
        return parts
    return None


def suggest_city(city_slugs):
    """עיר ברורה אחת אם המומחה סימן עיר אחת בלבד והיא ברשימה. אחרת None."""
    slugs = list(city_slugs or [])
    if len(slugs) == 1 and slugs[0] in SLUG_TO_CITY:
        return SLUG_TO_CITY[slugs[0]]
    return None


def _clean(raw):
    s = (raw or "").replace("`", "'")
    s = re.sub(r"\s+", " ", s).strip(" ,;")
    s = re.sub(r"\s*-\s*$", "", s)
    return s


def normalize_address(raw, city_slugs=(), override=None):
    """מחזיר (ערך לכתיבה או None, סטטוס, הצעת עיר או None).

    סטטוסים: override | ok | city_only | reordered | multi_city | region_only | street_city_added | street_no_city |
             filled_from_marked_city | empty | unrecognized
    """
    sug = suggest_city(city_slugs)
    if override:
        return _clean(override), "override", sug
    s = _clean(raw)
    if not s:
        return (sug, "filled_from_marked_city", sug) if sug else (None, "empty", None)

    segs = [x.strip() for x in s.split(",") if x.strip()]
    # פסיק בתוך הרחוב: 'חרצית 34, 4' (הקטע האחרון הוא ספרות בלבד) -> 'חרצית 34/4'
    while len(segs) > 1 and re.fullmatch(r"\d{1,3}[א-ת]?", segs[-1]) and re.search(r"\d", segs[-2]):
        segs[-2:] = ["%s/%s" % (segs[-2], segs[-1])]

    if len(segs) == 1:
        seg = segs[0]
        if _is_region(seg):
            return seg, "region_only", sug
        if is_city(seg):
            return seg, "city_only", sug
        multi = _split_multi(seg)
        if multi:
            return multi[0], "multi_city", sug
        if re.search(r"\d", seg) or _STREET_WORDS.search(seg):
            if sug:
                return "%s, %s" % (seg, sug), "street_city_added", sug
            return seg, "street_no_city", sug
        return seg, "unrecognized", sug

    if all(is_city(x) for x in segs):
        return segs[0], "multi_city", sug
    if is_city(segs[-1]) or _split_multi(segs[-1]):
        last = segs[-1] if is_city(segs[-1]) else _split_multi(segs[-1])[0]
        return ", ".join(segs[:-1] + [last]), "ok", sug
    if is_city(segs[0]):
        return ", ".join(segs[1:] + [segs[0]]), "reordered", sug
    return ", ".join(segs), "unrecognized", sug
