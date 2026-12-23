"""Test phần viết bài với model giả: không cần tải model, không gọi mạng."""
import json
import re
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).parent.parent
sys.path.insert(0, str(ROOT))
from writer import judge, matrix, site  # noqa: E402
from writer.article import Writer, clean, drop_strange, strange_facts, to_html, words  # noqa: E402
from writer.run import gate  # noqa: E402

BUSINESS = json.loads((ROOT / "gate/config.json").read_text(encoding="utf-8"))["business"]
ROW = {"id": "PBM-0001", "status": "TODO", "lang": "vi", "title": "Đổ xăng dọc đường khi đi xe máy xa Hà Nội", "keyword": "đổ xăng dọc đường",
       "entity": "đổ xăng", "slug": "do-xang-doc-duong-khi-di-xe-may-xa", "category": 9, "region": "Miền Bắc", "province": "", "old_name": "",
       "silo": "Kinh nghiệm", "topic": "Đổ xăng", "angle": "", "note": "", "cta": True, "wp_id": ""}
CAT = {"id": 9, "name": "Kinh nghiệm đi xe", "url": "https://thuexemaynguyentu.com/blog/kinh-nghiem/"}
POSTS = [{"title": f"Bài liên quan số {n}", "url": f"https://thuexemaynguyentu.com/bai-{n}/", "text": ""} for n in "abc"]
NOUNS = "bình cây kim van lốp ga dốc trạm quốc lộ đèo mưa sương chợ làng cầu bến phà núi rừng đồng ruộng xóm phố ngõ quán bếp mũ áo găng giày".split()


def prose(seed, n):
    """Đoạn văn vô nghĩa nhưng không lặp, để thử phần ghép và đếm."""
    w = [NOUNS[(seed * 7 + i * (3 + seed % 5) + i // 9) % len(NOUNS)] for i in range(n)]
    return " ".join(" ".join(w[i:i + 12]).capitalize() + "." for i in range(0, n, 12))


class FakeLLM:
    calls = 0

    def create_chat_completion(self, messages, response_format=None, **kw):
        FakeLLM.calls += 1
        task = messages[-1]["content"]
        if not response_format:
            text = "\n\n".join(prose(FakeLLM.calls * 3 + j, 72) for j in range(3))
            if "đúng 2 câu" in task:
                text = "Chuyến này nên chọn xe số vì bình xăng dễ đoán và máy khỏe. Khi nhận xe hãy nhờ cửa hàng chỉ kim xăng."
        else:
            props = response_format["schema"]["properties"]
            if "trang" in props:
                d = {"trang": ["Xăng"] * 4}
            elif "muc" in props:
                d = {"y_dinh": "biết khi nào cần đổ", "muc": [{"tieu_de": f"Mục {NOUNS[i]} cần xem trước", "y": ["a", "b", "c"], "dang": "doan"} for i in range(8)]}
            elif "seo_title" in props:
                d = {"seo_title": ["ngắn", "Đổ xăng dọc đường: khi nào nên dừng và xem gì trước"] * 2,
                     "meta": ["Đổ xăng dọc đường khi đi xe máy xa: cách canh bình, chọn cây xăng, việc cần xem trước khi đi và lúc nào nên dừng sớm. Xem ngay để chủ động."] * 4,
                     "tra_loi": "Đổ xăng dọc đường nên làm khi kim còn khoảng nửa bình. " + prose(5, 40)}
            elif "hoi_dap" in props:
                d = {"hoi_dap": [{"hoi": f"Câu hỏi {NOUNS[i]} là gì?", "dap": prose(50 + i, 36)} for i in range(5)]}
            else:
                keys = props["diem"]["properties"]
                d = {"uu_diem": "ổn", "loi": ["x", "y"], "muc_yeu": [{"tieu_de": "## Mục bình cần xem trước", "vi_sao": "chung chung"}],
                     "loi_nang": [{"ma": "FABRICATED_LEGAL", "trich": "câu này không hề có trong bài viết"}], "diem": {k: 10 for k in keys}}
            text = json.dumps(d, ensure_ascii=False)
        return {"choices": [{"message": {"content": text}}]}


class WriterTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS,
                       lambda t: [{"title": "Kim", "url": "https://vi.wikipedia.org/wiki/Kim", "text": "Kim loại."}])
        cls.article = cls.w.write()

    def test_article_passes_the_php_gate(self):
        r = gate(self.article, offline=True)
        self.assertEqual((r.get("critical"), r.get("errors"), r["partial"]), (None, None, {"earned": 44, "max": 44}), r.get("warnings"))
        self.assertGreaterEqual(words(self.article["content"]), 1500)

    def test_one_internal_link_per_paragraph(self):
        for p in re.findall(r"<p>.*?</p>", self.article["content"], re.S):
            self.assertLessEqual(len(re.findall(r'href="https://thuexemaynguyentu', p)), 1, p)

    def test_title_and_slug_come_from_matrix(self):
        self.assertEqual((self.article["title"], self.article["slug"]), (ROW["title"], ROW["slug"]))

    def test_no_rental_paragraph_when_matrix_says_no(self):
        w = Writer(FakeLLM(), {**ROW, "cta": False}, POSTS, CAT, BUSINESS, lambda t: [])
        self.assertNotIn("zalo.me", w.write()["content"])

    def test_judge_is_capped_and_ignores_unproven_critical(self):
        rv, weak = judge.review(self.w.ask, self.article, [m["tieu_de"] for m in self.w.outline["muc"]])
        self.assertEqual(rv["critical"], [])
        self.assertLessEqual(rv["scores"]["eeat"], 8)
        self.assertEqual(weak, [(0, "chung chung")])


class FactTest(unittest.TestCase):
    def test_unsupported_numbers_are_dropped(self):
        src = "Đèo dài 20 km, mở năm 1959."
        self.assertEqual(strange_facts("Đèo dài 20 km từ năm 1959.", src), [])
        for bad in ("Đèo dài 35 km.", "Vé vào cửa 50.000đ.", "Mở cửa từ năm 1994.", "Theo Nghị định 100 thì được.", "Gọi 0912345678 nhé."):
            self.assertTrue(strange_facts(bad, src), bad)
            self.assertEqual(drop_strange("Câu tốt. " + bad, src), ("Câu tốt.", 1), bad)

    def test_harmless_numbers_stay(self):
        self.assertEqual(strange_facts("Buộc 2 dây, dừng 3 lần, kiểm tra 4 góc.", ""), [])

    def test_markup_and_links_from_model_are_removed(self):
        self.assertEqual(clean("## Đề mục\n**Đậm** và [chữ](https://x.vn) 😀"), "Đậm và chữ")
        self.assertEqual(to_html("Mở <b>\n- một\n- hai\nCuối"), "<p>Mở &lt;b&gt;</p>\n<ul><li>một</li><li>hai</li></ul>\n<p>Cuối</p>")


class PickTest(unittest.TestCase):
    def rows(self):
        return [{**ROW, "id": "A", "status": "PUBLISHED"}, {**ROW, "id": "B"}, {**ROW, "id": "C", "title": "Mức phạt khi quá tốc độ"},
                {**ROW, "id": "D", "lang": "en"}, {**ROW, "id": "E"}]

    def test_skips_done_law_and_english(self):
        ids = lambda ledger, **k: [r["id"] for r in matrix.pick(self.rows(), ledger, 5, **k)]
        self.assertEqual(ids({}), ["B", "E"])
        self.assertEqual(ids({"B": {"trang_thai": "NHAP"}}), ["E"])
        self.assertEqual(ids({}, only=["A", "C"]), [])

    def test_ledger_roundtrip(self):
        with tempfile.TemporaryDirectory() as d:
            led = {}
            matrix.mark(led, "B", "NHAP", diem=88, wp_id=5, ly_do="vòng 1")
            matrix.save_ledger(f"{d}/so.csv", led)
            self.assertEqual(matrix.load_ledger(f"{d}/so.csv")["B"]["wp_id"], "5")
            self.assertEqual(matrix.load_ledger(f"{d}/khong-co.csv"), {})

    def test_existing_post_is_found_by_slug_or_title(self):
        post = {"post_id": 1, "slug": "khac", "title": "Đổ xăng dọc đường khi đi xe máy xa Hà Nội?"}
        self.assertEqual(site.find_same(ROW, [post]), post)
        self.assertEqual(site.find_same(ROW, [{**post, "title": "Khác hẳn", "slug": ROW["slug"]}])["post_id"], 1)
        self.assertIsNone(site.find_same(ROW, [{**post, "title": "Đổ xăng ở Hà Giang"}]))


if __name__ == "__main__":
    unittest.main()
