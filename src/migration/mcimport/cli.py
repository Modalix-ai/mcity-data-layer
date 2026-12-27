"""python -m mcimport run --db old.db --out DIR [--as-of YYYYMMDD] [--limit N] [--policy k=v ...] [--only users,articles,forum]

קורא את הדאמפ (SQLite, קריאה בלבד) וכותב קבצי JSONL + דוח. לא נוגע באתר.
הפלט מכיל מידע אישי ולכן חייב להיות מחוץ לריפו.
"""
import argparse
import datetime
import hashlib
import json
import os
import sqlite3
import sys
from collections import Counter

from . import __version__
from .articles import build_articles, load_sections
from .config import load_removed_sections
from .config import Policy, load_domains, load_overrides
from .forum import build_forum
from .report import build_report
from .textutil import norm_name
from .users import alias_rows, build_experts, build_staff_and_writers

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))


def _write_jsonl(path, rows):
    h = hashlib.sha256()
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        for r in rows:
            line = json.dumps(r, ensure_ascii=False, sort_keys=True) + "\n"
            f.write(line)
            h.update(line.encode("utf-8"))
    return h.hexdigest()


def run(db_path, out_dir, as_of=None, limit=None, policy=None, only=None, overrides_path=None, domains_path=None):
    policy = policy or Policy()
    out_abs = os.path.abspath(out_dir)
    if out_abs == REPO_ROOT or out_abs.startswith(REPO_ROOT + os.sep):
        raise SystemExit("הפלט מכיל מידע אישי ולכן אסור שיהיה בתוך הריפו: " + out_abs)
    only = set(only or ["users", "articles", "forum"])
    as_of = as_of or datetime.date.today().strftime("%Y%m%d")
    os.makedirs(out_abs, exist_ok=True)

    db = sqlite3.connect("file:%s?mode=ro" % db_path, uri=True)
    dm = load_domains(domains_path)
    secs, sec_cls = load_sections(db, load_overrides(overrides_path))
    secs_by_id = {s["id"]: s for s in secs}

    experts, st_users = build_experts(db, dm, policy, as_of)
    experts_by_id = {r["legacy_id"]: r for r in experts}
    staff_writers, widx, st_writers, wdups = build_staff_and_writers(db, policy, experts_by_id)
    arts, st_art, collisions = build_articles(db, dm, sec_cls, secs_by_id, experts_by_id, widx, policy, limit=limit)
    art_ids = {a["legacy_id"] for a in arts}
    forum, st_forum = build_forum(db, experts_by_id, art_ids, policy)

    sec_counts = Counter()
    for (raw,) in db.execute("select sections from rt_articles"):
        from .articles import _ints
        for s in _ints(raw):
            sec_counts[s] += 1

    sec_rows = []
    for sid, c in sorted(sec_cls.items()):
        row = dict(c, id=sid, name=secs_by_id[sid]["name"].strip(), articles=sec_counts.get(sid, 0))
        if policy.removed_sections == "exclude" and sid in load_removed_sections():
            row["removed"] = True    # הלקוח (25.11): המדור והכתבות שלו לא עוברים
        if c["kind"] == "unreviewed":
            n = norm_name(row["name"])
            # רמז בלבד: התאמת שם למומחה. לא מופעל אוטומטית כי יש שמות כפולים.
            row["name_match_expert_ids"] = sorted(i for i, e in experts_by_id.items()
                                                  if e["display_name"] and (e["display_name"] == n or n.startswith(e["display_name"] + " ")))
        sec_rows.append(row)
    db.close()
    files = {}
    if "users" in only:
        files["users.jsonl"] = [r for r in experts if not r.get("removed")] + staff_writers
    if "articles" in only:
        files["articles.jsonl"] = arts
    if "forum" in only:
        files["forum.jsonl"] = forum
    files["sections.jsonl"] = sec_rows

    hashes, counts = {}, {}
    for name, rows in files.items():
        hashes[name] = _write_jsonl(os.path.join(out_abs, name), rows)
        counts[name] = len(rows)
    rep = build_report(policy, as_of, sec_cls, secs_by_id, sec_counts, st_users, st_writers, st_art, st_forum,
                       collisions, wdups, counts)
    with open(os.path.join(out_abs, "report.md"), "w", encoding="utf-8") as f:
        f.write(rep)
    manifest = {"version": __version__, "as_of": as_of, "limit": limit, "policy": vars(policy), "sha256": hashes, "counts": counts}
    with open(os.path.join(out_abs, "manifest.json"), "w", encoding="utf-8") as f:
        json.dump(manifest, f, ensure_ascii=False, indent=2, sort_keys=True)
    return manifest, rep


def _email_aliases(a):
    import csv
    out_abs = os.path.abspath(a.out)
    if out_abs == REPO_ROOT or out_abs.startswith(REPO_ROOT + os.sep):
        raise SystemExit("הפלט מכיל מידע אישי ולכן אסור שיהיה בתוך הריפו: " + out_abs)
    os.makedirs(out_abs, exist_ok=True)
    policy = Policy.from_pairs(a.policy)
    as_of = a.as_of or datetime.date.today().strftime("%Y%m%d")
    db = sqlite3.connect("file:%s?mode=ro" % a.db, uri=True)
    experts, _ = build_experts(db, load_domains(), policy, as_of)
    db.close()
    rows = alias_rows(experts)
    with open(os.path.join(out_abs, "email-aliases.csv"), "w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=["id", "kind", "name", "active", "status", "original_email", "group_size", "alias"])
        w.writeheader()
        w.writerows(rows)
    with open(os.path.join(out_abs, "alias-forwarders.csv"), "w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["alias", "forward_to"])
        w.writerows((r["alias"], a.forward_to) for r in rows)
    by_status = Counter(r["status"] for r in rows)
    print("כתובות alias: %d (%s) -> %s" % (len(rows), ", ".join("%s=%d" % kv for kv in sorted(by_status.items())), out_abs))
    return 0


def main(argv=None):
    ap = argparse.ArgumentParser(prog="mcimport")
    sub = ap.add_subparsers(dest="cmd", required=True)
    r = sub.add_parser("run")
    r.add_argument("--db", required=True)
    r.add_argument("--out", required=True)
    r.add_argument("--as-of")
    r.add_argument("--limit", type=int)
    r.add_argument("--policy", action="append", default=[])
    r.add_argument("--only")
    m = sub.add_parser("images-manifest", help="רשימת קבצי התמונות הצפויים מהדאמפ (CSV)")
    m.add_argument("--db", required=True)
    m.add_argument("--out", required=True, help="נתיב קובץ CSV")
    c = sub.add_parser("images-check", help="בדיקת נוכחות מול תיקיית תמונות (לא קורא ולא ממיר)")
    c.add_argument("--folder", required=True)
    c.add_argument("--manifest", required=True)
    c.add_argument("--report")
    c.add_argument("--db", help="אופציונלי: מחשב כמה כתבות איבדו תמונה ראשית, לפי שנה")
    v = sub.add_parser("images-convert", help="המרת תמונות ל-WebP (מקור לקריאה בלבד, פלט לתיקייה חדשה מחוץ למקור)")
    v.add_argument("--folder", required=True, help="תיקיית המקור (files_media), לא משתנה")
    v.add_argument("--manifest", required=True, help="CSV מ-images-manifest")
    v.add_argument("--out", required=True, help="תיקיית פלט חדשה; הקבצים ב-<out>/webp, הטבלה ב-<out>/images-converted.csv")
    v.add_argument("--max-width", type=int, default=1600)
    v.add_argument("--target-kb", type=int, default=150)
    v.add_argument("--max-kb", type=int, default=250)
    v.add_argument("--min-quality", type=int, default=60)
    v.add_argument("--max-quality", type=int, default=82)
    v.add_argument("--workers", type=int, default=0, help="0 = מספר הליבות פחות אחת")
    v.add_argument("--source", help="רק מקור אחד (למשל article_main)")
    v.add_argument("--limit", type=int, help="רק N הקבצים הראשונים (לבדיקה)")
    v.add_argument("--dry-run", action="store_true", help="תכנון בלבד, בלי המרה")
    v.add_argument("--force", action="store_true", help="המרה מחדש גם לקבצים שכבר הומרו")
    v.add_argument("--tolerate-truncated", action="store_true", help="לקבל קבצים חתוכים (נטענים חלקית)")
    q = sub.add_parser("completeness", help="דוח חוסרים למומחים (CSV) לבדיקת הלקוח, מקבצי הפלט של run. מכיל שמות: מחוץ לריפו")
    q.add_argument("--run-dir", required=True, help="תיקיית הפלט של run (users.jsonl, articles.jsonl)")
    q.add_argument("--out", required=True, help="תיקיית פלט (מחוץ לריפו)")
    q.add_argument("--as-of")
    e = sub.add_parser("email-aliases", help="רשימת המומחים שמקבלים כתובת alias (CSV, מכיל מידע אישי: מחוץ לריפו)")
    e.add_argument("--db", required=True)
    e.add_argument("--out", required=True, help="תיקיית פלט (מחוץ לריפו)")
    e.add_argument("--as-of")
    e.add_argument("--policy", action="append", default=[])
    e.add_argument("--forward-to", default="info@mcity.co.il", help="היעד בקובץ ההעברות ל-SPD")
    a = ap.parse_args(argv)
    if a.cmd == "email-aliases":
        return _email_aliases(a)
    if a.cmd == "completeness":
        from . import completeness as cp
        out_abs = os.path.abspath(a.out)
        if out_abs == REPO_ROOT or out_abs.startswith(REPO_ROOT + os.sep):
            raise SystemExit("הפלט מכיל שמות אמיתיים ולכן אסור שיהיה בתוך הריפו: " + out_abs)
        os.makedirs(out_abs, exist_ok=True)
        as_of = a.as_of or datetime.date.today().strftime("%Y%m%d")
        users = cp.read_jsonl(os.path.join(a.run_dir, "users.jsonl"))
        rows, held = cp.expert_rows(users, as_of)
        cols = list(rows[0].keys()) if rows else []
        cp.write_csv(os.path.join(out_abs, "completeness-experts.csv"), rows, cols)
        cp.write_csv(os.path.join(out_abs, "completeness-held.csv"), held, ["id", "name", "reason", "field"])
        n_art, art = cp.article_summary(cp.read_jsonl(os.path.join(a.run_dir, "articles.jsonl")))
        print("מומחים: {} (ממתינים להחלטה: {}); כתבות לכתיבה: {:,}; חוסרים בכתבות: {}".format(len(rows), len(held), n_art, dict(art)))
        return 0
    if a.cmd == "images-manifest":
        from . import images
        rows = images.build_manifest(a.db)
        images.write_manifest(rows, a.out)
        print("קבצים צפויים: {:,} -> {}".format(len(rows), a.out))
        return 0
    if a.cmd == "images-convert":
        from . import images, images_convert as ic
        try:
            res = ic.run(a.folder, images.read_manifest(a.manifest), a.out, a.source, a.limit, a.workers, a.dry_run,
                         max_width=a.max_width, target_kb=a.target_kb, max_kb=a.max_kb, min_quality=a.min_quality,
                         max_quality=a.max_quality, force=a.force, tolerate_truncated=a.tolerate_truncated)
        except ValueError as ex:
            print("שגיאה:", ex, file=sys.stderr)
            return 2
        if a.dry_run:
            print(ic.format_plan(res))
            return 0
        ic.write_csv(res["results"], os.path.join(res["out"], "images-converted.csv"))
        text = ic.format_report(res)
        with open(os.path.join(res["out"], "images-convert-report.md"), "w", encoding="utf-8") as f:
            f.write(text)
        print(text)
        return 1 if any(r["status"] == "failed" for r in res["results"]) else 0
    if a.cmd == "images-check":
        from . import images
        text = images.format_check(images.check_folder(a.folder, images.read_manifest(a.manifest), a.db))
        if a.report:
            with open(a.report, "w", encoding="utf-8") as f:
                f.write(text)
        print(text)
        return 0
    manifest, _ = run(a.db, a.out, a.as_of, a.limit, Policy.from_pairs(a.policy), a.only.split(",") if a.only else None)
    print(json.dumps(manifest["counts"], ensure_ascii=False))
    print("report:", os.path.join(os.path.abspath(a.out), "report.md"))
    return 0


if __name__ == "__main__":
    sys.exit(main())
