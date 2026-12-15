"""ניקוי HTML של ביוגרפיות מומחים (החלטה 115).

הבעיה: כל 75 הביוגרפיות הן HTML. 50 עם style בתוך השורה, 14 עם פריסה מורכבת או תמונות, ושתיים (476, 495) הן קוד
Elementor שהודבק. בתבנית הנוכחית התגיות מוסרות בלי רווח, ולכן מילים נדבקות ("משפחתיתיועצת").

מה נשמר: פסקאות (p), שבירת שורה בודדת (br), הדגשה (strong, em), קישורים (a עם http, https, mailto, tel בלבד) ורשימות (ul, ol, li).
כל השאר נפרס: מחלקות, style, span, div, section, כותרות (נשמרות כפסקה מודגשת), טבלאות.
תמונות, סקריפטים ו-iframe מוסרים, ונספרים בדוח.
בין הפסקאות תמיד יש תו שורה חדשה, כך שגם תבנית שמסירה תגיות לא תדביק מילים.
פונקציה טהורה, בלי תלות בוורדפרס.
"""
import re
from html import escape
from html.parser import HTMLParser

_BLOCK = {"p", "div", "section", "article", "header", "footer", "main", "aside", "blockquote", "pre", "hr", "figure",
          "figcaption", "table", "thead", "tbody", "tfoot", "tr", "td", "th", "address", "dl", "dt", "dd", "form"}
_HEADING = {"h1", "h2", "h3", "h4", "h5", "h6"}
_LIST = {"ul", "ol"}
_SKIP = {"script", "style", "iframe", "noscript", "svg", "button", "select", "textarea", "head", "title", "object", "embed"}
_VOID = {"br", "img", "hr", "input", "meta", "link", "source", "wbr", "area", "base", "col", "param", "track"}
_INLINE_MAP = {"strong": "strong", "b": "strong", "em": "em", "i": "em"}
_SAFE_HREF = re.compile(r"^(https?://|mailto:|tel:)", re.I)
_WS = re.compile(r"[ \t\r\n\f\v ​‌‍‎‏﻿]+")
_BR2 = re.compile(r"(?:<br>\s*){2,}")


class _Cleaner(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.items = []        # ('p'|'li'|'open'|'close', html)
        self.parts = []        # חלקי הפסקה הנוכחית
        self.open_inline = []  # מחסנית strong, em, a פתוחים
        self.skip = 0
        self.list_stack = []   # 'ul' או 'ol' פתוחים
        self.li_depth = 0
        self.wrap_strong = False
        self.stats = {"img": 0, "script": 0, "links": 0, "links_dropped": 0, "headings": 0}

    # --- עזרים ---
    def _flush(self):
        for tag in reversed(self.open_inline):
            self.parts.append("</%s>" % tag)
        reopen = list(self.open_inline)
        html = "".join(self.parts)
        self.parts = []
        html = re.sub(r"(<(?:strong|em)>)(?:\s*<br>)+", r"\1", html)       # שבירת שורה צמודה לפתיחת תגית
        html = re.sub(r"(?:<br>\s*)+(</(?:strong|em)>)", r"\1", html)       # וצמודה לסגירה
        html = re.sub(r"<(strong|em)>\s*</\1>", "", html)
        html = re.sub(r"<a [^>]*>\s*</a>", "", html)
        html = html.strip()
        html = re.sub(r"^(?:<br>\s*)+|(?:\s*<br>)+$", "", html).strip()
        if html and re.sub(r"<[^>]+>|\s", "", html):
            chunks = [c.strip() for c in _BR2.split(html) if c.strip()]
            for c in chunks:
                if self.wrap_strong and not c.startswith("<strong>"):
                    c = "<strong>%s</strong>" % c
                kind = "li" if self.li_depth > 0 else "p"
                self.items.append((kind, c.replace("<br>", "<br>\n")))
        self.wrap_strong = False
        self.parts = []
        self.open_inline = []
        # תגיות שהיו פתוחות ממשיכות בבלוק הבא רק אם לא נסגרו; פשטות: לא ממשיכים
        del reopen

    # --- parser ---
    def handle_starttag(self, tag, attrs):
        tag = tag.lower()
        if tag in _SKIP:
            self.skip += 1
            if tag == "script":
                self.stats["script"] += 1
            return
        if self.skip:
            return
        if tag == "img":
            self.stats["img"] += 1
            return
        if tag == "br":
            self.parts.append("<br>")
            return
        if tag in _INLINE_MAP:
            t = _INLINE_MAP[tag]
            if t not in self.open_inline:
                self.open_inline.append(t)
                self.parts.append("<%s>" % t)
            return
        if tag == "a":
            href = dict(attrs).get("href") or ""
            href = href.strip()
            self.stats["links"] += 1
            if _SAFE_HREF.match(href) and "a" not in self.open_inline:
                self.open_inline.append("a")
                self.parts.append('<a href="%s">' % escape(href, quote=True))
            else:
                self.stats["links_dropped"] += 1
            return
        if tag in _HEADING:
            self._flush()
            self.wrap_strong = True
            self.stats["headings"] += 1
            return
        if tag in _LIST:
            self._flush()
            self.list_stack.append(tag)
            self.items.append(("open", "<%s>" % tag))
            return
        if tag == "li":
            self._flush()
            self.li_depth += 1
            return
        if tag in _BLOCK:
            self._flush()

    def handle_endtag(self, tag):
        tag = tag.lower()
        if tag in _SKIP:
            if self.skip:
                self.skip -= 1
            return
        if self.skip:
            return
        if tag in _INLINE_MAP:
            t = _INLINE_MAP[tag]
            if t in self.open_inline:
                self.open_inline.remove(t)
                self.parts.append("</%s>" % t)
            return
        if tag == "a":
            if "a" in self.open_inline:
                self.open_inline.remove("a")
                self.parts.append("</a>")
            return
        if tag in _HEADING:
            self._flush()
            return
        if tag in _LIST:
            self._flush()
            if self.list_stack:
                self.items.append(("close", "</%s>" % self.list_stack.pop()))
            return
        if tag == "li":
            self._flush()
            self.li_depth = max(0, self.li_depth - 1)
            return
        if tag in _BLOCK:
            self._flush()

    def handle_data(self, data):
        if self.skip:
            return
        data = _WS.sub(" ", data)
        if not self.parts or self.parts[-1] == "<br>":
            data = data.lstrip(" ")  # אחרי br או בתחילת פסקה אין רווח מוביל (שומר על אידמפוטנטיות)
        if data == "":
            return
        self.parts.append(escape(data, quote=False))

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag.lower() not in _VOID:
            self.handle_endtag(tag)


def clean_bio(raw):
    """מחזיר (html_נקי או None, flags, stats). None אם לא נשאר טקסט."""
    if raw is None or not str(raw).strip():
        return None, [], {}
    p = _Cleaner()
    p.feed(str(raw))
    p.close()
    p._flush()
    out = []
    for kind, h in p.items:
        if kind == "p":
            out.append("<p>%s</p>" % h)
        elif kind == "li":
            out.append("<li>%s</li>" % h)
        else:
            out.append(h)
    # רשימות ריקות
    html = "\n".join(out)
    html = re.sub(r"<(ul|ol)>\s*</\1>", "", html).strip()
    flags = []
    if p.stats["img"]:
        flags.append("bio_img_dropped")
    if p.stats["links_dropped"]:
        flags.append("bio_link_dropped")
    if not re.sub(r"<[^>]+>|\s", "", html):
        return None, flags + ["bio_empty_after_clean"], p.stats
    if html != str(raw).strip():
        flags.append("bio_cleaned")
    return html, flags, p.stats
