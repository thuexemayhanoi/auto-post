"""Lấy tư liệu từ Wikipedia tiếng Việt để model không phải tự nhớ dữ kiện."""
import html
import re
import time
import urllib.error
import urllib.parse
import urllib.request

HOST = "https://vi.wikipedia.org"
CUT = re.compile(r"<h2[^>]*>\s*(?:<[^>]+>\s*)*(?:Xem thêm|Tham khảo|Chú thích|Liên kết ngoài|Thư mục|Ghi chú)[\s\S]*")


def _get(path):
    req = urllib.request.Request(HOST + path, headers={"User-Agent": "auto-post/1.0 (WordPress article drafts)"})
    for wait in (2, 5, 15, 0):
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                return r.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            if e.code != 429 or not wait:
                return ""
        except (urllib.error.URLError, TimeoutError):
            if not wait:
                return ""
        time.sleep(wait)


def _text(page):
    """Chữ trong các đoạn văn, bỏ bảng, chú thích và phần nguồn cuối trang."""
    page = CUT.sub("", page)
    out = []
    for tag, body in re.findall(r"<(p|li|h2|h3)\b[^>]*>([\s\S]*?)</\1>", page):
        body = re.sub(r"<(style|sup|script)\b[\s\S]*?</\1>", "", body)
        body = re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", "", body))).strip()
        if body and (tag == "p" and len(body) > 40 or tag != "p" and len(body) > 25):
            out.append(body)
    return "\n".join(out)


def wiki(titles, limit=4, size=1800):
    """Mở thẳng trang theo tên. Không có trang hoặc là trang định hướng thì bỏ, không lấy bừa."""
    out = []
    for title in titles:
        title = re.sub(r"[_\s]+", " ", title).strip()
        if not title or title in [o["title"] for o in out]:
            continue
        text = _text(_get("/api/rest_v1/page/html/" + urllib.parse.quote(title.replace(" ", "_"), safe="")))
        if len(text) > 200 and not re.search(r"có thể (?:chỉ|là|đề cập|nói)[^.]{0,40}(?:sau|:)", text[:200]):
            out.append({"title": title, "url": f"{HOST}/wiki/{urllib.parse.quote(title.replace(' ', '_'))}",
                        "text": text[:size].rsplit(".", 1)[0] + "."})
        if len(out) == limit:
            break
    return out
