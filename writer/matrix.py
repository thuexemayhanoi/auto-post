"""Đọc matrix (chỉ đọc) và ghi sổ của máy.

Matrix là của chủ site. Máy chỉ ghi vào so-danh-dau.csv những bài nó đã đụng tới.
"""
import csv
import re
from datetime import datetime, timedelta, timezone

FIELDS = ["id", "trang_thai", "diem", "wp_id", "cap_nhat", "ly_do"]
# Bài về luật cần đối chiếu văn bản gốc, model nhỏ dễ bịa: để người viết.
LAW = re.compile(r"luật|pháp lý|\bphạt|bằng lái|giấy phép|giấy tờ|\bIDP\b|nồng độ|nghị định|biên giới|bảo hiểm|đăng ký xe|có được (?:đi|lái|phép)|cấm", re.I)


def _sheet(book, name):
    rows = book[name].iter_rows(values_only=True)
    head = next(rows)
    return [dict(zip(head, r)) for r in rows if r[0]]


def load_rows(path):
    """Các dòng matrix theo thứ tự lịch, gộp hai sheet."""
    import openpyxl  # chỉ cần khi đọc Excel, Actions không dùng
    book = openpyxl.load_workbook(path, read_only=True, data_only=True)
    info = {r["ID"]: r for r in _sheet(book, "Danh sách")}
    rows = []
    for plan in _sheet(book, "Lịch theo lô 48"):
        d = info[plan["ID"]]
        rows.append({
            "id": plan["ID"],
            "status": d["Trạng thái"],
            "lang": d["Ngôn ngữ"],
            "title": d["Tiêu đề đề xuất"],
            "keyword": d["Cụm từ khóa"],
            "entity": d["Thực thể"] or "",
            "slug": (plan["URL dự kiến"] or "").rstrip("/").rsplit("/", 1)[-1],
            "category": int(plan["ID danh mục"]) if plan["ID danh mục"] else 0,
            "region": d["Miền"] or "",
            "province": d["Tỉnh (34 tỉnh mới)"] or "",
            "old_name": d["Tên cũ"] or "",
            "silo": d["Silo"] or "",
            "topic": d["Nhóm chủ đề"] or "",
            "angle": d["Góc riêng / nguồn cần có"] or "",
            "note": d["Ghi chú QA"] or "",
            "cta": str(d["CTA thuê xe"] or "").startswith("Có"),
            "wp_id": plan["ID WordPress"] or "",
            "gio_dang": plan["Giờ dự kiến (Việt Nam)"].strftime("%Y-%m-%dT%H:%M:%S") if plan["Giờ dự kiến (Việt Nam)"] else "",
        })
    return rows


def is_law(row):
    return bool(LAW.search(" ".join((row["title"], row["keyword"] or "", row["topic"], row["angle"]))))


def load_ledger(path):
    try:
        with open(path, newline="", encoding="utf-8") as f:
            return {r["id"]: r for r in csv.DictReader(f)}
    except FileNotFoundError:
        return {}


def save_ledger(path, ledger):
    with open(path, "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, FIELDS)
        w.writeheader()
        w.writerows(ledger[k] for k in sorted(ledger))


def mark(ledger, row_id, status, **kw):
    now = datetime.now(timezone(timedelta(hours=7))).strftime("%Y-%m-%d %H:%M")
    old = ledger.get(row_id) or dict.fromkeys(FIELDS, "")
    ledger[row_id] = {**old, "id": row_id, "trang_thai": status, "cap_nhat": now, **kw}


def pick(rows, ledger, count=1, only=()):
    """Các dòng cần viết tiếp theo. `only` là ID chỉ định, vẫn phải còn TODO và chưa có trong sổ."""
    out = []
    for row in rows:
        if only and row["id"] not in only:
            continue
        if row["status"] != "TODO" or row["id"] in ledger:
            continue
        if row["lang"] != "vi" or not row["keyword"] or not row["slug"] or is_law(row):
            continue
        out.append(row)
        if len(out) == count:
            break
    return out
