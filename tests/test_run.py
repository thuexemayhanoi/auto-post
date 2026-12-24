"""Chạy cả lệnh writer.run với model giả và WordPress giả: đạt thì vào hàng chờ duyệt, trùng thì bỏ qua, rớt thì không lưu."""
import contextlib
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).parent.parent))
from tests.test_writer import CAT, POSTS, ROW, FakeLLM  # noqa: E402
from wordpress import check_login  # noqa: E402
from writer import matrix, queue, run  # noqa: E402


class RunTest(unittest.TestCase):
    def go(self, rows, *flags, honest=True, posts=POSTS):
        saved, llm = [], FakeLLM()
        llm.honest = honest
        real = run.gate
        with tempfile.TemporaryDirectory() as d, mock.patch.multiple(
                run.site, all_posts=lambda: [dict(p) for p in posts], category=lambda c: CAT, body=lambda p, r: "Buộc đồ thấp.",
                save_pending=lambda a: saved.append(a) or 900 + len(saved)), \
                mock.patch.object(run.sources, "wiki", lambda t: []), mock.patch.object(run.llm, "load", lambda p: llm), \
                mock.patch.object(run, "ROOT", run.ROOT), mock.patch.object(run, "gate", lambda a, r=None: real(a, r, offline=True)):
            f = Path(d) / "bai.json"
            f.write_text(json.dumps(rows, ensure_ascii=False), encoding="utf-8")
            out = io.StringIO()
            with mock.patch.object(sys, "argv", ["run", "--model", "x", "--bai", str(f), *flags]), contextlib.redirect_stdout(out):
                run.main()
        return saved, [json.loads(l[8:]) for l in out.getvalue().splitlines() if l.startswith("KET_QUA ")], out.getvalue()

    def test_pass_saves_pending_and_log_hides_content(self):
        saved, res, log = self.go([ROW], "--luu")
        self.assertEqual(([r["trang_thai"] for r in res], res[0]["wp_id"], len(saved)), (["CHO_DUYET"], 901, 1))
        self.assertGreaterEqual(res[0]["diem"], 85)
        for secret in (ROW["title"], ROW["keyword"], saved[0]["seo_title"]):
            self.assertNotIn(secret, log)

    def test_trial_run_never_saves(self):
        saved, res, _ = self.go([ROW])
        self.assertEqual((saved, res[0]["trang_thai"]), ([], "DAT"))

    def test_blocked_article_is_not_saved(self):
        saved, res, _ = self.go([ROW], "--luu", honest=False)
        self.assertEqual((saved, res[0]["trang_thai"]), ([], "BI_CHAN"))

    def test_existing_or_repeated_article_is_skipped(self):
        saved, res, _ = self.go([ROW, {**ROW, "id": "PBM-0002"}], "--luu")
        self.assertEqual(([r["trang_thai"] for r in res], len(saved)), (["CHO_DUYET", "TRUNG"], 1))

    def test_results_go_into_ledger(self):
        _, _, log = self.go([ROW], "--luu")
        with tempfile.TemporaryDirectory() as d:
            stamped = "\n".join("2026-12-24T01:02:03.0Z " + l for l in log.splitlines())
            with mock.patch.object(sys, "argv", ["queue", "ghi", "--data", d]), mock.patch.object(sys, "stdin", io.StringIO(stamped)), \
                    contextlib.redirect_stdout(io.StringIO()):
                queue.main()
            self.assertEqual(matrix.load_ledger(f"{d}/so-danh-dau.csv")[ROW["id"]]["trang_thai"], "CHO_DUYET")


class LoginTest(unittest.TestCase):
    def attempts(self, *answers):
        left = list(answers)
        with mock.patch.object(check_login, "login", lambda: left.pop(0)), mock.patch.object(check_login.time, "sleep", lambda s: None), \
                contextlib.redirect_stdout(io.StringIO()):
            return check_login.main(), len(left)

    def test_retries_only_lost_connections(self):
        lost = "Không kết nối được web: URLError"
        self.assertEqual(self.attempts(lost, None), (None, 0))
        self.assertEqual(self.attempts(lost, lost, lost, None), (lost, 1))
        self.assertEqual(self.attempts("Đăng nhập thất bại: HTTP 401", None), ("Đăng nhập thất bại: HTTP 401", 1))


if __name__ == "__main__":
    unittest.main()
