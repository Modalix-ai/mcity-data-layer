"""דוח חוסרים לבדיקת הלקוח: אילו שדות חסרים אצל כל מומחה, כדי שיוכל להשלים לפני הייבוא.

חשוב: שדה חסר לא חוסם ייבוא. הטוען מדלג רק על רשומה בלי key/login/role/display_name (מומחה) או בלי
key/legacy_id/title/status/תאריכים/author (כתבה), או על רשומה עם hold. כל שאר השדות אופציונליים וריקים לא מוצגים.

הפלט מכיל שמות אמיתיים (בלי טלפונים ובלי מיילים), ולכן חייב להיות מחוץ לריפו.
"""
import csv
import json
import os
from collections import Counter, defaultdict

from .config import MAPPINGS_DIR

ADDRESS_STATUS_HE = {
    "ok": "תקין", "city_only": "תקין (עיר בלבד)", "override": "הושלם על ידי הלקוח",
    "empty": "חסרה כתובת או עיר",
    "filled_from_marked_city": "נכתבה העיר שסומנה, לאישור",
    "street_city_added": "נוספה העיר שסומנה, לאישור",
    "reordered": "סודר מחדש: רחוב, עיר",
    "region_only": "אזור ולא עיר (למשל כל הארץ)",
    "multi_city": "כמה ערים, נכתבה הראשונה",
    "street_no_city": "רחוב בלי עיר",
    "unrecognized": "לא זוהה, לבדיקה",
}
NEEDS_CLIENT = {"empty", "street_no_city", "unrecognized", "multi_city", "region_only"}
CITY_NAMES = {
    "modiin": "מודיעין", "rishon": "ראשון לציון", "petah-tikva": "פתח תקווה", "rehovot": "רחובות", "tel-aviv": "תל אביב",
    "holon": "חולון בת-ים", "jerusalem": "ירושלים", "north": "ערי הצפון", "drom-hasharon": "דרום השרון", "ramat-gan": "רמת גן",
    "haifa": "חיפה והעמקים", "sharon": "ערי השרון", "ashdod": "אשקלון-אשדוד", "beer-sheva": "באר שבע והדרום",
}


def load_field_to_circle(path=None):
    path = path or os.path.join(MAPPINGS_DIR, "field_to_circle_proposed.csv")
    with open(path, encoding="utf-8", newline="") as f:
        return {r["field"]: r["circle"] for r in csv.DictReader(f)}


def read_jsonl(path):
    with open(path, encoding="utf-8") as f:
        return [json.loads(line) for line in f if line.strip()]


def _has(v):
    return bool(v) and str(v).strip() not in ("", "0")


def expert_rows(users, as_of):
    """(שורות למומחים שייכתבו, שורות למי שלא ייכתב ולמה)."""
    f2c = load_field_to_circle()
    rows, held = [], []
    for r in users:
        if r.get("kind") != "expert":
            continue
        base = {"id": r["legacy_id"], "name": r["display_name"]}
        if r.get("hold"):
            held.append(dict(base, reason=",".join(r["hold"]), field=r.get("profession") or ""))
            continue
        end = r.get("mc_subscription_end") or ""
        active = str(r.get("mc_active")) != "0"
        fields = []
        for a in r.get("author_categories") or []:
            if a["field"] and a["field"] not in fields:
                fields.append(a["field"])
        circles = []
        for fl in fields:
            c = f2c.get(fl)
            if c and c not in circles:
                circles.append(c)
        st = r.get("address_status") or "empty"
        rows.append({
            "id": r["legacy_id"], "name": r["display_name"],
            "active": "כן" if active else "לא",
            "card": "כן" if (active and not (end and end < as_of)) else "לא (לא פעיל או מנוי פג)",
            "sub_end": ("%s-%s-%s" % (end[:4], end[4:6], end[6:8])) if len(end) == 8 else "",
            "fields_old": ", ".join(fields) or "",
            "profession": r.get("profession") or "",
            "circles_proposed": ", ".join(circles),
            "cities_marked": ", ".join(CITY_NAMES.get(c, c) for c in r.get("cities") or []) + (" + ארצי" if r.get("national") else ""),
            "address_written": r.get("address") or "",
            "address_old": r.get("address_raw") or (r.get("address") if st in ("ok", "city_only") else ""),
            "address_status": ADDRESS_STATUS_HE.get(st, st),
            "address_needs_client": "כן" if st in NEEDS_CLIENT else "",
            "image": "יש" if _has(r.get("avatar_file")) else "חסר",
            "bio": "יש" if _has(r.get("bio")) else ("תיאור קצר בלבד" if _has(r.get("short_description")) else "חסר"),
            "phone": "יש" if _has(r.get("phone")) else "חסר",
            "email": "אישי" if (_has(r.get("email")) and not r.get("email_alias")) else ("כתובת חלופית" if r.get("email_alias") else "חסר"),
            "first_last": "יש" if (_has(r.get("first_name")) and _has(r.get("last_name"))) else "חסר",
            "facebook": "יש" if _has(r.get("facebook")) else "חסר",
            "instagram": "יש" if _has(r.get("instagram")) else "חסר",
            "linkedin": "יש" if _has(r.get("linkedin")) else "חסר",
            "youtube": "יש" if _has(r.get("youtube")) else "חסר",
            "website": "יש" if _has(r.get("url_business_card")) else "חסר",
        })
    return rows, held


def region_rows(users):
    """ספירת מומחים לכל אזור, לדפי האזור באתר הכרטיסים."""
    c = Counter()
    for r in users:
        if r.get("kind") == "expert" and not r.get("hold"):
            for s in r.get("cities") or []:
                c[s] += 1
    return [{"region": CITY_NAMES.get(s, s), "experts": n} for s, n in sorted(c.items(), key=lambda x: -x[1])]


def article_summary(articles):
    """ספירת חוסרים בכתבות שייכתבו. לא רשימה: 32 אלף כתבות."""
    c = Counter()
    n = 0
    for a in articles:
        if a.get("hold"):
            continue
        n += 1
        if not _has(a.get("image_file")):
            c["בלי תמונה ראשית"] += 1
        if not (a.get("topics") or []):
            c["בלי נושא"] += 1
        if not (a.get("cities") or []):
            c["בלי עיר"] += 1
        if not _has(a.get("excerpt")):
            c["בלי תקציר"] += 1
        if not _has(a.get("slug")):
            c["בלי כתובת (slug)"] += 1
        if not _has(a.get("seo_title")):
            c["בלי כותרת SEO"] += 1
    return n, c


def write_csv(path, rows, cols):
    with open(path, "w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=cols, extrasaction="ignore")
        w.writeheader()
        w.writerows(rows)
