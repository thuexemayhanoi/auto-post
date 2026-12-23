"""Chấm 56 điểm phần AI của cổng.

Model chấm phần đọc hiểu; code đặt trần cho những gì đếm được, vì model hay chấm nương tay.
"""
import json
import re

from writer.article import FILLER, STR, arr, obj, words
from writer.site import fold

MAX = {"title": 4, "meta": 4, "search_intent": 10, "content_quality": 10, "uniqueness": 4,
       "semantic": 5, "internal_links": 3, "eeat": 10, "aeo_geo": 3, "cta": 3}
CODES = ["FABRICATED_LEGAL", "COPIED_CONTENT", "WRONG_LANGUAGE"]
SYSTEM = """Bạn là người duyệt bài khó tính của một website tiếng Việt. Bạn đọc hết bài rồi mới chấm. Phần lớn bài chỉ đáng điểm trung bình; điểm cao phải có bằng chứng trong bài.
THANG ĐIỂM (10 điểm; tiêu chí khác quy theo tỉ lệ)
- 9–10: hiếm gặp, người trong nghề cũng học được điều mới.
- 7–8: hữu ích, cụ thể, chỉ còn lỗi nhỏ.
- 5–6: đúng nhưng chung chung, ai cũng viết được, có đoạn lặp ý hoặc câu cụt.
- 3–4: lan man, thiếu ý chính, nhiều câu sáo.
- 0–2: sai chủ đề, bịa hoặc vô nghĩa."""


def plain(content):
    text = re.sub(r"<h2[^>]*>(.*?)</h2>", r"\n\n## \1\n", content, flags=re.S)
    text = re.sub(r"<h3[^>]*>(.*?)</h3>", r"\n### \1\n", text, flags=re.S)
    text = re.sub(r"<li[^>]*>", "\n- ", text)
    text = re.sub(r"</(?:p|tr|ul|ol|table)>", "\n", text)
    text = re.sub(r'<a href="([^"]+)"[^>]*>(.*?)</a>', r"\2 (link)", text, flags=re.S)
    return re.sub(r"\n{3,}", "\n\n", re.sub(r"<[^>]+>", " ", text)).strip()


def caps(article):
    """Trần điểm theo thứ đếm được trong bài."""
    c = article["content"]
    paras = [re.sub(r"<[^>]+>", "", p) for p in re.findall(r"<p[^>]*>(.*?)</p>", c, re.S)]
    links = len(re.findall(r'<a [^>]*href="(?:https://thuexemaynguyentu\.com)?/(?!/)', c))
    outside = [u for u in re.findall(r'href="(https?://[^"]+)"', c) if "thuexemaynguyentu.com" not in u and "zalo.me" not in u]
    contact = bool(re.search(r'href="(?:tel:|https://zalo\.me)', c))
    sentences = [s for p in paras for s in re.split(r"(?<=[.!?])\s+", p) if s]
    stubby = sum(len(s.split()) <= 5 for s in sentences) / max(1, len(sentences))
    first = words(paras[0]) if paras else 0
    top = dict(MAX)
    top["cta"] = 2.5 if contact else 0.5
    top["internal_links"] = 3 if links >= 3 else 2.5 if links == 2 else 1.5 if links else 0
    top["eeat"] = 8 if outside else 6.5
    top["content_quality"] = 6 if stubby > 0.35 else 7.5 if stubby > 0.2 else 9
    top["aeo_geo"] = 3 if 25 <= first <= 90 and "thường gặp" in c else 1.5
    if fold(article["focus_keyword"]) not in fold(article["seo_title"]):
        top["title"] = 2.5
    if not 135 <= len(article["meta_description"]) <= 160:
        top["meta"] = 3
    return top


CLICHE = re.compile(r"tuyệt vời|lý tưởng|không thể bỏ (?:qua|lỡ)|trọn vẹn|đáng nhớ|khó quên|không thể nào quên|kỷ niệm|điểm nhấn|hãy cùng|khám phá|vô cùng|đóng vai trò quan trọng|không chỉ [^.]{3,60} mà còn", re.I)


def repeated(text):
    """Tỉ lệ câu gần trùng với một câu khác trong bài."""
    sents = [set(fold(s).split()) for s in re.split(r"(?<=[.!?])\s+|\n+", text) if len(s.split()) >= 8]
    twin = sum(any(i != j and len(a & b) / len(a | b) >= 0.6 for j, b in enumerate(sents)) for i, a in enumerate(sents))
    return twin / max(1, len(sents))


def reader_questions(ask, article):
    """Điều người tìm cần biết, hỏi trước và không cho model xem bài."""
    d = ask(f"""Một người gõ Google "{article['focus_keyword']}" rồi mở bài "{article['title']}".
Viết 5 câu hỏi cụ thể mà người đó cần bài trả lời, câu quan trọng nhất đứng đầu. Bám đúng tiêu đề, mỗi câu dưới 18 từ.""",
            260, obj(cau_hoi=arr(STR, 5, 5)), "Bạn hiểu rõ người tìm kiếm ở Việt Nam muốn gì.", 0.2)
    return d["cau_hoi"]


def review(ask, article, headings, questions):
    """Trả về (bản chấm cho cổng, danh sách mục yếu [(số thứ tự, lý do)]).

    Điểm search intent không do model cho: model phải trích câu trong bài trả lời từng câu hỏi,
    code kiểm tra câu trích có thật rồi mới tính điểm.
    """
    score = {"type": "number", "minimum": 0, "maximum": 10}
    keys = ["content_quality", "uniqueness", "semantic", "eeat", "title", "meta"]
    answer = obj(cau=STR, trich=STR, muc={"type": "string", "enum": ["khong", "mot_phan", "du"]})
    schema = obj(tra_loi=arr(answer, 5, 5), loi=arr(STR, 2, 4),
                 muc_yeu=arr(obj(tieu_de=STR, vi_sao=STR), 1, 3),
                 loi_nang=arr(obj(ma={"type": "string", "enum": CODES}, trich=STR), 0, 2),
                 diem=obj(**{k: score for k in keys}))
    text = plain(article["content"])
    ask_list = "\n".join(f"{i}. {q}" for i, q in enumerate(questions, 1))
    task = f"""BÀI VIẾT
{text}

HẾT BÀI.
TỪ KHÓA: {article['focus_keyword']}
SEO TITLE: {article['seo_title']}
META: {article['meta_description']}
TIÊU ĐỀ BÀI: {article['title']}

NGƯỜI ĐỌC CẦN BIẾT
{ask_list}

Chấm bài trên.
- tra_loi: lần lượt từng câu hỏi. cau: số thứ tự. trich: chép nguyên văn MỘT câu trong bài trả lời câu hỏi đó, không sửa chữ nào; bài không trả lời thì để trống. muc: du nếu câu đó trả lời đúng và cụ thể, mot_phan nếu chỉ chạm tới, khong nếu bài nói chuyện khác.
- loi: 2–4 lỗi cụ thể, mỗi lỗi dưới 25 từ.
- muc_yeu: 1–3 mục (chép đúng tiêu đề sau dấu ##) nên viết lại nhất và vì sao, dưới 25 từ.
- loi_nang: chỉ ghi khi thật sự có, kèm câu trích nguyên văn: FABRICATED_LEGAL (nêu điều luật, mức phạt không có nguồn), COPIED_CONTENT, WRONG_LANGUAGE. Không có thì để trống.
- diem, mỗi tiêu chí thang 0–10: content_quality (hữu ích, chính xác, cụ thể, không văn mẫu), uniqueness (góc riêng), semantic (đủ ý liên quan tới từ khóa), eeat (hiểu biết thật, nói rõ điều chưa chắc), title và meta (đúng bài, đúng từ khóa, đáng bấm)."""
    try:
        d = ask(task, 1100, schema, SYSTEM, 0.1)
    except json.JSONDecodeError:
        d = ask(task, 1600, schema, SYSTEM, 0.3)

    body = fold(text)
    worth = {"du": 1, "mot_phan": 0.5, "khong": 0}
    seen, hits = set(), []
    for t in d["tra_loi"]:
        quote = fold(t["trich"])
        real = len(quote.split()) >= 6 and quote in body and quote not in seen
        seen.add(quote)
        hits.append(worth[t["muc"]] if real else 0)
    # Câu quan trọng nhất nặng gấp đôi.
    intent = 9 * (hits[0] * 2 + sum(hits[1:])) / 6

    top = caps(article)
    per = 1000 / max(1, len(text.split()))
    bad, pad = len(CLICHE.findall(text)) * per, len(FILLER.findall(text)) * per
    twins = repeated(text)
    top["content_quality"] = min(top["content_quality"], 4 if bad > 8 or pad > 10 or twins > 0.3 else 6 if bad > 4 or pad > 5 or twins > 0.12 else 9)
    if pad > 5:  # văn đệm: đọc nhiều mà ít thông tin, không thể coi là bài của người có nghề
        top["eeat"], top["uniqueness"] = min(top["eeat"], 5.5), min(top["uniqueness"], 2)
    if intent < 4.5:  # lạc đề thì ý liên quan, độ hữu ích, title và meta cũng không còn đúng
        for k in ("content_quality", "semantic", "title", "meta", "eeat"):
            top[k] = min(top[k], MAX[k] / 2)
    got = {k: round(min(d["diem"][k] / 10 * MAX[k], top[k]) * 2) / 2 for k in keys}
    got["search_intent"] = round(intent * 2) / 2
    got.update({k: float(top[k]) for k in ("internal_links", "aeo_geo", "cta")})
    critical = [{"code": e["ma"], "evidence": e["trich"][:300]} for e in d["loi_nang"]
                if len(e["trich"]) >= 20 and fold(e["trich"])[:60] in body]
    order = [fold(h) for h in headings]
    weak = [(order.index(fold(w["tieu_de"].lstrip("# "))), w["vi_sao"]) for w in d["muc_yeu"] if fold(w["tieu_de"].lstrip("# ")) in order]
    missed = [q for q, h in zip(questions, hits) if h < 1]
    notes = f"văn mẫu {bad:.1f}/1000, câu đệm {pad:.1f}/1000, lặp {twins:.0%}, trả lời {hits}; " + "; ".join(d["loi"])
    return {"reviewer": "model", "scores": got, "critical": critical, "notes": notes[:900]}, weak, missed
