"""Nói chuyện với WordPress qua REST. Chỉ tạo bài mới ở trạng thái chờ duyệt, không sửa bài hay page đang có."""
import base64
import html
import json
import math
import os
import re
import time
import unicodedata
import urllib.error
import urllib.parse
import urllib.request
from collections import Counter

from wordpress.check_login import SITE, NoRedirect


def api(path, data=None, auth=False, tries=5, **params):
    url = f"{SITE}/wp-json/{path}" + (f"?{urllib.parse.urlencode(params, doseq=True)}" if params else "")
    head = {"User-Agent": "Mozilla/5.0 (compatible; auto-post/1.0)"}
    if auth:
        token = f"{os.environ['WP_USER'].strip()}:{os.environ['WP_APP_PASSWORD'].strip()}"
        head["Authorization"] = "Basic " + base64.b64encode(token.encode()).decode()
    body = None
    if data is not None:
        body, head["Content-Type"], tries = json.dumps(data).encode(), "application/json", 1  # không gửi lại lệnh ghi
    for i in range(tries):
        try:
            with urllib.request.build_opener(NoRedirect).open(urllib.request.Request(url, body, head), timeout=60) as r:
                return json.load(r), r.headers
        except urllib.error.HTTPError as e:
            if e.code < 500 and e.code != 429 or i == tries - 1:
                # Log công khai: chỉ nêu mã lỗi, không in nội dung.
                raise RuntimeError(f"WordPress trả HTTP {e.code} ở {path.split('?')[0]}") from None
        except (urllib.error.URLError, TimeoutError):
            if i == tries - 1:
                raise RuntimeError(f"Không gọi được WordPress ở {path.split('?')[0]}") from None
        time.sleep(10 * 2 ** i)


def fold(s):
    s = unicodedata.normalize("NFD", (s or "").lower().replace("đ", "d"))
    return " ".join(re.findall(r"[a-z0-9]+", "".join(c for c in s if not unicodedata.combining(c))))


def all_posts():
    """Mọi bài trên web, kể cả nháp và hẹn giờ, để không viết trùng."""
    out, page = [], 1
    while True:
        rows, head = api("wp/v2/posts", auth=True, context="edit", per_page=100, page=page, orderby="id", order="asc",
                         status="publish,future,draft,pending,private",
                         _fields="id,slug,link,status,title.raw,meta._yoast_wpseo_title,meta._yoast_wpseo_metadesc,meta._yoast_wpseo_focuskw")
        for r in rows:
            m = r.get("meta") or {}
            out.append({"post_id": r["id"], "slug": r["slug"], "url": r["link"], "status": r["status"], "title": r["title"]["raw"],
                        "seo_title": m.get("_yoast_wpseo_title") or r["title"]["raw"],
                        "meta_description": m.get("_yoast_wpseo_metadesc") or "",
                        "focus_keyword": m.get("_yoast_wpseo_focuskw") or ""})
        if page >= int(head.get("X-WP-TotalPages") or 1):
            return out
        page += 1


def find_same(row, posts):
    """Bài đã có trùng slug, trùng tiêu đề hoặc gần như cùng tiêu đề."""
    words = set(fold(row["title"]).split())
    for p in posts:
        other = set(fold(p["title"]).split())
        if p["slug"] == row["slug"] or (words and len(words & other) / len(words | other) >= 0.8):
            return p
    return None


def nearby(row, posts, limit=15):
    """Bài công khai có tiêu đề gần chủ đề nhất; từ càng hiếm càng nặng điểm."""
    live = [(set(fold(p["title"]).split()), p) for p in posts if p["status"] == "publish" and p["slug"] != row["slug"]]
    count = Counter(w for words, _ in live for w in words)
    main = set(fold(" ".join((row["title"], row["keyword"], row["entity"], row["old_name"]))).split())
    side = set(fold(re.sub(r"nguồn.*|kinh nghiệm|tiệm", "", row["angle"])).split()) - main
    score = lambda words: sum(math.log(len(live) / count[w]) * (1 if w in main else 0.7) for w in words & (main | side)) / math.sqrt(len(words) + 4)
    return [p for _, p in sorted(live, key=lambda x: -score(x[0]))[:limit]]


def body(post, row, size=1600):
    """Các phần sát chủ đề nhất trong một bài đã đăng, dạng chữ."""
    r, _ = api(f"wp/v2/posts/{post['post_id']}", _fields="content")
    blocks = re.split(r"(?=<h2)", r["content"]["rendered"])
    plain = [re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", re.sub(r"</(?:h\d|p|li)>", ". ", b)))).replace(" .", ".").replace("..", ".").strip() for b in blocks]
    want = set(fold(" ".join((row["title"], row["angle"]))).split())
    order = sorted(range(len(plain)), key=lambda i: -len(want & set(fold(plain[i]).split())))
    out, used = {}, 0
    for i in order:
        if used < size and len(plain[i]) > 80:
            out[i] = plain[i][:size - used]
            used += len(out[i])
    return "\n".join(out[i].rsplit(".", 1)[0] + "." for i in sorted(out))


def category(cid):
    if not cid:
        return None
    r, _ = api(f"wp/v2/categories/{cid}", _fields="id,name,link")
    return {"id": r["id"], "name": html.unescape(r["name"]), "url": r["link"]}


def save_pending(article):
    """Lưu bài mới vào hàng chờ duyệt (pending), kèm từ khóa, SEO title và meta. Trạng thái này không bao giờ tự đăng."""
    data = {"status": "pending", "title": article["title"], "slug": article["slug"], "content": article["content"],
            "excerpt": article["meta_description"], "categories": article["category_ids"],
            "meta": {"_yoast_wpseo_focuskw": article["focus_keyword"], "_yoast_wpseo_title": article["seo_title"],
                     "_yoast_wpseo_metadesc": article["meta_description"]}}
    for wait in (30, 120, 0):
        try:
            return api("wp/v2/posts", auth=True, data=data)[0]["id"]
        except RuntimeError:
            # Mất kết nối có thể xảy ra sau khi web đã lưu: hỏi lại trước khi gửi lần nữa.
            rows, _ = api("wp/v2/posts", auth=True, context="edit", status="pending", per_page=20, _fields="id,title.raw")
            for r in rows:
                if r["title"]["raw"] == article["title"]:
                    return r["id"]
            if not wait:
                raise
        time.sleep(wait)
