"""Viết và chấm bài bằng model chạy tại chỗ.

Model chỉ lo phần chữ. Giá, số điện thoại, link và nguồn do code chèn; câu có số liệu
không nằm trong tư liệu thì code bỏ.
"""
import html
import json
import re

from writer.site import fold

HUB = "https://thuexemaynguyentu.com/bo-suu-tap/bang-gia/"
MIN_WORDS, GOAL_WORDS = 1550, 1800
RULES = """Bạn là biên tập viên tiếng Việt nhiều năm của một cửa hàng cho thuê xe máy ở Hà Nội. Bạn viết cho người sắp tự chạy xe máy đi thật.
CÁCH VIẾT
- Câu đủ ý, nối mạch với nhau, giọng bình thường như người có kinh nghiệm nói chuyện. Không viết câu cụt.
- Nói cụ thể: làm gì, lúc nào, vì sao. Mỗi mục phải có ít nhất một việc người đọc làm theo được ngay.
- Không khen chung chung (tuyệt vời, lý tưởng, không thể bỏ qua, trải nghiệm đáng nhớ). Không kết mục bằng câu ví von, triết lý hay lời chúc.
- Không mở đầu kiểu "Khi nói đến", "Trong hành trình", "Hãy cùng tìm hiểu".
SỰ THẬT
- Số liệu, năm, khoảng cách, tên người, tên quán, tên đường chỉ được lấy từ TƯ LIỆU. Không có thì nói chung hoặc khuyên người đọc hỏi tại chỗ.
- Không tự nhận đã đi hay đã thử, không kể chuyện khách, không bịa đánh giá.
- Không nhắc giá thuê xe, số điện thoại, đường link, điều luật hay mức phạt. Hệ thống tự chèn phần đó."""

obj = lambda **p: {"type": "object", "properties": p, "required": list(p)}
arr = lambda item, lo, hi: {"type": "array", "items": item, "minItems": lo, "maxItems": hi}
STR = {"type": "string"}


def words(text):
    return len(re.sub(r"<[^>]+>", " ", text).split())


# ---------- kiểm số liệu ----------

UNIT = r"(?:đồng|đ\b|vnđ|nghìn|ngàn|triệu|tỷ|km|cây số|%|phần trăm|°C|độ C|mét|m\b|ha\b|kg|gram|g\b|lít|cc\b|năm tuổi|thế kỷ|người|hộ)"
FACT = re.compile(rf"(\d[\d.,]*)(?:\s*[-–]\s*(\d[\d.,]*))?\s*{UNIT}|\b(1[0-9]{{3}}|20\d{{2}})\b|(?:nghị định|thông tư|quyết định|điều|luật)\s*(?:số\s*)?(\d+)|\b(0\d{{8,10}})\b", re.I)


def strange_facts(text, allowed):
    """Số liệu có đơn vị, năm, số văn bản hay số điện thoại không thấy trong tư liệu."""
    norm = lambda n: n.strip(".,").replace(".", "").replace(",", ".")
    known = {norm(n) for n in re.findall(r"\d[\d.,]*", allowed)}
    return [m.group(0) for m in FACT.finditer(text) if any(g and norm(g) not in known for g in m.groups())]


def drop_strange(text, allowed):
    """Bỏ nguyên câu chứa số liệu lạ. Trả về (văn bản, số câu đã bỏ)."""
    gone, out = 0, []
    for line in text.split("\n"):
        keep = []
        for s in re.split(r"(?<=[.!?])\s+(?=[A-ZÀ-ỸĐ\"“])", line):
            if strange_facts(s, allowed):
                gone += 1
            else:
                keep.append(s)
        out.append(" ".join(keep))
    return "\n".join(out), gone


def clean(text):
    """Bỏ định dạng thừa model hay chèn."""
    text = re.sub(r"\[([^\]]+)\]\([^)]*\)|https?://\S+", r"\1", text)
    text = re.sub(r"[*_`]{1,3}(?=\S)|(?<=\S)[*_`]{1,3}", "", text)
    text = re.sub(r"(?m)^\s*#+.*$|^\s*-{3,}\s*$", "", text)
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
    def __init__(self, llm, row, posts, cat, business, wiki):
        self.llm, self.row, self.posts, self.cat, self.business, self.wiki = llm, row, posts, cat, business, wiki
        self.dropped = 0
        self.sources = []

    # ---------- gọi model ----------

    def ask(self, task, limit, schema=None, system=None, heat=0.6):
        r = self.llm.create_chat_completion(
            [{"role": "system", "content": system or self.system}, {"role": "user", "content": task}],
            max_tokens=limit, temperature=heat, top_p=0.95, repeat_penalty=1.05,
            **({"response_format": {"type": "json_object", "schema": schema}} if schema else {}))
        text = r["choices"][0]["message"]["content"]
        return json.loads(text) if schema else clean(text)

    def ask_json(self, task, limit, schema, heat=0.6):
        """JSON có thể bị cắt giữa chừng: thử lại một lần."""
        try:
            return self.ask(task, limit, schema, heat=heat)
        except json.JSONDecodeError:
            return self.ask(task, limit, schema, heat=heat)

    # ---------- chuẩn bị ----------

    def brief(self):
        r = self.row
        place = r["province"] + (f" (trước 1/7/2025 là {r['old_name']})" if r["old_name"] and r["old_name"] != r["province"] else "")
        lines = [f"Tiêu đề: {r['title']}", f"Từ khóa chính: {r['keyword']}", f"Góc viết riêng: {r['angle']}", f"Chuyên mục: {r['silo']}"]
        return "\n".join(lines + ([f"Địa phương: {place}"] if place else []))

    def research(self):
        self.system = RULES
        t = self.ask_json(f"{self.brief()}\n\nĐể viết bài này cần tra cứu. Nêu tên 6 trang Wikipedia tiếng Việt có khả năng tồn tại và sát chủ đề nhất: món ăn, địa danh, di tích, loại xe... Mỗi tên ngắn đúng như tên trang, không ghép nhiều ý.",
                          200, schema=obj(trang=arr(STR, 4, 6)), heat=0.2)
        self.sources = self.wiki(t["trang"])
        docs = "\n\n".join(f"[{s['title']}]\n{s['text']}" for s in self.sources) or "(không tìm được tư liệu: viết theo lẽ thường, không nêu số liệu)"
        near = "\n".join(f"- {p['title']}: {p['text']}" for p in self.posts)
        self.system = f"{RULES}\n\nTƯ LIỆU\n{docs}" + (f"\n\nBÀI ĐÃ CÓ TRÊN WEB (đừng viết lại)\n{near}" if near else "")
        self.allowed = f"{docs}\n{self.brief()}"

    def plan(self):
        k = self.row["keyword"]
        section = obj(tieu_de=STR, y=arr(STR, 3, 3), dang={"type": "string", "enum": ["doan", "danh_sach"]})
        self.outline = self.ask_json(f"""{self.brief()}

Lập dàn ý cho bài khoảng {GOAL_WORDS} từ.
- y_dinh: người gõ từ khóa này muốn biết điều gì, một câu.
- muc: 8 mục, tiêu đề mỗi mục 4–12 từ, cụ thể, không đánh số, không trùng ý nhau, xếp theo thứ tự người đọc cần. Mục đầu trả lời đúng điều người đọc hỏi. Ít nhất 2 mục nói chuyện đi xe máy theo góc viết riêng. Không có mục mở bài, kết luận hay hỏi đáp.
- y: 3 ý cụ thể cho mục đó, mỗi ý dưới 12 từ.
- dang: danh_sach cho 2 mục hợp liệt kê, còn lại doan.""",
                                      1500, schema=obj(y_dinh=STR, muc=arr(section, 8, 8)), heat=0.4)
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
                              900, schema=obj(seo_title=arr(STR, 4, 4), meta=arr(STR, 4, 4), tra_loi=STR))
            title = title or fit(d["seo_title"], 50, 66, k)
            meta = meta or fit(d["meta"], 135, 160, k)
            answer, gone = drop_strange(clean(d["tra_loi"]).replace("\n", " "), self.allowed)
            if title and meta and 30 <= words(answer) <= 88 and fold(k) in fold(answer):
                break
        if not title:
            title = self.row["title"] if 50 <= len(self.row["title"]) <= 66 else f"{k[0].upper() + k[1:]}: {self.row['title']}"[:66].rsplit(" ", 1)[0]
        self.seo_title, self.meta, self.answer = title, meta or answer[:157].rsplit(" ", 1)[0] + "…", answer

    def section(self, i, advice=""):
        m = self.outline["muc"][i]
        form = ("Mở bằng một đoạn ngắn, rồi 4–6 dòng bắt đầu bằng \"- \", mỗi dòng một câu trọn ý, rồi một đoạn giải thích thêm."
                if m["dang"] == "danh_sach" else "Viết 2–3 đoạn văn, mỗi đoạn 60–100 từ.")
        text = self.ask(self.context + f"""Viết mục {i + 1}: "{m['tieu_de']}".
Các ý phải có: {'; '.join(m['y'])}.
{form} Tổng khoảng 200 từ. Các đoạn cách nhau một dòng trống. Không ghi lại tiêu đề, không nói sang mục khác.{advice}""", 520)
        text = re.sub(r"[^.!?:\"”)\n]+$", "", text)  # câu cuối bị cắt vì hết lượt
        text, gone = drop_strange(text, self.allowed)
        self.dropped += gone
        return text

    def faq(self):
        item = obj(hoi=STR, dap=STR)
        d = self.ask_json(self.context + "Viết 5 câu hỏi người đọc hay hỏi thêm mà bài chưa nói kỹ, câu hỏi ngắn và tự nhiên. Mỗi câu trả lời 30–50 từ, trả lời ngay ở câu đầu.",
                          900, schema=obj(hoi_dap=arr(item, 5, 5)))
        out = []
        for q in d["hoi_dap"]:
            a, gone = drop_strange(clean(q["dap"]).replace("\n", " "), self.allowed)
            self.dropped += gone
            if words(a) >= 12:
                out.append((clean(q["hoi"]).rstrip("?. ") + "?", a))
        return out

    def ride_note(self):
        """Câu gợi ý xe riêng cho bài này, để đoạn thuê xe không giống nhau giữa các bài."""
        t, _ = drop_strange(self.ask(self.context + "Viết đúng 2 câu, tổng 30–45 từ: chuyến này nên chọn xe số hay tay ga và vì sao, cần dặn cửa hàng điều gì khi nhận xe. Không nêu giá.", 110), self.allowed)
        return " ".join(re.split(r"(?<=[.!?])\s+", t.replace("\n", " "))[:2])

    # ---------- ghép bài ----------

    def cta(self):
        money = lambda n: f"{n:,}".replace(",", ".") + "đ/ngày"
        price = {p["vehicle"]: money(p["day"]) for p in self.business["prices"]}
        phone = self.business["zalo"]
        zalo = f'<a href="https://zalo.me/{phone}">Zalo {phone[:4]} {phone[4:7]} {phone[7:]}</a>'
        hub = lambda t: f'<a href="{HUB}">{t}</a>'
        n = int(re.sub(r"\D", "", self.row["id"]) or 0)
        ends = [
            f"Honda Vision thuê {price['Honda Vision']}, Honda Wave {price['Honda Wave']}, mẫu khác xem ở {hub('bảng giá thuê xe máy')}. Nhắn {zalo} để hỏi xe còn trống.",
            f"Giá tham khảo của Honda Wave là {price['Honda Wave']}, các dòng còn lại có trong {hub('bảng giá xe máy cho thuê')}. Muốn hỏi xe trống ngày bạn đi thì nhắn {zalo}.",
            f"Cửa hàng ở 112 Nguyễn Văn Cừ, Long Biên, mở 9:00–21:00. Honda Vision {price['Honda Vision']}, giá từng mẫu nằm ở {hub('bảng giá thuê xe theo ngày')}; nhắn {zalo} trước khi qua.",
            f"Xem {hub('bảng giá thuê xe máy Hà Nội')} trước rồi nhắn {zalo} báo ngày đi. Honda Wave đang có giá tham khảo {price['Honda Wave']}.",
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
        self.research(); log(f"tư liệu: {len(self.sources)} trang")
        self.plan(); log("dàn ý xong")
        self.head(); log("đầu bài xong")
        self.body = []
        for i in range(len(self.outline["muc"])):
            self.body.append(self.section(i)); log(f"mục {i + 1}/{len(self.outline['muc'])}: {words(self.body[-1])} từ")
        self.note = self.ride_note() if self.row["cta"] else ""
        self.qa = self.faq(); log(f"hỏi đáp: {len(self.qa)} câu, bỏ {self.dropped} câu có số liệu lạ")
        return self.build()

    def revise(self, weak, missed=()):
        """Viết lại các mục bị chê, tối đa 3 mục mỗi vòng. Câu hỏi bài chưa trả lời được giao cho các mục đó."""
        weak = weak[:3]
        for n, (i, why) in enumerate(weak):
            need = "; ".join(missed[n::len(weak)])
            self.body[i] = self.section(i, f"\nBản trước bị chê: {why} Hãy viết lại cho khác hẳn và sửa đúng điểm đó." +
                                        (f" Trong mục này phải trả lời rõ: {need}" if need else ""))
        return self.build()
