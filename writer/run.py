"""Viết các bài được giao, chấm qua cổng, đạt thì lưu vào hàng chờ duyệt của WordPress.

Chỉ chạy khi có lệnh, không có lịch tự chạy. Log công khai nên chỉ in ID bài, tiến độ và điểm,
không in tiêu đề hay nội dung.

  python3 -m writer.run --model model.gguf --bai bai.json [--luu]
Không có --luu thì chỉ chạy thử, không ghi gì lên web.
"""
import argparse
import json
import os
import subprocess
import tempfile
import time
from pathlib import Path

from writer import judge, llm, site, sources
from writer.article import MIN_WORDS, Writer, words

ROOT = Path(__file__).parent.parent
ROUNDS = 3


def gate(article, review=None, offline=False):
    """Chạy cổng PHP. Trả về báo cáo; mã 2 là lỗi chạy nên dừng luôn."""
    with tempfile.TemporaryDirectory() as d:
        (Path(d) / "a.json").write_text(json.dumps(article, ensure_ascii=False), encoding="utf-8")
        cmd = ["php", str(ROOT / "gate/qa.php"), f"{d}/a.json"]
        if offline:
            cmd.append("--offline")
        if review:
            (Path(d) / "r.json").write_text(json.dumps(review, ensure_ascii=False), encoding="utf-8")
            cmd.append(f"--review={d}/r.json")
        r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode not in (0, 1):
        raise RuntimeError(r.stderr.strip()[:200])
    return {**json.loads(r.stdout), "passed": r.returncode == 0}


def codes(report):
    return sorted({i["code"] for i in report.get("critical") or []} | {i["code"] for i in report.get("errors") or []})


def produce(row, model, business, posts, log):
    """Viết rồi chấm, tối đa 3 vòng. Trả về (bài, báo cáo cuối, lịch sử điểm)."""
    w = Writer(model, row, site.nearby(row, posts), site.category(row["category"]), business, sources.wiki, site.body)
    article, history = w.write(log), []
    for n in range(1, ROUNDS + 1):
        base = gate(article)
        review, weak, missed = judge.review(w.ask_json, article, [m["tieu_de"] for m in w.outline["muc"]], w.questions)
        report = gate(article, {**review, "hash": base["hash"]})
        history.append(report["score"])
        log(f"vòng {n}: {report['score']} điểm, {words(article['content'])} từ, lỗi {codes(report) or 'không'}")
        if report["passed"] and words(article["content"]) >= MIN_WORDS - 50:
            return article, report, history, review
        if n < ROUNDS:
            short = sorted(range(len(w.body)), key=lambda i: words(w.body[i]))
            # Mục nên bỏ đi trước, rồi tới mục code đếm được lỗi, rồi mới tới lời chê của model.
            weak = [x for x in weak if x[2]] + w.stale() + [x for x in weak if not x[2]]
            weak = [x for n, x in enumerate(weak) if x[0] not in {y[0] for y in weak[:n]}] or [(short[0], "ngắn và chung chung.", False)]
            article = w.revise(weak, missed)
    return article, report, history, review


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--model", required=True)
    ap.add_argument("--bai", required=True, help="file JSON chứa danh sách dòng matrix")
    ap.add_argument("--luu", action="store_true", help="đạt cổng thì lưu vào hàng chờ duyệt")
    ap.add_argument("--in-bai", action="store_true", help="in cả bài ra log; chỉ dùng cho chủ đề đã công khai")
    ap.add_argument("--viet-lai", action="store_true", help="bỏ qua bước tìm bài trùng, chỉ dùng khi chạy thử")
    a = ap.parse_args()
    if a.luu and (a.viet_lai or a.in_bai):
        ap.error("--luu không đi cùng --viet-lai hay --in-bai")
    rows = json.loads(Path(a.bai).read_text(encoding="utf-8"))
    business = json.loads((ROOT / "gate/config.json").read_text(encoding="utf-8"))["business"]

    posts = site.all_posts()
    print(f"Trên web có {len(posts)} bài, kể cả nháp và hẹn giờ.", flush=True)
    index = ROOT / "data/published.json"
    index.parent.mkdir(exist_ok=True)
    model, results = None, []

    def finish(result):
        """In ngay từng bài: job có bị cắt giữa chừng thì các bài đã xong vẫn có kết quả."""
        results.append(result)
        print("KET_QUA " + json.dumps(result, ensure_ascii=False), flush=True)

    for row in rows:
        t0 = time.time()
        log = lambda s: print(f"[{row['id']} {(time.time() - t0) / 60:.0f} phút] {s}", flush=True)
        same = None if a.viet_lai else site.find_same(row, posts)
        if same:
            finish({"id": row["id"], "trang_thai": "TRUNG", "wp_id": same["post_id"], "diem": "", "ly_do": "đã có trên web"})
            continue
        skip = site.find_same(row, posts) if a.viet_lai else None
        others = [p for p in posts if p is not skip]
        index.write_text(json.dumps(others, ensure_ascii=False), encoding="utf-8")
        model = model or llm.load(a.model)
        article, report, history, review = produce(row, model, business, others, log)
        done = {"id": row["id"], "trang_thai": "BI_CHAN", "wp_id": "", "diem": report["score"],
                "ly_do": f"3 vòng: {history}; {', '.join(codes(report)) or 'dưới ngưỡng'}"}
        if report["passed"]:
            done.update(trang_thai="DAT", ly_do=f"vòng {len(history)}")
            if a.luu:
                done.update(trang_thai="CHO_DUYET", wp_id=site.save_pending(article))
                posts.append({"post_id": done["wp_id"], "slug": article["slug"], "title": article["title"], "url": "", "status": "pending", **{k: article[k] for k in ("seo_title", "meta_description", "focus_keyword")}})
        finish(done)
        if a.in_bai:
            print(json.dumps({"seo_title": article["seo_title"], "meta": article["meta_description"], "cham": review}, ensure_ascii=False, indent=1))
            print(judge.plain(article["content"]), flush=True)
    if os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as f:
            f.write("| Bài | Kết quả | Điểm | Ghi chú |\n|---|---|---|---|\n" + "".join(f"| {r['id']} | {r['trang_thai']} | {r['diem']} | {r['ly_do']} |\n" for r in results))


if __name__ == "__main__":
    main()
