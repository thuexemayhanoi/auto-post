# Hướng dẫn cho phiên chat AI

Repo này tự viết bài cho thuexemaynguyentu.com bằng model mã nguồn mở chạy trên GitHub Actions.
**Không có lịch tự chạy.** Chỉ chạy khi chủ site nhắn lệnh trong phiên chat, ví dụ "viết 3 bài đi". Không tự chạy, không tự đặt lịch.

## Khi có lệnh viết bài

1. Gắn thêm repo private `auto-post-data` vào phiên, đặt cạnh repo này. Ở đó có matrix và sổ đánh dấu.
2. Lấy bài: `python3 -m writer.queue lay --so-bai 3 > bai.json`. Muốn chỉ định thì dùng `--id`. Mỗi lệnh tối đa 5 bài.
3. Gọi workflow, `bai` là nội dung file vừa lấy, `luu` bật thì bài đạt được lưu vào hàng **chờ duyệt** (`pending`, không tự đăng):
   ```
   jq -n --rawfile bai bai.json '{ref:"main",inputs:{bai:$bai,luu:"true"}}' |
     gh api -X POST repos/thuexemayhanoi/auto-post/actions/workflows/viet-bai.yml/dispatches --input -
   ```
4. Mỗi bài là một job riêng. Chạy xong thì gộp log các job `Bài thứ …` vào `log.txt`, rồi ghi sổ: `python3 -m writer.queue ghi < log.txt`. Commit `so-danh-dau.csv` vào `auto-post-data`.
   Job dừng ở bước thử kết nối web là do máy GitHub đó không tới được web: chạy lại các job lỗi một lần bằng `gh api -X POST repos/thuexemayhanoi/auto-post/actions/runs/<run_id>/rerun-failed-jobs`.
5. **Đọc soát từng bài chờ duyệt** qua kết nối WordPress của phiên. Cổng chấm được bố cục, độ bám đề và văn đệm, nhưng model nhỏ vẫn có thể viết sai kiến thức mà đạt 85. Soát kiến thức xe, địa danh, đường đi, luật; sửa thẳng vào bài, bỏ ý lặp, rồi chạy lại cổng.
6. **Hẹn giờ đăng:** bài đã soát và chấm lại vẫn từ 85 thì chuyển sang `future` đúng giờ `gio_dang` của dòng matrix (giờ Việt Nam). Giờ đó đã qua hoặc còn dưới 24 tiếng, hay còn chỗ chưa chắc, thì để nguyên chờ duyệt và hỏi chủ site. Không bao giờ đăng ngay.
7. Báo chủ site: bài nào đã hẹn giờ (điểm, ngày giờ, link sửa bài, đã sửa gì), bài nào còn chờ duyệt, bài nào bị chặn và vì sao.

Các bài chạy song song, mỗi bài mất khoảng 30 phút tới 2 tiếng tùy máy GitHub và số vòng viết lại. Chờ lượt này xong hẳn mới gọi lượt sau. Để trống `bai` là chạy thử một chủ đề đã công khai, không ghi gì lên web.

## Luật không được phá

- Dưới 85 điểm hoặc có lỗi nặng thì không lưu, không hẹn giờ, không đăng.
- Không sửa title, meta của trang chủ và page tĩnh. Bài viết thì được.
- Mỗi đoạn tối đa 1 link nội bộ. Tiêu đề và slug lấy đúng theo matrix.
- Repo này public: không đưa matrix, từ khóa, bài chưa đăng hay mật khẩu vào đây hoặc vào log.
- Không sửa `gate/site/`: đó là bản copy nguyên gốc từ website.
- Bài về luật, giấy tờ, biên giới: máy bỏ qua, để người hoặc AI lớn viết có đối chiếu nguồn.
