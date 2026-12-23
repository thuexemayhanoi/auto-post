"""Lấy bài từ matrix và ghi kết quả vào sổ. Chạy trong phiên chat AI, không chạy trên Actions.

  python3 -m writer.queue lay --so-bai 3 > bai.json     # hoặc --id PBM-0001
  python3 -m writer.queue ghi < log-cua-actions.txt
"""
import argparse
import json
import re
import sys
from pathlib import Path

from writer import matrix

DATA = Path(__file__).parent.parent.parent / "auto-post-data"
MAX_ROWS = 5


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("viec", choices=["lay", "ghi"])
    ap.add_argument("--data", type=Path, default=DATA, help="thư mục repo auto-post-data")
    ap.add_argument("--so-bai", type=int, default=1)
    ap.add_argument("--id", nargs="*", default=[])
    a = ap.parse_args()
    book = a.data / "so-danh-dau.csv"
    ledger = matrix.load_ledger(book)
    if a.viec == "lay":
        count = len(a.id) or a.so_bai
        if not 1 <= count <= MAX_ROWS:
            ap.error(f"mỗi lệnh từ 1 đến {MAX_ROWS} bài")
        rows = matrix.pick(matrix.load_rows(a.data / "matrix/matrix.xlsx"), ledger, count, a.id)
        missing = set(a.id) - {r["id"] for r in rows}
        if missing or not rows:
            sys.exit(f"Không viết được: {', '.join(sorted(missing)) or 'hết bài phù hợp'} (đã làm, bài luật, hoặc không ở trạng thái TODO)")
        print(json.dumps(rows, ensure_ascii=False))
        return
    done = 0
    for line in re.findall(r"KET_QUA (\{.*\})", sys.stdin.read()):
        r = json.loads(line)
        if r["trang_thai"] == "DAT":  # chạy thử, chưa lưu gì lên web
            continue
        matrix.mark(ledger, r["id"], r["trang_thai"], diem=r["diem"], wp_id=r["wp_id"], ly_do=r["ly_do"])
        done += 1
    matrix.save_ledger(book, ledger)
    print(f"Đã ghi {done} bài vào sổ.")


if __name__ == "__main__":
    main()
