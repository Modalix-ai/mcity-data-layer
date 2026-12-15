"""בדיקות ניקוי HTML של ביוגרפיות (החלטה 115). פונקציה טהורה, בלי נתונים אמיתיים."""
import os
import re
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "src", "migration"))
from mcimport.bio_clean import clean_bio  # noqa: E402

ALLOWED = re.compile(r"<(?!/?(?:p|br|strong|em|a|ul|ol|li)\b)")


class BioCleanTest(unittest.TestCase):
    def test_empty(self):
        self.assertEqual(clean_bio(None)[0], None)
        self.assertEqual(clean_bio("  ")[0], None)

    def test_br_keeps_words_apart(self):
        h, f, _ = clean_bio('<span style="font-size: 24px;"><br />מאמנת ומשפחתית<br /></span><span>יועצת נישואין</span>')
        self.assertIn("משפחתית<br>\n", h)
        self.assertNotIn("משפחתיתיועצת", re.sub(r"<[^>]+>", "", h))
        self.assertIn("bio_cleaned", f)

    def test_style_class_span_div_removed(self):
        h, _, _ = clean_bio('<div class="x" style="color:red"><span style="a:b">שלום</span></div><div>עולם</div>')
        self.assertEqual(h, "<p>שלום</p>\n<p>עולם</p>")
        self.assertIsNone(ALLOWED.search(h))

    def test_elementor_markup_becomes_paragraphs(self):
        raw = ('<section class="elementor-section" data-id="1"><div class="elementor-container"><div class="elementor-widget-container">'
               '<h2 class="elementor-heading-title"><strong>כותרת</strong></h2></div></div></section>'
               '<section><div><p>פסקה ראשונה</p><p>פסקה שנייה</p></div></section>')
        h, _, _ = clean_bio(raw)
        self.assertEqual(h, "<p><strong>כותרת</strong></p>\n<p>פסקה ראשונה</p>\n<p>פסקה שנייה</p>")

    def test_heading_is_bold_paragraph(self):
        h, _, st = clean_bio("<h3>נושא</h3>טקסט")
        self.assertEqual(h, "<p><strong>נושא</strong></p>\n<p>טקסט</p>")
        self.assertEqual(st["headings"], 1)

    def test_lists_kept(self):
        h, _, _ = clean_bio("<ul><li>א</li><li><b>ב</b></li></ul>")
        self.assertEqual(h, "<ul>\n<li>א</li>\n<li><strong>ב</strong></li>\n</ul>")

    def test_links_only_safe(self):
        h, f, st = clean_bio('<a href="https://x.co.il/p?a=1&b=2">אתר</a> <a href="javascript:alert(1)">רע</a> <a href="mailto:a@b.co">מייל</a>')
        self.assertIn('<a href="https://x.co.il/p?a=1&amp;b=2">אתר</a>', h)
        self.assertNotIn("javascript", h)
        self.assertIn('<a href="mailto:a@b.co">מייל</a>', h)
        self.assertIn("רע", h)
        self.assertIn("bio_link_dropped", f)
        self.assertEqual(st["links_dropped"], 1)

    def test_img_script_style_removed_and_counted(self):
        h, f, st = clean_bio('<p>טקסט</p><img src="a.jpg"><script>alert(1)</script><style>p{}</style><iframe src="x"></iframe>')
        self.assertEqual(h, "<p>טקסט</p>")
        self.assertIn("bio_img_dropped", f)
        self.assertEqual(st["img"], 1)
        self.assertEqual(st["script"], 1)

    def test_html_without_text_is_none(self):
        h, f, _ = clean_bio('<div class="x"><br /></div><img src="a.jpg">')
        self.assertIsNone(h)
        self.assertIn("bio_empty_after_clean", f)

    def test_entities_and_nbsp(self):
        h, _, _ = clean_bio("<p>א&nbsp;&nbsp;ב &amp; ג &lt;ד&gt;</p>")
        self.assertEqual(h, "<p>א ב &amp; ג &lt;ד&gt;</p>")

    def test_double_br_is_paragraph_break(self):
        h, _, _ = clean_bio("שורה א<br><br>שורה ב")
        self.assertEqual(h, "<p>שורה א</p>\n<p>שורה ב</p>")

    def test_plain_text_is_wrapped(self):
        self.assertEqual(clean_bio("טקסט פשוט")[0], "<p>טקסט פשוט</p>")

    def test_unclosed_inline_tags_do_not_leak(self):
        h, _, _ = clean_bio("<p><strong>פתוח</p><p>אחר</p>")
        self.assertEqual(h, "<p><strong>פתוח</strong></p>\n<p>אחר</p>")

    def test_idempotent(self):
        once = clean_bio('<div style="x"><b>א</b><br>ב</div><ul><li>ג</li></ul>')[0]
        self.assertEqual(clean_bio(once)[0], once)


if __name__ == "__main__":
    unittest.main()
