# BookingOne Unified Design System (BC175)

> **Single Source of Truth** cho toàn bộ 4 cổng giao diện BookingOne: **Customer Portal** (Khách hàng), **Hotel Admin Portal** (Quản trị khách sạn), **Operator Portal** (Vận hành nền tảng) và **Admin Tổng Portal** (Quản trị toàn hệ thống).
>
> **Triển khai thực tế:** Toàn bộ biến CSS (`--bo-*`) và component nền tảng đặt tập trung tại `booking_khach_san/assets/css/design-system.css`, được kế thừa đồng bộ bởi `style.css` + `listing-tvlk.css` (Customer) và `admin.css` + `admin-v2.css` (3 cổng Admin). **Tuyệt đối không cài thêm framework CSS xung đột** (không Bootstrap/Tailwind/Material trộn lẫn).

---

## 1. Mục tiêu & Nguyên tắc Thiết kế (Product Design Principles)

1. **Tin cậy chuẩn OTA hiện đại (Customer):** Giao diện sáng, thoáng, rõ thứ bậc thông tin (ảnh → tên/vị trí → giá → CTA). Loại bỏ 100% nhãn kỹ thuật/đồ án, badge chồng chéo và thông tin giá bị lặp.
2. **Tĩnh lặng chuẩn SaaS/PMS doanh nghiệp (3 cổng Admin):** Nền trung tính `#F4F6F9`, thẻ trắng viền mảnh `1px solid #E2E8F0`, sidebar tối `#0F172A`, **1 màu hành động chính duy nhất `#0064D2`**. Loại bỏ hoàn toàn thẻ KPI gradient cầu vồng, nút neon cạnh tranh màu và hình tròn trang trí `::after`.
3. **Nhất quán 1 hệ token (`--bo-*`):** Thay thế 4 bộ biến rời rạc trước BC175 (`--primary`, `--bo-primary`, `--adm-primary`, `--v2-*`) bằng 1 hệ token duy nhất với lớp alias tương thích ngược.
4. **Chuẩn tiếp cận WCAG 2.2 AA mặc định:** Tỷ lệ tương phản văn bản thường tối thiểu `4.5:1`, vòng lấy nét bàn phím `2px solid #0064D2; outline-offset: 2px`, không bao giờ dùng màu đơn lẻ để biểu đạt trạng thái, tôn trọng `prefers-reduced-motion`.
5. **Trung thực dữ liệu & tách bạch vai trò:** Chỉ hiển thị đúng ngôn ngữ nghiệp vụ cho từng đối tượng; giữ nguyên 100% logic chống đặt trùng, khóa bản quyền ảnh HTTP 422 và dữ liệu trung thực.

---

## 2. Kiến trúc CSS & Thứ tự Nạp (Zero-Conflict Cascade)

### 2.1. Thứ tự nạp chuẩn
- **Customer Portal (`includes/header.php`):**
  1. `assets/vendor/fonts/inter/inter.css` (Font Inter cục bộ hỗ trợ đầy đủ dấu tiếng Việt)
  2. `assets/vendor/fontawesome/css/all.min.css`
  3. `assets/css/design-system.css` *(Token `:root`, focus ring, typography, component nguyên tử, header/footer)*
  4. `assets/css/style.css` *(Kế thừa `var(--bo-*)` cho layout trang khách)*
  5. `assets/css/responsive.css` *(Breakpoint chung)*
  6. CSS chuyên trang (`home-tvlk.css`, `listing-tvlk.css`, `detail-tvlk.css`, `booking-tvlk.css`, `account-tvlk.css`) — **tất cả tham chiếu `var(--bo-*)`**.
- **3 Cổng Admin (`admin/includes/admin-shell-top.php`):**
  1. `assets/vendor/fonts/inter/inter.css`
  2. `assets/vendor/fontawesome/css/all.min.css`
  3. `assets/css/design-system.css` *(Token `:root` dùng chung)*
  4. `assets/css/admin.css` *(Khung shell cơ sở kế thừa `var(--bo-*)`)*
  5. `assets/css/admin-v2.css` *(Ghi đè sạch `body.adm-v2` kế thừa `var(--bo-admin-*)`)*

> **Quy tắc chuyển đổi an toàn:** Không nạp `style.css` của Customer vào Admin nếu không cần, hoặc đảm bảo `admin-v2.css` luôn kế thừa trực tiếp từ `--bo-*` và không bị các rule toàn cục của Customer ghi đè.

---

## 3. Hệ thống Màu sắc & Kiểm chuẩn Tương phản WCAG 2.2 AA

### 3.1. Customer Portal Palette
| Vai trò | Token CSS | Mã màu | Tương phản trên `#FFFFFF` | Quy tắc sử dụng |
| :--- | :--- | :--- | :--- | :--- |
| **Primary Blue** | `--bo-primary` | `#0064D2` | **5.64:1 (AA PASS)** | Link, tab active, nút hành động chính phụ, icon thương hiệu *(thay `#0194f3` cũ chỉ đạt 3.15:1 FAIL AA)* |
| **Primary Hover** | `--bo-primary-hover` | `#0052AD` | **7.54:1 (AAA PASS)** | Trạng thái `:hover` / `:active` của Primary Blue |
| **Primary Light Tint** | `--bo-primary-soft` | `#EFF6FF` | — | Nền chip active, nền hover nhẹ, khung highlight dịu |
| **Primary Border Tint** | `--bo-primary-border` | `#BFDBFE` | — | Viền chip/tab đang chọn |
| **Primary CTA Orange** | `--bo-cta` | `#C2410C` | **5.18:1 (AA PASS)** | **CHỈ dùng cho CTA chuyển đổi chính:** "Tìm kiếm", "Xem phòng", "Đặt phòng", "Thanh toán" (chữ trắng bold trên nền cam đậm chuẩn WCAG 2.2 AA) |
| **CTA Hover** | `--bo-cta-hover` | `#9A3412` | **7.40:1 (AAA PASS)** | Trạng thái `:hover` của CTA Orange |
| **CTA Price / Text Orange** | `--bo-cta-text` | `#C2410C` | **5.18:1 (AA PASS)** | Hiển thị giá tiền VNĐ nổi bật trên nền trắng `#FFFFFF` |
| **Canvas Background** | `--bo-bg` | `#F8FAFC` | — | Nền tổng thể toàn trang khách |
| **Surface White** | `--bo-surface` | `#FFFFFF` | — | Nền card, panel, modal, form |
| **Surface Subtle** | `--bo-surface-subtle` | `#F1F5F9` | — | Nền phụ, bảng header, ô bị khóa |
| **Border Default** | `--bo-border` | `#E2E8F0` | — | Viền chuẩn 1px cho mọi card/bảng |
| **Border Strong** | `--bo-border-strong` | `#CBD5E1` | — | Viền input, nút outline, đường phân cách rõ |
| **Text Primary** | `--bo-text` | `#0F172A` | **17.85:1 (AAA)** | Tiêu đề, tên khách sạn, số liệu chính |
| **Text Secondary** | `--bo-text-secondary` | `#475569` | **7.58:1 (AAA)** | Mô tả, địa chỉ, nội dung bảng |
| **Text Muted** | `--bo-text-muted` | `#475569` | **7.58:1 (AAA)** | Nhãn phụ, metadata, badge trên nền sáng `#F1F5F9`/`#F4F7FB`/`#EFF6FF` (`> 6.3:1` AA PASS) |

### 3.2. Semantic Status Palette (Dùng chung cả 4 cổng — CHỈ cho trạng thái thật)
| Trạng thái | Text/Icon Token | Mã màu | Tương phản trên `#FFFFFF` | Soft BG Token | Border Token | Bắt buộc đi kèm |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Success** | `--bo-success` | `#15803D` | **5.13:1 (AA)** | `#F0FDF4` | `#BBF7D0` | Icon `fa-circle-check` + chữ rõ nghĩa |
| **Warning** | `--bo-warning` | `#B45309` | **5.02:1 (AA)** | `#FFFBEB` | `#FDE68A` | Icon `fa-triangle-exclamation` + chữ rõ nghĩa |
| **Danger** | `--bo-danger` | `#B91C1C` | **6.47:1 (AA)** | `#FEF2F2` | `#FECACA` | Icon `fa-circle-exclamation` + chữ rõ nghĩa |
| **Info** | `--bo-info` | `#0064D2` | **5.64:1 (AA)** | `#EFF6FF` | `#BFDBFE` | Icon `fa-circle-info` + chữ rõ nghĩa |

> **Quy tắc bất biến:** Trạng thái **KHÔNG BAO GIỜ** chỉ truyền đạt bằng màu sắc; mọi badge, alert và dòng lỗi form đều phải có đồng thời **icon + nhãn chữ tiếng Việt rõ ràng**.

### 3.3. 3 Admin Portals Palette (Hotel Admin · Operator · Admin Tổng)
| Vai trò | Token CSS | Mã màu | Quy tắc áp dụng |
| :--- | :--- | :--- | :--- |
| **Admin Canvas** | `--bo-admin-bg` | `#F4F6F9` | Nền vùng nội dung chính dịu mắt khi làm việc dài giờ |
| **Admin Card Surface** | `--bo-admin-surface` | `#FFFFFF` | 100% KPI cards, bảng, hộp bộ lọc đều nền trắng + `1px solid #E2E8F0` |
| **Sidebar Base** | `--bo-admin-sidebar-bg` | `#0F172A` | Thanh điều hướng trái phẳng, lịch lãm (bỏ gradient xanh gắt cũ) |
| **Sidebar Active Surface** | `--bo-admin-sidebar-active` | `#1E293B` | Nền mục đang chọn kèm thanh chỉ báo trái `3px solid #38BDF8` |
| **Sidebar Text / Muted** | `--bo-admin-sidebar-text` / `-muted` | `#E2E8F0` / `#94A3B8` | Icon đơn sắc thống nhất (không icon đa màu cầu vồng) |
| **Single Primary Action** | `--bo-primary` | `#0064D2` | Nút hành động chính duy nhất trên mỗi màn hình/thanh công cụ |
| **Chart.js Calm Palette** | `--bo-chart-1..4` | `#0064D2`, `#64748B`, `#0D9488`, `#D97706` | Tối đa 4 màu dịu đồng nhất cho mọi biểu đồ doanh thu/booking (cấm biểu đồ 3D/cầu vồng) |

> **CẤM TUYỆT ĐỐI trong 3 cổng Admin:**
> - CẤM thẻ KPI full-bleed gradient (`.ha-grad--blue`, `.ha-grad--amber`, `.ha-grad--orange`, `.ha-grad--cyan`, `.ha-grad--emerald`, `.ha-grad--teal`, `.ha-grad--coral`, `.ha-grad--violet`).
> - CẤM viền trên cầu vồng nhiều màu trên 1 dải KPI (`.ha-kpi-accent--cyan/orange/green/indigo/purple`).
> - CẤM ô nút tác vụ nhanh nền màu đặc rực rỡ (đen/cyan/cam/tím/xanh lá) và các hình tròn trang trí `::after`.
> - Màu mạnh (`#B91C1C` / `#B45309`) **CHỈ** dành cho cảnh báo khẩn cấp thật (VD: đơn quá hạn cần xử lý ngay, lỗi đồng bộ thanh toán).

---

## 4. Token CSS Chuẩn (`booking_khach_san/assets/css/design-system.css`)

Wave 2 (`bc175-w2-design-css`) đặt nguyên khối `:root` chuẩn dưới đây ở đầu `design-system.css` và ánh xạ các biến cũ (`--primary`, `--adm-primary`, `--v2-*`) trỏ trực tiếp về `--bo-*`:

```css
:root {
    /* ── Brand & Action Colors ── */
    --bo-primary: #0064D2;
    --bo-primary-hover: #0052AD;
    --bo-primary-soft: #EFF6FF;
    --bo-primary-border: #BFDBFE;

    --bo-cta: #C2410C;
    --bo-cta-hover: #9A3412;
    --bo-cta-soft: #FFF7ED;
    --bo-cta-text: #C2410C;

    /* ── Neutral Surfaces & Borders (Customer) ── */
    --bo-bg: #F8FAFC;
    --bo-surface: #FFFFFF;
    --bo-surface-subtle: #F1F5F9;
    --bo-border: #E2E8F0;
    --bo-border-strong: #CBD5E1;

    /* ── Typography Colors (All >= WCAG 2.2 AA 4.5:1 on #FFFFFF and light tints) ── */
    --bo-text: #0F172A;
    --bo-text-secondary: #475569;
    --bo-text-muted: #475569;
    --bo-text-inverse: #FFFFFF;

    /* ── Semantic Status (ALWAYS pair with icon + text) ── */
    --bo-success: #15803D;
    --bo-success-bg: #F0FDF4;
    --bo-success-border: #BBF7D0;

    --bo-warning: #B45309;
    --bo-warning-bg: #FFFBEB;
    --bo-warning-border: #FDE68A;

    --bo-danger: #B91C1C;
    --bo-danger-bg: #FEF2F2;
    --bo-danger-border: #FECACA;

    --bo-info: #0064D2;
    --bo-info-bg: #EFF6FF;
    --bo-info-border: #BFDBFE;

    /* ── 3 Admin Portals Tokens ── */
    --bo-admin-bg: #F4F6F9;
    --bo-admin-surface: #FFFFFF;
    --bo-admin-sidebar-bg: #0F172A;
    --bo-admin-sidebar-active: #1E293B;
    --bo-admin-sidebar-hover: rgba(255, 255, 255, 0.06);
    --bo-admin-sidebar-border: rgba(255, 255, 255, 0.08);
    --bo-admin-sidebar-text: #E2E8F0;
    --bo-admin-sidebar-muted: #94A3B8;
    --bo-admin-sidebar-w: 252px;
    --bo-admin-topbar-h: 60px;

    /* ── Chart.js Calm Palette ── */
    --bo-chart-1: #0064D2;
    --bo-chart-2: #64748B;
    --bo-chart-3: #0D9488;
    --bo-chart-4: #D97706;

    /* ── Typography Scale & Stacks ── */
    --bo-font-sans: 'Inter', 'Plus Jakarta Sans', 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, sans-serif;
    --bo-font-mono: ui-monospace, 'Cascadia Code', 'Segoe UI Mono', Menlo, Consolas, monospace;
    --bo-text-xs: 0.75rem;     /* 12px */
    --bo-text-sm: 0.875rem;    /* 14px */
    --bo-text-base: 1rem;      /* 16px */
    --bo-text-lg: 1.125rem;    /* 18px */
    --bo-text-xl: 1.25rem;     /* 20px */
    --bo-text-2xl: 1.5rem;     /* 24px */
    --bo-text-3xl: 1.875rem;   /* 30px */

    /* ── Spacing Scale (4px base grid) ── */
    --bo-space-1: 4px;
    --bo-space-2: 8px;
    --bo-space-3: 12px;
    --bo-space-4: 16px;
    --bo-space-5: 20px;
    --bo-space-6: 24px;
    --bo-space-8: 32px;

    /* ── Border Radii (3 clean steps + pill) ── */
    --bo-radius-sm: 6px;       /* Inputs, badges, inline controls */
    --bo-radius-md: 8px;       /* Buttons, sub-cards, nav items */
    --bo-radius-lg: 12px;      /* Cards, panels, modals, drawers */
    --bo-radius-pill: 9999px;  /* Filter chips, status pills */

    /* ── 2-Step Elevation System ONLY ── */
    --bo-shadow-1: 0 1px 3px rgba(15, 23, 42, 0.06), 0 1px 2px rgba(15, 23, 42, 0.04);
    --bo-shadow-2: 0 10px 25px -5px rgba(15, 23, 42, 0.10), 0 4px 10px -4px rgba(15, 23, 42, 0.06);

    /* ── Focus Ring & Transitions ── */
    --bo-focus-ring: 2px solid #0064D2;
    --bo-focus-offset: 2px;
    --bo-transition: 160ms ease;

    /* ── Layout Containers ── */
    --bo-container: 1240px;

    /* ── Backward-Compatible Aliases (for style.css / admin.css / admin-v2.css) ── */
    --bo-primary-dark: var(--bo-primary-hover);
    --bo-accent: var(--bo-cta);
    --bo-accent-dark: var(--bo-cta-hover);
    --bo-navy: #0F172A;
    --bo-navy-deep: #0B1220;
    --bo-text-2: var(--bo-text-secondary);
    --bo-muted: var(--bo-text-muted);
    --bo-shadow-sm: var(--bo-shadow-1);
    --bo-shadow-md: var(--bo-shadow-2);
    --bo-shadow-lg: var(--bo-shadow-2);
}
```

### Ánh xạ kế thừa tại `style.css` & `admin-v2.css`
- Trong `style.css`: `--primary: var(--bo-primary); --primary-dark: var(--bo-primary-hover); --primary-light: var(--bo-primary-soft); --accent: var(--bo-cta); --accent-dark: var(--bo-cta-hover); --text: var(--bo-text); --text-muted: var(--bo-text-muted); --border: var(--bo-border); --bg: var(--bo-bg);`
- Trong `admin-v2.css`: `--v2-canvas: var(--bo-admin-bg); --v2-surface: var(--bo-admin-surface); --v2-border: var(--bo-border); --v2-text: var(--bo-text); --v2-text-2: var(--bo-text-secondary); --v2-muted: var(--bo-text-muted); --v2-blue: var(--bo-primary); --v2-sky: var(--bo-primary); --v2-radius: var(--bo-radius-lg); --v2-radius-sm: var(--bo-radius-md); --v2-shadow: var(--bo-shadow-1); --v2-shadow-md: var(--bo-shadow-2);`

---

## 5. Typography, Spacing & Nhịp Đọc Tiếng Việt

- **Font stack:** `--bo-font-sans` ưu tiên `Inter` (đã có bản local trong `assets/vendor/fonts/inter/inter.css`), dự phòng `'Plus Jakarta Sans'`, `'Segoe UI'`. Kiểm chuẩn hiển thị sắc nét đầy đủ dấu tiếng Việt (`Ă, Â, Đ, Ê, Ô, Ơ, Ư`, dấu hỏi/ngã/nặng ở cỡ `12px–30px`).
- **Thang chữ chuẩn:**

| Token | Cỡ chữ | Line-height | Weight | Ứng dụng |
| :--- | :--- | :--- | :--- | :--- |
| `--bo-text-3xl` | `30px` | `1.2` | `800` | Hero H1 trang chủ, số liệu KPI nổi bật (tối đa 1 số chính) |
| `--bo-text-2xl` | `24px` | `1.25` | `800` | Page H1 (Customer & Admin), giá tiền chính trang chi tiết |
| `--bo-text-xl` | `20px` | `1.3` | `700` | Tiêu đề mục (Section H2), giá phòng trên card tìm kiếm |
| `--bo-text-lg` | `18px` | `1.35` | `700` | Tên khách sạn trên card, tiêu đề modal/drawer |
| `--bo-text-base` | `16px` | `1.5` | `400/600` | Văn bản nội dung chính, ô nhập liệu mobile (tránh zoom iOS) |
| `--bo-text-sm` | `14px` | `1.5` | `400/600` | Nội dung bảng Admin, nút bấm, địa chỉ, mô tả thẻ |
| `--bo-text-xs` | `12px` | `1.4` | `500/600` | Nhãn trên input, badge/chip, chú thích, breadcrumb |

- **Quy tắc số liệu tài chính & mã đơn:** Mọi giá VNĐ (`429.030 đ`), cột số lượng và mã đặt phòng (`#BK20261206B2EA2A`) bắt buộc áp dụng `font-variant-numeric: tabular-nums; white-space: nowrap;`.
- **Cấm cắt chuỗi giữa từ bằng `substr()` PHP:** Khi cần giới hạn dòng, dùng CSS `display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;` thay vì cắt thô giữa từ như `chưa xác thực b`.

---

## 6. Chuẩn Component Contracts (Implementation-Ready)

### 6.1. Khung Ảnh Cố Định Tỷ Lệ 4:3 (Khắc phục triệt để OWNER-03 & OWNER-09)
Mọi thẻ khách sạn ngang (`tim-kiem.php`, `khach-san.php`), thẻ nổi bật (`index.php`), thẻ phòng (`chi-tiet-khach-san.php`, `goi-y-khach-san.php`), thumbnail đơn đặt phòng (`dat-phong-cua-toi.php`) và ảnh hồ sơ Admin (`admin/khach-san/`) **BẮT BUỘC** dùng khung khóa tỷ lệ cứng để ảnh dọc (`1200×1600`, `768×1200`) hoặc ảnh siêu rộng (`1200×320`) **KHÔNG BAO GIỜ** kéo cao CSS Grid row hoặc bóp méo hình:

```css
/* Khung ảnh chuẩn 4:3 (dùng cho vertical card, room card, mobile card, admin profile) */
.bo-media-4x3 {
    position: relative;
    width: 100%;
    aspect-ratio: 4 / 3;
    overflow: hidden;
    background: var(--bo-surface-subtle);
    border-radius: var(--bo-radius-md);
}
.bo-media-4x3 > img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    display: block;
}

/* Horizontal Hotel Card (Desktop 3 cột: 268px | 1fr | 220px) — khóa chiều cao ảnh cứng */
.tvl-hcard__media {
    position: relative;
    width: 268px;
    height: 201px;          /* Chính xác 4:3 cho rộng 268px; không dùng height:100% thả nổi */
    min-height: 201px;
    max-height: 201px;
    align-self: stretch;
    overflow: hidden;
    background: var(--bo-surface-subtle);
}
.tvl-hcard__media > img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    display: block;
}
@media (max-width: 768px) {
    .tvl-hcard__media {
        width: 100%;
        height: auto;
        min-height: 0;
        max-height: none;
        aspect-ratio: 4 / 3;
    }
}
```
- **Empty/Missing Image Fallback (`.bo-media-fallback`):** Khi khách sạn/phòng chưa có ảnh hợp lệ, hiển thị khung 4:3 nền `#F1F5F9` viền `1px solid #E2E8F0` với icon `fa-building` màu `#94A3B8` và chữ gọn `"Đang cập nhật hình ảnh"` — tuyệt đối không để khoảng trắng lơ lửng.

### 6.2. Quy tắc Badge & Chip (Tối đa 2 Badge/Card — Khắc phục OWNER-01 & OWNER-07)
- **Giới hạn cứng trên thẻ khách sạn (Customer):** Tối đa **2 badge** cho toàn bộ 1 card (1 nhãn Loại hình gọn ở góc trên trái ảnh — VD `Khách sạn` / `Resort` / `Biệt thự`, và tối đa 1 chip thông tin hữu ích ở phần thân như `Miễn phí hủy` hoặc `Đặt ngay`).
- **CẤM dán trên ảnh card Customer:** `Ảnh minh họa nội bộ`, `Xác minh đặt ngay`, `Tư vấn đặt phòng`, `[Demo]`.
- **Chỉ 1 vị trí hiển thị giá duy nhất** (cột phải thẻ); không lặp lại dòng `"Giá thực tế ... đ/đêm · Đáp ứng sức chứa..."` ở cột giữa.

### 6.3. Thanh Bộ Lọc Không Cuộn Lồng & Thanh Kết Quả 2 Tầng (Khắc phục OWNER-04, OWNER-05, OWNER-06)
- **Filter Sidebar (`.filter-sidebar`):**
  - Bỏ `max-height: calc(100vh - 128px); overflow-y: auto;` trên `.filter-sidebar` để thanh lọc cuộn tự nhiên cùng trang (0 thanh cuộn lồng nhau!).
  - Với danh sách dài (44 Tỉnh/Thành phố), hiển thị 8 tỉnh phổ biến đầu tiên + nút `"Xem thêm tỉnh/thành"` (hoặc ô lọc nhanh tên tỉnh) thay vì `.filter-scroll { max-height: 205px; overflow-y: auto; }`.
- **Results Topbar 2 tầng (`.results-topbar`):**
  - **Tầng 1 (Full-width `100%`):** `<h2>` tiêu đề kết quả (VD: `Khách sạn tại Đà Lạt` — 1 dòng rộng thoáng, không bị bóp 160px) + dòng phụ ngắn gọn (`Tìm thấy 4 chỗ nghỉ · 20/12 – 22/12 · 2 người lớn`).
  - **Tầng 2 (Toolbar):** **ĐÚNG 1 bộ điều khiển sắp xếp duy nhất** (1 nhóm tab sắp xếp hoặc 1 `<select>` có `<label for="sortSelect">Sắp xếp:</label>`) + nút `Xem bản đồ`. Xóa hoàn toàn radio sắp xếp thừa trong sidebar và xóa dropdown trùng với sort pills.

### 6.4. Buttons (Phân cấp Rõ Ràng — Tối đa 1 Primary/Toolbar)
```css
.bo-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: var(--bo-space-2);
    min-height: 40px;
    padding: 0 var(--bo-space-4);
    border-radius: var(--bo-radius-md);
    font-size: var(--bo-text-sm);
    font-weight: 600;
    line-height: 1;
    border: 1px solid transparent;
    cursor: pointer;
    text-decoration: none;
    white-space: nowrap;
    transition: background var(--bo-transition), border-color var(--bo-transition), color var(--bo-transition);
}
.bo-btn--sm { min-height: 34px; padding: 0 var(--bo-space-3); font-size: 13px; }
.bo-btn--lg { min-height: 44px; padding: 0 var(--bo-space-6); font-size: 15px; font-weight: 700; }

.bo-btn--primary   { background: var(--bo-primary); color: #FFFFFF; }
.bo-btn--primary:hover { background: var(--bo-primary-hover); }

.bo-btn--cta       { background: var(--bo-cta); color: #FFFFFF; font-weight: 700; }
.bo-btn--cta:hover { background: var(--bo-cta-hover); }

.bo-btn--secondary { background: #FFFFFF; color: var(--bo-text); border-color: var(--bo-border-strong); }
.bo-btn--secondary:hover { background: var(--bo-surface-subtle); border-color: var(--bo-primary); color: var(--bo-primary); }

.bo-btn--ghost     { background: transparent; color: var(--bo-text-secondary); }
.bo-btn--ghost:hover { background: var(--bo-surface-subtle); color: var(--bo-text); }

.bo-btn--danger    { background: var(--bo-danger-bg); color: var(--bo-danger); border-color: var(--bo-danger-border); }
.bo-btn--danger:hover { background: var(--bo-danger); color: #FFFFFF; }
```
- **Mobile touch target:** Các nút hành động chính trên `<= 768px` đạt `min-height: 44px`.

### 6.5. Form Controls (Inputs, Selects, Checkboxes, Radios, File Input)
- **Bắt buộc `<label for="...">` nằm phía trên mọi trường nhập liệu** (không bao giờ dùng `placeholder` thay cho `<label>`). Trường bắt buộc gắn dấu `*` kèm `aria-required="true"`.
- Chiều cao chuẩn `40px` (`--bo-radius-sm: 6px`), viền `1px solid var(--bo-border-strong)`, nền `#FFFFFF`, chữ `#0F172A`.
- Trạng thái lỗi: viền `var(--bo-danger)`, dòng thông báo lỗi `12px` màu `var(--bo-danger)` kèm icon `fa-circle-exclamation` gắn qua `aria-describedby`.
- Upload file tiếng Việt: ẩn `<input type="file">` bằng `.sr-only` gắn với `<label class="bo-btn bo-btn--secondary">` ghi rõ `"Chọn ảnh đại diện"` (không để lộ `"Choose File / No file chosen"` tiếng Anh).

### 6.6. Admin Neutral KPI Card Contract (Khắc phục OWNER-08)
```css
.bo-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: var(--bo-space-4);
}
.bo-kpi-card {
    background: var(--bo-admin-surface);
    border: 1px solid var(--bo-border);
    border-radius: var(--bo-radius-lg);
    padding: var(--bo-space-4) var(--bo-space-5);
    box-shadow: var(--bo-shadow-1);
    display: flex;
    flex-direction: column;
    gap: var(--bo-space-2);
}
.bo-kpi-card--alert {
    border-left: 3px solid var(--bo-danger); /* CHỈ dùng khi có cảnh báo khẩn cấp > 0 */
}
.bo-kpi-card__label {
    font-size: var(--bo-text-xs);
    font-weight: 600;
    color: var(--bo-text-muted);
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.bo-kpi-card__value {
    font-size: var(--bo-text-2xl);
    font-weight: 800;
    color: var(--bo-text);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
}
.bo-kpi-card__meta {
    font-size: var(--bo-text-xs);
    color: var(--bo-text-secondary);
}
```
- **Giới hạn mật độ Dashboard:** Tối đa **4–6 thẻ KPI** trong 1 dải trên mỗi màn hình Admin (không chồng 2–4 hàng KPI hoặc 21 thẻ trên cùng 1 trang như trước BC175).

### 6.7. Data Tables (Admin & Customer Account)
- Bọc mọi `<table>` trong `.bo-table-wrap { width: 100%; overflow-x: auto; border: 1px solid var(--bo-border); border-radius: var(--bo-radius-lg); background: #FFFFFF; }`.
- `thead th`: nền `#F8FAFC`, chữ `12px` đậm `#475569`, `text-transform: uppercase; letter-spacing: 0.04em; padding: 12px 14px; border-bottom: 1px solid var(--bo-border);`.
- `tbody td`: `padding: 12px 14px; font-size: 14px; color: var(--bo-text); border-bottom: 1px solid #F1F5F9; vertical-align: middle;`.
- **Cột tiền VNĐ (`.bo-col-money`):** `text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; font-weight: 700;`.
- **Cột mã đặt phòng / mã giao dịch (`.bo-col-code`):** `font-family: var(--bo-font-mono); white-space: nowrap; font-size: 13px;`.
- **Cột Thao tác (`.bo-col-actions`):** Tối đa 1 nút chính gọn + 1 nút phụ hoặc menu dropdown rõ nhãn (cấm hàng 4–5 nút nhiều màu và cấm nút chỉ có icon không có chữ/aria-label).

### 6.8. Modals, Drawers, Pagination & 4 Trạng Thái Giao Diện
- **Modals & Slide-over Drawers:** `role="dialog" aria-modal="true"`, bo góc `--bo-radius-lg`, bóng `--bo-shadow-2`, đóng bằng phím `Escape` và click backdrop, giữ nút đóng `40×40px` có `aria-label="Đóng"`.
- **Pagination:** Hàng nút `36×36px` (`--bo-radius-md`), trang hiện tại nền `--bo-primary` chữ trắng (`aria-current="page"`), giữ nguyên 100% tham số lọc/sắp xếp trong URL.
- **Empty State (`.bo-empty-state`):** Card trắng viền `1px solid var(--bo-border)`, căn giữa, icon đơn sắc `32px` (`#94A3B8`), tiêu đề ngắn, giải thích 1 câu và 1 nút CTA rõ hành động tiếp theo.
- **Loading State (`.bo-skeleton`):** Khối xám `#E2E8F0` chuyển nhịp nhẹ `#F1F5F9` (tắt hẳn khi `prefers-reduced-motion: reduce`), đồng nhất chiều cao thẻ để tránh layout shift (CLS).
- **Error / Alert State (`.bo-alert--*`):** Nền soft semantic + viền `1px` + thanh trái `3px`, bắt buộc icon + tiêu đề + hướng xử lý ngắn gọn.
- **Floating Chat Widget:** Cố định góc dưới cùng bên phải (`position: fixed; right: 20px; bottom: 20px; z-index: 950;`), chiều rộng gọn ở mobile (`width: 48px; height: 48px; border-radius: 9999px;`), thêm `padding-bottom: 72px` cuối nội dung nếu cần để **không bao giờ che giá tiền, nút In phiếu hay trạng thái tài khoản**.

---

## 7. Chuẩn Truy cập (WCAG 2.2 AA), Bố cục Heading & Giảm Chuyển động

```css
/* BẮT BUỘC trên toàn hệ thống — KHÔNG BAO GIỜ đặt outline: none trên :focus-visible */
:where(a, button, input, select, textarea, summary, [tabindex]):focus-visible {
    outline: var(--bo-focus-ring);
    outline-offset: var(--bo-focus-offset);
}

/* Hỗ trợ người dùng nhạy cảm với chuyển động */
@media (prefers-reduced-motion: reduce) {
    *, *::before, *::after {
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
        scroll-behavior: auto !important;
    }
}
```

- **Thứ tự Heading chuẩn:** Mỗi trang có **đúng 1 thẻ `<h1>`** xuất hiện trước mọi `<h2>`. Trên 3 cổng Admin, tiêu đề trang ở topbar đổi từ `<h2>` thành `<span class="adm-topbar-title">` để `<h1>` ở tiêu đề chính luôn là heading đầu tiên.
- **Responsive Breakpoints chuẩn (`0px` horizontal overflow):**
  - Desktop chuẩn: `>= 1280px` (kiểm chuẩn tại `1440×900`)
  - Tablet: `768px – 1024px` (kiểm chuẩn tại `768×1024`, sidebar Admin thu thành drawer)
  - Mobile: `<= 480px` (kiểm chuẩn tại `390×844`, hotel card xếp dọc khung ảnh 4:3 phía trên, filter sidebar mở dạng slide-over drawer)

---

## 8. Quy chuẩn Ngôn ngữ 4 Nhóm Đối tượng (Copy Governance)

| Nhóm | Phạm vi áp dụng | Được phép hiển thị | Cấm hiển thị |
| :--- | :--- | :--- | :--- |
| **(A) Khách hàng (Customer)** | Toàn bộ trang public & tài khoản khách | Tiếng Việt OTA tự nhiên, thân thiện: `"Khách sạn"`, `"Còn 8 phòng"`, `"Miễn phí hủy"`, `"Lịch sử điểm thưởng"`, `"Liên hệ nhận báo giá"`, lý do gợi ý theo dữ liệu thật | `Ảnh minh họa nội bộ`, `đồ án`, `Demo`, `DEMO10`, `Xác minh đặt ngay`, `Giá phòng xác minh`, `Giá thực tế` lặp, `Có thông tin phòng (chỉ KS có loại phòng hợp lệ)`, `Sổ cái`, `Flask`, `Cosine`, `Haversine`, `MySQL`, `SQL`, `GIA_PHONG`, `CHUA_DU_DU_LIEU`, `is_ml_prediction`, `Hybrid Score`, `Xác thực IPN`, `VNPAY SANDBOX 2.1.0`, `nhóm sinh viên PTPMMNM` |
| **(B) Nhân sự vận hành (Hotel Admin & Operator)** | `admin/index.php`, `dat-phong/`, `phong/`, `ho-tro-don/`, `tin-nhan/`, `hoan-tien/`, `bao-cao.php` | Thuật ngữ nghiệp vụ khách sạn/OTA rõ ràng: `"Hàng đợi đổi ngày"`, `"Lịch tồn phòng"`, `"Dữ liệu kiểm thử / Sandbox"`, `"Hồ sơ thương mại"` | Tên bảng SQL (`YEU_CAU_DOI_NGAY`, `PHONG_TON`, `TINNHAN_KHACHSAN`, `LIEN_HE_HOTRO`, `DATPHONG_DICHVU`), tên hàm PHP, tên Windows Task Scheduler (`BookingOne_ReleaseExpiredHolds`) |
| **(C) Quản trị kỹ thuật (Admin Tổng — Hệ thống)** | Riêng `admin/he-thong/index.php` (và tab kỹ thuật của `admin/kiem-duyet-anh/`) | Được phép hiển thị trung thực toàn bộ chỉ số hệ thống: `Flask (:5000)`, `CHUA_DU_DU_LIEU`, `SHA-256`, `key_id`, `AES-256-GCM`, 4 schedulers, Email Queue, HTTP 422 policy | Không rò rỉ khóa bí mật, mật khẩu, token thật hoặc PII nhạy cảm; không cắt chuỗi giữa từ |
| **(D) Kiểm toán & Pháp lý** | DB (`QUAN_TRI_BAN_QUYEN_ANH`, `SECURITY_AUDIT_LOG`, `EMAIL_LOG`) & tài liệu nội bộ | Giữ nguyên 100% metadata pháp lý, trạng thái bản quyền (`0 commercial_verified`), không giả mạo doanh thu thương mại | Tuyệt đối không sửa đổi giảm nhẹ rào chắn HTTP 422 hay mở lộ 46 khách sạn mẫu ẩn |

---

## 9. Checklist Nghiệm thu Design System cho Wave 2 & Wave 3

- [ ] `booking_khach_san/assets/css/design-system.css` khai báo đầy đủ khối `:root` `--bo-*` và được dùng chung cho cả Customer & 3 cổng Admin (0 framework CSS xung đột).
- [ ] Màu chính `#0064D2` (5.64:1 AA), chữ `#0F172A`/`#475569`/`#64748B` (>= 4.5:1 AA), vòng `:focus-visible` `2px solid #0064D2` hoạt động trên toàn site, có `prefers-reduced-motion`.
- [ ] Khung ảnh 4:3 cố định hoạt động trên mọi thẻ khách sạn/phòng (Biệt thự Hằng Nga, Emeralda Resort Ninh Bình, `goi-y-khach-san.php` đều `ratioDiff <= 1.4`).
- [ ] 0 nested scrollbars ở filter sidebar, 0 trùng lặp sort controls, tiêu đề kết quả full-width thoáng, tối đa 2 badge/card.
- [ ] 0 thẻ KPI gradient cầu vồng ở 3 cổng Admin; biểu đồ Chart.js Admin Tổng & Hotel Admin hiển thị đầy đủ dữ liệu với bảng màu dịu và trục VNĐ nguyên.
- [ ] 0px horizontal overflow tại `1440×900`, `768×1024`, `390×844` và 0 chuỗi kỹ thuật/đồ án rò rỉ sang Customer UI.
