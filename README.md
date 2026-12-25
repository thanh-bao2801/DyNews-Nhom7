# 📰 DyNews – Hệ thống quản lý tin tức và blog nhiều tác giả

> **Đồ án môn học – Phát triển ứng dụng Web (Đề 4 – Nhóm 7)**  
> Giảng viên hướng dẫn: **Bùi Thị Phương Thảo**

[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-10.11-4479A1?logo=mysql&logoColor=white)](https://mariadb.org/)
[![OpenAI API](https://img.shields.io/badge/OpenAI-Responses%20API-412991?logo=openai&logoColor=white)](https://platform.openai.com/docs/api-reference/responses)
[![CKEditor 5](https://img.shields.io/badge/CKEditor-5%20Classic%2041.4.2-0287D0)](https://ckeditor.com/ckeditor-5/)
[![Test Cases](https://img.shields.io/badge/Test%20Cases-122%2F122%20Đạt%20(100%25)-16a34a)](#kiểm-thử-hệ-thống)

---

## 👨‍🏫 Thông tin nhóm thực hiện

- **Đề tài:** Đề 4 – Hệ thống quản lý tin tức và blog nhiều tác giả (**DyNews**)
- **Giảng viên hướng dẫn:** Bùi Thị Phương Thảo
- **Thành viên Nhóm 7:**
  1. Vũ Anh Tuấn
  2. Voòng Hôn Duy
  3. Bùi Hồng Thái
  4. Trần Lê Thanh Bảo

---

## ✨ Tính năng nổi bật

### 1. Phân quyền 4 vai trò (RBAC – đồng bộ DB thời gian thực)
- **Khách (Guest) & Độc giả (Reader):** Xem tin nổi bật, lọc theo tab (*Nóng / Mới / Chủ đề*), chuyên mục, thẻ (tag), tác giả; tìm kiếm, phân trang (10 bài/trang); gợi ý bài viết liên quan; chia sẻ Facebook / Zalo / sao chép liên kết; thích bài & bình luận; bình luận phân cấp nhiều tầng (AJAX); quản lý hồ sơ, đổi mật khẩu, xem lịch sử đăng nhập & hộp thư thông báo.
- **Tác giả (Author):** Dashboard thống kê bài viết/lượt xem; soạn thảo với **CKEditor 5 Classic (tiếng Việt)**; tải ảnh đại diện (tối đa 2MB, kiểm tra MIME thực); tạo tóm tắt AI qua AJAX; lưu nháp, gửi duyệt, hủy duyệt (`pending → draft`); sửa & gửi lại bài bị từ chối kèm lý do.
- **Kiểm duyệt viên (Moderator):** Dashboard tổng quan, hàng đợi duyệt bài có hộp **tóm tắt AI nội bộ**, duyệt / từ chối kèm lý do / ẩn / hiện lại bài viết, đánh dấu bài nổi bật, kiểm duyệt bình luận. *(Ràng buộc: không được tự duyệt hoặc xử lý bài viết do chính mình sáng tác.)*
- **Quản trị viên (Admin):** Toàn quyền của Moderator + đăng bài trực tiếp không cần duyệt + quản lý người dùng (tạo, khóa/mở, đổi vai trò, đặt lại mật khẩu) + quản lý Chuyên mục & Thẻ (Tags).

### 2. Chức năng nâng cao & bảo mật
- **Tích hợp OpenAI Responses API (`includes/ai.php`):** Tự động tóm tắt bài viết bằng tiếng Việt, tách riêng `ai_summary` (chỉ Admin/Moderator xem) và `summary` (công khai cho độc giả), có chỉ dẫn chống *Prompt Injection* và cơ chế dự phòng an toàn khi API lỗi.
- **Lọc ngôn từ nhạy cảm đa ngôn ngữ (`includes/comment_moderation.php`):** Chuẩn hóa Unicode NFKC, xóa ký tự ẩn zero-width, giải mã *leetspeak* (`l0n`, `c@c`, `f.u.c.k`...), giảm chặn nhầm tiếng Việt thường ngày (*"lon nước ngọt"*, *"500 ml"*), hiển thị popup Pokémon khóc nhắc nhở khi vi phạm.
- **Khôi phục mật khẩu bằng Recovery Code (không cần SMTP):** Cấp mã ngẫu nhiên một lần khi đăng ký/đặt lại, băm SHA-256 trong CSDL, tự cấp mã mới sau mỗi lần reset.
- **Bảo mật 7 lớp:** PDO Prepared Statements gốc (chống SQLi), `DOMDocument` whitelist + `htmlspecialchars` (chống XSS), CSRF token + `hash_equals`, `password_hash` (bcrypt), khóa tạm 5 phút sau 5 lần nhập sai (chống brute-force), kiểm tra lại trạng thái/vai trò từ DB ở mỗi request, và `.htaccess` chặn thực thi PHP trong `public/uploads/`.

---

## 📁 Tổ chức thư mục repository

```text
DyNews2/
├── DyNews/                         # Mã nguồn chính của ứng dụng web (PHP 8.2 & MySQL)
│   ├── config/
│   │   ├── config.php              # Kết nối PDO MySQL utf8mb4, múi giờ Asia/Ho_Chi_Minh
│   │   └── config_ai.example.php   # File mẫu cấu hình OpenAI API (copy thành config_ai.php)
│   ├── DB/
│   │   └── dynews.sql              # File cơ sở dữ liệu (10 bảng InnoDB, khóa ngoại, chỉ mục, seed)
│   ├── includes/                   # Thư viện dùng chung (auth, security, AI, moderation, helpers)
│   │   ├── auth.php                # Session, RBAC 4 vai trò & đồng bộ quyền từ DB
│   │   ├── functions.php           # e(), CSRF token, slug tiếng Việt, định dạng ngày
│   │   ├── post_content.php        # Lọc HTML DOMDocument, upload/xóa ảnh, bài liên quan
│   │   ├── post_helpers.php        # Giữ ngữ cảnh lọc & phân trang
│   │   ├── ai.php                  # Gọi OpenAI /v1/responses qua PHP cURL
│   │   ├── comment_moderation.php  # Lọc từ nhạy cảm đa ngôn ngữ & modal cảnh báo
│   │   ├── comment_helper.php      # Dựng cây bình luận phân cấp & avatar
│   │   ├── notification_helper.php # Thông báo 7 sự kiện dùng chung
│   │   ├── profile_helper.php      # Hồ sơ cá nhân & upload avatar
│   │   ├── admin_sidebar.php       # Sidebar Admin / Moderator
│   │   ├── author_sidebar.php      # Sidebar Author
│   │   └── pokeball_welcome.php    # Hiệu ứng chào mừng Pokéball SVG
│   ├── admin/                      # Trang quản trị & kiểm duyệt (19 tệp)
│   ├── author/                     # Trang dành cho tác giả (13 tệp)
│   ├── reader/                     # Trang dành cho độc giả (8 tệp)
│   ├── public/
│   │   ├── css/styles.css          # Stylesheet nền dùng chung
│   │   ├── images/logo.png         # Logo DyNews
│   │   └── uploads/                # Thư mục ảnh (avatars/, posts/) kèm .htaccess bảo mật
│   ├── index.php                   # Trang chủ, tìm kiếm, chi tiết bài & bình luận AJAX
│   ├── login.php / register.php    # Đăng nhập & đăng ký cấp mã khôi phục
│   └── forgot_password.php / reset_password.php
├── TestCase_DyNews_Nhom7.xlsx      # Bộ 122 Test Cases & nhật ký 4 lỗi đã sửa
├── nhom7_ct6.pdf                   # Báo cáo đồ án (PDF)
├── ThuyetTrinh_Nhom7.pptx          # Slide thuyết trình nhóm
├── .gitignore                      # Loại trừ file chứa API Key, video & file tạm
└── README.md                       # Tài liệu hướng dẫn cài đặt & sử dụng
```

---

## 🛠️ Công nghệ sử dụng

| Tầng | Công nghệ |
| :--- | :--- |
| **Frontend** | HTML5, CSS3 (Responsive Flexbox/Grid), Vanilla JavaScript (ES6), Fetch/AJAX, Inline SVG |
| **Rich Text Editor** | CKEditor 5 Classic `41.4.2` (CDN + gói tiếng Việt `vi.js`) |
| **Backend** | PHP `8.2+`, Apache (XAMPP), PDO (`pdo_mysql`), `cURL`, `mbstring`, `DOMDocument`, `fileinfo`, `intl` |
| **Database** | MySQL / MariaDB `10.11` (`InnoDB`, `utf8mb4_unicode_ci`, 10 bảng chuẩn hóa) |
| **Third-party APIs** | OpenAI Responses API (`POST /v1/responses`), Facebook Sharer, Zalo Web Share |

---

## 🚀 Hướng dẫn cài đặt & chạy dưới Local (XAMPP)

### Bước 1: Yêu cầu môi trường
- Cài đặt **XAMPP** (khuyến nghị **PHP 8.2+** và **MariaDB 10.11+**).
- Đảm bảo các PHP extension sau đã được bật trong `C:\xampp\php\php.ini` (bỏ dấu `;` ở đầu dòng nếu đang bị tắt):
  ```ini
  extension=curl
  extension=fileinfo
  extension=gd
  extension=intl
  extension=mbstring
  extension=pdo_mysql
  ```
- Trình duyệt hiện đại: Google Chrome hoặc Microsoft Edge.

### Bước 2: Đưa mã nguồn vào thư mục web server
Sao chép (hoặc clone) thư mục `DyNews/` vào `htdocs` của XAMPP:
```text
C:\xampp\htdocs\DyNews\
```
> *Lưu ý:* Hệ thống tự động tính `BASE_PATH` trong `includes/auth.php`, nên bạn cũng có thể đặt bên trong thư mục con (ví dụ `C:\xampp\htdocs\DyNews2\DyNews\`) mà không bị lỗi đường dẫn.

### Bước 3: Khởi động Apache & MySQL, import cơ sở dữ liệu
1. Mở **XAMPP Control Panel** → nhấn **Start** cho **Apache** và **MySQL**.
2. Truy cập **phpMyAdmin**: `http://localhost/phpmyadmin`.
3. Chọn tab **Import** → chọn tệp **[`DyNews/DB/dynews.sql`](DyNews/DB/dynews.sql)** → nhấn **Import / Go**.  
   *(File SQL đã có sẵn lệnh `CREATE DATABASE IF NOT EXISTS dynews` và dữ liệu mẫu gồm 4 tài khoản, 3 chuyên mục, 4 thẻ.)*

### Bước 4: Cấu hình kết nối Database & OpenAI API
1. **Kết nối CSDL** – kiểm tra `DyNews/config/config.php`:
   ```php
   const DB_NAME = 'dynews';
   const DB_USER = 'root';
   const DB_PASSWORD = '';      // Sửa lại nếu MySQL của bạn có mật khẩu
   const DB_HOST = 'localhost';
   const PORT = 3306;
   ```
2. **Cấu hình OpenAI API (tùy chọn cho tính năng Tóm tắt AI):**
   - Sao chép `DyNews/config/config_ai.example.php` thành **`DyNews/config/config_ai.php`**.
   - Điền khóa API của bạn vào `OPENAI_API_KEY`:
     ```php
     <?php
     define("OPENAI_API_KEY", "your-openai-api-key-here");
     define("OPENAI_MODEL", "gpt-6-luna");
     ```
   - *Nếu chưa có API Key:* có thể để trống `""`, website vẫn hoạt động đầy đủ; khi gửi duyệt bài hệ thống sẽ lưu `ai_status = 'failed'` và hiển thị thông báo để người duyệt biết.

### Bước 5: Chạy ứng dụng
Mở trình duyệt và truy cập:
- **Trang chủ:** `http://localhost/DyNews/index.php` *(hoặc đường dẫn tương ứng nếu đặt trong thư mục con)*
- **Đăng nhập:** `http://localhost/DyNews/login.php`
- **Đăng ký:** `http://localhost/DyNews/register.php`
- **Quên mật khẩu:** `http://localhost/DyNews/forgot_password.php`

Hoặc chạy nhanh bằng PHP built-in server (vẫn cần bật MySQL trong XAMPP):
```bash
cd DyNews
php -S 127.0.0.1:8000
```
Sau đó mở `http://127.0.0.1:8000/index.php`.

---

## 👤 Tài khoản mẫu trong file `dynews.sql`

File `DyNews/DB/dynews.sql` khởi tạo sẵn 4 tài khoản mẫu (mật khẩu đã được băm bcrypt `$2y$10$...`):

| Username | Vai trò (`role`) | Ghi chú |
| :--- | :--- | :--- |
| `admin` | `admin` | Quản trị toàn hệ thống, đăng bài trực tiếp |
| `moderator` | `moderator` | Kiểm duyệt bài viết & bình luận |
| `author` | `author` | Soạn thảo, lưu nháp, gửi duyệt bài |
| `reader` | `reader` | Đọc tin, bình luận, thích bài, quản lý hồ sơ |

> *Mẹo:* Bạn có thể tự đăng ký tài khoản `author` hoặc `reader` mới tại trang `register.php` (hệ thống sẽ cấp mã khôi phục riêng 1 lần), hoặc cập nhật lại hash mật khẩu trong bảng `users` bằng `password_hash()` của PHP nếu cần test nhanh trên môi trường local.

---

## 🗄️ Cơ sở dữ liệu (`DyNews/DB/dynews.sql`)

Cơ sở dữ liệu `dynews` gồm **10 bảng** chuẩn hóa (`InnoDB`, `utf8mb4_unicode_ci`):
1. `users` – tài khoản, vai trò, hồ sơ, bộ đếm khóa tạm đăng nhập & khôi phục
2. `categories` – danh mục chuyên mục bài viết
3. `tags` – thẻ từ khóa (`utf8mb4_bin`)
4. `posts` – bài viết, nội dung HTML, trạng thái duyệt & trường tóm tắt AI
5. `post_tags` – liên kết N–M giữa bài viết và thẻ
6. `comments` – bình luận phân cấp (tự tham chiếu `parent_id`)
7. `likes` – lượt thích bài viết
8. `comment_likes` – lượt thích bình luận
9. `notifications` – thông báo 7 loại sự kiện tương tác & bảo mật
10. `login_history` – nhật ký đăng nhập (IP, User-Agent, thời gian)

---

## ✅ Kiểm thử hệ thống

Kết quả kiểm thử chi tiết được lưu trong **[`TestCase_DyNews_Nhom7.xlsx`](TestCase_DyNews_Nhom7.xlsx)** (thực hiện ngày 22–23/12/2026 trên XAMPP, Chrome & Edge):
- **Chức năng yêu cầu (11 nhóm):** `85 / 85` Đạt (100%)
- **Chức năng mở rộng (9 nhóm):** `37 / 37` Đạt (100%)
- **Tổng cộng:** **`122 / 122` Test Cases Đạt (100%)**
- **Lỗi phát hiện & đã khắc phục:** `4 / 4` (`TK-03`, `TN-04`, `DK-08`, `TG-03`)

---

## ⚠️ Lưu ý bảo mật trước khi push lên GitHub

- File **`DyNews/config/config_ai.php`** chứa khóa OpenAI API đã được đưa vào **`.gitignore`** để tránh rò rỉ khóa bí mật.
- Luôn kiểm tra `git status` trước khi commit để đảm bảo không có file chứa secret nào được staged.
- Nếu khóa API đã từng bị chia sẻ, hãy **thu hồi (revoke)** ngay trên OpenAI Dashboard và tạo khóa mới.
