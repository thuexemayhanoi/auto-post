# auto-post

Tự viết bài bằng model mã nguồn mở chạy trên GitHub Actions, chỉ đăng khi qua cổng QA từ 85 điểm.

## Tiến độ

1. **Cổng QA** (đã có)
2. Đọc ma trận từ khóa Excel, viết theo đúng tiêu đề trong Excel
3. Model local viết bài, model chấm phần AI
4. Qua cổng thì tự đăng lên WordPress

## Cổng QA

```
php gate/qa.php bai.json [--review=cham.json] [--offline]
```

| Mã thoát | Nghĩa |
|---|---|
| 0 | Đạt: đủ điểm chấm, từ 85 điểm, không có lỗi critical |
| 1 | Bị chặn, báo cáo JSON ghi rõ lỗi và cách sửa |
| 2 | Cổng gặp lỗi, coi như không đạt |

- `bai.json`: `title`, `seo_title`, `meta_description`, `focus_keyword`, `slug`, `content` (HTML).
- `cham.json`: `hash` (lấy từ báo cáo), `reviewer`, `scores`, `critical`. Bài sửa sau khi chấm thì phải chấm lại.
- 44 điểm do code chấm, 56 điểm do AI chấm. Thiếu phần AI thì bài không đạt.
- Slug phải là chữ Latinh thường không dấu, số và gạch ngang (`thue-xe-may-ha-noi`). Có dấu, chữ đ, chữ Hán, ký hiệu hay emoji đều bị chặn.
- `--offline`: không kiểm tra link 404.

| Đường dẫn | Nội dung |
|---|---|
| `gate/site/` | Bản sao nguyên gốc cổng QA 1.3.1 của thuexemaynguyentu.com. Không sửa tại đây |
| `gate/wp-shim.php` | Phần thay WordPress và quyết định cho qua hay chặn |
| `gate/config.json` | Ngưỡng điểm, trang Hub, số điện thoại, bảng giá |
| `data/published.json` | Danh sách bài đã đăng để chống trùng (chưa có, làm ở bước 2) |

Test: `python3 -m unittest discover -s tests`
