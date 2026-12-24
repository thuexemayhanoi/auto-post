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
from writer.article import SECTIONS, Writer, clean, drop_copied, drop_strange, strange_facts, to_html, words  # noqa: E402
from writer.run import gate  # noqa: E402

BUSINESS = json.loads((ROOT / "gate/config.json").read_text(encoding="utf-8"))["business"]
ROW = {"id": "PBM-0001", "status": "TODO", "lang": "vi", "title": "Đổ xăng dọc đường khi đi xe máy xa Hà Nội", "keyword": "đổ xăng dọc đường",
       "entity": "đổ xăng", "slug": "do-xang-doc-duong-khi-di-xe-may-xa", "category": 9, "region": "Miền Bắc", "province": "", "old_name": "",
       "silo": "Kinh nghiệm", "topic": "Đổ xăng", "angle": "", "note": "", "cta": True, "wp_id": ""}
CAT = {"id": 9, "name": "Kinh nghiệm đi xe", "url": "https://thuexemaynguyentu.com/blog/kinh-nghiem/"}
POSTS = [{"post_id": i, "status": "publish", "slug": f"bai-{n}", "title": f"Bài liên quan số {n}", "url": f"https://thuexemaynguyentu.com/bai-{n}/"} for i, n in enumerate("abc")]
NOUNS = "bình cây kim van lốp ga dốc trạm quốc lộ đèo mưa sương chợ làng cầu bến phà núi rừng đồng ruộng xóm phố ngõ quán bếp mũ áo găng giày".split()


def prose(seed, n):
    """Đoạn văn vô nghĩa nhưng không lặp, để thử phần ghép và đếm."""
    w = [NOUNS[(seed * 7 + i * (3 + seed % 5) + i // 9) % len(NOUNS)] for i in range(n)]
    return " ".join(" ".join(w[i:i + 12]).capitalize() + "." for i in range(0, n, 12))


class FakeLLM:
    calls = 0
    forced = 0
    broken = False  # trả JSON hỏng khi không bị ép
    honest = True  # trích câu có thật trong bài, hay bịa câu trích

    def create_chat_completion(self, messages, response_format=None, **kw):
        FakeLLM.calls += 1
        task = messages[-1]["content"]
        asks_json = "Chỉ trả về JSON" in task
        FakeLLM.forced += bool(response_format)
        if asks_json and self.broken:
            text = "Đây là kết quả: {hỏng"
        elif not response_format and not asks_json:
            text = "\n\n".join(prose(FakeLLM.calls * 3 + j, 72) for j in range(3))
        else:
            mau = task[task.rindex("\n{") + 1:] if asks_json else ""
            props = {k: 1 for k in ("trang", "vi_sao", "muc", "seo_title", "cau_hoi", "hoi_dap") if f'"{k}": ' in mau and '"diem"' not in mau} if asks_json else response_format["schema"]["properties"]
            if "trang" in props:
                d = {"bai": [2, 1, 99, 3], "trang": ["Xăng"] * 4}
            elif "vi_sao" in props:
                d = {"xe": "xe_so", "vi_sao": "Chuyến này nên chọn xe số vì bình xăng dễ đoán và máy khỏe. Khi nhận xe hãy nhờ người giao chỉ kim xăng."}
            elif "muc" in props:
                d = {"y_dinh": "biết khi nào cần đổ", "muc": [{"tieu_de": f"Mục {NOUNS[i]} cần xem trước", "y": ["a", "b", "c"], "dang": "doan"} for i in range(SECTIONS)]}
            elif "seo_title" in props:
                d = {"seo_title": ["ngắn", "Đổ xăng dọc đường: khi nào nên dừng và xem gì trước"] * 2,
                     "meta": ["Đổ xăng dọc đường khi đi xe máy xa: cách canh bình, chọn cây xăng, việc cần xem trước khi đi và lúc nào nên dừng sớm. Xem ngay để chủ động."] * 4,
                     "tra_loi": "Đổ xăng dọc đường nên làm khi kim còn khoảng nửa bình. " + prose(5, 40)}
            elif "cau_hoi" in props:
                d = {"cau_hoi": [f"Câu {i}?" for i in range(5)]}
            elif "hoi_dap" in props:
                d = {"hoi_dap": [{"hoi": f"Câu hỏi {NOUNS[i]} là gì?", "dap": prose(50 + i, 36)} for i in range(5)]}
            else:
                keys = ["content_quality", "uniqueness", "semantic", "eeat", "title", "meta"]
                real = [l for l in task.split("\n") if len(l.split()) > 20 and l.endswith(".")]
                d = {"tra_loi": [{"cau": i + 1, "muc": "du", "trich": real[i].split(". ")[0] if self.honest else f"câu số {i} này nghe rất hợp lý nhưng không có"} for i in range(5)],
                     "loi": ["x", "y"], "muc_yeu": [{"tieu_de": "## Mục bình cần xem trước", "vi_sao": "chung chung", "nen": "viet_lai"}],
                     "loi_nang": [{"ma": "FABRICATED_LEGAL", "trich": "câu này không hề có trong bài viết"}], "diem": {k: 10 for k in keys}}
            text = "```json\n" + json.dumps(d, ensure_ascii=False) + "\n```" if asks_json else json.dumps(d, ensure_ascii=False)
        return {"choices": [{"message": {"content": text}}]}


class WriterTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS,
                       lambda t: [{"title": "Kim", "url": "https://vi.wikipedia.org/wiki/Kim", "text": "Kim loại."}], lambda post, row: "Đèo dài 45 km. Buộc đồ thấp cho dễ lái.")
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

    def test_bad_json_falls_back_to_schema(self):
        llm = FakeLLM()
        w = Writer(llm, ROW, POSTS, CAT, BUSINESS, lambda t: [])
        w.write()
        self.assertEqual(w.forced, 0)
        llm.broken = True
        w = Writer(llm, ROW, POSTS, CAT, BUSINESS, lambda t: [])
        self.assertIn("Câu hỏi thường gặp", w.write()["content"])
        self.assertGreater(w.forced, 3)

    def test_section_gutted_by_filters_is_rewritten_once(self):
        w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS, lambda t: [])
        w.write()
        tasks = []

        def ask(task, *a, **k):
            tasks.append(task)
            return "Tỉnh có 1.900.000 người. Những con số này rất lớn." if len(tasks) == 1 else prose(9, 120)
        w.ask = ask
        self.assertGreater(words(w.section(0)), 90)
        self.assertEqual(len(tasks), 2)
        self.assertIn("không nêu con số", tasks[1])

    def test_duplicate_section_is_removed_only_when_long_enough(self):
        w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS, lambda t: [])
        w.write()
        title = w.outline["muc"][3]["tieu_de"]
        self.assertNotIn(title, w.revise([(3, "trùng.", True)])["content"])
        self.assertEqual(len(w.body), len(w.outline["muc"]))
        w.body = [prose(i, 60) for i in range(len(w.body))]
        w.section = lambda i, advice="": "Viết lại."
        w.revise([(0, "trùng.", True)])
        self.assertEqual((len(w.body), w.body[0]), (len(w.outline["muc"]), "Viết lại."))

    def test_bike_follows_the_title(self):
        for title, car in (("Xe tay ga leo dốc", "Honda Vision"), ("Xe số leo dốc", "Honda Wave"), ("Xe số hay tay ga", "Honda Wave")):
            w = Writer(FakeLLM(), {**ROW, "title": title}, POSTS, CAT, BUSINESS, lambda t: [])
            w.write()
            self.assertEqual(w.car, car, title)

    def test_model_picks_related_posts_and_other_places_lose_numbers(self):
        self.assertEqual([p["slug"] for p in self.w.posts], ["bai-b", "bai-a", "bai-c"])
        self.assertIn("Buộc đồ thấp cho dễ lái.", self.w.docs)
        self.assertNotIn("45 km", self.w.docs)

    def test_price_matches_recommended_bike(self):
        self.assertIn("Honda Wave", self.article["content"])
        self.assertNotIn("Honda Vision", self.article["content"])

    def test_padded_sections_are_flagged(self):
        w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS, lambda t: [])
        w.write()
        self.assertEqual(w.stale(), [])
        w.body[2] += " Việc này giúp bạn đảm bảo an toàn trong suốt hành trình."
        self.assertEqual([x[0] for x in w.stale()], [2])

    def test_no_rental_paragraph_when_matrix_says_no(self):
        w = Writer(FakeLLM(), {**ROW, "cta": False}, POSTS, CAT, BUSINESS, lambda t: [])
        self.assertNotIn("zalo.me", w.write()["content"])

    def judge(self, honest=True, **change):
        self.w.llm.honest = honest
        article = {**self.article, **change}
        return judge.review(self.w.ask_json, article, [m["tieu_de"] for m in self.w.outline["muc"]], self.w.questions)

    def test_judge_is_capped_and_ignores_unproven_critical(self):
        before = FakeLLM.forced
        rv, weak, missed = self.judge()
        self.assertEqual(FakeLLM.forced, before)
        self.assertEqual((rv["critical"], missed), ([], []))
        self.assertEqual(rv["scores"]["search_intent"], 9)
        self.assertLessEqual(rv["scores"]["eeat"], 8)
        self.assertEqual(weak, [(0, "chung chung", False)])
        base = gate(self.article, offline=True)
        self.assertTrue(gate(self.article, {**rv, "hash": base["hash"]}, offline=True)["passed"])

    def test_invented_quotes_earn_nothing_and_block(self):
        """Model cho điểm tối đa nhưng trích câu không có trong bài: coi như lạc đề, phải bị chặn."""
        rv, _, missed = self.judge(honest=False)
        self.assertEqual((rv["scores"]["search_intent"], len(missed)), (0, 5))
        base = gate(self.article, offline=True)
        r = gate(self.article, {**rv, "hash": base["hash"]}, offline=True)
        self.assertFalse(r["passed"])
        self.assertLess(r["score"], 75)

    def test_cliche_text_is_capped(self):
        fluff = "<p>Đây là trải nghiệm tuyệt vời, trọn vẹn và đáng nhớ mà bạn không thể bỏ qua cùng gia đình mình.</p>" * 12
        rv, _, _ = self.judge(content=self.article["content"] + fluff)
        self.assertLessEqual(rv["scores"]["content_quality"], 4)

    def test_revision_asks_for_missing_answers(self):
        asked = []
        w = Writer(FakeLLM(), ROW, POSTS, CAT, BUSINESS, lambda t: [])
        w.write()
        w.section = lambda i, advice="": asked.append((i, advice)) or "Mới."
        w.revise([(1, "khô.", False), (4, "lặp.", False)], ["Q1?", "Q2?", "Q3?"])
        self.assertEqual([i for i, _ in asked], [1, 4])
        self.assertIn("Q1?; Q3?", asked[0][1])
        self.assertIn("Q2?", asked[1][1])


class FactTest(unittest.TestCase):
    def test_unsupported_numbers_are_dropped(self):
        src = "Đèo dài 20 km, mở năm 1959."
        self.assertEqual(strange_facts("Đèo dài 20 km từ năm 1959.", src), [])
        for bad in ("Đèo dài 35 km.", "Vé vào cửa 50.000đ.", "Mở cửa từ năm 1994.", "Theo Nghị định 100 thì được.", "Gọi 0912345678 nhé."):
            self.assertTrue(strange_facts(bad, src), bad)
            self.assertEqual(drop_strange("Câu tốt. " + bad, src), ("Câu tốt.", 1), bad)

    def test_invented_durations_and_ranges(self):
        for bad in ("Bánh để được 3 đến 5 ngày.", "Nghỉ sau mỗi 2 tiếng.", "Khoảng 30% là đường xấu."):
            self.assertTrue(strange_facts(bad, "Đèo dài 20 km."), bad)
        self.assertEqual(strange_facts("Bánh để được 3 đến 5 ngày.", "dùng trong 3-5 ngày"), [])

    def test_copied_sentences_are_dropped(self):
        src = "Bánh gai là một loại bánh ngọt truyền thống của Việt Nam, màu đen."
        self.assertEqual(drop_copied("Bánh gai là một loại bánh ngọt truyền thống của Việt Nam. Vỏ bánh màu đen.", src), ("Vỏ bánh màu đen.", 1))

    def test_compass_directions_are_dropped(self):
        self.assertEqual(drop_strange("Chạy về phía tây là tới. Chợ mở buổi sáng.", ""), ("Chợ mở buổi sáng.", 1))
        self.assertEqual(drop_strange("Đồ ăn miền Bắc ít cay.", "")[1], 0)

    def test_trade_mistakes_are_dropped(self):
        for bad in ("Kiểm tra dây buộc trước khi vào đường cao tốc.", "Xe tay ga nên chuyển số sớm khi leo dốc.", "Điều kiện đườnggradient lớn.",
                    "Bình xăng của xe tay ga thường nhỏ hơn xe số.", "Xe ga chỉ có một cấp số cố định.",
                    "Việc tính kỹ quãng đường giúp bạn yên tâm hơn."):
            self.assertEqual(drop_strange("Câu tốt. " + bad, ""), ("Câu tốt.", 1), bad)
        for good in ("Xe máy bị cấm vào cao tốc nên đi quốc lộ.", "Xe tay ga không có số thấp để ghìm dốc.", "Xe số về số thấp còn xe tay ga thì giữ ga đều.",
                     "Ghé Vietnamese House hoặc Nghiêng Coffee nghỉ chân.", "Buộc việc này trước khi đi."):
            self.assertEqual(drop_strange(good, "")[1], 0, good)

    def test_harmless_numbers_stay(self):
        self.assertEqual(strange_facts("Buộc 2 dây, dừng 3 lần, kiểm tra 4 góc.", ""), [])

    def test_wording_is_tightened(self):
        self.assertEqual(clean("Bạn nên xem lốp. Bạn nên buộc lại dây để đảm bảo hành lý không bị xô."), "Bạn nên xem lốp. Buộc lại dây để hành lý không bị xô.")
        self.assertEqual(clean("- Bạn cần gom đồ."), "- Gom đồ.")
        self.assertEqual(drop_strange("Hỏi người bán. Vì tư liệu không nêu giá nên chưa rõ.", ""), ("Hỏi người bán.", 1))

    def test_markup_and_links_from_model_are_removed(self):
        self.assertEqual(clean("## Đề mục\n**Đậm** và [chữ](https://x.vn) 😀"), "Đậm và chữ")
        self.assertEqual(to_html("Mở <b>\n- một\n- hai\nCuối"), "<p>Mở &lt;b&gt;</p>\n<ul><li>một</li><li>hai</li></ul>\n<p>Cuối</p>")


class SaveTest(unittest.TestCase):
    def test_lost_connection_does_not_create_two_posts(self):
        article = {"title": "T", "slug": "t", "content": "", "meta_description": "", "category_ids": [], "focus_keyword": "", "seo_title": ""}
        calls = []

        def api(path, data=None, **k):
            calls.append("ghi" if data else "xem")
            self.assertEqual((data or k)["status"], "pending")
            if data:
                raise RuntimeError("mất kết nối")
            return [{"id": 7, "title": {"raw": "T"}}], {}
        old, site.api = site.api, api
        try:
            self.assertEqual(site.save_pending(article), 7)
        finally:
            site.api = old
        self.assertEqual(calls, ["ghi", "xem"])


class PickTest(unittest.TestCase):
    def rows(self):
        return [{**ROW, "id": "A", "status": "PUBLISHED"}, {**ROW, "id": "B"}, {**ROW, "id": "C", "title": "Mức phạt khi quá tốc độ"},
                {**ROW, "id": "D", "lang": "en"}, {**ROW, "id": "E"}]

    def test_skips_done_law_and_english(self):
        ids = lambda ledger, **k: [r["id"] for r in matrix.pick(self.rows(), ledger, 5, **k)]
        self.assertEqual(ids({}), ["B", "E"])
        self.assertEqual(ids({"B": {"trang_thai": "CHO_DUYET"}}), ["E"])
        self.assertEqual(ids({}, only=["A", "C"]), [])

    def test_ledger_roundtrip(self):
        with tempfile.TemporaryDirectory() as d:
            led = {}
            matrix.mark(led, "B", "CHO_DUYET", diem=88, wp_id=5, ly_do="vòng 1")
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
