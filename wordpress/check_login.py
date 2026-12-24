"""Thử đăng nhập WordPress bằng Application Password. Chỉ đọc, không đăng hay sửa gì.

Repo public nên log ai cũng xem được: không in tên đăng nhập, mật khẩu hay nội dung phản hồi.
"""
import base64
import json
import os
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

SITE = json.loads((Path(__file__).parent.parent / "gate/config.json").read_text(encoding="utf-8"))["site"]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Không theo chuyển hướng, để mật khẩu không bị gửi sang địa chỉ khác."""

    def redirect_request(self, *args):
        return None


def main(waits=(20, 40, 0)):
    """Thử ba lần: thỉnh thoảng một máy GitHub không mở được kết nối tới web."""
    for wait in waits:
        error = login()
        if not error or not error.startswith("Không kết nối được") or not wait:
            return error
        print(f"{error}, thử lại sau {wait} giây.", flush=True)
        time.sleep(wait)


def login():
    user, password = (os.environ.get(k, "").strip() for k in ("WP_USER", "WP_APP_PASSWORD"))
    for name, value in (("WP_USER", user), ("WP_APP_PASSWORD", password)):
        print(f"{name}: {'có' if value else 'KHÔNG THẤY'}")
    if not (user and password):
        return "Thiếu secret, chưa thử đăng nhập."

    token = base64.b64encode(f"{user}:{password}".encode()).decode()
    req = urllib.request.Request(f"{SITE}/wp-json/wp/v2/users/me?context=edit",
                                 headers={"Authorization": f"Basic {token}", "User-Agent": "auto-post/1.0"})
    try:
        with urllib.request.build_opener(NoRedirect).open(req, timeout=30) as res:
            caps = json.load(res).get("capabilities", {})
    except urllib.error.HTTPError as e:
        try:
            code = json.loads(e.read()).get("code", "")
        except ValueError:
            code = "không phải phản hồi của WordPress, có thể bị tường lửa chặn"
        return f"Đăng nhập {SITE} thất bại: HTTP {e.code} ({code})"
    except (urllib.error.URLError, TimeoutError, ValueError) as e:
        return f"Không kết nối được {SITE}: {type(e).__name__}"

    print(f"Đăng nhập {SITE}: THÀNH CÔNG")
    for cap, label in (("edit_posts", "Tạo bài nháp"), ("publish_posts", "Đăng bài"), ("upload_files", "Tải ảnh lên")):
        print(f"{label}: {'được' if caps.get(cap) else 'KHÔNG có quyền'}")
    return None if caps.get("publish_posts") else "Tài khoản không có quyền đăng bài."


if __name__ == "__main__":
    sys.exit(main())
