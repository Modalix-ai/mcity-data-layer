"""רווח בין מילים בגוף הכתבה (אותו עיקרון כמו בביו, החלטה 115), בלי לשנות שום דבר אחר.

הכתבות עוברות כמו שהן (הכתבה שהובילה לבקשת עיצוב הפסקאות נראית כך גם באתר הישן). הסיכון היחיד שנשאר הוא כשמשהו
מסיר תגיות בלי להחליף ברווח (תקציר אוטומטי, תיאור של Yoast, ייצוא): "שורה<br />שורה" הופך ל"שורהשורה".

הכלל: מוסיפים תו רווח אחד, ורק בין שני טקסטים שמופרדים בתגית בלוק או br (או כמה) ונוגעים בלי שום רווח. רווח בין אלמנטי בלוק או אחרי br
מתבטל בתצוגה (הדפדפן מכווץ אותו), ובניגוד לתו שורה חדשה, wpautop של וורדפרס לא הופך אותו ל-br נוסף.
אין הסרה, אין שינוי תווים, אין נגיעה בתוך תגיות (מאפיינים) ובתוך script, style, pre, textarea. אידמפוטנטי.
"""
import re

_BLOCKS = "p|div|li|ul|ol|h[1-6]|tr|td|th|table|thead|tbody|tfoot|blockquote|section|article|header|footer|figure|figcaption|dl|dt|dd|hr|br"
_TAG = re.compile(r"<(/?)(%s)(?=[\s/>])[^>]*>" % _BLOCKS, re.I)
_PROTECTED = re.compile(r"<(script|style|pre|textarea)\b.*?</\1\s*>", re.I | re.S)


_TOKEN = re.compile(r"(<[^>]*>)|([^<]+)")


def _starts_space(t):
    return t[0].isspace() or t.lower().startswith("&nbsp;")


def _ends_space(t):
    return t[-1].isspace() or t.lower().endswith("&nbsp;")


def _space_segment(s):
    """רווח אחד אחרי תגית השבירה הראשונה בין שני טקסטים שנוגעים זה בזה בלי רווח (כך שהסרת תגיות תדביק מילים)."""
    out, n = [], 0
    prev_nonspace, gap = False, None
    for m in _TOKEN.finditer(s):
        tag, text = m.group(1), m.group(2)
        if tag:
            out.append(tag)
            if prev_nonspace and gap is None and _TAG.fullmatch(tag):
                gap = len(out)          # מיקום מיד אחרי תגית השבירה הראשונה
            continue
        if prev_nonspace and gap is not None and not _starts_space(text):
            out.insert(gap, " ")
            n += 1
        out.append(text)
        prev_nonspace, gap = not _ends_space(text), None
    return "".join(out), n


def space_tag_boundaries(html):
    """מחזיר (html, מספר רווחים שנוספו)."""
    if not html:
        return html, 0
    parts, pos, total = [], 0, 0
    for m in _PROTECTED.finditer(html):
        seg, n = _space_segment(html[pos:m.start()])
        parts += [seg, m.group(0)]; total += n; pos = m.end()
    seg, n = _space_segment(html[pos:])
    parts.append(seg); total += n
    return "".join(parts), total
