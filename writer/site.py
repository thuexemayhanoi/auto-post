"""Nói chuyện với WordPress qua REST. Chỉ tạo bài nháp mới, không sửa bài hay page đang có."""
import base64
import html
import json
import os
import re
import time
import unicodedata
import urllib.error
import urllib.parse
import urllib.request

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


def related(row, limit=6):
    """Bài công khai đúng địa danh hoặc cùng chuyên mục, dùng làm link nội bộ và tư liệu."""
    places = [fold(x) for x in (row["entity"], row["keyword"], row["old_name"], row["province"]) if x]
    plain = lambda s: re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", s))).strip()
    found = {}
    queries = [{"search": q} for q in dict.fromkeys(filter(None, (row["entity"], row["old_name"], row["province"])))]
    if row["category"]:
        queries.append({"categories": row["category"]})
    for q in queries:
        for r in api("wp/v2/posts", per_page=20, _fields="id,link,slug,title,excerpt", **q)[0]:
            p = {"title": plain(r["title"]["rendered"]), "url": r["link"], "text": plain(r["excerpt"]["rendered"])[:300]}
            score = 3 * sum(x in fold(p["title"]) for x in places) + sum(x in fold(p["text"]) for x in places) + ("categories" in q)
            if score and r["slug"] != row["slug"] and score > found.get(r["id"], (0,))[0]:
                found[r["id"]] = (score, p)
    return [p for _, p in sorted(found.values(), key=lambda x: -x[0])[:limit]]


def category(cid):
    if not cid:
        return None
    r, _ = api(f"wp/v2/categories/{cid}", _fields="id,name,link")
    return {"id": r["id"], "name": html.unescape(r["name"]), "url": r["link"]}


def save_draft(article):
    """Lưu bài mới ở trạng thái nháp, kèm từ khóa, SEO title và meta."""
    data = {"status": "draft", "title": article["title"], "slug": article["slug"], "content": article["content"],
            "excerpt": article["meta_description"], "categories": article["category_ids"],
            "meta": {"_yoast_wpseo_focuskw": article["focus_keyword"], "_yoast_wpseo_title": article["seo_title"],
                     "_yoast_wpseo_metadesc": article["meta_description"]}}
    for wait in (30, 120, 0):
        try:
            return api("wp/v2/posts", auth=True, data=data)[0]["id"]
        except RuntimeError:
            # Mất kết nối có thể xảy ra sau khi web đã lưu: hỏi lại trước khi gửi lần nữa.
            rows, _ = api("wp/v2/posts", auth=True, context="edit", status="draft", per_page=20, _fields="id,title.raw")
            for r in rows:
                if r["title"]["raw"] == article["title"]:
                    return r["id"]
            if not wait:
                raise
        time.sleep(wait)
