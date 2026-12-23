"""Chạy: python3 -m unittest discover -s tests"""
import json
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
FULL = {"title": 4, "meta": 4, "search_intent": 10, "content_quality": 10, "uniqueness": 4,
        "semantic": 5, "internal_links": 3, "eeat": 10, "aeo_geo": 3, "cta": 3}


def run(article, review=None):
    with tempfile.TemporaryDirectory() as d:
        a = Path(d, "a.json")
        a.write_text(article if isinstance(article, str) else json.dumps(article), encoding="utf-8")
        cmd = ["php", str(ROOT / "gate/qa.php"), str(a), "--offline"]
        if review is not None:
            r = Path(d, "r.json")
            r.write_text(json.dumps(review), encoding="utf-8")
            cmd.append(f"--review={r}")
        p = subprocess.run(cmd, capture_output=True, text=True)
        return p.returncode, json.loads(p.stdout) if p.stdout else None, p.stderr


def good_article():
    """Văn bản giả lập đủ dài, chỉ để thử cổng, không phải bài mẫu."""
    body = ["<p>Thuê xe máy Hà Nội theo ngày có giá tham khảo từ 150.000đ với xe số và 200.000đ với xe tay ga. "
            "Khách cần xác nhận xe còn sẵn, mức cọc và giấy tờ trước khi ký hợp đồng thuê.</p>"]
    for i in range(1, 9):
        body.append(f"<h2>Mục số {i} về chuẩn bị chuyến đi</h2>")
        for j in range(1, 6):
            body.append(f"<p>Đoạn {i}.{j} nêu bước chuẩn bị thứ {i * 10 + j}: người thuê kiểm tra phanh, đèn, lốp và gương, "
                        f"chụp lại tình trạng xe lúc nhận, đọc kỹ điều khoản rồi mới ký hợp đồng và bắt đầu di chuyển trong thành phố.</p>")
    body.append('<p>Mức giá từng dòng xe nằm trong <a href="https://thuexemaynguyentu.com/bo-suu-tap/bang-gia/">bảng giá các dòng xe</a>.</p>')
    body.append("<h2>Câu hỏi thường gặp</h2><h3>Có cần đặt trước không?</h3><p>Nên gọi trước để cửa hàng xác nhận xe còn sẵn.</p>")
    body.append('<p>Gọi <a href="tel:0942467674">0942467674</a> để đặt xe.</p>')
    return {"title": "Thuê xe máy Hà Nội theo ngày: giá, thủ tục và cách đặt xe",
            "focus_keyword": "thuê xe máy hà nội", "slug": "thue-xe-may-ha-noi-theo-ngay",
            "meta_description": "Thuê xe máy Hà Nội theo ngày tại Nguyễn Tú: giá tham khảo từ 150.000đ, thủ tục rõ ràng, "
                                "xe đủ loại. Gọi hoặc nhắn Zalo để giữ xe trước khi đến.",
            "content": "\n".join(body)}


class GateTest(unittest.TestCase):
    def setUp(self):
        self.article = good_article()
        _, report, err = run(self.article)
        self.assertIsNotNone(report, err)
        self.hash = report["hash"]

    def review(self, **over):
        return {"hash": self.hash, "reviewer": "test", "scores": {**FULL, **over}}

    def test_pass(self):
        code, r, err = run(self.article, self.review())
        self.assertEqual((code, r["critical"] if "critical" in r else []), (0, []), err)
        self.assertGreaterEqual(r["score"], 95)

    def test_no_review_blocks(self):
        code, r, _ = run(self.article)
        self.assertEqual((code, r["status"]), (1, "PENDING_REVIEW"))

    def test_partial_review_blocks(self):
        rv = self.review()
        del rv["scores"]["eeat"]
        self.assertEqual(run(self.article, rv)[0], 1)

    def test_threshold_85(self):
        base = run(self.article, self.review())[1]["score"]
        need = base - 85  # số điểm AI được phép mất
        cut_q = min(10, need)
        ok = self.review(content_quality=10 - cut_q, eeat=10 - (need - cut_q))
        code, r, _ = run(self.article, ok)
        self.assertEqual((code, r["score"]), (0, 85))
        ok["scores"]["cta"] -= 0.5
        code, r, _ = run(self.article, ok)
        self.assertEqual((code, r["score"]), (1, 84.5))

    def test_critical_blocks_even_with_high_score(self):
        self.article["content"] = self.article["content"].replace(
            "Nên gọi trước", 'Xem <a href="/a/">trang thứ nhất</a> và <a href="/b/">trang thứ hai</a>. Nên gọi trước')
        self.hash = run(self.article)[1]["hash"]
        code, r, _ = run(self.article, self.review())
        self.assertEqual(code, 1)
        self.assertGreaterEqual(r["score"], 85)
        self.assertEqual([i["code"] for i in r["critical"]], ["PARA_MULTI_LINK"])

    def slug_result(self, slug, **over):
        art = {**self.article, "slug": slug, **over}
        self.hash = run(art)[1]["hash"]
        code, r, _ = run(art, self.review())
        return code, [i["code"] for i in r.get("critical", [])]

    def test_bad_slugs_block(self):
        for slug in ["thuê-xe-máy-hà-nội", "đặt-xe-may", "thue-xe-mãy", "thue-xe-mạy", "租摩托车河内", "thue-xe-河内",
                     "バイク", "аренда-байка", "thue-xe-🏍", "thue-xe-♥", "%e7%a7%9f-xe", "Thue-Xe-May", "thue xe may",
                     "thue_xe_may", "thue--xe", "-thue-xe", "thue-xe-", "thue-xe\n", "2026", "thue-xe/may"]:
            with self.subTest(slug=slug):
                self.assertEqual(self.slug_result(slug), (1, ["SLUG_INVALID"]))

    def test_good_slugs_pass(self):
        for slug in ["thue-xe-may-ha-noi", "thue-xe-50cc-ha-noi", "thue-xe-may-2026"]:
            with self.subTest(slug=slug):
                self.assertEqual(self.slug_result(slug), (0, []))

    def test_missing_slug_uses_title(self):
        self.assertEqual(self.slug_result(""), (0, []))
        code, crit = self.slug_result("", title="租摩托车", seo_title=self.article["title"])
        self.assertEqual((code, "SLUG_INVALID" in crit), (1, True))

    def test_ai_critical_blocks(self):
        rv = self.review()
        rv["critical"] = [{"code": "FABRICATED_LEGAL", "evidence": "Bài trích một nghị định không tồn tại."}]
        self.assertEqual(run(self.article, rv)[0], 1)

    def test_stale_review_is_rejected(self):
        rv = self.review()
        self.article["content"] += "<p>Thêm một câu sau khi đã chấm.</p>"
        self.assertEqual(run(self.article, rv)[0], 2)

    def test_broken_input_never_passes(self):
        self.assertEqual(run("{hỏng")[0], 2)

    def test_same_result_as_live_site(self):
        """Kết quả validate-content của site ngày 2026-12-23 trên đúng bài này."""
        art = json.loads((ROOT / "tests/fixtures/bai-nhieu-loi.json").read_text(encoding="utf-8"))
        code, r, _ = run(art)
        self.assertEqual(code, 1)
        self.assertEqual(r["hash"], "66ee89b2c79c987ca7c691d95a7a17b0c22458bc99c35a38e320dd5f7fe76e01")
        self.assertEqual({i["code"] for i in r["critical"]},
                         {"WORD_COUNT_OUT_OF_RANGE", "PARA_MULTI_LINK", "BUSINESS_PHONE_WRONG", "BUSINESS_PRICE_WRONG"})
        # Site chấm 34; ở đây 35 vì repo đã khai báo trang Hub còn site thì chưa.
        self.assertEqual(r["partial"], {"earned": 35, "max": 44})


if __name__ == "__main__":
    unittest.main()
