"""Viết và chấm bài bằng model chạy tại chỗ.

Model chỉ lo phần chữ. Giá, số điện thoại, link và nguồn do code chèn; câu có số liệu
không nằm trong tư liệu thì code bỏ.
"""
import html
import json
import re

from writer.site import fold

HUB = "https://thuexemaynguyentu.com/bo-suu-tap/bang-gia/"
MIN_WORDS, SECTIONS = 1500, 8
FILLER = re.compile(r"đảm bảo|trong suốt|hạn chế tối đa|tối ưu|giúp (?:bạn|cho|giữ|xe|người)|việc \w+ \w+[^.]{0,40} giúp|phù hợp với|đóng vai trò", re.I)
RULES = """Bạn là biên tập viên tiếng Việt nhiều năm của một cửa hàng cho thuê xe máy ở Hà Nội. Bạn viết cho người sắp tự chạy xe máy đi chơi, không phải người chở hàng thuê.
CÁCH VIẾT
- Mỗi câu phải cho người đọc biết thêm một điều: làm gì, lúc nào, ở đâu, vì sao. Câu nào bỏ đi mà bài không mất gì thì đừng viết.
- Câu đủ chủ ngữ vị ngữ, nối mạch, giọng bình thường. Gọi người đọc là "bạn", nhưng không mở câu nào cũng bằng "Bạn nên", "Bạn cần", "Hãy".
- CẤM dùng: đảm bảo, giúp bạn, giúp cho, trong suốt, hạn chế tối đa, tối ưu, đóng vai trò, phù hợp với, việc sử dụng, tuyệt vời, lý tưởng, trải nghiệm, trọn vẹn.
- Không kết mục bằng câu tổng kết, ví von hay lời chúc. Không lặp lại ý đã nói ở mục khác.
SỰ THẬT
- Số liệu, thời hạn, khoảng cách, tên người, tên quán, tên đường chỉ được lấy từ TƯ LIỆU. Không có thì khuyên người đọc hỏi hoặc xem ở đâu, đừng đoán.
- Dùng ý trong TƯ LIỆU nhưng viết bằng lời khác, không chép nguyên câu.
- Không tự nhận đã đi hay đã thử, không kể chuyện khách.
- Không chỉ hướng đông, tây, nam, bắc và không tả đường đi nếu TƯ LIỆU không nói rõ đường nào.
- Không nhắc giá thuê xe, số điện thoại, đường link, điều luật hay mức phạt: hệ thống tự chèn. Xe người đọc đi là xe số hoặc tay ga phổ thông.
KIẾN THỨC NGHỀ, KHÔNG ĐƯỢC VIẾT TRÁI
- Xe máy bị cấm vào đường cao tốc. Mọi lộ trình đi quốc lộ, tỉnh lộ.
- Xe tay ga dùng hộp số vô cấp, không có số để chuyển. Chỉ xe số mới về số thấp khi lên dốc, xuống dốc.
- Xe số phổ thông ăn ít xăng hơn tay ga. Bình xăng tay ga không nhỏ hơn bình xe số.
- Cửa hàng cho thuê xe chỉ ở Hà Nội, không có chi nhánh ở nơi đến.
VÍ DỤ GIỌNG VĂN CẦN CÓ (chỉ học giọng, không lấy nội dung)
"Phòng quay ra mặt đường thì sáng dậy nhìn được trời, nhưng đêm xe tải chạy qua rất ồn. Ai khó ngủ nên xin phòng phía trong, đổi lại phải chịu tối hơn một chút."
"Hỏi chủ nhà đúng hai điều: mấy giờ khóa cổng và nước nóng dùng chung hay riêng. Nếu họ trả lời lưng chừng thì xem phòng trước rồi hãy trả tiền."
"""

obj = lambda **p: {"type": "object", "properties": p, "required": list(p)}
arr = lambda item, lo, hi: {"type": "array", "items": item, "minItems": lo, "maxItems": hi}
STR = {"type": "string"}


def sample(schema):
    """Mẫu JSON cho model nhìn theo."""
    kind = schema["type"]
    if kind == "object":
        return "{" + ", ".join(f'"{k}": {sample(v)}' for k, v in schema["properties"].items()) + "}"
    if kind == "array":
        lo, hi = schema["minItems"], schema["maxItems"]
        return f"[{sample(schema['items'])}, ... {lo if lo == hi else f'{lo} đến {hi}'} phần tử]"
    return '"' + "|".join(schema.get("enum", ["..."])) + '"' if kind == "string" else "0"


def fits(data, schema):
    """Dữ liệu có đúng mẫu không. Mảng dài quá thì cắt bớt."""
    kind = schema["type"]
    if kind == "object":
        return isinstance(data, dict) and all(k in data and fits(data[k], v) for k, v in schema["properties"].items())
    if kind == "array":
        if not isinstance(data, list) or len(data) < schema["minItems"]:
            return False
        del data[schema["maxItems"]:]
        return all(fits(x, schema["items"]) for x in data)
    if kind == "string":
        return isinstance(data, str) and data in schema.get("enum", [data])
    return isinstance(data, (int, float)) and schema.get("minimum", data) <= data <= schema.get("maximum", data)


def words(text):
    return len(re.sub(r"<[^>]+>", " ", text).split())


# ---------- kiểm số liệu ----------

UNIT = r"(?:đồng|đ|vnđ|nghìn|ngàn|triệu|tỷ|km|cây số|%|phần trăm|°C|độ C|mét|m|ha|kg|gram|g|lít|cc|năm tuổi|thế kỷ|người|hộ|ngày|đêm|tuần|tháng|năm|giờ|tiếng|phút)(?!\w)"
FACT = re.compile(rf"(\d[\d.,]*)(?:\s*(?:[-–]|đến|tới)\s*(\d[\d.,]*))?\s*{UNIT}|\b(1[0-9]{{3}}|20\d{{2}})\b|(?:nghị định|thông tư|quyết định|điều|luật)\s*(?:số\s*)?(\d+)|\b(0\d{{8,10}})\b", re.I)


def strange_facts(text, allowed):
    """Số liệu có đơn vị, năm, số văn bản hay số điện thoại không thấy trong tư liệu."""
    norm = lambda n: n.strip(".,").replace(".", "").replace(",", ".")
    known = {norm(n) for n in re.findall(r"\d[\d.,]*", allowed)}
    return [m.group(0) for m in FACT.finditer(text) if any(g and norm(g) not in known for g in m.groups())]


HEADING_WAY = re.compile(r"(?:về|theo|ở|nằm|sang|ra)\s+(?:phía|hướng)\s+(?:chính\s+)?(?:đông|tây|nam|bắc)\b", re.I)


NO = r"không|cấm|tránh|đừng|chưa|khỏi|thay vì|quy định"
WRONG = [
    re.compile(rf"^(?!.*\b(?:{NO})\b).*cao tốc", re.I),  # nhắc cao tốc mà không nói là cấm hay tránh
    re.compile(rf"^(?!.*\b(?:{NO})\b)(?!.*xe số).*(?:tay ga|xe ga).*(?:số thấp|(?:chuyển|sang|vào|trả|thay đổi) số)", re.I),
]
WRONG += [
    re.compile(r"^(?=.*(?:tay ga|xe ga)).*(?:bình xăng|bình chứa|dung tích)[^,;]*\b(?:nhỏ|bé|ít) hơn", re.I),
    re.compile(r"^(?=.*(?:tay ga|xe ga)).*cấp số cố định", re.I),
]
WRONG.append(re.compile(r"\btư liệu\b", re.I))  # model nói chuyện với người ra đề thay vì với người đọc
TAIL = re.compile(r"^(?:Việc|Cách|Điều)\b.*\b(?:giúp|đảm bảo|hạn chế|ngăn)", re.I)  # câu chỉ nhắc lại lợi ích của câu trước


def wrong(sentence):
    """Câu trái kiến thức nghề hoặc có từ dính nhau. Tên riêng nước ngoài không tính là từ dính."""
    if any(w.search(sentence) for w in WRONG):
        return True
    # Âm tiết tiếng Việt dài nhất 7 chữ, có dấu mà dài hơn là từ dính.
    return any(len(w) > 7 and not w.isascii() for w in re.findall(r"[^\W\d_]+", sentence))


def drop_strange(text, allowed):
    """Bỏ câu có số liệu lạ, câu chỉ hướng đông tây nam bắc (model hay đọc ngược), câu sai nghề và câu đệm.

    Trả về (văn bản, số câu đã bỏ).
    """
    gone, out = 0, []
    for line in text.split("\n"):
        keep = []
        for s in re.split(r"(?<=[.!?])\s+(?=[A-ZÀ-ỸĐ\"“])", line):
            if strange_facts(s, allowed) or HEADING_WAY.search(s) or wrong(s) or TAIL.search(re.sub(r"^\s*[-•]\s*", "", s)):
                gone += 1
            else:
                keep.append(s)
        out.append(" ".join(keep))
    return "\n".join(out), gone


def drop_copied(text, source, size=9):
    """Bỏ câu chép nguyên từ `size` từ liền nhau trong tư liệu. Trả về (văn bản, số câu đã bỏ)."""
    src = f" {fold(source)} "
    gone, out = 0, []
    for line in text.split("\n"):
        keep = []
        for s in re.split(r"(?<=[.!?])\s+(?=[A-ZÀ-ỸĐ\"“])", line):
            w = fold(s).split()
            copied = any(f" {' '.join(w[i:i + size])} " in src for i in range(len(w) - size + 1))
            gone += copied
            if not copied:
                keep.append(s)
        out.append(" ".join(keep))
    return "\n".join(out), gone


def shorten(line):
    """Mỗi đoạn chỉ giữ một câu mở bằng "Bạn nên/cần/hãy", các câu sau vào thẳng việc."""
    out, seen = [], bool(re.match(r"\s*[-•]", line))
    for s in re.split(r"(?<=[.!?])\s+", line):
        m = re.match(r"(\s*(?:[-•]\s*)?)(?:Bạn (?:nên|cần|hãy)|Hãy) (?!là\b|có\b)(\w)", s)
        if m and seen:
            s = m.group(1) + m.group(2).upper() + s[m.end():]
        seen = seen or bool(m)
        out.append(s)
    return " ".join(out)


def clean(text):
    """Bỏ định dạng thừa model hay chèn."""
    text = re.sub(r"\[([^\]]+)\]\([^)]*\)|https?://\S+", r"\1", text)
    text = re.sub(r"[*_`]{1,3}(?=\S)|(?<=\S)[*_`]{1,3}", "", text)
    text = re.sub(r"(?m)^\s*#+.*$|^\s*-{3,}\s*$", "", text)
    text = re.sub(r"\b(để|nhằm) đảm bảo (?=(?:\w+ ){1,5}(?:không|luôn|được|nằm|vẫn|đều)\b)", r"\1 ", text)
    text = "\n".join(shorten(line) for line in text.split("\n"))
    text = re.sub(r"[\U0001F000-\U0001FAFF\u2600-\u27BF]", "", text)
    return re.sub(r"\n{3,}", "\n\n", text).strip()


def to_html(text):
    out, items = [], []
    def flush():
        if items:
            out.append("<ul>" + "".join(f"<li>{i}</li>" for i in items) + "</ul>")
            items.clear()
    for line in filter(None, (l.strip() for l in text.split("\n"))):
        m = re.match(r"(?:[-•+]|\d+[.)])\s+(.+)", line)
        if m:
            items.append(html.escape(m.group(1), quote=False))
        else:
            flush()
            out.append(f"<p>{html.escape(line, quote=False)}</p>")
    flush()
    return "\n".join(out)


def fit(options, low, high, must):
    """Lựa chọn đầu tiên vừa độ dài và có từ khóa."""
    good = [o.strip().rstrip(".") if high < 100 else o.strip() for o in options]
    good = [o for o in good if low <= len(o) <= high and fold(must) in fold(o)]
    return good[0] if good else None


class Writer:
    def __init__(self, llm, row, posts, cat, business, wiki, read=lambda post, row: ""):
        """posts: bài trên web gần chủ đề; read: hàm lấy nội dung một bài; wiki: hàm mở trang Wikipedia."""
        self.llm, self.row, self.near, self.cat, self.business, self.wiki, self.read = llm, row, posts, cat, business, wiki, read
        self.posts = []
        self.dropped = self.forced = 0
        self.sources = []

    # ---------- gọi model ----------

    def ask(self, task, limit, schema=None, system=None, heat=0.6):
        r = self.llm.create_chat_completion(
            [{"role": "system", "content": system or self.system}, {"role": "user", "content": task}],
            max_tokens=limit, temperature=heat, top_p=0.95, repeat_penalty=1.0,
            **({"response_format": {"type": "json_object", "schema": schema}} if schema else {}))
        return r["choices"][0]["message"]["content"]

    def ask_json(self, task, limit, schema, system=None, heat=0.6):
        """Để model tự viết JSON rồi kiểm tra; sai mới ép theo schema, vì ép chậm gấp ba."""
        text = self.ask(f"{task}\n\nChỉ trả về JSON đúng mẫu này, không thêm chữ nào khác:\n{sample(schema)}", limit, None, system, heat)
        try:
            data = json.loads(text[text.index("{"):text.rindex("}") + 1])
            if fits(data, schema):
                return data
        except ValueError:
            pass
        self.forced += 1
        for size in (limit, limit * 3 // 2):
            try:
                return json.loads(self.ask(task, size, schema, system, heat))
            except ValueError:
                continue
        raise RuntimeError("model không trả được JSON đúng mẫu")

    # ---------- chuẩn bị ----------

    def brief(self):
        r = self.row
        place = r["province"] + (f" (trước 1/7/2025 là {r['old_name']}; trong bài gọi là {r['old_name']} như tiêu đề)" if r["old_name"] and r["old_name"] != r["province"] else "")
        angle = re.sub(r"[;,]?\s*(?:nguồn|kinh nghiệm tiệm)[^;]*", "", r["angle"]).strip("; ")
        lines = [f"Tiêu đề: {r['title']}", f"Từ khóa chính: {r['keyword']}", f"Góc viết riêng: {angle or r['title']}", f"Chuyên mục: {r['silo']}"]
        return "\n".join(lines + ([f"Địa phương: {place}"] if place else []))

    def research(self):
        self.system = RULES
        titles = "\n".join(f"{i}. {p['title']}" for i, p in enumerate(self.near, 1))
        t = self.ask_json(f"""{self.brief()}

BÀI ĐÃ CÓ TRÊN WEB
{titles}

Tìm tư liệu cho bài mới.
- bai: số thứ tự của tối đa 4 bài ở trên thật sự có ích cho người đọc bài mới, có ích nhất đứng đầu. Không có bài nào thì để trống.
- trang: 6 trang Wikipedia tiếng Việt cần mở. Bắt buộc có từng món ăn, địa danh, di tích, loài vật nêu trong tiêu đề. Mỗi tên ngắn đúng như tên trang, không ghép nhiều ý.""",
                          260, obj(bai=arr({"type": "integer"}, 0, 4), trang=arr(STR, 3, 6)), heat=0.2)
        self.posts = [self.near[i - 1] for i in dict.fromkeys(t["bai"]) if 1 <= i <= len(self.near)]
        self.sources = self.wiki(t["trang"])
        places = [fold(x) for x in (self.row["entity"], self.row["old_name"], self.row["keyword"]) if x]
        docs = [f"[{s['title']}]\n{s['text']}" for s in self.sources]
        for p in self.posts[:3]:
            text = self.read(p, self.row)
            if not any(x in fold(p["title"]) for x in places):
                text, _ = drop_strange(text, "")  # bài nói nơi khác: số liệu của nó không dùng được ở đây
            if text.strip():
                docs.append(f"[Bài của cửa hàng: {p['title']}]\n{text}")
        self.docs = "\n\n".join(docs)
        self.system = f"{RULES}\nTƯ LIỆU\n{self.docs or '(không có: viết theo lẽ thường, không nêu số liệu)'}"
        self.allowed = f"{self.docs}\n{self.brief()}"

    def tidy(self, text):
        """Bỏ câu có số liệu lạ và câu chép nguyên từ tư liệu."""
        text, a = drop_strange(text, self.allowed)
        text, b = drop_copied(text, f"{self.docs}\n{RULES}")
        self.dropped += a + b
        return re.sub(r"\n{3,}", "\n\n", text).strip()

    def ask_reader(self):
        """Điều người tìm cần biết, hỏi khi model chưa thấy tư liệu. Dùng để lập dàn ý và để chấm."""
        d = self.ask_json(f"""Một người gõ Google "{self.row['keyword']}" rồi mở bài "{self.row['title']}".
Viết 5 câu hỏi cụ thể mà người đó cần bài trả lời, câu quan trọng nhất đứng đầu. Bám đúng tiêu đề, mỗi câu dưới 18 từ, năm câu hỏi năm chuyện khác nhau. Không hỏi giá bán, địa chỉ quán, số điện thoại hay dịch vụ giao hàng vì những thứ đó đổi liên tục.""",
                          260, obj(cau_hoi=arr(STR, 5, 5)), "Bạn hiểu rõ người tìm kiếm ở Việt Nam muốn gì.", 0.2)
        self.questions = d["cau_hoi"]

    def plan(self):
        section = obj(tieu_de=STR, y=arr(STR, 3, 3), dang={"type": "string", "enum": ["doan", "danh_sach"]})
        asked = "\n".join(f"- {q}" for q in self.questions)
        self.outline = self.ask_json(f"""{self.brief()}
Người đọc cần biết:
{asked}

Lập dàn ý cho bài.
- y_dinh: người gõ từ khóa này rồi mở bài này muốn biết điều gì, một câu.
- muc: {SECTIONS} mục theo thứ tự người đọc cần. Mỗi câu hỏi ở trên có một mục trả lời thẳng, câu quan trọng nhất ở mục đầu; các mục còn lại theo góc viết riêng. Đọc tên mục phải thấy liên quan trực tiếp tới tiêu đề bài: không có mục giới thiệu địa lý, lịch sử, định nghĩa chung. Mỗi mục một chuyện riêng, không nói lại chuyện của mục khác. Tiêu đề 4–12 từ, cụ thể, không đánh số. Không có mục mở bài, kết luận, hỏi đáp hay chọn xe thuê.
- y: 3 ý cho mục đó, mỗi ý dưới 14 từ, là một điều làm được hoặc một sự thật lấy từ TƯ LIỆU, không phải lời khuyên chung.
- dang: danh_sach cho nhiều nhất 2 mục hợp liệt kê, còn lại doan.""",
                                      1500, obj(y_dinh=STR, muc=arr(section, SECTIONS, SECTIONS)), heat=0.4)
        plan = "\n".join(f"{i}. {m['tieu_de']}: {'; '.join(m['y'])}" for i, m in enumerate(self.outline["muc"], 1))
        self.context = f"{self.brief()}\nNgười đọc muốn: {self.outline['y_dinh']}\nDàn ý cả bài:\n{plan}\n\n"

    def head(self):
        """SEO title, meta và đoạn trả lời đầu bài."""
        k = self.row["keyword"]
        title = meta = None
        for _ in range(3):
            d = self.ask_json(self.context + f"""Viết phần đầu bài.
- seo_title: 4 phương án, mỗi phương án 52–62 ký tự, có nguyên cụm "{k}" ở gần đầu, đúng nội dung, không giật tít.
- meta: 4 phương án, mỗi phương án 140–155 ký tự, có nguyên cụm "{k}", nói bài giúp được gì và mời xem.
- tra_loi: một đoạn 50–75 từ, câu đầu mở bằng "{k[0].upper() + k[1:]}", trả lời thẳng điều người đọc muốn biết.""",
                              900, obj(seo_title=arr(STR, 4, 4), meta=arr(STR, 4, 4), tra_loi=STR))
            title = title or fit(d["seo_title"], 50, 66, k)
            meta = meta or fit(d["meta"], 135, 160, k)
            answer = self.tidy(clean(d["tra_loi"]).replace("\n", " "))
            if title and meta and 30 <= words(answer) <= 88 and fold(k) in fold(answer):
                break
        if not title:
            title = self.row["title"] if 50 <= len(self.row["title"]) <= 66 else f"{k[0].upper() + k[1:]}: {self.row['title']}"[:66].rsplit(" ", 1)[0]
        self.seo_title, self.meta, self.answer = title, meta or answer[:157].rsplit(" ", 1)[0] + "…", answer

    def section(self, i, advice="", again=False):
        m = self.outline["muc"][i]
        form = ("Mở bằng một câu, rồi 4–6 dòng bắt đầu bằng \"- \", mỗi dòng một hai câu trọn ý nói rõ làm gì và vì sao."
                if m["dang"] == "danh_sach" else "Viết 3 đoạn văn, mỗi đoạn 60–90 từ.")
        text = clean(self.ask(self.context + f"""Viết mục {i + 1}: "{m['tieu_de']}".
Các ý phải có: {'; '.join(m['y'])}.
{form} Tổng khoảng 220 từ. Các đoạn cách nhau một dòng trống. Không ghi lại tiêu đề, không nói sang mục khác.{advice}""", 620))
        text = re.sub(r"[^.!?:\"”)\n]+$", "", text)  # câu cuối bị cắt vì hết lượt
        before = self.dropped
        text = self.tidy(text)
        if words(text) < 90 and self.dropped > before and not again:
            # Bỏ câu xong chỉ còn vài mẩu rời: viết lại một lần, không cho nêu số.
            return self.section(i, advice + "\nMục này không nêu con số, năm hay thời hạn nào, chỉ nói việc cần làm.", again=True)
        return text

    def faq(self):
        item = obj(hoi=STR, dap=STR)
        d = self.ask_json(self.context + "Viết 5 câu hỏi người đọc hay hỏi thêm mà dàn ý chưa có, bám đúng tiêu đề bài, câu hỏi ngắn và tự nhiên. Mỗi câu trả lời 30–50 từ, trả lời ngay ở câu đầu.",
                          900, obj(hoi_dap=arr(item, 5, 5)))
        out = []
        for q in d["hoi_dap"]:
            a = self.tidy(clean(q["dap"]).replace("\n", " "))
            if words(a) >= 12:
                out.append((clean(q["hoi"]).rstrip("?. ") + "?", a))
        return out

    def ride_note(self):
        """Nên thuê xe số hay tay ga cho chuyến này, viết riêng từng bài để đoạn thuê xe không giống nhau."""
        title = fold(self.row["title"])
        scooter, manual = bool(re.search(r"\b(?:tay ga|xe ga)\b", title)), bool(re.search(r"\bxe so\b", title))
        kind = "tay_ga" if scooter and not manual else "xe_so" if manual and not scooter else ""
        fixed = {"tay_ga": "Bài nói về xe tay ga nên chọn tay_ga.", "xe_so": "Bài nói về xe số nên chọn xe_so.", "": ""}[kind]
        d = self.ask_json(self.context + f"""Người đọc chưa có xe và sẽ thuê ở Hà Nội cho chuyến này. {fixed}
- xe: xe_so hoặc tay_ga, loại hợp hơn.
- vi_sao: 2 câu, tổng 30–45 từ, vì sao loại đó hợp với chuyến này và nên thử hay xem gì trên xe lúc nhận. Không nêu giá, không nói về hàng quán ở nơi đến.""",
                          160, obj(xe={"type": "string", "enum": ["xe_so", "tay_ga"]}, vi_sao=STR))
        self.car = {"xe_so": "Honda Wave", "tay_ga": "Honda Vision"}[kind or d["xe"]]
        return self.tidy(clean(d["vi_sao"]).replace("\n", " "))

    # ---------- ghép bài ----------

    def cta(self):
        money = lambda n: f"{n:,}".replace(",", ".") + "đ/ngày"
        price = {p["vehicle"]: money(p["day"]) for p in self.business["prices"]}
        phone = self.business["zalo"]
        zalo = f'<a href="https://zalo.me/{phone}">Zalo {phone[:4]} {phone[4:7]} {phone[7:]}</a>'
        hub = lambda t: f'<a href="{HUB}">{t}</a>'
        n = int(re.sub(r"\D", "", self.row["id"]) or 0)
        car = self.car
        ends = [
            f"{car} thuê {price[car]}, mẫu khác xem ở {hub('bảng giá thuê xe máy')}. Nhắn {zalo} để hỏi xe còn trống.",
            f"Giá tham khảo của {car} là {price[car]}, các dòng còn lại có trong {hub('bảng giá xe máy cho thuê')}. Muốn hỏi xe trống ngày bạn đi thì nhắn {zalo}.",
            f"Cửa hàng ở 112 Nguyễn Văn Cừ, Long Biên, mở 9:00–21:00. {car} {price[car]}, giá từng mẫu nằm ở {hub('bảng giá thuê xe theo ngày')}; nhắn {zalo} trước khi qua.",
            f"Xem {hub('bảng giá thuê xe máy Hà Nội')} trước rồi nhắn {zalo} báo ngày đi. {car} đang có giá tham khảo {price[car]}.",
        ]
        heads = ["Thuê xe cho chuyến này", "Chưa có xe thì thuê thế nào", "Chọn xe thuê ở Hà Nội", "Thuê xe trước khi đi"]
        return f"<h2>{heads[n % 4]}</h2>\n<p>{html.escape(self.note, quote=False)}</p>\n<p>{ends[n % 4]}</p>"

    def build(self):
        """HTML cả bài: trả lời ngay, các mục, thuê xe, hỏi đáp, nguồn. Mỗi đoạn tối đa một link nội bộ."""
        k = self.row["keyword"]
        first = html.escape(self.answer, quote=False)
        first = re.sub(re.escape(html.escape(k)), lambda m: f"<strong>{m.group(0)}</strong>", first, count=1, flags=re.I)
        links = list(self.posts[:3])
        parts = [f"<p>{first}</p>"]
        spots = {len(self.body) * (j + 1) // (len(links) + 1): p for j, p in enumerate(links)}
        lead = ["Đọc thêm bài", "Chi tiết hơn có ở bài", "Xem thêm bài"]
        for i, m in enumerate(self.outline["muc"]):
            parts.append(f"<h2>{html.escape(clean(m['tieu_de']).rstrip('.:'), quote=False)}</h2>\n{to_html(self.body[i])}")
            if i in spots:
                p = spots[i]
                parts.append(f'<p>{lead[i % 3]} <a href="{p["url"]}">{html.escape(p["title"], quote=False)}</a>.</p>')
        if self.row["cta"]:
            parts.append(self.cta())
        parts.append("<h2>Câu hỏi thường gặp</h2>")
        parts += [f"<h3>{html.escape(q, quote=False)}</h3>\n<p>{html.escape(a, quote=False)}</p>" for q, a in self.qa]
        if self.cat:
            parts.append(f'<p>Các cung khác nằm trong chuyên mục <a href="{self.cat["url"]}">{html.escape(self.cat["name"], quote=False)}</a>.</p>')
        text = fold(" ".join(self.body) + self.answer)
        used = [s for s in self.sources if fold(re.sub(r"\(.*?\)", "", s["title"])) in text]
        if used:
            parts.append("<p>Tư liệu tham khảo: " + ", ".join(f'<a href="{s["url"]}">{html.escape(s["title"], quote=False)}</a>' for s in used) + " (Wikipedia tiếng Việt).</p>")
        return {"title": self.row["title"], "seo_title": self.seo_title, "meta_description": self.meta, "focus_keyword": k,
                "slug": self.row["slug"], "content": "\n".join(parts), "category_ids": [self.cat["id"]] if self.cat else [],
                "category_links": {str(self.cat["id"]): self.cat["url"]} if self.cat else {}}

    def write(self, log=lambda s: None):
        self.ask_reader()
        self.research(); log(f"tư liệu: {len(self.sources)} trang Wikipedia, {len(self.posts)} bài trên web")
        self.plan(); log("dàn ý xong")
        self.head(); log("đầu bài xong")
        self.body = []
        for i in range(len(self.outline["muc"])):
            self.body.append(self.section(i)); log(f"mục {i + 1}/{len(self.outline['muc'])}: {words(self.body[-1])} từ")
        self.note = self.ride_note() if self.row["cta"] else ""
        self.qa = self.faq(); log(f"hỏi đáp: {len(self.qa)} câu, đã bỏ {self.dropped} câu có số liệu lạ hoặc chép nguyên, ép JSON {self.forced} lần")
        return self.build()

    def stale(self):
        """Mục nhiều cụm đệm hoặc quá ngắn, đếm bằng code."""
        out = []
        for i, text in enumerate(self.body):
            hits = sorted({h.lower() for h in FILLER.findall(text)})
            if len(FILLER.findall(text)) >= 3:
                out.append((i, f"nhiều cụm đệm ({', '.join(hits[:4])}), câu dài mà ít thông tin.", False))
            elif words(text) < 90:
                out.append((i, "quá ngắn, thiếu việc cụ thể.", False))
        return out

    def revise(self, weak, missed=()):
        """Bỏ mục trùng ý, viết lại mục yếu, tối đa 3 mục mỗi vòng. Câu hỏi bài chưa trả lời được giao cho mục viết lại."""
        weak, gone = weak[:3], []
        for i, why, drop in weak:
            spare = sum(words(b) for b in self.body) - words(self.body[i])
            if drop and spare >= MIN_WORDS - 250 and len(self.body) - len(gone) > 5:
                gone.append(i)
        redo = [(i, why) for i, why, _ in weak if i not in gone]
        for n, (i, why) in enumerate(redo):
            need = "; ".join(missed[n::len(redo)])
            self.body[i] = self.section(i, f"\nBản trước bị chê: {why} Hãy viết lại cho khác hẳn và sửa đúng điểm đó." +
                                        (f" Trong mục này phải trả lời rõ: {need}" if need else ""))
        for i in sorted(gone, reverse=True):
            del self.body[i], self.outline["muc"][i]
        return self.build()
