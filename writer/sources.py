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


def text_of(page):
    """Chữ trong các đoạn văn, bỏ bảng, chú thích và phần nguồn cuối trang."""
    page = page[page.find('id="mw-content-text"') + 1:]
    page = CUT.sub("", page)
    out = []
    for tag, body in re.findall(r"<(p|li|h2|h3)\b[^>]*>([\s\S]*?)</\1>", page):
        body = re.sub(r"<(style|sup|script)\b[\s\S]*?</\1>", "", body)
        body = re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", "", body))).strip()
        if body and (tag == "p" and len(body) > 40 or tag != "p" and len(body) > 25):
            out.append(body)
    return "\n".join(out)


def wiki(titles, limit=3, size=1500):
    """Mở thẳng trang theo tên. Không có trang hoặc là trang định hướng thì bỏ, không lấy bừa."""
    out = []
    for title in dict.fromkeys(re.sub(r"[_\s]+", " ", t).strip() for t in titles):
        for name in (title, title + " (tỉnh)"):
            path = "/wiki/" + urllib.parse.quote(name.replace(" ", "_"))
            page = _get(path) if name.strip() else ""
            if 'id="disambig' in page or "Trang_định_hướng" in page or "disambigbox" in page:
                continue  # thử tên có đuôi (tỉnh)
            text = text_of(page)
            if len(text) > 200:
                out.append({"title": title, "url": HOST + path, "text": cut(text, size)})
            break
        if len(out) == limit:
            break
    return out


def cut(text, size):
    return text if len(text) <= size else text[:size].rsplit(".", 1)[0] + "."
