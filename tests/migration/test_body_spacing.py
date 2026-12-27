"""רווח בין מילים בגוף הכתבה: מוסיף רק רווח, רק בגבולות תגיות בלוק ו-br, ולא נוגע בשום דבר אחר."""
import os
import re
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "src", "migration"))
from mcimport.body_spacing import space_tag_boundaries as sp  # noqa: E402


def stripped(h):
    return re.sub(r"<[^>]+>", "", h)


class SpacingTest(unittest.TestCase):
    def test_br_between_words(self):
        out, n = sp("שורה<br />שורה")
        self.assertEqual(out, "שורה<br /> שורה")
        self.assertEqual(n, 1)
        self.assertNotIn("שורהשורה", stripped(out))

    def test_adjacent_paragraphs(self):
        out, _ = sp("<p>א</p><p>ב</p>")
        self.assertEqual(stripped(out).split(), ["א", "ב"])
        self.assertNotIn("אב", stripped(out))

    def test_text_glued_to_block_close(self):
        out, _ = sp("<p>מילה</p>מילה<div>עוד</div>")
        self.assertEqual(stripped(out).split(), ["מילה", "מילה", "עוד"])

    def test_one_space_per_gap_even_with_several_tags(self):
        out, n = sp("א</strong></p><p><br />ב")
        self.assertEqual(n, 1)
        self.assertEqual(stripped(out).split(), ["א", "ב"])

    def test_existing_whitespace_is_left_alone(self):
        for s in ["<p>א</p>\r\n<p>ב</p>", "א<br />\nב", "<p> א </p> <p> ב </p>", "<p>\nא\n</p>"]:
            self.assertEqual(sp(s), (s, 0), s)

    def test_only_whitespace_is_added(self):
        s = '<p style="text-align: justify;" dir="rtl">אב<br />גד</p><p><a href="x">קישור</a>עוד</p><img src="a.jpg" alt="t">טקסט<ul><li>א</li><li>ב</li></ul>'
        out, n = sp(s)
        self.assertEqual(out.replace(" ", ""), s.replace(" ", ""))
        self.assertEqual(len(out) - len(s), n)

    def test_attributes_and_inline_tags_untouched(self):
        s = '<p class="a b">x<strong>y</strong>z<a href="u v">w</a></p>'
        out, _ = sp(s)
        self.assertIn('class="a b"', out)
        self.assertIn('href="u v"', out)
        self.assertIn("x<strong>y</strong>z<a", out)   # תגיות inline לא מקבלות רווח: כך מילה ב-strong לא נשברת

    def test_protected_blocks_are_not_touched(self):
        s = "<pre>a<br>b</pre><script>var x='<p>y</p>';</script>"
        self.assertEqual(sp(s), (s, 0))

    def test_idempotent(self):
        s = "א<br />ב</p><p>ג<div>ד</div>ה"
        once, _ = sp(s)
        self.assertEqual(sp(once), (once, 0))

    def test_empty_and_plain_text(self):
        self.assertEqual(sp(""), ("", 0))
        self.assertEqual(sp(None), (None, 0))
        self.assertEqual(sp("טקסט בלי תגיות"), ("טקסט בלי תגיות", 0))

    def test_nbsp_counts_as_space(self):
        s = "<p>א</p>\xa0<p>ב</p>"
        self.assertEqual(sp(s)[0].count("  "), 0)


if __name__ == "__main__":
    unittest.main()
