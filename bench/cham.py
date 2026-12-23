"""Model chấm có phân biệt được bài hay, bài dở không? Chỉ dùng bài đã công khai trên web.

  python3 bench/cham.py model.gguf 11554 11637 vo-nghia:11554 lac-de:11637
"""
import html
import json
import re
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent.parent))
from tests.test_writer import prose  # noqa: E402
from writer import judge, llm, site  # noqa: E402
from writer.article import Writer  # noqa: E402

KEYS = {"11554": "lịch trình Hà Giang dự phòng", "11637": "hành lý tay ga", "11611": "băng giá Đồng Văn", "11613": "ngã xe ở Hà Giang"}
GENERIC = ("Đây là một chủ đề rất quan trọng mà bất kỳ ai cũng nên quan tâm. Trải nghiệm tuyệt vời này chắc chắn sẽ mang lại cho bạn những kỷ niệm "
           "không thể nào quên. Hãy chuẩn bị thật kỹ lưỡng để có một chuyến đi trọn vẹn và ý nghĩa bên người thân.")
w = Writer(llm.load(sys.argv[1]), None, [], None, None, None)
for arg in sys.argv[2:]:
    kind, _, pid = arg.rpartition(":")
    p, _ = site.api(f"wp/v2/posts/{pid}", _fields="title,content,yoast_head_json.title,yoast_head_json.description")
    y = p["yoast_head_json"]
    a = {"title": html.unescape(p["title"]["rendered"]), "focus_keyword": KEYS[pid], "seo_title": html.unescape(y["title"]),
         "meta_description": html.unescape(y.get("description", "")), "content": p["content"]["rendered"]}
    n = iter(range(10 ** 6))
    if kind == "vo-nghia":
        a["content"] = re.sub(r"<p[^>]*>.*?</p>", lambda m: f"<p>{prose(next(n), 60)}</p>", a["content"], flags=re.S)
    if kind == "sao-rong":
        a["content"] = re.sub(r"<p[^>]*>.*?</p>", lambda m: f"<p>{GENERIC}</p>", a["content"], flags=re.S)
    if kind == "lac-de":
        a["focus_keyword"], a["title"] = "thuê xe điện ở Hà Nội", "Thuê xe điện ở Hà Nội: giá, pin và chỗ sạc"
    t = time.time()
    heads = [html.unescape(re.sub(r"<[^>]+>", "", h)) for h in re.findall(r"<h2[^>]*>(.*?)</h2>", a["content"], re.S)]
    w.row = {"keyword": a["focus_keyword"], "title": a["title"]}
    w.ask_reader()
    rv, weak, missed = judge.review(w.ask_json, a, heads, w.questions)
    print(f"== {arg}: {sum(rv['scores'].values())}/56 sau {time.time() - t:.0f} giây\n{json.dumps(rv, ensure_ascii=False)}\nhỏi: {w.questions}\nyếu: {weak}", flush=True)
