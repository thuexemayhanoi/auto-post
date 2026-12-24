# auto-post

Tự viết bài cho thuexemaynguyentu.com bằng model mã nguồn mở (Gemma 4 12B) chạy trên GitHub Actions. Bài từ 85 điểm mới qua cổng.

**Không tự chạy.** Chỉ chạy khi chủ site nhắn lệnh trong một phiên chat AI. Cách làm cho AI nằm ở `AGENTS.md`.

## Các bước

1. Lấy dòng chưa viết tiếp theo trong matrix Excel (ở repo private `auto-post-data`), bỏ qua bài đã có trong sổ hoặc đã có trên web.
2. Tra Wikipedia tiếng Việt và các bài gần chủ đề trên web làm tư liệu.
3. Gemma lập dàn ý rồi viết từng mục. Code chèn giá, Zalo, link và nguồn, đồng thời bỏ câu có số liệu không thấy trong tư liệu.
4. Cổng QA chấm. Chưa đạt thì viết lại mục yếu, tối đa 3 vòng.
5. Đạt thì lưu vào hàng chờ duyệt (Pending) của WordPress, chưa đăng. Không đạt thì ghi lý do.
6. Phiên chat AI đọc soát từng bài, chấm lại rồi hẹn giờ đăng theo lịch trong matrix. Cổng không bắt được hết lỗi kiến thức, nên bài chưa soát thì không hẹn giờ.

| Đường dẫn | Nội dung |
|---|---|
| `writer/queue.py` | Lấy bài từ matrix, ghi sổ |
| `writer/article.py` | Viết bài và chèn dữ liệu cố định |
| `writer/judge.py` | Chấm 56 điểm phần AI, có trần do code đặt |
| `writer/run.py` | Chạy cả quy trình trên Actions |

## Cổng QA

```
php gate/qa.php bai.json [--review=cham.json] [--offline]
```

| Mã thoát | Nghĩa |
|---|---|
| 0 | Đạt: đủ điểm chấm, từ 85 điểm, không có lỗi critical |
| 1 | Bị chặn, báo cáo JSON ghi rõ lỗi và cách sửa |
| 2 | Cổng gặp lỗi, coi như không đạt |

- `bai.json`: `title`, `seo_title`, `meta_description`, `focus_keyword`, `slug`, `content` (HTML), `category_ids`, `category_links`.
- `cham.json`: `hash` (lấy từ báo cáo), `reviewer`, `scores`, `critical`. Bài sửa sau khi chấm thì phải chấm lại.
- 44 điểm do code chấm, 56 điểm do AI chấm. Thiếu phần AI thì bài không đạt.
- Slug phải là chữ Latinh thường không dấu, số và gạch ngang (`thue-xe-may-ha-noi`). Có dấu, chữ đ, chữ Hán, ký hiệu hay emoji đều bị chặn.
- `--offline`: không kiểm tra link 404.

| Đường dẫn | Nội dung |
|---|---|
| `gate/site/` | Bản sao nguyên gốc cổng QA 1.3.1 của thuexemaynguyentu.com. Không sửa tại đây |
| `gate/wp-shim.php` | Phần thay WordPress và quyết định cho qua hay chặn |
| `gate/config.json` | Ngưỡng điểm, số điện thoại, bảng giá |
| `data/published.json` | Danh sách bài đang có trên web để chống trùng, tạo lúc chạy |

Test: `python3 -m unittest discover -s tests`
