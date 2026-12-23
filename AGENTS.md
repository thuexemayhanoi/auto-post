# Hướng dẫn cho phiên chat AI

Repo này tự viết bài cho thuexemaynguyentu.com bằng model mã nguồn mở chạy trên GitHub Actions.
**Không có lịch tự chạy.** Chỉ chạy khi chủ site nhắn lệnh trong phiên chat, ví dụ "viết 3 bài đi". Không tự chạy, không tự đặt lịch.

## Khi có lệnh viết bài

1. Gắn thêm repo private `auto-post-data` vào phiên, đặt cạnh repo này. Ở đó có matrix và sổ đánh dấu.
2. Lấy bài: `python3 -m writer.queue lay --so-bai 3 > bai.json`. Muốn chỉ định thì dùng `--id`. Mỗi lệnh tối đa 5 bài.
3. Gọi workflow, `bai` là nội dung file vừa lấy, `luu` bật thì bài đạt được lưu **nháp**:
   ```
   jq -n --rawfile bai bai.json '{ref:"main",inputs:{bai:$bai,luu:"true"}}' |
     gh api -X POST repos/thuexemayhanoi/auto-post/actions/workflows/viet-bai.yml/dispatches --input -
   ```
4. Chạy xong thì tải log của job, rồi ghi sổ: `python3 -m writer.queue ghi < log.txt`. Commit `so-danh-dau.csv` vào `auto-post-data`.
5. Báo chủ site: bài nào đạt (điểm, link nháp), bài nào bị chặn và vì sao. Chỉ đăng khi chủ site bảo đăng.

## Luật không được phá

- Dưới 85 điểm hoặc có lỗi nặng thì không lưu, không đăng.
- Không sửa title, meta của trang chủ và page tĩnh. Bài viết thì được.
- Mỗi đoạn tối đa 1 link nội bộ. Tiêu đề và slug lấy đúng theo matrix.
- Repo này public: không đưa matrix, từ khóa, bản nháp hay mật khẩu vào đây hoặc vào log.
- Không sửa `gate/site/`: đó là bản copy nguyên gốc từ website.
- Bài về luật, giấy tờ, biên giới: máy bỏ qua, để người hoặc AI lớn viết có đối chiếu nguồn.
