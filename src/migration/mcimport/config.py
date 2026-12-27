"""מדיניות ופרמטרים. כל מה שתלוי בהחלטת לקוח או מעצב הוא כאן, עם ברירת מחדל שמחזיקה (hold) ולא כותבת בשקט."""
import json
import os
from dataclasses import dataclass, field

HERE = os.path.dirname(os.path.abspath(__file__))
MAPPINGS_DIR = os.path.join(os.path.dirname(HERE), "mappings")

# כתובות ששמורות ולא יכולות להיות slug של כתבה (מסמך 10 סעיף 2)
RESERVED_SLUGS = {"expert", "all_expert", "all-expert", "madorim", "index", "section", "video", "thanks", "news", "author"}

TOPICS = [
    "news", "local-consumption", "body-and-soul", "parents-and-children",
    "relationships", "culture-and-leisure", "city-and-area-events",
]


@dataclass
class Policy:
    # --- תלויי לקוח (X7a). ברירת מחדל: להחזיק ולא לכתוב ---
    cutoff_year: int = 2015              # שנת חתך (הלקוח, 24.11.2026): מ-2015 ואילך. None = בלי חיתוך
    pre_cutoff: str = "exclude"          # exclude | hold   (כתבות לפני החתך: מוסרות, לא מוחזקות)
    marketing_agency: str = "exclude"    # exclude | hold | include   (הלקוח: תוכן שיווקי בלי שם מומחה או חברה מוסר) (קידום קישורים של סוכנויות: buypost, Best Links וכו', ~5,400 כתבות)
    marketing_agency_kept: str = "include"  # exclude | hold | include   (הלקוח, 24.11: buypost, Best Links, אופיר כתבות תדמית, Mega Links, לינקשייק, Seo Rush נשארים, ~5,400 כתבות)
    marketing_expert: str = "include"    # exclude | hold | include   (הלקוח: עם שם מומחה או חברה נשאר) (כתבות בשם מומחה משלם, "<שם> - תוכן שיווקי", ~2,700, רובן שאלות ותשובות)
    expired_experts: str = "include"     # hold | include   (הלקוח, 24.11: נשארים, מטעמים משפטיים. הלקוח יסיר ידנית אם ירצה)   (מנוי שפג: מיובא כלא פעיל רק אם include)
    inactive_experts: str = "include"    # hold | include   (הלקוח, 24.11: נשארים, מטעמים משפטיים)   (מומחים לא פעילים)
    circles: str = "include"             # exclude | hold | include   (הלקוח, 24.11: מעגלי נטוורקינג נשארים: לפי אזור, עיר ותחום)
    removed_records: str = "exclude"     # exclude | hold   (הלקוח, 24.11: רשומות בדיקה וחשבונות פנימיים מוסרים, וגם master - הבית של המתווכים)
    removed_sections: str = "exclude"    # exclude | include   (הלקוח, 25.11: מדורים שהוסרו, והכתבות שלהם, ראו mappings/removed_sections.csv)
    body_spacing: bool = True            # רווח בין מילים בגבולות תגיות בגוף הכתבה (כמו בביו). הכתבות עצמן עוברות כמות שהן
    realestate_experts: str = "hold"     # hold | include
    shared_email: str = "alias"          # alias | blank | keep_first_active   (alias, החלטה 111: כתובת ייחודית בדומיין mcity לכל מי שהמייל שלו משותף, חסר או פגום)
    alias_domain: str = "mcity.co.il"    # הדומיין של כתובות ה-alias. ההעברה לתיבה אחת מוגדרת בשרת המייל (SPD), לא כאן
    alias_prefix: str = "expert"         # expert-<id>@<domain>
    section_exclusion: str = "hold"      # hold | include  (כתבות שכל המדורים שלהן נדל"ן/בחירות/בדיקה)
    forum: str = "exclude"               # exclude | hold | include  (הלקוח: שאלות שפורסמו ולא הומרו לכתבה מוסרות)
    # --- תלויי מעצב ---
    slug_policy: str = "hebrew"          # hebrew | translit   (X19)
    # --- מדיניות פנימית שלנו, להכרעה ---
    writer_policy: str = "contributor"   # contributor | staff (כתב רגיל עם כתבות)
    all14_as_national: bool = False      # כתבה בכל 14 הערים נשמרת כמסומנת (דגל all_regions), לא הופכת לארצית

    @classmethod
    def from_pairs(cls, pairs):
        p = cls()
        for s in pairs or []:
            k, _, v = s.partition("=")
            if not hasattr(p, k):
                raise SystemExit("מדיניות לא מוכרת: %s" % k)
            cur = getattr(p, k)
            if isinstance(cur, bool):
                v = v.lower() in ("1", "true", "yes")
            elif k == "cutoff_year":
                v = int(v) if v else None
            setattr(p, k, v)
        return p


def load_domains(path=None):
    path = path or os.path.join(MAPPINGS_DIR, "domains.json")
    with open(path, encoding="utf-8") as f:
        raw = json.load(f)
    return {int(k): v for k, v in raw.items() if not k.startswith("_")}


def load_expert_classes(path=None):
    """סיווג ידני של רשומות מומחה (מעגלים נשארים, פנימיות ובדיקה מוסרות). id -> שורה."""
    import csv
    path = path or os.path.join(MAPPINGS_DIR, "expert_records.csv")
    out = {}
    if not os.path.exists(path):
        return out
    with open(path, encoding="utf-8", newline="") as f:
        for row in csv.DictReader(f):
            if row.get("id"):
                out[int(row["id"])] = row
    return out


def load_email_alias_ids(path=None):
    """מומחים שצריכים כתובת alias גם אם יש להם מייל אישי ייחודי (למשל ביקשו שלא לשלוח לכתובת שלהם).
    קובץ אופציונלי mappings/email_alias_ids.csv עם עמודות id,note. מחזיר קבוצת מזהים."""
    import csv
    path = path or os.path.join(MAPPINGS_DIR, "email_alias_ids.csv")
    if not os.path.exists(path):
        return set()
    with open(path, encoding="utf-8", newline="") as f:
        return {int(r["id"]) for r in csv.DictReader(f) if (r.get("id") or "").strip().isdigit()}


def load_address_overrides(path=None):
    """כתובות שהלקוח השלים או תיקן: mappings/expert_address_overrides.csv עם העמודות id,address,note.
    הערך נכתב כמו שהוא (הלקוח אחראי לפורמט 'רחוב מספר, עיר'). מחזיר id -> כתובת."""
    import csv
    path = path or os.path.join(MAPPINGS_DIR, "expert_address_overrides.csv")
    out = {}
    if not os.path.exists(path):
        return out
    with open(path, encoding="utf-8", newline="") as f:
        for row in csv.DictReader(f):
            if (row.get("id") or "").strip().isdigit() and (row.get("address") or "").strip():
                out[int(row["id"])] = row["address"].strip()
    return out


def load_removed_sections(path=None):
    """מדורים שהלקוח הורה להסיר, והכתבות המשויכות אליהם. מחזיר קבוצת מזהי מדור."""
    import csv
    path = path or os.path.join(MAPPINGS_DIR, "removed_sections.csv")
    if not os.path.exists(path):
        return set()
    with open(path, encoding="utf-8", newline="") as f:
        return {int(r["id"]) for r in csv.DictReader(f) if r.get("id")}


def load_overrides(path=None):
    import csv
    path = path or os.path.join(MAPPINGS_DIR, "section_overrides.csv")
    out = {}
    if not os.path.exists(path):
        return out
    with open(path, encoding="utf-8", newline="") as f:
        for row in csv.DictReader(f):
            if row.get("id"):
                out[int(row["id"])] = row
    return out
