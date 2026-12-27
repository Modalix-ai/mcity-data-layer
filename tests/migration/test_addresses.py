"""נרמול כתובת מומחה ל'רחוב מספר, עיר', סיווג חשבונות 'מעגל ...', ושדות רשתות. בלי נתונים אמיתיים."""
import csv
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "src", "migration"))
from mcimport.addresses import normalize_address as na, suggest_city  # noqa: E402
from mcimport.config import MAPPINGS_DIR, load_address_overrides  # noqa: E402
from mcimport.users import clean_instagram  # noqa: E402


class AddressTest(unittest.TestCase):
    def test_street_then_city_is_kept(self):
        self.assertEqual(na("ז`בוטינסקי 5, רעננה"), ("ז'בוטינסקי 5, רעננה", "ok", None))

    def test_city_first_is_reordered_so_city_comes_after_the_last_comma(self):
        v, st, _ = na("מודיעין, עמק דותן  - מול בנין 29")
        self.assertEqual((v, st), ("עמק דותן - מול בנין 29, מודיעין", "reordered"))

    def test_comma_inside_street_is_not_a_city(self):
        # 'חרצית 34, 4': הקטע האחרון הוא דירה, לא עיר. בלי עיר ובלי אזור סימון ברור: נשאר רחוב ומסומן
        v, st, sug = na("חרצית 34, 4", ["modiin", "rishon"])
        self.assertEqual((v, st, sug), ("חרצית 34/4", "street_no_city", None))

    def test_street_without_city_gets_the_single_marked_city(self):
        self.assertEqual(na("חרצית 34/4", ["modiin"])[:2], ("חרצית 34/4, מודיעין", "street_city_added"))

    def test_city_only_and_region_only_stay(self):
        self.assertEqual(na("פתח תקווה")[:2], ("פתח תקווה", "city_only"))
        self.assertEqual(na("כל הארץ")[:2], ("כל הארץ", "region_only"))

    def test_city_lists_use_the_first_city(self):
        self.assertEqual(na("נתניה, בני ברק")[:2], ("נתניה", "multi_city"))
        self.assertEqual(na("חדרה ורמת אביב")[:2], ("חדרה", "multi_city"))

    def test_empty_gets_marked_city_only_when_clear(self):
        self.assertEqual(na("", ["tel-aviv"])[:2], ("תל אביב", "filled_from_marked_city"))
        self.assertEqual(na("", ["north"]), (None, "empty", None))          # אזור רחב, אין עיר
        self.assertEqual(na("", ["modiin", "rishon"]), (None, "empty", None))  # כמה ערים, לא מנחשים
        self.assertEqual(na(None, []), (None, "empty", None))

    def test_unknown_text_is_not_rewritten(self):
        self.assertEqual(na("ירושלים- מבשרת ציון")[:2], ("ירושלים- מבשרת ציון", "unrecognized"))

    def test_override_wins(self):
        self.assertEqual(na("כל הארץ", [], "הרצל 1, חיפה")[:2], ("הרצל 1, חיפה", "override"))

    def test_every_written_address_has_the_city_after_the_last_comma_or_is_a_single_city(self):
        for raw, slugs in [("מודיעין, עמק דותן 29", []), ("הנחושת 5, תל אביב", []), ("שוהם", []), ("רחוב הגפן 3", ["rehovot"])]:
            v, st, _ = na(raw, slugs)
            if "," in v:
                self.assertTrue(v.split(",")[-1].strip() in ("מודיעין", "תל אביב", "רחובות"), v)

    def test_suggest_city_only_for_one_clear_marked_city(self):
        self.assertEqual(suggest_city(["rishon"]), "ראשון לציון")
        self.assertIsNone(suggest_city(["holon"]))       # חולון בת-ים: אזור
        self.assertIsNone(suggest_city(["rishon", "modiin"]))

    def test_overrides_file_is_optional(self):
        self.assertEqual(load_address_overrides("/nonexistent.csv"), {})


class CircleAccountsTest(unittest.TestCase):
    def test_seven_named_circle_accounts_are_classified_as_circles(self):
        with open(os.path.join(MAPPINGS_DIR, "expert_records.csv"), encoding="utf-8", newline="") as f:
            rows = {int(r["id"]): r for r in csv.DictReader(f)}
        for i in (663, 666, 667, 668, 669, 670, 671):
            self.assertEqual(rows[i]["class"], "circle", i)
            self.assertTrue(rows[i]["name"].startswith("מעגל"), i)
        self.assertEqual(sum(1 for r in rows.values() if r["class"] == "circle"), 31)


class InstagramTest(unittest.TestCase):
    def test_only_full_instagram_links(self):
        self.assertEqual(clean_instagram("https://www.instagram.com/rabin.lucy/"), "https://www.instagram.com/rabin.lucy/")
        self.assertIsNone(clean_instagram("rabin.lucy"))
        self.assertIsNone(clean_instagram("https://example.com/instagram.com/x"))
        self.assertIsNone(clean_instagram(None))


if __name__ == "__main__":
    unittest.main()
