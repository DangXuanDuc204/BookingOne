# TỪ ĐIỂN DỮ LIỆU CHÍNH THỨC — BOOKINGONE (`ql_datphongkhachsan`)

> **Gói hồ sơ luận văn (BC168 — `03_database_design`)** | Nguồn trích xuất trực tiếp từ `information_schema` của CSDL vận hành chính thức `ql_datphongkhachsan` (MariaDB `10.4.32-MariaDB`, Git `main@02384bf`, thời điểm snapshot: `2026-12-05 21:16:04 +07:00`).
> **Cam kết an toàn & trung thực:** 0 thao tác ghi CSDL, 0 bảng/cột/khóa ngoại bịa đặt, 0 dữ liệu PII thô / mật khẩu / bí mật.

## 1. Tổng quan Kiến trúc & Đối soát Phạm vi Schema (BC166 vs BC167/BC168)

| Chỉ số kỹ thuật | Giá trị thực tế (`ql_datphongkhachsan`) | Ghi chú đối soát |
| :--- | :---: | :--- |
| Hệ quản trị CSDL | `MariaDB 10.4.32` | Engine `InnoDB`, Collation `utf8mb4_unicode_ci` |
| Tổng số đối tượng CSDL | **63** | `60 BASE TABLEs` + `3 VIEWs` |
| Phân loại 60 bảng vật lý | **39 Core** + **21 Audit/Ops** | Khớp 100% với `docs/release_manifest_bc167.json` |
| Tổng số cột (Columns) | **735** | `709` cột của 60 bảng cơ sở + `26` cột của 3 Views |
| Khóa ngoại vật lý (Physical FKs) | **74** | Ràng buộc toàn vẹn tham chiếu cưỡng chế bởi InnoDB |
| Liên kết nghiệp vụ logic (App-level) | **36** | Quan hệ logic kiểm soát ở tầng ứng dụng PHP (không tạo FK vật lý) |
| Tổng số chỉ mục (Indexes) | **204** | Bao gồm `PRIMARY`, `UNIQUE` và `BTREE` indexes |
| Tổng số bản ghi sống (Live Rows) | **40,074** | Đọc trực tiếp tại thời điểm `2026-12-05 21:16:04 +07:00` |

### Giải thích đối soát BC166 (35 bảng) vs BC167/BC168 (60 bảng + 3 views)

- Trong đợt kiểm toán **BC166 (`BC166-20`)**, Agent kiểm toán độc lập đã lấy dấu vân tay (SHA-256 fingerprint) trên **tập con 35 bảng nghiệp vụ lõi** phục vụ đối chiếu tính bất biến dữ liệu lõi.
- Trong hồ sơ chốt phiên bản bảo vệ **BC167** và bộ thiết kế CSDL hoàn chỉnh **BC168**, toàn bộ lược đồ vật lý trong `information_schema` của `ql_datphongkhachsan` được kiểm kê đầy đủ gồm chính xác **60 `BASE TABLE`** và **3 `VIEW`**:
  - **39 bảng Core Business / Domain:** lưu trữ toàn bộ thực thể nghiệp vụ (người dùng, địa giới, khách sạn, loại phòng, giá, tồn phòng, đặt phòng, thanh toán, hủy/hoàn tiền, đánh giá, dịch vụ, tư vấn, đối tác, hợp đồng, hoa hồng & quyết toán).
  - **21 bảng Audit / History / Security / Operational Support:** lưu trữ toàn bộ nhật ký kiểm toán (`lich_su_*`), nhật ký email (`email_log`), phân công quản trị (`phancong_admin_khachsan`), bảo mật đặt lại mật khẩu (`password_reset_*`), lịch sử xem (`khachsan_da_xem`) và ứng viên khách sạn (`ung_vien_khach_san`).
  - **3 Physical SQL Views:** `view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat`.

## 2. Mục lục 7 Domain & 60 Bảng Vật lý

| Domain | Sơ đồ ERD | Số bảng | Core | Audit/Ops | Tổng bản ghi sống |
| :--- | :--- | :---: | :---: | :---: | :---: |
| **D1** — 1. Users, Auth & RBAC | [`erd_01_users_auth_rbac`](./images/erd_01_users_auth_rbac.png) | 5 | 1 | 4 | 21 |
| **D2** — 2. Hotels, Rooms & Amenities | [`erd_02_hotels_rooms_amenities`](./images/erd_02_hotels_rooms_amenities.png) | 14 | 12 | 2 | 5,733 |
| **D3** — 3. Pricing, Inventory & Promos | [`erd_03_pricing_inventory_promos`](./images/erd_03_pricing_inventory_promos.png) | 6 | 4 | 2 | 31,464 |
| **D4** — 4. Bookings, Payments & Refunds | [`erd_04_bookings_payments_refunds`](./images/erd_04_bookings_payments_refunds.png) | 8 | 8 | 0 | 534 |
| **D5** — 5. Services & Consultations | [`erd_05_services_consultations`](./images/erd_05_services_consultations.png) | 7 | 6 | 1 | 478 |
| **D6** — 6. Partners, Contracts & Commissions | [`erd_06_partners_contracts_commissions`](./images/erd_06_partners_contracts_commissions.png) | 12 | 8 | 4 | 134 |
| **D7** — 7. Audit, Scheduler & Support | [`erd_07_audit_scheduler_support`](./images/erd_07_audit_scheduler_support.png) | 8 | 0 | 8 | 1,710 |
| **VIEWS** — 3 Physical SQL Views | [`erd_08_views_dependency`](./images/erd_08_views_dependency.png) | 3 Views | — | — | Virtual |

## 3. Phân biệt 74 Khóa ngoại Vật lý (Physical FKs) vs Quan hệ Logic (Application-Level)

Trong hệ thống BookingOne, toàn vẹn tham chiếu được thiết kế kết hợp hai lớp:
1. **74 Khóa ngoại vật lý (`FOREIGN KEY` InnoDB):** Cưỡng chế trực tiếp ở tầng DBMS (`ON DELETE CASCADE / RESTRICT / SET NULL`), bảo vệ chặt chẽ chuỗi giao dịch lõi (`khachsan -> loai_phong -> gia_phong / phong_ton`, `datphong -> datphong_phong / thanhtoan / huy_datphong / danhgia`, `ky_quyet_toan_hoa_hong -> chi_tiet_quyet_toan_hoa_hong`).
2. **14 Quan hệ nghiệp vụ logic (Application-Level):** Chủ yếu nằm ở các bảng nhật ký kiểm toán (`lich_su_*`), bảng đối tác/hợp đồng (`doitac`, `hop_dong_doi_tac`, `tai_lieu_doitac`), bảng hoàn tiền (`hoantien`) và bảng `email_log` nhằm cho phép lưu giữ dấu vết kiểm toán độc lập (immutable audit trail) ngay cả khi bản ghi nghiệp vụ thay đổi hoặc được lưu trữ lịch sử.

<details>
<summary>Xem danh sách đầy đủ 74 Khóa ngoại vật lý (Physical Foreign Keys)</summary>

| # | Tên ràng buộc (`CONSTRAINT_NAME`) | Bảng con.Cột | Tham chiếu (`Bảng cha.Cột`) | `ON DELETE` | `ON UPDATE` |
| :-: | :--- | :--- | :--- | :---: | :---: |
| 1 | `fk_anhks_khachsan` | `anh_khachsan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 2 | `fk_anhlp_loaiphong` | `anh_loai_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 3 | `fk_chhh_ks` | `cau_hinh_hoa_hong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 4 | `fk_chhh_user` | `cau_hinh_hoa_hong.Ma_Nguoi_Tao` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 5 | `fk_chinhsach_khachsan` | `chinhsach_khachsan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 6 | `fk_ctqt_dp` | `chi_tiet_quyet_toan_hoa_hong.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 7 | `fk_ctqt_ky` | `chi_tiet_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | `ky_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | `CASCADE` | `RESTRICT` |
| 8 | `fk_danhgia_datphong` | `danhgia.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `SET NULL` | `RESTRICT` |
| 9 | `fk_danhgia_khachsan` | `danhgia.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 10 | `fk_danhgia_nguoidung` | `danhgia.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `SET NULL` | `RESTRICT` |
| 11 | `fk_datphong_khachsan` | `datphong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `RESTRICT` | `RESTRICT` |
| 12 | `fk_datphong_nguoidung` | `datphong.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `SET NULL` | `RESTRICT` |
| 13 | `fk_dp_magiamgia` | `datphong.Ma_Giam_Gia` | `ma_giam_gia.Ma_Giam_Gia` | `SET NULL` | `RESTRICT` |
| 14 | `fk_dpdv_datphong` | `datphong_dichvu.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 15 | `fk_dpdv_dichvu` | `datphong_dichvu.Ma_Dich_Vu` | `dichvu.Ma_Dich_Vu` | `RESTRICT` | `RESTRICT` |
| 16 | `fk_dpgp_dpp` | `datphong_gia_phong.Ma_Dat_Phong_Phong` | `datphong_phong.Ma_Dat_Phong_Phong` | `CASCADE` | `RESTRICT` |
| 17 | `fk_dpp_datphong` | `datphong_phong.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 18 | `fk_dpp_loaiphong` | `datphong_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `RESTRICT` | `RESTRICT` |
| 19 | `fk_dichvu_tiennghi` | `dichvu.Ma_Tien_Nghi_Lien_Ket` | `tiennghi.Ma_Tien_Nghi` | `SET NULL` | `RESTRICT` |
| 20 | `fk_doitac_nguoidung` | `doitac.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 21 | `fk_email_log_datphong` | `email_log.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 22 | `fk_giaphong_loaiphong` | `gia_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 23 | `fk_ht_dp` | `hoantien.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 24 | `fk_ht_proc_user` | `hoantien.Ma_Nguoi_Xu_Ly` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 25 | `fk_ht_req_user` | `hoantien.Ma_Nguoi_Yeu_Cau` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 26 | `fk_hhd_dp` | `hoa_hong_don.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 27 | `fk_hhd_ks` | `hoa_hong_don.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 28 | `fk_huy_datphong` | `huy_datphong.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 29 | `fk_huy_nguoidung` | `huy_datphong.Ma_Nguoi_Huy` | `nguoidung.Ma_Nguoi_Dung` | `SET NULL` | `RESTRICT` |
| 30 | `fk_khachsan_doitac` | `khachsan.Ma_Doi_Tac` | `doitac.Ma_Doi_Tac` | `SET NULL` | `RESTRICT` |
| 31 | `fk_khachsan_tinhthanh` | `khachsan.Ma_Tinh_Thanh` | `tinh_thanh.Ma_Tinh_Thanh` | `RESTRICT` | `RESTRICT` |
| 32 | `fk_da_xem_hotel` | `khachsan_da_xem.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 33 | `fk_da_xem_user` | `khachsan_da_xem.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 34 | `fk_ksdv_dichvu` | `khachsan_dichvu.Ma_Dich_Vu` | `dichvu.Ma_Dich_Vu` | `CASCADE` | `RESTRICT` |
| 35 | `fk_ksdv_khachsan` | `khachsan_dichvu.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 36 | `fk_kstn_khachsan` | `khachsan_tiennghi.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 37 | `fk_kstn_tiennghi` | `khachsan_tiennghi.Ma_Tien_Nghi` | `tiennghi.Ma_Tien_Nghi` | `CASCADE` | `RESTRICT` |
| 38 | `fk_khacho_datphong` | `khach_o.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 39 | `fk_kqthh_approver` | `ky_quyet_toan_hoa_hong.Ma_Nguoi_Xac_Nhan` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 40 | `fk_kqthh_creator` | `ky_quyet_toan_hoa_hong.Ma_Nguoi_Tao` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 41 | `fk_kqthh_ks` | `ky_quyet_toan_hoa_hong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 42 | `fk_lsgp_khuyenmai` | `lich_su_gia_phong.Ma_Khuyen_Mai` | `khuyenmai.Ma_Khuyen_Mai` | `SET NULL` | `RESTRICT` |
| 43 | `fk_lsgp_loaiphong` | `lich_su_gia_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 44 | `fk_lsgp_nguoidung` | `lich_su_gia_phong.Nguoi_Thuc_Hien` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 45 | `fk_lshh_ks` | `lich_su_hoa_hong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 46 | `fk_lshh_user` | `lich_su_hoa_hong.Ma_Nguoi_Thuc_Hien` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 47 | `fk_lshtd_dp` | `lich_su_ho_tro_don.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 48 | `fk_lshtd_user` | `lich_su_ho_tro_don.Ma_Nguoi_Thuc_Hien` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 49 | `fk_kdh_ks` | `lich_su_kiem_duyet_khachsan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 50 | `fk_kdh_user` | `lich_su_kiem_duyet_khachsan.Ma_Nguoi_Duyet` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 51 | `fk_lsqt_actor` | `lich_su_quan_tri_tai_khoan.Ma_Nguoi_Thuc_Hien` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 52 | `fk_lsqt_target` | `lich_su_quan_tri_tai_khoan.Ma_Nguoi_Dung_Bi_Tac_Dong` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 53 | `fk_lsqthh_ky` | `lich_su_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | `ky_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | `CASCADE` | `RESTRICT` |
| 54 | `fk_lsqthh_user` | `lich_su_quyet_toan_hoa_hong.Ma_Nguoi_Thuc_Hien` | `nguoidung.Ma_Nguoi_Dung` | `RESTRICT` | `RESTRICT` |
| 55 | `fk_lsyc_req` | `lich_su_yeu_cau_dat_phong.Ma_Yeu_Cau` | `yeu_cau_dat_phong.Ma_Yeu_Cau` | `CASCADE` | `RESTRICT` |
| 56 | `fk_loaiphong_khachsan` | `loai_phong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 57 | `fk_lpdv_dichvu` | `loai_phong_dichvu.Ma_Dich_Vu` | `dichvu.Ma_Dich_Vu` | `CASCADE` | `RESTRICT` |
| 58 | `fk_lpdv_loaiphong` | `loai_phong_dichvu.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 59 | `fk_lptn_loaiphong` | `loai_phong_tiennghi.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 60 | `fk_lptn_tiennghi` | `loai_phong_tiennghi.Ma_Tien_Nghi` | `tiennghi.Ma_Tien_Nghi` | `CASCADE` | `RESTRICT` |
| 61 | `fk_magiamgia_khuyenmai` | `ma_giam_gia.Ma_Khuyen_Mai` | `khuyenmai.Ma_Khuyen_Mai` | `SET NULL` | `RESTRICT` |
| 62 | `fk_mgg_khachsan` | `ma_giam_gia.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `SET NULL` | `RESTRICT` |
| 63 | `fk_password_reset_user` | `password_reset_tokens.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 64 | `fk_pc_khachsan` | `phancong_admin_khachsan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 65 | `fk_pc_nguoidung` | `phancong_admin_khachsan.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 66 | `fk_phongton_loaiphong` | `phong_ton.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 67 | `fk_thanhtoan_datphong` | `thanhtoan.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | `CASCADE` | `RESTRICT` |
| 68 | `fk_yt_khachsan` | `yeuthich_khachsan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 69 | `fk_yt_nguoidung` | `yeuthich_khachsan.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 70 | `fk_yc_hotel` | `yeu_cau_dat_phong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | `CASCADE` | `RESTRICT` |
| 71 | `fk_yc_room` | `yeu_cau_dat_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | `CASCADE` | `RESTRICT` |
| 72 | `fk_yc_user` | `yeu_cau_dat_phong.Ma_Nguoi_Dung` | `nguoidung.Ma_Nguoi_Dung` | `CASCADE` | `RESTRICT` |
| 73 | `fk_ycdv_req` | `yeu_cau_dat_phong_dichvu.Ma_Yeu_Cau` | `yeu_cau_dat_phong.Ma_Yeu_Cau` | `RESTRICT` | `RESTRICT` |
| 74 | `fk_ycdv_service` | `yeu_cau_dat_phong_dichvu.Ma_Dich_Vu` | `dichvu.Ma_Dich_Vu` | `RESTRICT` | `RESTRICT` |

</details>

<details>
<summary>Xem danh sách 14 Quan hệ nghiệp vụ logic (Application-Level Relations)</summary>

| # | Bảng nguồn.Cột | Tham chiếu logic (`Bảng đích.Cột`) | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :--- |
| 1 | `ung_vien_khach_san.Ma_Khach_San_Trung` | `khachsan.Ma_Khach_San` | Khách sạn trùng lặp phát hiện khi đối chiếu |
| 2 | `lich_su_ton_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | Loại phòng có biến động tồn |
| 3 | `tai_lieu_doitac.Ma_Doi_Tac` | `doitac.Ma_Doi_Tac` | Đối tác nộp tài liệu KYC |
| 4 | `lich_su_xac_minh_doitac.Ma_Doi_Tac` | `doitac.Ma_Doi_Tac` | Đối tác được thẩm định/xác minh |
| 5 | `yeu_cau_hop_tac.Ma_Doi_Tac_Tao` | `doitac.Ma_Doi_Tac` | Đối tác được tạo sau khi duyệt hợp tác |
| 6 | `yeu_cau_hop_tac.Ma_Khach_San_Tao` | `khachsan.Ma_Khach_San` | Khách sạn được khởi tạo từ hồ sơ hợp tác |
| 7 | `lich_su_yeu_cau_hop_tac.Ma_Yeu_Cau` | `yeu_cau_hop_tac.Ma_Yeu_Cau` | Hồ sơ yêu cầu hợp tác được xử lý |
| 8 | `hop_dong_doi_tac.Ma_Doi_Tac` | `doitac.Ma_Doi_Tac` | Đối tác ký kết hợp đồng |
| 9 | `hop_dong_doi_tac.Ma_Khach_San` | `khachsan.Ma_Khach_San` | Khách sạn thuộc phạm vi hợp đồng |
| 10 | `hop_dong_doi_tac.Ma_Yeu_Cau` | `yeu_cau_hop_tac.Ma_Yeu_Cau` | Yêu cầu hợp tác dẫn tới hợp đồng |
| 11 | `lich_su_giu_phong.Ma_Dat_Phong` | `datphong.Ma_Dat_Phong` | Đơn đặt phòng trong sự kiện giữ/nhả chỗ |
| 12 | `lich_su_giu_phong.Ma_Khach_San` | `khachsan.Ma_Khach_San` | Khách sạn liên quan sự kiện giữ phòng |
| 13 | `lich_su_kiem_duyet_loai_phong.Ma_Loai_Phong` | `loai_phong.Ma_Loai_Phong` | Loại phòng được kiểm duyệt |
| 14 | `lich_su_chinh_sach_thanh_toan.Ma_Khach_San` | `khachsan.Ma_Khach_San` | Khách sạn thay đổi chính sách thanh toán |

</details>

## 4. Đặc tả Chi tiết 60 Bảng Vật lý theo 7 Domain

### Domain 1: Người dùng, Xác thực & Phân quyền (Users, Auth & RBAC)

- **Mô tả:** Quản lý tài khoản người dùng đa vai trò (customer, hotel_admin, partner, operator, super_admin), phân công quản trị khách sạn, đặt lại mật khẩu an toàn và nhật ký quản trị tài khoản.
- **Sơ đồ ERD:** [`images/erd_01_users_auth_rbac.png`](./images/erd_01_users_auth_rbac.png) | [`images/erd_01_users_auth_rbac.svg`](./images/erd_01_users_auth_rbac.svg) | Nguồn: [`sources/erd_01_users_auth_rbac.mmd`](./sources/erd_01_users_auth_rbac.mmd), [`sources/erd_01_users_auth_rbac.dbml`](./sources/erd_01_users_auth_rbac.dbml)

#### Bảng `nguoidung`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `14` | **Số cột:** `12` | **Indexes:** `3` | **PK:** `Ma_Nguoi_Dung` | **UNIQUE:** `Email`, `Google_Sub` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Tài khoản người dùng hệ thống (khách hàng, quản trị khách sạn, đối tác, vận hành, siêu quản trị).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 2 | `Ho_Ten` | `varchar(100)` | NO | NULL | — | Họ và tên người dùng/khách lưu trú. |
| 3 | `Email` | `varchar(100)` | NO | NULL | UNIQUE | Địa chỉ email tài khoản/liên hệ (PII — cần che mờ trong báo cáo). |
| 4 | `Google_Sub` | `varchar(64)` | YES | `NULL` | UNIQUE | Định danh duy nhất (subject ID) khi đăng nhập bằng Google OAuth. |
| 5 | `Auth_Provider` | `enum('local','google','both')` | NO | `'local'` | — | Nhà cung cấp xác thực (local, google...). |
| 6 | `So_Dien_Thoai` | `varchar(20)` | YES | `NULL` | — | Số điện thoại người dùng/đối tác (PII — che mờ trong báo cáo). |
| 7 | `Mat_Khau_Hash` | `varchar(255)` | NO | NULL | — | Mật khẩu đã băm bằng thuật toán an toàn (password_hash — không lưu mật khẩu gốc). |
| 8 | `Vai_Tro` | `enum('admin','hotel_admin','operator','customer')` | YES | `'customer'` | — | Vai trò phân quyền RBAC (customer, hotel_admin, partner, operator, super_admin). |
| 9 | `Anh_Dai_Dien` | `varchar(255)` | YES | `NULL` | — | Đường dẫn tương đối ảnh đại diện. |
| 10 | `Trang_Thai` | `enum('active','inactive','locked')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 11 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 12 | `Ngay_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `phancong_admin_khachsan`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `7` | **Số cột:** `4` | **Indexes:** `3` | **PK:** `Ma_Phan_Cong` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Phân công quyền quản trị khách sạn cụ thể cho tài khoản hotel_admin.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Phan_Cong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi phân công quản trị khách sạn. |
| 2 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Ngay_Phan_Cong` | `datetime` | YES | `current_timestamp()` | — | Thời điểm phân công quản trị khách sạn. |

#### Bảng `password_reset_tokens`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `7` | **Indexes:** `3` | **PK:** `Ma_Token` | **UNIQUE:** `Token_Hash` | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Mã token đặt lại mật khẩu có thời hạn (lưu dạng băm bảo mật).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Token` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi token đặt lại mật khẩu. |
| 2 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 3 | `Token_Hash` | `char(64)` | NO | NULL | UNIQUE | Giá trị băm SHA-256 của token đặt lại mật khẩu. |
| 4 | `Expires_At` | `datetime` | NO | NULL | — | Thời điểm hết hạn của token đặt lại mật khẩu. |
| 5 | `Used_At` | `datetime` | YES | `NULL` | — | Thời điểm token đặt lại mật khẩu đã được sử dụng. |
| 6 | `Request_IP` | `varchar(45)` | YES | `NULL` | — | Địa chỉ IP gửi yêu cầu đặt lại mật khẩu. |
| 7 | `Created_At` | `datetime` | NO | `current_timestamp()` | — | Thời điểm tạo bản ghi. |

#### Bảng `password_reset_rate_limit`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `3` | **Indexes:** `2` | **PK:** `Ma_RL` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Giới hạn tần suất yêu cầu đặt lại mật khẩu theo địa chỉ IP băm để chống lạm dụng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_RL` | `bigint(20)` | NO | NULL | **PK**, AI | Khóa chính bản ghi giới hạn tần suất (rate-limit). |
| 2 | `Ip_Hash` | `char(64)` | NO | NULL | — | Giá trị băm của địa chỉ IP để giới hạn tần suất (rate-limit). |
| 3 | `Created_At` | `datetime` | NO | `current_timestamp()` | — | Thời điểm tạo bản ghi. |

#### Bảng `lich_su_quan_tri_tai_khoan`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `10` | **Indexes:** `3` | **PK:** `Ma_Lich_Su_TK` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Nhật ký kiểm toán các thao tác khóa/mở khóa, đổi vai trò tài khoản quản trị.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su_TK` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký quản trị tài khoản. |
| 2 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người thực hiện thao tác kiểm toán. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 3 | `Ma_Nguoi_Dung_Bi_Tac_Dong` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã tài khoản người dùng chịu tác động quản trị. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 4 | `Hanh_Dong` | `varchar(60)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 5 | `Vai_Tro_Truoc` | `varchar(30)` | YES | `NULL` | — | Vai trò người dùng trước khi thay đổi. |
| 6 | `Vai_Tro_Sau` | `varchar(30)` | YES | `NULL` | — | Vai trò người dùng sau khi thay đổi. |
| 7 | `Trang_Thai_Truoc` | `varchar(30)` | YES | `NULL` | — | Trạng thái trước thao tác kiểm toán. |
| 8 | `Trang_Thai_Sau` | `varchar(30)` | YES | `NULL` | — | Trạng thái sau thao tác kiểm toán. |
| 9 | `Ly_Do` | `text` | NO | NULL | — | Lý do thực hiện thao tác/thay đổi. |
| 10 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

### Domain 2: Địa giới, Khách sạn, Loại phòng, Tiện nghi & Nội dung

- **Mô tả:** Danh mục tỉnh thành, đơn vị hành chính, hồ sơ khách sạn, chính sách khách sạn, loại phòng, thư viện ảnh, tiện nghi, danh sách yêu thích, lịch sử xem, ứng viên khách sạn và cẩm nang du lịch.
- **Sơ đồ ERD:** [`images/erd_02_hotels_rooms_amenities.png`](./images/erd_02_hotels_rooms_amenities.png) | [`images/erd_02_hotels_rooms_amenities.svg`](./images/erd_02_hotels_rooms_amenities.svg) | Nguồn: [`sources/erd_02_hotels_rooms_amenities.mmd`](./sources/erd_02_hotels_rooms_amenities.mmd), [`sources/erd_02_hotels_rooms_amenities.dbml`](./sources/erd_02_hotels_rooms_amenities.dbml)

#### Bảng `tinh_thanh`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `44` | **Số cột:** `9` | **Indexes:** `2` | **PK:** `Ma_Tinh_Thanh` | **UNIQUE:** `Slug` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Danh mục tỉnh/thành phố điểm đến phục vụ tìm kiếm, lọc và AI gợi ý.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Tinh_Thanh` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh tỉnh/thành phố. |
| 2 | `Ten_Tinh_Thanh` | `varchar(100)` | NO | NULL | — | Tên tỉnh/thành phố. |
| 3 | `Slug` | `varchar(150)` | NO | NULL | UNIQUE | Định danh URL thân thiện SEO (duy nhất). |
| 4 | `Hinh_Anh` | `varchar(255)` | YES | `NULL` | — | Đường dẫn hình ảnh minh họa. |
| 5 | `Mo_Ta` | `text` | YES | `NULL` | — | Mô tả chi tiết đối tượng. |
| 6 | `Trang_Thai` | `varchar(30)` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 7 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 8 | `Ma_DVHC` | `int(11)` | YES | `NULL` | — | Khóa chính đơn vị hành chính. |
| 9 | `Loai_Diem_Den` | `varchar(30)` | NO | `'diem_du_lich'` | — | Phân loại điểm đến (biển, núi, đô thị, di sản...). |

#### Bảng `don_vi_hanh_chinh`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `34` | **Số cột:** `6` | **Indexes:** `3` | **PK:** `Ma_DVHC` | **UNIQUE:** `Slug`, `Ten_DVHC` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Danh mục đơn vị hành chính chuẩn hóa (tỉnh/thành/quận/huyện) theo cấu trúc địa lý.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_DVHC` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính đơn vị hành chính. |
| 2 | `Ten_DVHC` | `varchar(100)` | NO | NULL | UNIQUE | Tên đơn vị hành chính. |
| 3 | `Slug` | `varchar(120)` | NO | NULL | UNIQUE | Định danh URL thân thiện SEO (duy nhất). |
| 4 | `Loai` | `enum('tinh','thanh_pho_trung_uong')` | NO | `'tinh'` | — | Phân loại đối tượng/bản ghi. |
| 5 | `Gom_Tu` | `varchar(255)` | YES | `NULL` | — | Thông tin gộp đơn vị hành chính (nếu có). |
| 6 | `Can_Cu_Phap_Ly` | `varchar(120)` | NO | `'Nghi quyet 202/2025/QH15'` | — | Căn cứ pháp lý của hợp đồng/hồ sơ đối tác. |

#### Bảng `khachsan`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `207` | **Số cột:** `21` | **Indexes:** `4` | **PK:** `Ma_Khach_San` | **UNIQUE:** `Slug` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Hồ sơ chi tiết khách sạn: tên, địa chỉ, tọa độ, xếp hạng sao, điểm đánh giá, trạng thái kiểm duyệt.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Khach_San` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh khách sạn. |
| 2 | `Ma_Doi_Tac` | `int(11)` | YES | `NULL` | FK → `doitac.Ma_Doi_Tac` | Khóa chính/khóa ngoại định danh đối tác khách sạn. |
| 3 | `Ma_Tinh_Thanh` | `int(11)` | NO | NULL | FK → `tinh_thanh.Ma_Tinh_Thanh` | Khóa chính/khóa ngoại định danh tỉnh/thành phố. |
| 4 | `Ten_Khach_San` | `varchar(200)` | NO | NULL | — | Tên khách sạn. |
| 5 | `Slug` | `varchar(220)` | NO | NULL | UNIQUE | Định danh URL thân thiện SEO (duy nhất). |
| 6 | `Dia_Chi` | `varchar(255)` | NO | NULL | — | Địa chỉ chi tiết của khách sạn/đối tác. |
| 7 | `Mo_Ta_Ngan` | `varchar(500)` | YES | `NULL` | — | Mô tả tóm tắt hiển thị trên thẻ danh sách. |
| 8 | `Mo_Ta_Chi_Tiet` | `text` | YES | `NULL` | — | Nội dung mô tả đầy đủ. |
| 9 | `Loai_Hinh` | `varchar(100)` | YES | `'Khách sạn'` | — | Loại hình lưu trú (khách sạn, resort, homestay, villa...). |
| 10 | `So_Sao` | `int(11)` | YES | `3` | — | Hạng sao tiêu chuẩn của khách sạn (1 đến 5 sao). |
| 11 | `Diem_Danh_Gia` | `decimal(3,1)` | YES | `0.0` | — | Điểm đánh giá trung bình (thang 5 hoặc thang 10). |
| 12 | `So_Luong_Danh_Gia` | `int(11)` | YES | `0` | — | Tổng số đánh giá hợp lệ của khách sạn. |
| 13 | `Vi_Do` | `varchar(50)` | YES | `NULL` | — | Tọa độ vĩ độ địa lý (Latitude) của khách sạn. |
| 14 | `Kinh_Do` | `varchar(50)` | YES | `NULL` | — | Tọa độ kinh độ địa lý (Longitude) của khách sạn. |
| 15 | `Website_Nguon` | `varchar(500)` | YES | `NULL` | — | Trang web nguồn thu thập thông tin ứng viên khách sạn. |
| 16 | `Nguon_Du_Lieu` | `varchar(255)` | YES | `NULL` | — | Nguồn gốc xuất xứ dữ liệu (operational, seed, crawl, migration...). |
| 17 | `Trang_Thai` | `enum('active','inactive','pending','reference')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 18 | `Noi_Bat` | `tinyint(4)` | YES | `0` | — | Cờ đánh dấu nổi bật hiển thị ưu tiên trên trang chủ. |
| 19 | `An_Danh_Muc_Chinh` | `tinyint(1)` | NO | `0` | — | Cờ ẩn khách sạn khỏi danh mục tìm kiếm chính (1 = ẩn, 0 = hiển thị). |
| 20 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 21 | `Ngay_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `chinhsach_khachsan`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `98` | **Số cột:** `23` | **Indexes:** `2` | **PK:** `Ma_Chinh_Sach` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Chính sách lưu trú, nhận/trả phòng, đặt cọc, thanh toán và hủy phòng của từng khách sạn.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Chinh_Sach` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi chính sách khách sạn. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Gio_Nhan_Phong` | `time` | YES | `'14:00:00'` | — | Giờ nhận phòng tiêu chuẩn (Check-in). |
| 4 | `Gio_Tra_Phong` | `time` | YES | `'12:00:00'` | — | Giờ trả phòng tiêu chuẩn (Check-out). |
| 5 | `Chinh_Sach_Tre_Em` | `text` | YES | `NULL` | — | Quy định lưu trú và phụ thu dành cho trẻ em. |
| 6 | `Chinh_Sach_Thu_Cung` | `text` | YES | `NULL` | — | Quy định về vật nuôi/thú cưng tại khách sạn. |
| 7 | `Chinh_Sach_Hut_Thuoc` | `text` | YES | `NULL` | — | Quy định về hút thuốc tại khách sạn. |
| 8 | `Chinh_Sach_Huy` | `text` | YES | `NULL` | — | Mô tả chi tiết chính sách hủy phòng. |
| 9 | `Quy_Dinh_Khac` | `text` | YES | `NULL` | — | Các quy định lưu trú bổ sung khác của khách sạn. |
| 10 | `Loai_Chinh_Sach_Thanh_Toan` | `enum('unverified','no_deposit','deposit_percent','deposit_fixed','prepay_100')` | NO | `'unverified'` | — | Loại hình chính sách thanh toán (toàn bộ, đặt cọc, tại khách sạn). |
| 11 | `Ty_Le_Coc` | `decimal(5,2)` | YES | `NULL` | — | Tỷ lệ phần trăm đặt cọc theo chính sách khách sạn (%). |
| 12 | `So_Tien_Coc_Co_Dinh` | `decimal(12,2)` | YES | `NULL` | — | Mức tiền cọc cố định nếu áp dụng (VNĐ). |
| 13 | `Dieu_Kien_Thu_Tien` | `enum('after_hotel_confirm','immediate_hold','at_checkin')` | NO | `'after_hotel_confirm'` | — | Điều kiện và quy định thu tiền thanh toán. |
| 14 | `Thoi_Han_Thanh_Toan_Coc_Phut` | `int(11)` | NO | `60` | — | Thời lượng cho phép thanh toán cọc (phút). |
| 15 | `Thoi_Diem_Thanh_Toan_Con_Lai` | `enum('at_checkin','before_checkin_24h','not_applicable')` | NO | `'at_checkin'` | — | Thời điểm phải thanh toán phần còn lại của đơn đặt cọc. |
| 16 | `Cho_Phep_Huy_Mien_Phi` | `tinyint(1)` | NO | `1` | — | Cờ cho phép hủy miễn phí trong hạn quy định (1 = có, 0 = không). |
| 17 | `So_Gio_Truoc_Checkin_Mien_Phi` | `int(11)` | NO | `72` | — | Số giờ trước giờ nhận phòng cho phép hủy miễn phí. |
| 18 | `Ty_Le_Hoan_Sau_Han` | `decimal(5,2)` | NO | `0.00` | — | Tỷ lệ phần trăm hoàn tiền nếu hủy sau thời hạn miễn phí (%). |
| 19 | `Trang_Thai_Xac_Minh_Chinh_Sach` | `enum('chua_xac_minh','cho_duyet','da_xac_minh')` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh chính sách thanh toán khách sạn. |
| 20 | `Nguoi_Cap_Nhat_Chinh_Sach` | `int(11)` | YES | `NULL` | — | Mã người cập nhật chính sách khách sạn. |
| 21 | `Ngay_Cap_Nhat_Chinh_Sach` | `datetime` | YES | `NULL` | — | Thời điểm cập nhật chính sách khách sạn gần nhất. |
| 22 | `Nguoi_Duyet_Chinh_Sach` | `int(11)` | YES | `NULL` | — | Mã quản trị viên phê duyệt chính sách thanh toán. |
| 23 | `Ngay_Duyet_Chinh_Sach` | `datetime` | YES | `NULL` | — | Thời điểm phê duyệt chính sách thanh toán. |

#### Bảng `anh_khachsan`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `536` | **Số cột:** `6` | **Indexes:** `2` | **PK:** `Ma_Anh` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Thư viện hình ảnh giới thiệu khách sạn (gồm cờ ảnh chính và thứ tự hiển thị).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Anh` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính định danh ảnh. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Duong_Dan_Anh` | `varchar(255)` | NO | NULL | — | Đường dẫn tệp ảnh lưu trên máy chủ. |
| 4 | `La_Anh_Chinh` | `tinyint(4)` | YES | `0` | — | Cờ đánh dấu ảnh đại diện chính (1 = ảnh chính, 0 = ảnh phụ). |
| 5 | `Thu_Tu_Hien_Thi` | `int(11)` | YES | `0` | — | Thứ tự sắp xếp hiển thị trên giao diện. |
| 6 | `Mo_Ta` | `varchar(255)` | YES | `NULL` | — | Mô tả chi tiết đối tượng. |

#### Bảng `loai_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `557` | **Số cột:** `20` | **Indexes:** `2` | **PK:** `Ma_Loai_Phong` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Danh mục hạng phòng/loại phòng thuộc từng khách sạn (diện tích, giường, sức chứa, trạng thái).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh loại phòng. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ten_Loai_Phong` | `varchar(150)` | NO | NULL | — | Tên hạng phòng/loại phòng. |
| 4 | `Slug` | `varchar(180)` | NO | NULL | — | Định danh URL thân thiện SEO (duy nhất). |
| 5 | `Mo_Ta_Ngan` | `varchar(500)` | YES | `NULL` | — | Mô tả tóm tắt hiển thị trên thẻ danh sách. |
| 6 | `Mo_Ta_Chi_Tiet` | `text` | YES | `NULL` | — | Nội dung mô tả đầy đủ. |
| 7 | `Dien_Tich_M2` | `decimal(6,2)` | YES | `NULL` | — | Diện tích phòng tính theo mét vuông (m²). |
| 8 | `So_Nguoi_Lon_Toi_Da` | `int(11)` | YES | `2` | — | Sức chứa người lớn tối đa của loại phòng. |
| 9 | `So_Tre_Em_Toi_Da` | `int(11)` | YES | `0` | — | Sức chứa trẻ em tối đa của loại phòng. |
| 10 | `Loai_Giuong` | `varchar(150)` | YES | `NULL` | — | Mô tả cấu hình giường ngủ (1 giường đôi, 2 giường đơn...). |
| 11 | `So_Luong_Phong` | `int(11)` | YES | `0` | — | Số lượng phòng đặt cho loại phòng này. |
| 12 | `Trang_Thai` | `enum('pending','active','inactive')` | YES | `'pending'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 13 | `Nguon_Du_Lieu` | `varchar(500)` | YES | `NULL` | — | Nguồn gốc xuất xứ dữ liệu (operational, seed, crawl, migration...). |
| 14 | `Xac_Nhan_Thong_So` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận thông số kỹ thuật loại phòng đã kiểm duyệt. |
| 15 | `Xac_Nhan_Quyen_Hinh_Anh` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận quyền sử dụng hình ảnh hợp pháp khi kiểm duyệt. |
| 16 | `Nguoi_Cap_Nhat` | `int(11)` | YES | `NULL` | — | Định danh người cập nhật bản ghi. |
| 17 | `Nguoi_Duyet` | `int(11)` | YES | `NULL` | — | Mã người phê duyệt. |
| 18 | `Ngay_Duyet` | `datetime` | YES | `NULL` | — | Thời điểm phê duyệt hồ sơ/hợp đồng. |
| 19 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 20 | `Ngay_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `anh_loai_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `919` | **Số cột:** `6` | **Indexes:** `2` | **PK:** `Ma_Anh` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Thư viện hình ảnh chi tiết cho từng loại phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Anh` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính định danh ảnh. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong` | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Duong_Dan_Anh` | `varchar(255)` | NO | NULL | — | Đường dẫn tệp ảnh lưu trên máy chủ. |
| 4 | `La_Anh_Chinh` | `tinyint(4)` | YES | `0` | — | Cờ đánh dấu ảnh đại diện chính (1 = ảnh chính, 0 = ảnh phụ). |
| 5 | `Thu_Tu_Hien_Thi` | `int(11)` | YES | `0` | — | Thứ tự sắp xếp hiển thị trên giao diện. |
| 6 | `Mo_Ta` | `varchar(255)` | YES | `NULL` | — | Mô tả chi tiết đối tượng. |

#### Bảng `tiennghi`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `32` | **Số cột:** `5` | **Indexes:** `1` | **PK:** `Ma_Tien_Nghi` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Danh mục tiện nghi chuẩn (Wifi, hồ bơi, bữa sáng, bãi đậu xe...) dùng chung toàn hệ thống.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Tien_Nghi` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh tiện nghi. |
| 2 | `Ten_Tien_Nghi` | `varchar(120)` | NO | NULL | — | Tên tiện nghi. |
| 3 | `Icon` | `varchar(100)` | YES | `NULL` | — | Tên biểu tượng (icon class) hiển thị trên giao diện. |
| 4 | `Loai_Tien_Nghi` | `enum('hotel','room')` | YES | `'hotel'` | — | Nhóm tiện nghi (khách sạn, phòng, giải trí, an ninh...). |
| 5 | `Trang_Thai` | `enum('active','inactive')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |

#### Bảng `khachsan_tiennghi`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `1,390` | **Số cột:** `2` | **Indexes:** `2` | **PK:** `Ma_Khach_San`, `Ma_Tien_Nghi` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Bảng trung gian N-N ánh xạ tiện nghi thuộc khách sạn.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Khach_San` | `int(11)` | NO | NULL | **PK**, FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 2 | `Ma_Tien_Nghi` | `int(11)` | NO | NULL | **PK**, FK → `tiennghi.Ma_Tien_Nghi` | Khóa chính/khóa ngoại định danh tiện nghi. |

#### Bảng `loai_phong_tiennghi`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `1,304` | **Số cột:** `2` | **Indexes:** `2` | **PK:** `Ma_Loai_Phong`, `Ma_Tien_Nghi` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Bảng trung gian N-N ánh xạ tiện nghi thuộc loại phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | **PK**, FK → `loai_phong.Ma_Loai_Phong` | Khóa chính/khóa ngoại định danh loại phòng. |
| 2 | `Ma_Tien_Nghi` | `int(11)` | NO | NULL | **PK**, FK → `tiennghi.Ma_Tien_Nghi` | Khóa chính/khóa ngoại định danh tiện nghi. |

#### Bảng `yeuthich_khachsan`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `3` | **Số cột:** `3` | **Indexes:** `2` | **PK:** `Ma_Khach_San`, `Ma_Nguoi_Dung` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Danh sách khách sạn yêu thích (wishlist) của người dùng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | **PK**, FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | **PK**, FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

#### Bảng `khachsan_da_xem`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `45` | **Số cột:** `3` | **Indexes:** `3` | **PK:** `Ma_Khach_San`, `Ma_Nguoi_Dung` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Lịch sử các khách sạn người dùng đã xem gần đây (hỗ trợ cá nhân hóa & gợi ý AI).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | **PK**, FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | **PK**, FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Lan_Xem_Cuoi` | `datetime` | NO | `current_timestamp()` | — | Thời điểm gần nhất người dùng xem khách sạn này. |

#### Bảng `ung_vien_khach_san`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `560` | **Số cột:** `11` | **Indexes:** `3` | **PK:** `Ma_Ung_Vien` | **UNIQUE:** `Ma_Nguon`, `Nguon` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Dữ liệu ứng viên khách sạn thu thập/sàng lọc trước khi duyệt đưa vào danh mục chính thức.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Ung_Vien` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi ứng viên khách sạn. |
| 2 | `Nguon` | `varchar(40)` | NO | NULL | UNIQUE | Nguồn phát sinh thay đổi/dữ liệu. |
| 3 | `Ma_Nguon` | `varchar(40)` | NO | NULL | UNIQUE | Mã định danh nguồn gốc dữ liệu bên ngoài. |
| 4 | `Ten_Goc` | `varchar(255)` | NO | NULL | — | Tên gốc của ứng viên khách sạn từ nguồn thu thập. |
| 5 | `Ten_Chuan_Hoa` | `varchar(255)` | NO | NULL | — | Tên khách sạn/đối tượng đã chuẩn hóa phục vụ so khớp trùng lặp. |
| 6 | `Dia_Diem_Goc` | `varchar(100)` | NO | NULL | — | Tên địa điểm gốc trước khi chuẩn hóa. |
| 7 | `Ma_Tinh_Thanh` | `int(11)` | YES | `NULL` | — | Khóa chính/khóa ngoại định danh tỉnh/thành phố. |
| 8 | `Ma_Khach_San_Trung` | `int(11)` | YES | `NULL` | — | Mã khách sạn bị phát hiện trùng lặp với ứng viên. |
| 9 | `Trang_Thai_Xac_Minh` | `enum('chua_xac_minh','da_co_trong_he_thong','da_xac_minh_nhap')` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh KYC đối tác. |
| 10 | `Giay_Phep_Nguon` | `varchar(60)` | NO | `'CC BY-NC 4.0'` | — | Thông tin giấy phép/nguồn gốc dữ liệu ứng viên. |
| 11 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

#### Bảng `cam_nang_du_lich`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `4` | **Số cột:** `13` | **Indexes:** `3` | **PK:** `Ma_Bai_Viet` | **UNIQUE:** `Slug` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Bài viết cẩm nang du lịch, gợi ý điểm đến gắn theo tỉnh thành.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Bai_Viet` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bài viết cẩm nang du lịch. |
| 2 | `Tieu_De` | `varchar(255)` | NO | NULL | — | Tiêu đề email, đánh giá hoặc bài viết cẩm nang. |
| 3 | `Slug` | `varchar(255)` | NO | NULL | UNIQUE | Định danh URL thân thiện SEO (duy nhất). |
| 4 | `Chuyen_Muc` | `enum('diem_den','kinh_nghiem_chon_phong','meo_dat_phong','du_lich_gia_dinh')` | NO | `'diem_den'` | — | Chuyên mục phân loại bài viết cẩm nang du lịch. |
| 5 | `Tom_Tat` | `varchar(500)` | NO | NULL | — | Đoạn tóm tắt ngắn của bài viết cẩm nang du lịch. |
| 6 | `Noi_Dung` | `mediumtext` | NO | NULL | — | Nội dung chi tiết (đánh giá, bài viết cẩm nang, điều khoản). |
| 7 | `Anh_Dai_Dien` | `varchar(255)` | YES | `NULL` | — | Đường dẫn tương đối ảnh đại diện. |
| 8 | `Nguon_Bai_Viet` | `varchar(150)` | NO | `'Biên tập BookingKS'` | — | Nguồn tham khảo bài viết cẩm nang du lịch. |
| 9 | `Trang_Thai` | `enum('nhap','xuat_ban')` | NO | `'nhap'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 10 | `Ngay_Xuat_Ban` | `date` | YES | `NULL` | — | Thời điểm xuất bản bài viết cẩm nang du lịch. |
| 11 | `Nguoi_Tao` | `int(11)` | YES | `NULL` | — | Mã người khởi tạo bản ghi. |
| 12 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 13 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

### Domain 3: Giá phòng, Tồn phòng & Khuyến mãi (Pricing, Inventory & Promos)

- **Mô tả:** Bảng giá phòng theo ngày (rolling 365 ngày), tồn phòng theo ngày (tổng/đã đặt/giữ chỗ/đã xác nhận/còn trống), lịch sử biến động giá và tồn phòng, chương trình khuyến mãi và mã giảm giá.
- **Sơ đồ ERD:** [`images/erd_03_pricing_inventory_promos.png`](./images/erd_03_pricing_inventory_promos.png) | [`images/erd_03_pricing_inventory_promos.svg`](./images/erd_03_pricing_inventory_promos.svg) | Nguồn: [`sources/erd_03_pricing_inventory_promos.mmd`](./sources/erd_03_pricing_inventory_promos.mmd), [`sources/erd_03_pricing_inventory_promos.dbml`](./sources/erd_03_pricing_inventory_promos.dbml)

#### Bảng `gia_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `2,332` | **Số cột:** `9` | **Indexes:** `2` | **PK:** `Ma_Gia_Phong` | **UNIQUE:** `Ma_Loai_Phong`, `Ngay_Ap_Dung` | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Bảng giá phòng theo từng loại phòng và ngày áp dụng (hỗ trợ giá niêm yết, giá khuyến mãi, lịch cuốn 365 ngày).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Gia_Phong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại bản ghi giá phòng theo ngày. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong`, UNIQUE | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ngay_Ap_Dung` | `date` | NO | NULL | UNIQUE | Ngày áp dụng mức giá phòng. |
| 4 | `Gia_Moi_Dem` | `decimal(12,2)` | NO | NULL | — | Giá niêm yết mỗi đêm của loại phòng (VNĐ). |
| 5 | `Gia_Khuyen_Mai` | `decimal(12,2)` | YES | `NULL` | — | Giá phòng khuyến mãi mỗi đêm (VNĐ). |
| 6 | `Trang_Thai` | `enum('active','inactive')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 7 | `Nguon_Cap_Nhat` | `varchar(50)` | YES | `'legacy_seed'` | — | Nguồn cập nhật giá/tồn phòng (manual, rolling_cron, legacy_seed...). |
| 8 | `Nguoi_Cap_Nhat` | `int(11)` | YES | `NULL` | — | Định danh người cập nhật bản ghi. |
| 9 | `Thoi_Gian_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật gần nhất. |

#### Bảng `lich_su_gia_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `2,190` | **Số cột:** `15` | **Indexes:** `4` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Nhật ký kiểm toán mọi thay đổi giá niêm yết, giá khuyến mãi và nguồn cập nhật.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong` | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ngay_Ap_Dung` | `date` | NO | NULL | — | Ngày áp dụng mức giá phòng. |
| 4 | `Gia_Niem_Yet_Truoc` | `decimal(12,2)` | YES | `NULL` | — | Giá niêm yết trước khi cập nhật (VNĐ). |
| 5 | `Gia_Khuyen_Mai_Truoc` | `decimal(12,2)` | YES | `NULL` | — | Giá khuyến mãi trước khi cập nhật (VNĐ). |
| 6 | `Gia_Thuc_Te_Truoc` | `decimal(12,2)` | YES | `NULL` | — | Giá thực tế bán ra trước khi cập nhật (VNĐ). |
| 7 | `Gia_Niem_Yet_Sau` | `decimal(12,2)` | NO | NULL | — | Giá niêm yết sau khi cập nhật (VNĐ). |
| 8 | `Gia_Khuyen_Mai_Sau` | `decimal(12,2)` | YES | `NULL` | — | Giá khuyến mãi sau khi cập nhật (VNĐ). |
| 9 | `Gia_Thuc_Te_Sau` | `decimal(12,2)` | NO | NULL | — | Giá thực tế bán ra sau khi cập nhật (VNĐ). |
| 10 | `Loai_Ngay` | `enum('ngay_thuong','cuoi_tuan')` | NO | `'ngay_thuong'` | — | Phân loại ngày áp dụng giá (ngày thường, cuối tuần, ngày lễ). |
| 11 | `Ma_Khuyen_Mai` | `int(11)` | YES | `NULL` | FK → `khuyenmai.Ma_Khuyen_Mai` | Khóa chính/khóa ngoại chương trình khuyến mãi. |
| 12 | `Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người thực hiện thao tác. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 13 | `Vai_Tro_Thuc_Hien` | `varchar(50)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 14 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 15 | `Thoi_Diem_Thay_Doi` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thay đổi. |

#### Bảng `phong_ton`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `25,712` | **Số cột:** `13` | **Indexes:** `2` | **PK:** `Ma_Phong_Ton` | **UNIQUE:** `Ma_Loai_Phong`, `Ngay_Luu_Tru` | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Tồn kho phòng theo ngày cho từng loại phòng (tổng, đã đặt, giữ chỗ, đã xác nhận, bảo trì, còn trống).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Phong_Ton` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại bản ghi tồn phòng theo ngày. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong`, UNIQUE | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ngay_Luu_Tru` | `date` | NO | NULL | UNIQUE | Ngày lưu trú cụ thể cho từng đêm trong snapshot giá. |
| 4 | `Tong_So_Phong` | `int(11)` | NO | `0` | — | Tổng số lượng phòng vật lý của loại phòng trong ngày. |
| 5 | `So_Phong_Da_Dat` | `int(11)` | NO | `0` | — | Tổng số phòng đã đặt trong ngày. |
| 6 | `So_Phong_Giu_Cho` | `int(11)` | NO | `0` | — | Số phòng đang tạm giữ chỗ chờ thanh toán. |
| 7 | `So_Phong_Da_Xac_Nhan` | `int(11)` | NO | `0` | — | Số phòng đã được xác nhận thanh toán/đặt phòng. |
| 8 | `So_Phong_Bao_Tri` | `int(11)` | NO | `0` | — | Số phòng đang bảo trì không mở bán trong ngày. |
| 9 | `So_Phong_Con_Trong` | `int(11)` | NO | `0` | — | Số phòng còn trống khả dụng (Tong - Da_Dat - Giu_Cho - Bao_Tri). |
| 10 | `Dung_Ban` | `tinyint(4)` | YES | `0` | — | Cờ tạm dừng bán phòng trong ngày (stop-sell: 1 = dừng bán, 0 = mở bán). |
| 11 | `Nguon_Cap_Nhat` | `varchar(50)` | YES | `'legacy_seed'` | — | Nguồn cập nhật giá/tồn phòng (manual, rolling_cron, legacy_seed...). |
| 12 | `Nguoi_Cap_Nhat` | `int(11)` | YES | `NULL` | — | Định danh người cập nhật bản ghi. |
| 13 | `Thoi_Gian_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật gần nhất. |

#### Bảng `lich_su_ton_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `1,206` | **Số cột:** `13` | **Indexes:** `2` | **PK:** `Ma_Lich_Su_Ton` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký biến động số lượng tồn phòng gắn với đơn đặt phòng hoặc điều chỉnh thủ công.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su_Ton` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký biến động tồn phòng. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ngay_Luu_Tru` | `date` | NO | NULL | — | Ngày lưu trú cụ thể cho từng đêm trong snapshot giá. |
| 4 | `Tong_So_Phong_Truoc` | `int(11)` | YES | `NULL` | — | Tổng số phòng trước khi điều chỉnh tồn kho. |
| 5 | `Tong_So_Phong_Sau` | `int(11)` | NO | NULL | — | Tổng số phòng sau khi điều chỉnh tồn kho. |
| 6 | `So_Phong_Trong_Truoc` | `int(11)` | YES | `NULL` | — | Số phòng trống trước khi biến động tồn kho. |
| 7 | `So_Phong_Trong_Sau` | `int(11)` | NO | NULL | — | Số phòng trống sau khi biến động tồn kho. |
| 8 | `Dung_Ban_Sau` | `tinyint(4)` | NO | `0` | — | Trạng thái dừng bán sau khi thay đổi. |
| 9 | `Nguon_Cap_Nhat` | `varchar(50)` | NO | `'admin_manual'` | — | Nguồn cập nhật giá/tồn phòng (manual, rolling_cron, legacy_seed...). |
| 10 | `Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | — | Mã người thực hiện thao tác. |
| 11 | `Vai_Tro_Thuc_Hien` | `varchar(50)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 12 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 13 | `Thoi_Diem_Thay_Doi` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thay đổi. |

#### Bảng `khuyenmai`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `6` | **Số cột:** `6` | **Indexes:** `1` | **PK:** `Ma_Khuyen_Mai` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Chương trình khuyến mãi theo thời gian hiệu lực và phần trăm ưu đãi.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Khuyen_Mai` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại chương trình khuyến mãi. |
| 2 | `Ten_Khuyen_Mai` | `varchar(200)` | NO | NULL | — | Tên chương trình khuyến mãi. |
| 3 | `Mo_Ta` | `text` | YES | `NULL` | — | Mô tả chi tiết đối tượng. |
| 4 | `Ngay_Bat_Dau` | `date` | NO | NULL | — | Ngày bắt đầu hiệu lực chương trình khuyến mãi/mã giảm giá. |
| 5 | `Ngay_Ket_Thuc` | `date` | NO | NULL | — | Ngày kết thúc hiệu lực chương trình khuyến mãi/hợp đồng. |
| 6 | `Trang_Thai` | `enum('active','inactive')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |

#### Bảng `ma_giam_gia`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `18` | **Số cột:** `10` | **Indexes:** `4` | **PK:** `Ma_Giam_Gia` | **UNIQUE:** `Code` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Mã giảm giá (voucher/coupon) áp dụng toàn sàn hoặc riêng từng khách sạn với giới hạn lượt dùng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Giam_Gia` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại mã giảm giá (voucher). |
| 2 | `Ma_Khuyen_Mai` | `int(11)` | YES | `NULL` | FK → `khuyenmai.Ma_Khuyen_Mai` | Khóa chính/khóa ngoại chương trình khuyến mãi. |
| 3 | `Ma_Khach_San` | `int(11)` | YES | `NULL` | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Code` | `varchar(50)` | NO | NULL | UNIQUE | Mã định danh/mã giảm giá dạng chuỗi duy nhất. |
| 5 | `Loai_Giam` | `enum('phan_tram','so_tien')` | YES | `'phan_tram'` | — | Hình thức giảm giá (phan_tram hoặc so_tien_co_dinh). |
| 6 | `Gia_Tri_Giam` | `decimal(12,2)` | NO | `0.00` | — | Mức giảm giá (số tiền VNĐ hoặc phần trăm tùy Loai_Giam). |
| 7 | `Gia_Tri_Don_Toi_Thieu` | `decimal(12,2)` | YES | `0.00` | — | Giá trị đơn hàng tối thiểu để áp dụng mã giảm giá (VNĐ). |
| 8 | `So_Luong` | `int(11)` | YES | `NULL` | — | Số lượng dịch vụ hoặc phòng. |
| 9 | `So_Lan_Da_Dung` | `int(11)` | YES | `0` | — | Số lượt mã giảm giá đã được sử dụng. |
| 10 | `Trang_Thai` | `enum('active','inactive')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |

### Domain 4: Đặt phòng, Thanh toán, Hủy, Hoàn tiền & Đánh giá

- **Mô tả:** Luồng giao dịch lõi: đơn đặt phòng, chi tiết phòng đặt, snapshot giá theo đêm, danh sách khách lưu trú, giao dịch thanh toán (VNPay/tiền mặt), hủy đặt phòng, hoàn tiền và đánh giá sau lưu trú.
- **Sơ đồ ERD:** [`images/erd_04_bookings_payments_refunds.png`](./images/erd_04_bookings_payments_refunds.png) | [`images/erd_04_bookings_payments_refunds.svg`](./images/erd_04_bookings_payments_refunds.svg) | Nguồn: [`sources/erd_04_bookings_payments_refunds.mmd`](./sources/erd_04_bookings_payments_refunds.mmd), [`sources/erd_04_bookings_payments_refunds.dbml`](./sources/erd_04_bookings_payments_refunds.dbml)

#### Bảng `datphong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `130` | **Số cột:** `41` | **Indexes:** `6` | **PK:** `Ma_Dat_Phong` | **UNIQUE:** `Idempotency_Key`, `Ma_Don_Dat_Phong` | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Bảng giao dịch trung tâm lưu thông tin đơn đặt phòng, liên hệ, tổng tiền, trạng thái đơn, thanh toán và nguồn dữ liệu.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 2 | `Ma_Don_Dat_Phong` | `varchar(50)` | NO | NULL | UNIQUE | Mã đơn đặt phòng công khai hiển thị cho khách hàng (ví dụ: BK...). |
| 3 | `Ma_Xac_Nhan_Khach_San` | `varchar(80)` | YES | `NULL` | — | Mã xác nhận đặt phòng từ lễ tân/hệ thống khách sạn. |
| 4 | `Nguoi_Xac_Nhan_Khach_San` | `int(11)` | YES | `NULL` | — | Mã người xác nhận đơn từ phía khách sạn. |
| 5 | `Ngay_Xac_Nhan_Khach_San` | `datetime` | YES | `NULL` | — | Thời điểm khách sạn xác nhận đơn đặt phòng. |
| 6 | `Ghi_Chu_Xac_Nhan_Khach_San` | `varchar(255)` | YES | `NULL` | — | Ghi chú xác nhận tình trạng phòng từ phía khách sạn. |
| 7 | `Ma_Nguoi_Dung` | `int(11)` | YES | `NULL` | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 8 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 9 | `Ngay_Nhan_Phong` | `date` | NO | NULL | — | Ngày nhận phòng (Check-in) của đơn đặt phòng. |
| 10 | `Ngay_Tra_Phong` | `date` | NO | NULL | — | Ngày trả phòng (Check-out) của đơn đặt phòng. |
| 11 | `So_Dem` | `int(11)` | NO | NULL | — | Số đêm lưu trú (Ngay_Tra_Phong - Ngay_Nhan_Phong). |
| 12 | `Tam_Tinh` | `decimal(12,2)` | YES | `0.00` | — | Tổng tiền tạm tính trước khi trừ giảm giá (VNĐ). |
| 13 | `Ma_Giam_Gia` | `int(11)` | YES | `NULL` | FK → `ma_giam_gia.Ma_Giam_Gia` | Khóa chính/khóa ngoại mã giảm giá (voucher). |
| 14 | `Ma_Code_Giam_Gia` | `varchar(50)` | YES | `NULL` | — | Chuỗi mã giảm giá áp dụng trên đơn đặt phòng. |
| 15 | `So_Tien_Giam` | `decimal(12,2)` | YES | `0.00` | — | Tổng số tiền giảm từ mã giảm giá/khuyến mãi (VNĐ). |
| 16 | `Tong_Tien` | `decimal(12,2)` | YES | `0.00` | — | Tổng giá trị thanh toán cuối cùng của đơn đặt phòng (VNĐ). |
| 17 | `Chinh_Sach_Coc_Ap_Dung` | `varchar(32)` | YES | `NULL` | — | Snapshot chính sách đặt cọc được áp dụng tại thời điểm đặt phòng. |
| 18 | `Ty_Le_Coc_Ap_Dung` | `decimal(5,2)` | YES | `NULL` | — | Tỷ lệ đặt cọc thực tế áp dụng trên đơn (%). |
| 19 | `So_Tien_Can_Coc` | `decimal(12,2)` | YES | `NULL` | — | Số tiền cọc tối thiểu cần thanh toán (VNĐ). |
| 20 | `Thoi_Han_Thanh_Toan_Coc` | `datetime` | YES | `NULL` | — | Thời điểm hết hạn thanh toán tiền cọc. |
| 21 | `Thoi_Diem_Thanh_Toan_Con_Lai` | `varchar(40)` | YES | `NULL` | — | Thời điểm phải thanh toán phần còn lại của đơn đặt cọc. |
| 22 | `Snapshot_Chinh_Sach_Huy` | `text` | YES | `NULL` | — | Bản chụp bất biến chính sách hủy tại thời điểm đặt đơn. |
| 23 | `Trang_Thai_Dat_Phong` | `enum('cho_xac_nhan','da_xac_nhan','da_nhan_phong','da_tra_phong','da_huy')` | YES | `'cho_xac_nhan'` | — | Trạng thái vòng đời đơn đặt phòng (cho_xac_nhan, da_xac_nhan, da_nhan_phong, da_tra_phong, da_huy...). |
| 24 | `Trang_Thai_Thanh_Toan` | `enum('chua_thanh_toan','cho_xac_nhan_coc','dat_coc','da_thanh_toan','that_bai','hoan_tien')` | YES | `'chua_thanh_toan'` | — | Trạng thái thanh toán của đơn (chua_thanh_toan, da_coc, da_thanh_toan, hoan_tien...). |
| 25 | `Ten_Nguoi_Lien_He` | `varchar(100)` | NO | NULL | — | Họ tên người liên hệ của đơn đặt phòng. |
| 26 | `Email_Lien_He` | `varchar(100)` | YES | `NULL` | — | Địa chỉ email người liên hệ đặt phòng. |
| 27 | `So_Dien_Thoai_Lien_He` | `varchar(20)` | NO | NULL | — | Số điện thoại liên hệ của đơn đặt phòng. |
| 28 | `Yeu_Cau_Dac_Biet` | `text` | YES | `NULL` | — | Yêu cầu đặc biệt của khách hàng khi đặt phòng. |
| 29 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 30 | `Ngay_Cap_Nhat` | `datetime` | YES | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |
| 31 | `Thoi_Han_Giu_Cho` | `datetime` | YES | `NULL` | — | Thời điểm hết hạn giữ phòng chờ thanh toán. |
| 32 | `Da_Giai_Phong_Giu_Cho` | `tinyint(1)` | NO | `0` | — | Cờ đánh dấu đơn hết hạn đã được giải phóng phòng giữ chỗ. |
| 33 | `Thoi_Gian_Giai_Phong` | `datetime` | YES | `NULL` | — | Thời điểm hoàn tất giải phóng giữ chỗ. |
| 34 | `Ly_Do_Giai_Phong` | `varchar(255)` | YES | `NULL` | — | Lý do giải phóng giữ chỗ phòng (hết hạn thanh toán, hủy đơn...). |
| 35 | `Idempotency_Key` | `varchar(64)` | YES | `NULL` | UNIQUE | Khóa chống xử lý trùng lặp giao dịch thanh toán/hoàn tiền. |
| 36 | `Nguon_Du_Lieu_Giao_Dich` | `varchar(32)` | YES | `NULL` | — | Nguồn gốc giao dịch đặt phòng/thanh toán (web, sandbox, seed...). |
| 37 | `Moi_Truong_Du_Lieu` | `varchar(24)` | YES | `NULL` | — | Phân loại môi trường dữ liệu (operational, demo, seed, test) phục vụ tách bạch báo cáo. |
| 38 | `Trang_Thai_Xac_Minh_Du_Lieu` | `varchar(24)` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh độ chính xác dữ liệu khách sạn. |
| 39 | `Ma_Tham_Chieu_Xac_Minh` | `varchar(100)` | YES | `NULL` | — | Mã tham chiếu hồ sơ xác minh. |
| 40 | `Ngay_Xac_Minh_Du_Lieu` | `datetime` | YES | `NULL` | — | Thời điểm xác minh chất lượng dữ liệu khách sạn. |
| 41 | `Nguoi_Xac_Minh_Du_Lieu` | `int(11)` | YES | `NULL` | — | Mã người xác minh dữ liệu khách sạn. |

#### Bảng `datphong_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `130` | **Số cột:** `8` | **Indexes:** `3` | **PK:** `Ma_Dat_Phong_Phong` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Chi tiết các loại phòng và số lượng phòng được đặt trong mỗi đơn đặt phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Dat_Phong_Phong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính dòng chi tiết loại phòng thuộc đơn đặt phòng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong` | Khóa chính/khóa ngoại định danh loại phòng. |
| 4 | `So_Luong_Phong` | `int(11)` | NO | `1` | — | Số lượng phòng đặt cho loại phòng này. |
| 5 | `So_Nguoi_Lon` | `int(11)` | YES | `1` | — | Số lượng khách người lớn. |
| 6 | `So_Tre_Em` | `int(11)` | YES | `0` | — | Số lượng trẻ em lưu trú. |
| 7 | `Gia_Moi_Dem` | `decimal(12,2)` | NO | NULL | — | Giá niêm yết mỗi đêm của loại phòng (VNĐ). |
| 8 | `Thanh_Tien` | `decimal(12,2)` | NO | NULL | — | Thành tiền dòng chi tiết phòng hoặc dịch vụ (VNĐ). |

#### Bảng `datphong_gia_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `17` | **Số cột:** `4` | **Indexes:** `2` | **PK:** `Ma_Dat_Phong_Gia_Phong` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Snapshot đơn giá theo từng đêm lưu trú của đơn đặt phòng để đảm bảo bất biến tài chính.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Dat_Phong_Gia_Phong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi snapshot giá theo đêm của đơn đặt phòng. |
| 2 | `Ma_Dat_Phong_Phong` | `int(11)` | NO | NULL | FK → `datphong_phong.Ma_Dat_Phong_Phong` | Khóa chính dòng chi tiết loại phòng thuộc đơn đặt phòng. (Tham chiếu `datphong_phong.Ma_Dat_Phong_Phong`). |
| 3 | `Ngay_Luu_Tru` | `date` | NO | NULL | — | Ngày lưu trú cụ thể cho từng đêm trong snapshot giá. |
| 4 | `Gia_Moi_Dem` | `decimal(12,2)` | NO | NULL | — | Giá niêm yết mỗi đêm của loại phòng (VNĐ). |

#### Bảng `khach_o`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `6` | **Indexes:** `2` | **PK:** `Ma_Khach_O` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Danh sách thông tin khách lưu trú thực tế gắn với từng đơn đặt phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Khach_O` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính thông tin khách lưu trú. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ho_Ten` | `varchar(100)` | NO | NULL | — | Họ và tên người dùng/khách lưu trú. |
| 4 | `So_Giay_To` | `varchar(50)` | YES | `NULL` | — | Số giấy tờ tùy thân/pháp lý (CCCD/Hộ chiếu/GPKD). |
| 5 | `Quoc_Tich` | `varchar(100)` | YES | `NULL` | — | Quốc tịch của khách lưu trú. |
| 6 | `Ngay_Sinh` | `date` | YES | `NULL` | — | Ngày sinh của khách lưu trú. |

#### Bảng `thanhtoan`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `129` | **Số cột:** `16` | **Indexes:** `4` | **PK:** `Ma_Thanh_Toan` | **UNIQUE:** `Idempotency_Key`, `Ma_Giao_Dich` | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Lịch sử giao dịch thanh toán (VNPay sandbox/tiền mặt/chuyển khoản), mã giao dịch, idempotency và trạng thái.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Thanh_Toan` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại giao dịch thanh toán. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Giao_Dich` | `varchar(100)` | YES | `NULL` | UNIQUE | Mã giao dịch từ cổng thanh toán hoặc hệ thống nội bộ. |
| 4 | `Idempotency_Key` | `varchar(64)` | YES | `NULL` | UNIQUE | Khóa chống xử lý trùng lặp giao dịch thanh toán/hoàn tiền. |
| 5 | `Cong_Thanh_Toan` | `enum('cash','bank_transfer','momo','vnpay')` | YES | `'cash'` | — | Cổng thanh toán thực hiện giao dịch (VNPay, nội bộ...). |
| 6 | `So_Tien` | `decimal(12,2)` | NO | NULL | — | Số tiền giao dịch thanh toán (VNĐ). |
| 7 | `Trang_Thai` | `enum('cho_thanh_toan','thanh_cong','that_bai','hoan_tien')` | YES | `'cho_thanh_toan'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 8 | `Noi_Dung` | `text` | YES | `NULL` | — | Nội dung chi tiết (đánh giá, bài viết cẩm nang, điều khoản). |
| 9 | `Ngay_Thanh_Toan` | `datetime` | YES | `current_timestamp()` | — | Thời điểm ghi nhận giao dịch thanh toán. |
| 10 | `Vnp_Create_Date` | `char(14)` | YES | `NULL` | — | Chuỗi thời gian tạo giao dịch theo chuẩn VNPay (YYYYMMDDHHmmss). |
| 11 | `Nguon_Du_Lieu_Giao_Dich` | `varchar(32)` | YES | `NULL` | — | Nguồn gốc giao dịch đặt phòng/thanh toán (web, sandbox, seed...). |
| 12 | `Moi_Truong_Du_Lieu` | `varchar(24)` | YES | `NULL` | — | Phân loại môi trường dữ liệu (operational, demo, seed, test) phục vụ tách bạch báo cáo. |
| 13 | `Trang_Thai_Xac_Minh_Du_Lieu` | `varchar(24)` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh độ chính xác dữ liệu khách sạn. |
| 14 | `Ma_Tham_Chieu_Xac_Minh` | `varchar(100)` | YES | `NULL` | — | Mã tham chiếu hồ sơ xác minh. |
| 15 | `Ngay_Xac_Minh_Du_Lieu` | `datetime` | YES | `NULL` | — | Thời điểm xác minh chất lượng dữ liệu khách sạn. |
| 16 | `Nguoi_Xac_Minh_Du_Lieu` | `int(11)` | YES | `NULL` | — | Mã người xác minh dữ liệu khách sạn. |

#### Bảng `huy_datphong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `8` | **Số cột:** `6` | **Indexes:** `3` | **PK:** `Ma_Huy` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Hồ sơ hủy đơn đặt phòng, lý do hủy, thời điểm hủy và người thực hiện.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Huy` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi hủy đơn đặt phòng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Nguoi_Huy` | `int(11)` | YES | `NULL` | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người dùng/quản trị viên thực hiện hủy đơn. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 4 | `Ly_Do_Huy` | `text` | YES | `NULL` | — | Lý do khách hàng hoặc quản trị viên hủy đơn đặt phòng. |
| 5 | `So_Tien_Hoan` | `decimal(12,2)` | YES | `0.00` | — | Số tiền hoàn theo chính sách (VNĐ). |
| 6 | `Ngay_Huy` | `datetime` | YES | `current_timestamp()` | — | Thời điểm hủy đơn đặt phòng. |

#### Bảng `hoantien`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `25` | **Indexes:** `5` | **PK:** `Ma_Hoan_Tien` | **UNIQUE:** `Vnp_Request_Id` | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Hồ sơ yêu cầu và xử lý hoàn tiền (một phần/toàn phần) gắn với đơn đặt phòng và giao dịch thanh toán.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Hoan_Tien` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính hồ sơ hoàn tiền. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Nguoi_Yeu_Cau` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người khởi tạo yêu cầu hoàn tiền/hỗ trợ. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 4 | `So_Tien_Da_Thanh_Toan` | `decimal(12,2)` | NO | `0.00` | — | Tổng số tiền khách đã thanh toán hợp lệ cho đơn (VNĐ). |
| 5 | `So_Tien_De_Nghi` | `decimal(12,2)` | NO | NULL | — | Số tiền đề nghị hoàn (VNĐ). |
| 6 | `So_Tien_Hoan_Thuc_Te` | `decimal(12,2)` | NO | `0.00` | — | Số tiền thực tế đã hoàn cho khách hàng (VNĐ). |
| 7 | `Ly_Do` | `varchar(100)` | NO | NULL | — | Lý do thực hiện thao tác/thay đổi. |
| 8 | `Loai_Hoan_Tien` | `enum('huy_don','giam_gia_doi_ngay','boi_thuong_uu_dai','hoan_coc','thu_thua')` | NO | `'boi_thuong_uu_dai'` | — | Loại hoàn tiền (toàn phần hoặc một phần). |
| 9 | `Phuong_Thuc` | `varchar(50)` | NO | `'chuyen_khoan'` | — | Phương thức thanh toán (vnpay, tien_mat, chuyen_khoan...). |
| 10 | `Kenh_Hoan_Tien` | `enum('hoan_noi_bo','vnpay_chua_xac_nhan','vnpay_da_xac_nhan')` | NO | `'hoan_noi_bo'` | — | Kênh thực hiện hoàn tiền (VNPay refund, chuyển khoản ngân hàng...). |
| 11 | `Ghi_Chu` | `text` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 12 | `Trang_Thai` | `enum('cho_xu_ly','da_chap_thuan','tu_choi','da_hoan_tien')` | NO | `'cho_xu_ly'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 13 | `Ma_Nguoi_Xu_Ly` | `int(11)` | YES | `NULL` | FK → `nguoidung.Ma_Nguoi_Dung` | Mã nhân sự vận hành xử lý yêu cầu. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 14 | `Ly_Do_Xu_Ly` | `text` | YES | `NULL` | — | Lý do phê duyệt/từ chối/đóng yêu cầu. |
| 15 | `Ma_Tham_Chieu_Hoan_Tien` | `varchar(120)` | YES | `NULL` | — | Mã tham chiếu giao dịch hoàn tiền từ cổng thanh toán. |
| 16 | `Vnp_Request_Id` | `varchar(32)` | YES | `NULL` | UNIQUE | Mã định danh yêu cầu hoàn tiền gửi tới API VNPay. |
| 17 | `Ngay_Yeu_Cau` | `datetime` | NO | `current_timestamp()` | — | Thời điểm gửi yêu cầu hoàn tiền. |
| 18 | `Ngay_Xu_Ly` | `datetime` | YES | `NULL` | — | Thời điểm xử lý yêu cầu/hoàn tiền. |
| 19 | `Ngay_Hoan_Thanh` | `datetime` | YES | `NULL` | — | Thời điểm hoàn tất xử lý hoàn tiền. |
| 20 | `Nguon_Du_Lieu_Giao_Dich` | `varchar(32)` | YES | `NULL` | — | Nguồn gốc giao dịch đặt phòng/thanh toán (web, sandbox, seed...). |
| 21 | `Moi_Truong_Du_Lieu` | `varchar(24)` | YES | `NULL` | — | Phân loại môi trường dữ liệu (operational, demo, seed, test) phục vụ tách bạch báo cáo. |
| 22 | `Trang_Thai_Xac_Minh_Du_Lieu` | `varchar(24)` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh độ chính xác dữ liệu khách sạn. |
| 23 | `Ma_Tham_Chieu_Xac_Minh` | `varchar(100)` | YES | `NULL` | — | Mã tham chiếu hồ sơ xác minh. |
| 24 | `Ngay_Xac_Minh_Du_Lieu` | `datetime` | YES | `NULL` | — | Thời điểm xác minh chất lượng dữ liệu khách sạn. |
| 25 | `Nguoi_Xac_Minh_Du_Lieu` | `int(11)` | YES | `NULL` | — | Mã người xác minh dữ liệu khách sạn. |

#### Bảng `danhgia`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `120` | **Số cột:** `10` | **Indexes:** `4` | **PK:** `Ma_Danh_Gia` | **UNIQUE:** — | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Đánh giá và chấm điểm của khách hàng sau lưu trú (kèm trạng thái kiểm duyệt/cách ly đánh giá không hợp lệ).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Danh_Gia` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính đánh giá của khách hàng. |
| 2 | `Ma_Nguoi_Dung` | `int(11)` | YES | `NULL` | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Ma_Dat_Phong` | `int(11)` | YES | `NULL` | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 5 | `So_Diem` | `int(11)` | NO | `5` | — | Điểm đánh giá khách hàng chấm cho đơn lưu trú. |
| 6 | `Thang_Diem` | `tinyint(3) unsigned` | NO | `5` | — | Thang điểm đánh giá (mặc định 5 hoặc 10). |
| 7 | `Tieu_De` | `varchar(200)` | YES | `NULL` | — | Tiêu đề email, đánh giá hoặc bài viết cẩm nang. |
| 8 | `Noi_Dung` | `text` | YES | `NULL` | — | Nội dung chi tiết (đánh giá, bài viết cẩm nang, điều khoản). |
| 9 | `Trang_Thai` | `enum('active','hidden')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 10 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

### Domain 5: Dịch vụ đi kèm & Yêu cầu tư vấn đặt phòng

- **Mô tả:** Danh mục dịch vụ bổ trợ (spa, đưa đón, ẩm thực...), ánh xạ dịch vụ theo khách sạn/loại phòng/đơn đặt phòng, và quy trình tiếp nhận — theo dõi lịch sử yêu cầu tư vấn đặt phòng.
- **Sơ đồ ERD:** [`images/erd_05_services_consultations.png`](./images/erd_05_services_consultations.png) | [`images/erd_05_services_consultations.svg`](./images/erd_05_services_consultations.svg) | Nguồn: [`sources/erd_05_services_consultations.mmd`](./sources/erd_05_services_consultations.mmd), [`sources/erd_05_services_consultations.dbml`](./sources/erd_05_services_consultations.dbml)

#### Bảng `dichvu`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `46` | **Số cột:** `11` | **Indexes:** `3` | **PK:** `Ma_Dich_Vu` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Danh mục dịch vụ bổ trợ (ẩm thực, spa, đưa đón sân bay, tour...) dùng cho bán kèm và AI gợi ý dịch vụ.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Dich_Vu` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh dịch vụ bổ trợ. |
| 2 | `Ten_Dich_Vu` | `varchar(150)` | NO | NULL | — | Tên dịch vụ bổ trợ. |
| 3 | `Mo_Ta` | `text` | YES | `NULL` | — | Mô tả chi tiết đối tượng. |
| 4 | `Loai_Dich_Vu` | `enum('an_uong','di_chuyen','thu_gian','tien_ich','khac')` | NO | `'khac'` | — | Nhóm phân loại dịch vụ (ăn uống, đưa đón, spa, giải trí...). |
| 5 | `Don_Vi_Tinh` | `varchar(50)` | NO | NULL | — | Đơn vị tính của dịch vụ (lượt, người, đêm, gói...). |
| 6 | `Ma_Tien_Nghi_Lien_Ket` | `int(11)` | YES | `NULL` | FK → `tiennghi.Ma_Tien_Nghi` | Mã tiện nghi liên kết tương ứng với dịch vụ. |
| 7 | `Trang_Thai` | `enum('active','inactive')` | NO | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 8 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 9 | `Nguon_Xac_Minh_URL` | `varchar(500)` | YES | `NULL` | — | Đường dẫn nguồn tham chiếu xác minh thông tin. |
| 10 | `Ngay_Xac_Minh` | `date` | YES | `NULL` | — | Thời điểm xác minh hồ sơ đối tác. |
| 11 | `Trang_Thai_Xac_Minh` | `enum('chua_xac_minh','da_xac_minh','cho_xac_nhan')` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh KYC đối tác. |

#### Bảng `khachsan_dichvu`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `423` | **Số cột:** `11` | **Indexes:** `3` | **PK:** `Ma_KS_Dich_Vu` | **UNIQUE:** `Ma_Dich_Vu`, `Ma_Khach_San` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Ánh xạ dịch vụ được cung cấp tại từng khách sạn cùng đơn giá và trạng thái áp dụng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_KS_Dich_Vu` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính liên kết dịch vụ của khách sạn. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San`, UNIQUE | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ma_Dich_Vu` | `int(11)` | NO | NULL | FK → `dichvu.Ma_Dich_Vu`, UNIQUE | Khóa chính/khóa ngoại định danh dịch vụ bổ trợ. |
| 4 | `Gia_Dich_Vu` | `decimal(12,2)` | YES | `NULL` | — | Đơn giá áp dụng cho dịch vụ tại khách sạn/loại phòng (VNĐ). |
| 5 | `Mien_Phi` | `tinyint(1)` | NO | `0` | — | Cờ đánh dấu dịch vụ miễn phí (1 = miễn phí, 0 = có phí). |
| 6 | `Bao_Gom_Trong_Gia_Phong` | `tinyint(1)` | NO | `0` | — | Cờ xác định dịch vụ đã bao gồm trong giá phòng (1 = có, 0 = tính riêng). |
| 7 | `Ap_Dung_Tu_So_Nguoi` | `int(11)` | NO | `1` | — | Số người tối thiểu để áp dụng dịch vụ/chính sách. |
| 8 | `Trang_Thai` | `enum('active','inactive')` | NO | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 9 | `Nguon_Xac_Minh_URL` | `varchar(500)` | YES | `NULL` | — | Đường dẫn nguồn tham chiếu xác minh thông tin. |
| 10 | `Ngay_Xac_Minh` | `date` | YES | `NULL` | — | Thời điểm xác minh hồ sơ đối tác. |
| 11 | `Trang_Thai_Xac_Minh` | `enum('chua_xac_minh','da_xac_minh','cho_xac_nhan')` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh KYC đối tác. |

#### Bảng `loai_phong_dichvu`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `2` | **Số cột:** `7` | **Indexes:** `3` | **PK:** `Ma_LP_Dich_Vu` | **UNIQUE:** `Ma_Dich_Vu`, `Ma_Loai_Phong` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Ánh xạ dịch vụ đi kèm hoặc miễn phí theo từng loại phòng cụ thể.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_LP_Dich_Vu` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính liên kết dịch vụ của loại phòng. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | FK → `loai_phong.Ma_Loai_Phong`, UNIQUE | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ma_Dich_Vu` | `int(11)` | NO | NULL | FK → `dichvu.Ma_Dich_Vu`, UNIQUE | Khóa chính/khóa ngoại định danh dịch vụ bổ trợ. |
| 4 | `Gia_Dich_Vu` | `decimal(12,2)` | YES | `NULL` | — | Đơn giá áp dụng cho dịch vụ tại khách sạn/loại phòng (VNĐ). |
| 5 | `Mien_Phi` | `tinyint(1)` | NO | `0` | — | Cờ đánh dấu dịch vụ miễn phí (1 = miễn phí, 0 = có phí). |
| 6 | `Bao_Gom_Trong_Gia_Phong` | `tinyint(1)` | NO | `0` | — | Cờ xác định dịch vụ đã bao gồm trong giá phòng (1 = có, 0 = tính riêng). |
| 7 | `Trang_Thai` | `enum('active','inactive')` | NO | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |

#### Bảng `datphong_dichvu`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `7` | **Indexes:** `3` | **PK:** `Ma_DP_Dich_Vu` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Chi tiết các dịch vụ bổ trợ khách hàng đã chọn kèm theo đơn đặt phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_DP_Dich_Vu` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính dịch vụ đi kèm trong đơn đặt phòng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Dich_Vu` | `int(11)` | NO | NULL | FK → `dichvu.Ma_Dich_Vu` | Khóa chính/khóa ngoại định danh dịch vụ bổ trợ. |
| 4 | `So_Luong` | `int(11)` | NO | `1` | — | Số lượng dịch vụ hoặc phòng. |
| 5 | `Don_Gia` | `decimal(12,2)` | NO | `0.00` | — | Đơn giá phòng hoặc dịch vụ (VNĐ). |
| 6 | `Thanh_Tien` | `decimal(12,2)` | NO | `0.00` | — | Thành tiền dòng chi tiết phòng hoặc dịch vụ (VNĐ). |
| 7 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |

#### Bảng `yeu_cau_dat_phong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `3` | **Số cột:** `23` | **Indexes:** `5` | **PK:** `Ma_Yeu_Cau` | **UNIQUE:** `Ma_Tra_Cuu` | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Yêu cầu tư vấn đặt phòng (đoàn/nhu cầu đặc biệt) trước khi chuyển đổi thành đơn chính thức.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Yeu_Cau` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 2 | `Ma_Tra_Cuu` | `char(12)` | NO | NULL | UNIQUE | Mã tra cứu công khai hồ sơ yêu cầu hợp tác. |
| 3 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 4 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 5 | `Ma_Loai_Phong` | `int(11)` | YES | `NULL` | FK → `loai_phong.Ma_Loai_Phong` | Khóa chính/khóa ngoại định danh loại phòng. |
| 6 | `Loai_Yeu_Cau` | `enum('chon_phong','tu_van_khach_san')` | NO | `'chon_phong'` | — | Loại yêu cầu hỗ trợ hoặc yêu cầu đặt phòng. |
| 7 | `Ngay_Nhan` | `date` | NO | NULL | — | Ngày nhận phòng dự kiến. |
| 8 | `Ngay_Tra` | `date` | NO | NULL | — | Ngày trả phòng dự kiến. |
| 9 | `So_Nguoi_Lon` | `int(11)` | NO | `2` | — | Số lượng khách người lớn. |
| 10 | `So_Tre_Em` | `int(11)` | NO | `0` | — | Số lượng trẻ em lưu trú. |
| 11 | `So_Phong` | `int(11)` | NO | `1` | — | Số lượng phòng dự kiến/đặt. |
| 12 | `Ho_Ten_Lien_He` | `varchar(100)` | NO | NULL | — | Họ và tên người liên hệ. |
| 13 | `Email_Lien_He` | `varchar(150)` | NO | NULL | — | Địa chỉ email người liên hệ đặt phòng. |
| 14 | `SDT_Lien_He` | `varchar(20)` | NO | NULL | — | Số điện thoại người liên hệ (PII — che mờ trong báo cáo). |
| 15 | `Ghi_Chu_Khach` | `varchar(500)` | YES | `NULL` | — | Ghi chú hoặc yêu cầu thêm từ khách hàng. |
| 16 | `Trang_Thai` | `enum('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan','da_xac_nhan','tu_choi','da_huy')` | NO | `'cho_xu_ly'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 17 | `Ghi_Chu_Xu_Ly` | `varchar(500)` | YES | `NULL` | — | Ghi chú của quản trị viên/vận hành trong quá trình xử lý. |
| 18 | `Nguon_Xac_Nhan` | `varchar(255)` | YES | `NULL` | — | Nguồn xác nhận đơn từ khách sạn. |
| 19 | `Bang_Chung_Xac_Nhan` | `varchar(500)` | YES | `NULL` | — | Thông tin/chứng từ bằng chứng xác nhận từ khách sạn hoặc đối tác. |
| 20 | `Nguoi_Xu_Ly` | `int(11)` | YES | `NULL` | — | Mã người xử lý yêu cầu. |
| 21 | `Ngay_Xu_Ly` | `datetime` | YES | `NULL` | — | Thời điểm xử lý yêu cầu/hoàn tiền. |
| 22 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 23 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `yeu_cau_dat_phong_dichvu`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `1` | **Số cột:** `9` | **Indexes:** `3` | **PK:** `Ma_Yeu_Cau_Dich_Vu` | **UNIQUE:** `Ma_Dich_Vu`, `Ma_Yeu_Cau` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Danh sách dịch vụ dự kiến đi kèm trong yêu cầu tư vấn đặt phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Yeu_Cau_Dich_Vu` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính dịch vụ đi kèm trong yêu cầu tư vấn đặt phòng. |
| 2 | `Ma_Yeu_Cau` | `int(11)` | NO | NULL | FK → `yeu_cau_dat_phong.Ma_Yeu_Cau`, UNIQUE | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 3 | `Ma_Dich_Vu` | `int(11)` | NO | NULL | FK → `dichvu.Ma_Dich_Vu`, UNIQUE | Khóa chính/khóa ngoại định danh dịch vụ bổ trợ. |
| 4 | `Trang_Thai` | `enum('cho_xac_nhan','da_xac_nhan','tu_choi')` | NO | `'cho_xac_nhan'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 5 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 6 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 7 | `Nguoi_Xu_Ly` | `int(11)` | YES | `NULL` | — | Mã người xử lý yêu cầu. |
| 8 | `Ngay_Xu_Ly` | `datetime` | YES | `NULL` | — | Thời điểm xử lý yêu cầu/hoàn tiền. |
| 9 | `Ghi_Chu_Xu_Ly` | `varchar(255)` | YES | `NULL` | — | Ghi chú của quản trị viên/vận hành trong quá trình xử lý. |

#### Bảng `lich_su_yeu_cau_dat_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `3` | **Số cột:** `10` | **Indexes:** `2` | **PK:** `Ma_Log` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Nhật ký xử lý và chuyển trạng thái của từng yêu cầu tư vấn đặt phòng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Log` | `bigint(20)` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký hệ thống. |
| 2 | `Ma_Yeu_Cau` | `int(11)` | NO | NULL | FK → `yeu_cau_dat_phong.Ma_Yeu_Cau` | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 3 | `Trang_Thai_Cu` | `varchar(40)` | NO | NULL | — | Trạng thái trước khi chuyển đổi. |
| 4 | `Trang_Thai_Moi` | `varchar(40)` | NO | NULL | — | Trạng thái mới sau khi chuyển đổi. |
| 5 | `Nguon_Xac_Nhan` | `varchar(255)` | YES | `NULL` | — | Nguồn xác nhận đơn từ khách sạn. |
| 6 | `Bang_Chung_Xac_Nhan` | `varchar(500)` | YES | `NULL` | — | Thông tin/chứng từ bằng chứng xác nhận từ khách sạn hoặc đối tác. |
| 7 | `Ghi_Chu` | `varchar(500)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 8 | `Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | — | Mã người thực hiện thao tác. |
| 9 | `Vai_Tro_Thuc_Hien` | `varchar(40)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 10 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

### Domain 6: Đối tác, Hợp đồng & Quyết toán Hoa hồng

- **Mô tả:** Quản lý hồ sơ pháp lý đối tác (KYC), tài liệu xác minh, yêu cầu hợp tác, hợp đồng đối tác, cấu hình tỷ lệ hoa hồng, hoa hồng theo đơn và kỳ quyết toán đối soát hoa hồng.
- **Sơ đồ ERD:** [`images/erd_06_partners_contracts_commissions.png`](./images/erd_06_partners_contracts_commissions.png) | [`images/erd_06_partners_contracts_commissions.svg`](./images/erd_06_partners_contracts_commissions.svg) | Nguồn: [`sources/erd_06_partners_contracts_commissions.mmd`](./sources/erd_06_partners_contracts_commissions.mmd), [`sources/erd_06_partners_contracts_commissions.dbml`](./sources/erd_06_partners_contracts_commissions.dbml)

#### Bảng `doitac`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `4` | **Số cột:** `22` | **Indexes:** `2` | **PK:** `Ma_Doi_Tac` | **UNIQUE:** — | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Hồ sơ đối tác khách sạn (pháp nhân, mã số thuế, người đại diện, trạng thái xác minh KYC).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Doi_Tac` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại định danh đối tác khách sạn. |
| 2 | `Ma_Nguoi_Dung` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Khóa chính/khóa ngoại định danh tài khoản người dùng. |
| 3 | `Ten_Doi_Tac` | `varchar(150)` | NO | NULL | — | Tên thương hiệu/tên hiển thị của đối tác. |
| 4 | `Ten_Cong_Ty` | `varchar(200)` | YES | `NULL` | — | Tên công ty/doanh nghiệp đối tác. |
| 5 | `Dia_Chi` | `varchar(255)` | YES | `NULL` | — | Địa chỉ chi tiết của khách sạn/đối tác. |
| 6 | `Ma_So_Thue` | `varchar(50)` | YES | `NULL` | — | Mã số thuế doanh nghiệp/đối tác. |
| 7 | `So_Hop_Dong` | `varchar(80)` | YES | `NULL` | — | Số hợp đồng đối tác duy nhất. |
| 8 | `Phuong_Thuc_Xac_Nhan` | `enum('manual_partner','manual_admin','pms_api')` | NO | `'manual_partner'` | — | Phương thức xác nhận đặt phòng với khách sạn. |
| 9 | `Hieu_Luc_Tu` | `date` | YES | `NULL` | — | Ngày bắt đầu hiệu lực áp dụng. |
| 10 | `Hieu_Luc_Den` | `date` | YES | `NULL` | — | Ngày kết thúc hiệu lực áp dụng. |
| 11 | `Duoc_Phep_Nhan_Booking` | `tinyint(1)` | NO | `0` | — | Cờ cho phép khách sạn/loại phòng nhận đơn đặt phòng thực tế. |
| 12 | `Trang_Thai_Xac_Minh` | `enum('chua_xac_minh','cho_duyet','da_xac_minh','tu_choi','thu_hoi','het_hieu_luc')` | NO | `'chua_xac_minh'` | — | Trạng thái xác minh KYC đối tác. |
| 13 | `Can_Cu_Hop_Tac` | `varchar(255)` | YES | `NULL` | — | Căn cứ pháp lý hoặc thỏa thuận hợp tác. |
| 14 | `Nguoi_Duyet` | `int(11)` | YES | `NULL` | — | Mã người phê duyệt. |
| 15 | `Ngay_Duyet` | `datetime` | YES | `NULL` | — | Thời điểm phê duyệt hồ sơ/hợp đồng. |
| 16 | `Chinh_Sach_Thanh_Toan` | `enum('pay_after_confirm','pay_at_hotel','deposit_30','full_prepay')` | NO | `'pay_after_confirm'` | — | Chính sách thanh toán áp dụng (trả trước, đặt cọc, trả tại khách sạn). |
| 17 | `Ty_Le_Thue_VAT` | `decimal(5,2)` | NO | `10.00` | — | Tỷ lệ thuế giá trị gia tăng VAT (%). |
| 18 | `Ty_Le_Phi_Dich_Vu` | `decimal(5,2)` | NO | `0.00` | — | Tỷ lệ phí dịch vụ khách sạn (%). |
| 19 | `Thoi_Han_Giu_Cho_Phut` | `int(11)` | NO | `30` | — | Thời lượng giữ phòng tối đa (tính bằng phút). |
| 20 | `Ghi_Chu` | `text` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 21 | `Trang_Thai` | `enum('active','inactive')` | YES | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 22 | `Ngay_Tao` | `datetime` | YES | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

#### Bảng `tai_lieu_doitac`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `18` | **Indexes:** `4` | **PK:** `Ma_Tai_Lieu` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Kho tài liệu pháp lý/KYC của đối tác kèm hàm băm SHA-256 và trạng thái thẩm định.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Tai_Lieu` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi tài liệu pháp lý đối tác. |
| 2 | `Ma_Doi_Tac` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh đối tác khách sạn. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Loai_Tai_Lieu` | `enum('hop_dong_hop_tac','giay_phep_kinh_doanh','phu_luc_gia_ton','bien_ban_tham_dinh')` | NO | `'hop_dong_hop_tac'` | — | Loại giấy tờ pháp lý đối tác (GPKD, CCCD, giấy ủy quyền...). |
| 5 | `Ten_File_Goc` | `varchar(255)` | NO | NULL | — | Tên tệp gốc do người dùng tải lên. |
| 6 | `Duong_Dan_Bao_Mat` | `varchar(255)` | NO | NULL | — | Đường dẫn lưu trữ bảo mật cho tài liệu pháp lý đối tác. |
| 7 | `Mime_Type` | `varchar(100)` | NO | NULL | — | Định dạng MIME của tệp tài liệu tải lên. |
| 8 | `Kich_Thuoc_Bytes` | `int(11) unsigned` | NO | `0` | — | Dung lượng tệp tài liệu tính bằng byte. |
| 9 | `Sha256_Hash` | `char(64)` | NO | NULL | — | Giá trị băm SHA-256 kiểm toàn vẹn tệp tài liệu đối tác. |
| 10 | `Trang_Thai_Tai_Lieu` | `enum('active','archived','revoked')` | NO | `'active'` | — | Trạng thái thẩm định tài liệu đối tác (cho_duyet, hop_le, tu_choi). |
| 11 | `Trang_Thai_Tham_Dinh` | `enum('cho_tham_dinh','da_tham_dinh','tu_choi')` | NO | `'cho_tham_dinh'` | — | Trạng thái thẩm định hồ sơ. |
| 12 | `Nguoi_Tham_Dinh` | `int(11)` | YES | `NULL` | — | Mã nhân sự thẩm định tài liệu. |
| 13 | `Ngay_Tham_Dinh` | `datetime` | YES | `NULL` | — | Thời điểm thẩm định tài liệu đối tác. |
| 14 | `Ghi_Chu_Tham_Dinh` | `varchar(255)` | YES | `NULL` | — | Ghi chú của nhân viên thẩm định hồ sơ. |
| 15 | `La_Tai_Lieu_Kiem_Thu` | `tinyint(1)` | NO | `0` | — | Cờ phân biệt tài liệu phục vụ kiểm thử với tài liệu pháp lý thật. |
| 16 | `Nguoi_Tai_Len` | `int(11)` | NO | NULL | — | Mã người dùng tải lên tài liệu. |
| 17 | `Vai_Tro_Tai_Len` | `varchar(50)` | NO | NULL | — | Vai trò của người tải lên tài liệu. |
| 18 | `Thoi_Gian_Tai_Len` | `datetime` | NO | `current_timestamp()` | — | Thời điểm tải lên tài liệu đối tác. |

#### Bảng `lich_su_xac_minh_doitac`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `13` | **Indexes:** `3` | **PK:** `Ma_Log` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký thẩm định, phê duyệt hoặc từ chối xác minh hồ sơ đối tác.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Log` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký hệ thống. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ma_Doi_Tac` | `int(11)` | YES | `NULL` | — | Khóa chính/khóa ngoại định danh đối tác khách sạn. |
| 4 | `Hanh_Dong` | `varchar(60)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 5 | `Trang_Thai_Xac_Minh_Truoc` | `varchar(32)` | YES | `NULL` | — | Trạng thái xác minh trước kiểm duyệt. |
| 6 | `Trang_Thai_Xac_Minh_Sau` | `varchar(32)` | NO | NULL | — | Trạng thái xác minh sau kiểm duyệt. |
| 7 | `So_Hop_Dong` | `varchar(80)` | YES | `NULL` | — | Số hợp đồng đối tác duy nhất. |
| 8 | `Can_Cu_Hop_Tac` | `varchar(255)` | YES | `NULL` | — | Căn cứ pháp lý hoặc thỏa thuận hợp tác. |
| 9 | `Duoc_Phep_Booking_Sau` | `tinyint(1)` | NO | `0` | — | Trạng thái cho phép nhận đặt phòng sau kiểm duyệt. |
| 10 | `Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | — | Mã người thực hiện thao tác. |
| 11 | `Vai_Tro_Thuc_Hien` | `varchar(50)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 12 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 13 | `Thoi_Diem` | `datetime` | NO | `current_timestamp()` | — | Thời điểm phát sinh sự kiện. |

#### Bảng `yeu_cau_hop_tac`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `36` | **Indexes:** `5` | **PK:** `Ma_Yeu_Cau` | **UNIQUE:** `Ma_Ho_So` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Hồ sơ đăng ký hợp tác mở bán khách sạn mới trên nền tảng BookingOne.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Yeu_Cau` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 2 | `Ma_Ho_So` | `varchar(32)` | NO | NULL | UNIQUE | Mã hồ sơ đăng ký hợp tác. |
| 3 | `Loai_Dang_Ky` | `enum('khach_san_hien_co','co_so_moi')` | NO | `'khach_san_hien_co'` | — | Hình thức đăng ký hợp tác (cá nhân/doanh nghiệp/chuỗi khách sạn). |
| 4 | `Ma_Khach_San_Lien_Ket` | `int(11)` | YES | `NULL` | — | Mã khách sạn liên kết với tài khoản/hồ sơ. |
| 5 | `Ma_Nguoi_Dung_Gui` | `int(11)` | YES | `NULL` | — | Mã người dùng gửi yêu cầu hợp tác. |
| 6 | `Ten_Nguoi_Dai_Dien` | `varchar(150)` | NO | NULL | — | Họ tên người đại diện pháp luật của đối tác. |
| 7 | `Chuc_Vu_Dai_Dien` | `varchar(100)` | YES | `NULL` | — | Chức vụ người đại diện pháp luật của đối tác. |
| 8 | `Email` | `varchar(150)` | NO | NULL | — | Địa chỉ email tài khoản/liên hệ (PII — cần che mờ trong báo cáo). |
| 9 | `So_Dien_Thoai` | `varchar(30)` | NO | NULL | — | Số điện thoại người dùng/đối tác (PII — che mờ trong báo cáo). |
| 10 | `Ten_Khach_San` | `varchar(255)` | NO | NULL | — | Tên khách sạn. |
| 11 | `Ten_Phap_Nhan` | `varchar(255)` | NO | NULL | — | Tên pháp nhân đầy đủ của đối tác. |
| 12 | `Ma_So_Thue` | `varchar(50)` | YES | `NULL` | — | Mã số thuế doanh nghiệp/đối tác. |
| 13 | `Ma_Tinh_Thanh` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh tỉnh/thành phố. |
| 14 | `Dia_Chi` | `varchar(255)` | NO | NULL | — | Địa chỉ chi tiết của khách sạn/đối tác. |
| 15 | `So_Phong_Du_Kien` | `int(11)` | NO | `0` | — | Số lượng phòng dự kiến mở bán trong hồ sơ hợp tác. |
| 16 | `Vi_Do` | `decimal(10,7)` | YES | `NULL` | — | Tọa độ vĩ độ địa lý (Latitude) của khách sạn. |
| 17 | `Kinh_Do` | `decimal(10,7)` | YES | `NULL` | — | Tọa độ kinh độ địa lý (Longitude) của khách sạn. |
| 18 | `Xac_Nhan_Vi_Tri` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận tọa độ vị trí khách sạn đã kiểm duyệt. |
| 19 | `Nguon_Vi_Tri` | `varchar(50)` | YES | `NULL` | — | Nguồn xác định tọa độ địa lý khách sạn. |
| 20 | `De_Nghi_Hop_Tac` | `text` | YES | `NULL` | — | Nội dung đề nghị hợp tác của đối tác. |
| 21 | `Chinh_Sach_Thanh_Toan_De_Xuat` | `enum('pay_at_hotel','pay_after_confirm','deposit_30','full_prepay')` | NO | `'pay_at_hotel'` | — | Chính sách thanh toán đề xuất trong hồ sơ hợp tác. |
| 22 | `Tai_Lieu_Dinh_Kem` | `varchar(255)` | YES | `NULL` | — | Đường dẫn tài liệu đính kèm trong hồ sơ hợp tác. |
| 23 | `Tai_Lieu_Ten_Goc` | `varchar(255)` | YES | `NULL` | — | Tên tệp gốc của tài liệu đính kèm. |
| 24 | `Tai_Lieu_Mime` | `varchar(100)` | YES | `NULL` | — | Định dạng MIME của tài liệu đính kèm. |
| 25 | `Tai_Lieu_Size` | `int(11)` | NO | `0` | — | Kích thước tài liệu đính kèm (bytes). |
| 26 | `Tai_Lieu_Sha256` | `char(64)` | YES | `NULL` | — | Mã băm SHA-256 kiểm toàn vẹn tài liệu đính kèm. |
| 27 | `Trang_Thai` | `enum('moi_tiep_nhan','dang_xac_minh','can_bo_sung','da_duyet','tu_choi')` | NO | `'moi_tiep_nhan'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 28 | `Phan_Hoi_Admin` | `text` | YES | `NULL` | — | Nội dung phản hồi chính thức từ quản trị viên. |
| 29 | `Nguoi_Xu_Ly` | `int(11)` | YES | `NULL` | — | Mã người xử lý yêu cầu. |
| 30 | `Thoi_Gian_Xu_Ly` | `datetime` | YES | `NULL` | — | Thời điểm xử lý yêu cầu/sự kiện. |
| 31 | `Ma_Doi_Tac_Tao` | `int(11)` | YES | `NULL` | — | Mã đối tác được khởi tạo từ hồ sơ yêu cầu hợp tác. |
| 32 | `Ma_Khach_San_Tao` | `int(11)` | YES | `NULL` | — | Mã khách sạn được tạo từ hồ sơ yêu cầu hợp tác. |
| 33 | `Ma_Tai_Khoan_Doi_Tac` | `int(11)` | YES | `NULL` | — | Mã tài khoản người dùng gắn với đối tác. |
| 34 | `Ip_Gui` | `varchar(45)` | YES | `NULL` | — | Địa chỉ IP gửi yêu cầu hợp tác. |
| 35 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 36 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `lich_su_yeu_cau_hop_tac`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `9` | **Indexes:** `2` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký xét duyệt và phản hồi hồ sơ đăng ký hợp tác.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Yeu_Cau` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 3 | `Trang_Thai_Truoc` | `varchar(30)` | YES | `NULL` | — | Trạng thái trước thao tác kiểm toán. |
| 4 | `Trang_Thai_Sau` | `varchar(30)` | NO | NULL | — | Trạng thái sau thao tác kiểm toán. |
| 5 | `Hanh_Dong` | `varchar(60)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 6 | `Noi_Dung` | `text` | YES | `NULL` | — | Nội dung chi tiết (đánh giá, bài viết cẩm nang, điều khoản). |
| 7 | `Nguoi_Thuc_Hien` | `int(11)` | YES | `NULL` | — | Mã người thực hiện thao tác. |
| 8 | `Vai_Tro_Thuc_Hien` | `varchar(30)` | YES | `NULL` | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 9 | `Thoi_Gian` | `datetime` | NO | `current_timestamp()` | — | Mốc thời gian ghi nhận sự kiện. |

#### Bảng `hop_dong_doi_tac`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `31` | **Indexes:** `6` | **PK:** `Ma_Hop_Dong` | **UNIQUE:** `So_Hop_Dong` | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Hợp đồng hợp tác thương mại giữa nền tảng và đối tác (tỷ lệ hoa hồng, hiệu lực, chữ ký/IP ký).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Hop_Dong` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính hợp đồng đối tác. |
| 2 | `Ma_Yeu_Cau` | `int(11)` | YES | `NULL` | — | Khóa chính/khóa ngoại yêu cầu tư vấn đặt phòng hoặc yêu cầu hợp tác. |
| 3 | `Ma_Doi_Tac` | `int(11)` | YES | `NULL` | — | Khóa chính/khóa ngoại định danh đối tác khách sạn. |
| 4 | `Ma_Khach_San` | `int(11)` | YES | `NULL` | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 5 | `So_Hop_Dong` | `varchar(80)` | NO | NULL | UNIQUE | Số hợp đồng đối tác duy nhất. |
| 6 | `Ten_Phap_Nhan` | `varchar(255)` | NO | NULL | — | Tên pháp nhân đầy đủ của đối tác. |
| 7 | `Ma_So_Thue` | `varchar(50)` | YES | `NULL` | — | Mã số thuế doanh nghiệp/đối tác. |
| 8 | `Ten_Nguoi_Dai_Dien` | `varchar(150)` | NO | NULL | — | Họ tên người đại diện pháp luật của đối tác. |
| 9 | `Chuc_Vu_Dai_Dien` | `varchar(100)` | YES | `NULL` | — | Chức vụ người đại diện pháp luật của đối tác. |
| 10 | `Email_Doi_Tac` | `varchar(150)` | NO | NULL | — | Địa chỉ email đại diện đối tác. |
| 11 | `So_Dien_Thoai` | `varchar(30)` | NO | NULL | — | Số điện thoại người dùng/đối tác (PII — che mờ trong báo cáo). |
| 12 | `Ten_Khach_San` | `varchar(255)` | NO | NULL | — | Tên khách sạn. |
| 13 | `Dia_Chi_Khach_San` | `varchar(255)` | NO | NULL | — | Địa chỉ khách sạn trong hồ sơ đăng ký hợp tác. |
| 14 | `Ty_Le_Hoa_Hong` | `decimal(5,2)` | NO | `12.00` | — | Tỷ lệ phần trăm hoa hồng nền tảng (%). |
| 15 | `Chinh_Sach_Thanh_Toan` | `varchar(60)` | NO | `'deposit_percent'` | — | Chính sách thanh toán áp dụng (trả trước, đặt cọc, trả tại khách sạn). |
| 16 | `Chinh_Sach_Huy_Mac_Dinh` | `varchar(255)` | NO | `'Hủy miễn phí trước 72 giờ; sau hạn hoàn theo thỏa thuận đối tác'` | — | Chính sách hủy phòng mặc định của khách sạn. |
| 17 | `Ngay_Bat_Dau` | `date` | NO | NULL | — | Ngày bắt đầu hiệu lực chương trình khuyến mãi/mã giảm giá. |
| 18 | `Ngay_Ket_Thuc` | `date` | NO | NULL | — | Ngày kết thúc hiệu lực chương trình khuyến mãi/hợp đồng. |
| 19 | `Dieu_Khoan_Bo_Sung` | `text` | YES | `NULL` | — | Các điều khoản bổ sung trong hợp đồng đối tác. |
| 20 | `Trang_Thai_Hop_Dong` | `enum('ban_thao','cho_doi_tac_ky','doi_tac_da_chap_thuan','da_xac_minh','tu_choi','het_hieu_luc')` | NO | `'ban_thao'` | — | Trạng thái vòng đời hợp đồng đối tác (nhap, cho_ky, hieu_luc, het_han, cham_dut). |
| 21 | `Nguoi_Soan` | `int(11)` | YES | `NULL` | — | Mã quản trị viên soạn thảo hợp đồng. |
| 22 | `Ngay_Soan` | `datetime` | YES | `NULL` | — | Thời điểm soạn thảo hợp đồng đối tác. |
| 23 | `Nguoi_Ky_Doi_Tac` | `int(11)` | YES | `NULL` | — | Họ tên/tài khoản người ký phía đối tác. |
| 24 | `Ten_Nguoi_Ky_Doi_Tac` | `varchar(150)` | YES | `NULL` | — | Họ tên người đại diện ký hợp đồng phía đối tác. |
| 25 | `Ngay_Doi_Tac_Ky` | `datetime` | YES | `NULL` | — | Thời điểm đối tác ký xác nhận hợp đồng. |
| 26 | `Ip_Doi_Tac_Ky` | `varchar(45)` | YES | `NULL` | — | Địa chỉ IP ghi nhận khi đối tác xác nhận ký hợp đồng. |
| 27 | `Nguoi_Xac_Minh` | `int(11)` | YES | `NULL` | — | Mã quản trị viên xác minh đối tác. |
| 28 | `Ngay_Xac_Minh` | `datetime` | YES | `NULL` | — | Thời điểm xác minh hồ sơ đối tác. |
| 29 | `Noi_Dung_Snapshot_Hash` | `char(64)` | YES | `NULL` | — | Hàm băm SHA-256 của toàn văn hợp đồng tại thời điểm ký để chống giả mạo. |
| 30 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 31 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `cau_hinh_hoa_hong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `8` | **Indexes:** `3` | **PK:** `Ma_Cau_Hinh` | **UNIQUE:** `Ma_Khach_San`, `Ngay_Hieu_Luc` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Cấu hình tỷ lệ hoa hồng hiệu lực theo khách sạn và khoảng thời gian áp dụng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Cau_Hinh` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính cấu hình tỷ lệ hoa hồng. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San`, UNIQUE | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ty_Le_Phan_Tram` | `decimal(5,2)` | NO | NULL | — | Tỷ lệ giảm giá theo phần trăm (%). |
| 4 | `Ngay_Hieu_Luc` | `date` | NO | NULL | UNIQUE | Ngày hợp đồng bắt đầu có hiệu lực. |
| 5 | `Trang_Thai` | `enum('active','inactive')` | NO | `'active'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 6 | `Ma_Nguoi_Tao` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người dùng/quản trị viên khởi tạo bản ghi. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 7 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 8 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

#### Bảng `hoa_hong_don`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `130` | **Số cột:** `9` | **Indexes:** `3` | **PK:** `Ma_Hoa_Hong_Don` | **UNIQUE:** `Ma_Dat_Phong` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Bản ghi tính toán hoa hồng cho từng đơn đặt phòng (doanh thu thuần, tỷ lệ snapshot, tiền hoa hồng dự kiến/thực nhận).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Hoa_Hong_Don` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi tính hoa hồng theo đơn đặt phòng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong`, UNIQUE | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Ty_Le_Hoa_Hong` | `decimal(5,2)` | YES | `NULL` | — | Tỷ lệ phần trăm hoa hồng nền tảng (%). |
| 5 | `Co_So_Tinh` | `decimal(12,2)` | NO | `0.00` | — | Cơ sở tính toán hoa hồng (ví dụ: tổng tiền chưa VAT hoặc thực thu). |
| 6 | `Tien_Hoa_Hong_Du_Kien` | `decimal(12,2)` | NO | `0.00` | — | Tiền hoa hồng dự kiến dựa trên tổng giá trị đơn (VNĐ). |
| 7 | `Tien_Hoa_Hong_Thuc_Nhan` | `decimal(12,2)` | NO | `0.00` | — | Tiền hoa hồng thực nhận theo thực thu (VNĐ). |
| 8 | `Trang_Thai_Ghi_Nhan` | `enum('chua_cau_hinh','chua_du_dieu_kien','du_kien_dat_coc','du_dieu_kien','da_huy_hoac_hoan')` | NO | `'chua_cau_hinh'` | — | Trạng thái ghi nhận doanh thu/hoa hồng của đơn. |
| 9 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `lich_su_hoa_hong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `8` | **Indexes:** `3` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Nhật ký thay đổi cấu hình tỷ lệ hoa hồng theo khách sạn.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ty_Le_Cu` | `decimal(5,2)` | YES | `NULL` | — | Tỷ lệ hoa hồng trước khi thay đổi (%). |
| 4 | `Ty_Le_Moi` | `decimal(5,2)` | NO | NULL | — | Tỷ lệ hoa hồng sau khi thay đổi (%). |
| 5 | `Ngay_Hieu_Luc` | `date` | NO | NULL | — | Ngày hợp đồng bắt đầu có hiệu lực. |
| 6 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người thực hiện thao tác kiểm toán. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 7 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 8 | `Ngay_Thay_Doi` | `datetime` | NO | `current_timestamp()` | — | Thời điểm phát sinh thay đổi trong bảng lịch sử. |

#### Bảng `ky_quyet_toan_hoa_hong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `18` | **Indexes:** `5` | **PK:** `Ma_Ky_Quyet_Toan` | **UNIQUE:** — | **Physical FKs:** `3`
- **Vai trò nghiệp vụ:** Kỳ quyết toán đối soát hoa hồng định kỳ theo đối tác/khách sạn và trạng thái chuyển tiền.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Ky_Quyet_Toan` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính/khóa ngoại kỳ quyết toán hoa hồng. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Tu_Ngay` | `date` | NO | NULL | — | Ngày bắt đầu kỳ quyết toán hoặc khoảng hiệu lực. |
| 4 | `Den_Ngay` | `date` | NO | NULL | — | Ngày kết thúc hiệu lực hoặc kỳ quyết toán. |
| 5 | `So_Don_Hop_Le` | `int(11)` | NO | `0` | — | Tổng số đơn hợp lệ trong kỳ quyết toán hoa hồng. |
| 6 | `Tong_Thu_Hop_Le` | `decimal(14,2)` | NO | `0.00` | — | Tổng số tiền thu hợp lệ trong kỳ quyết toán (VNĐ). |
| 7 | `Tong_Hoan_Thuc_Te` | `decimal(14,2)` | NO | `0.00` | — | Tổng số tiền hoàn thực tế trong kỳ quyết toán (VNĐ). |
| 8 | `Doanh_Thu_Thuan` | `decimal(14,2)` | NO | `0.00` | — | Doanh thu thuần làm cơ sở tính hoa hồng sau giảm trừ (VNĐ). |
| 9 | `Co_So_Tinh_Hoa_Hong` | `decimal(14,2)` | NO | `0.00` | — | Cơ sở tính hoa hồng quy định trong hợp đồng đối tác. |
| 10 | `Tong_Hoa_Hong_Phai_Quyet_Toan` | `decimal(14,2)` | NO | `0.00` | — | Tổng tiền hoa hồng phải quyết toán trong kỳ (VNĐ). |
| 11 | `Trang_Thai` | `enum('nhap','cho_xac_nhan_chi','da_quyet_toan','da_huy')` | NO | `'nhap'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 12 | `Ma_Chung_Tu_Chuyen_Tien` | `varchar(100)` | YES | `NULL` | — | Mã chứng từ chuyển khoản thanh toán quyết toán hoa hồng. |
| 13 | `Ngay_Xac_Nhan_Chuyen_Tien` | `datetime` | YES | `NULL` | — | Thời điểm xác nhận đã chuyển tiền quyết toán hoa hồng. |
| 14 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 15 | `Ma_Nguoi_Tao` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người dùng/quản trị viên khởi tạo bản ghi. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 16 | `Ma_Nguoi_Xac_Nhan` | `int(11)` | YES | `NULL` | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người xác nhận giao dịch/quyết toán. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 17 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |
| 18 | `Ngay_Cap_Nhat` | `datetime` | NO | `current_timestamp()` | — | Thời điểm cập nhật bản ghi gần nhất. |

#### Bảng `chi_tiet_quyet_toan_hoa_hong`

- **Phân loại:** `Core Business/Domain` | **Số bản ghi sống:** `0` | **Số cột:** `12` | **Indexes:** `4` | **PK:** `Ma_Chi_Tiet` | **UNIQUE:** `Active_Booking_Lock` | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Chi tiết từng đơn đặt phòng được tổng hợp vào kỳ quyết toán hoa hồng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Chi_Tiet` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính dòng chi tiết quyết toán hoa hồng. |
| 2 | `Ma_Ky_Quyet_Toan` | `int(11)` | NO | NULL | FK → `ky_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | Khóa chính/khóa ngoại kỳ quyết toán hoa hồng. |
| 3 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 4 | `Active_Booking_Lock` | `int(11)` | YES | `NULL` | UNIQUE | Cờ khóa bảo vệ đơn đang hoạt động khỏi thao tác trùng lặp. |
| 5 | `Ty_Le_Hoa_Hong_Snapshot` | `decimal(5,2)` | NO | NULL | — | Tỷ lệ hoa hồng được chụp cố định tại thời điểm tạo đơn (%). |
| 6 | `Tien_Thu_Hop_Le` | `decimal(14,2)` | NO | `0.00` | — | Tổng số tiền thu hợp lệ của đơn dùng đối soát (VNĐ). |
| 7 | `Tien_Hoan_Thuc_Te` | `decimal(14,2)` | NO | `0.00` | — | Tổng số tiền đã hoàn thực tế của đơn (VNĐ). |
| 8 | `Doanh_Thu_Thuan` | `decimal(14,2)` | NO | `0.00` | — | Doanh thu thuần làm cơ sở tính hoa hồng sau giảm trừ (VNĐ). |
| 9 | `Co_So_Tinh` | `decimal(14,2)` | NO | `0.00` | — | Cơ sở tính toán hoa hồng (ví dụ: tổng tiền chưa VAT hoặc thực thu). |
| 10 | `Tien_Hoa_Hong_Quyet_Toan` | `decimal(14,2)` | NO | `0.00` | — | Tiền hoa hồng chốt đưa vào kỳ quyết toán (VNĐ). |
| 11 | `Trang_Thai_Hieu_Luc` | `enum('hieu_luc','da_thu_hoi')` | NO | `'hieu_luc'` | — | Trạng thái hiệu lực của cấu hình hoa hồng. |
| 12 | `Ngay_Tao` | `datetime` | NO | `current_timestamp()` | — | Thời điểm khởi tạo bản ghi. |

#### Bảng `lich_su_quyet_toan_hoa_hong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `9` | **Indexes:** `3` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Nhật ký chuyển trạng thái và xác nhận chứng từ thanh toán kỳ quyết toán hoa hồng.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Ky_Quyet_Toan` | `int(11)` | NO | NULL | FK → `ky_quyet_toan_hoa_hong.Ma_Ky_Quyet_Toan` | Khóa chính/khóa ngoại kỳ quyết toán hoa hồng. |
| 3 | `Hanh_Dong` | `varchar(50)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 4 | `Trang_Thai_Cu` | `varchar(30)` | YES | `NULL` | — | Trạng thái trước khi chuyển đổi. |
| 5 | `Trang_Thai_Moi` | `varchar(30)` | NO | NULL | — | Trạng thái mới sau khi chuyển đổi. |
| 6 | `Ma_Chung_Tu` | `varchar(100)` | YES | `NULL` | — | Số/mã chứng từ tài chính. |
| 7 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người thực hiện thao tác kiểm toán. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 8 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 9 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

### Domain 7: Nhật ký Kiểm toán, Tác vụ Giữ phòng & Hỗ trợ Vận hành

- **Mô tả:** Các bảng kiểm toán và vận hành hệ thống: nhật ký giữ phòng/nhả giữ chỗ, lịch sử chạy Windows Task Scheduler, phân loại môi trường dữ liệu, kiểm duyệt khách sạn/loại phòng, chính sách thanh toán, hỗ trợ đơn và log email.
- **Sơ đồ ERD:** [`images/erd_07_audit_scheduler_support.png`](./images/erd_07_audit_scheduler_support.png) | [`images/erd_07_audit_scheduler_support.svg`](./images/erd_07_audit_scheduler_support.svg) | Nguồn: [`sources/erd_07_audit_scheduler_support.mmd`](./sources/erd_07_audit_scheduler_support.mmd), [`sources/erd_07_audit_scheduler_support.dbml`](./sources/erd_07_audit_scheduler_support.dbml)

#### Bảng `lich_su_giu_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `185` | **Số cột:** `13` | **Indexes:** `3` | **PK:** `Ma_Log_Giu_Phong` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký chi tiết các sự kiện giữ chỗ (hold), gia hạn và giải phóng phòng hết hạn.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Log_Giu_Phong` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký sự kiện giữ phòng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh loại phòng. |
| 5 | `So_Luong_Phong` | `int(11)` | NO | `1` | — | Số lượng phòng đặt cho loại phòng này. |
| 6 | `Hanh_Dong` | `enum('hold_created','hold_confirmed','hold_expired_released','hold_cancelled_released','hold_release_blocked')` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 7 | `Thoi_Han_Giu_Cho` | `datetime` | YES | `NULL` | — | Thời điểm hết hạn giữ phòng chờ thanh toán. |
| 8 | `Trang_Thai_Truoc` | `varchar(40)` | YES | `NULL` | — | Trạng thái trước thao tác kiểm toán. |
| 9 | `Trang_Thai_Sau` | `varchar(40)` | NO | NULL | — | Trạng thái sau thao tác kiểm toán. |
| 10 | `Nguoi_Thuc_Hien` | `int(11)` | YES | `NULL` | — | Mã người thực hiện thao tác. |
| 11 | `Vai_Tro_Thuc_Hien` | `varchar(50)` | NO | `'system'` | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 12 | `Ghi_Chu` | `varchar(255)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 13 | `Thoi_Diem` | `datetime` | NO | `current_timestamp()` | — | Thời điểm phát sinh sự kiện. |

#### Bảng `lich_su_chay_tac_vu_giu_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `1,135` | **Số cột:** `9` | **Indexes:** `2` | **PK:** `Ma_Lan_Chay` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký thực thi tác vụ tự động nhả giữ chỗ (Windows Task Scheduler `\BookingOne_ReleaseExpiredHolds`, mỗi 5 phút).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lan_Chay` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính mỗi lần thực thi tác vụ tự động giải phóng giữ chỗ. |
| 2 | `Nguon_Kich_Hoat` | `varchar(50)` | NO | `'cli_scheduler'` | — | Nguồn kích hoạt tác vụ giữ phòng (windows_task_scheduler, cli, web). |
| 3 | `Thoi_Gian_Bat_Dau` | `datetime` | NO | NULL | — | Thời điểm bắt đầu thực thi tác vụ giữ phòng. |
| 4 | `Thoi_Gian_Ket_Thuc` | `datetime` | YES | `NULL` | — | Thời điểm kết thúc thực thi tác vụ giữ phòng. |
| 5 | `Trang_Thai` | `enum('running','completed','skipped_locked','failed')` | NO | `'running'` | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 6 | `So_Don_Quet` | `int(11)` | NO | `0` | — | Tổng số đơn được tác vụ giữ phòng kiểm tra trong lần chạy. |
| 7 | `So_Don_Giai_Phong` | `int(11)` | NO | `0` | — | Số lượng đơn hết hạn đã được tác vụ giải phóng trong lần chạy. |
| 8 | `So_Phong_Giai_Phong` | `int(11)` | NO | `0` | — | Tổng số phòng được hoàn trả về kho trống trong lần chạy tác vụ. |
| 9 | `Chi_Tiet_Loi` | `text` | YES | `NULL` | — | Thông tin chi tiết nhật ký chạy hoặc mô tả lỗi kỹ thuật. |

#### Bảng `lich_su_phan_loai_du_lieu`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `242` | **Số cột:** `12` | **Indexes:** `3` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký kiểm toán quá trình phân loại môi trường dữ liệu (operational vs demo/seed/test).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `bigint(20) unsigned` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Loai_Doi_Tuong` | `varchar(24)` | NO | NULL | — | Loại thực thể bị tác động trong nhật ký phân loại dữ liệu. |
| 3 | `Ma_Doi_Tuong` | `bigint(20) unsigned` | NO | NULL | — | Mã định danh bản ghi đối tượng trong nhật ký phân loại dữ liệu. |
| 4 | `Nguon_Cu` | `varchar(32)` | YES | `NULL` | — | Nguồn dữ liệu trước khi chuẩn hóa. |
| 5 | `Nguon_Moi` | `varchar(32)` | YES | `NULL` | — | Nguồn dữ liệu sau khi chuẩn hóa. |
| 6 | `Moi_Truong_Cu` | `varchar(24)` | YES | `NULL` | — | Nhãn phân loại môi trường dữ liệu trước khi thay đổi. |
| 7 | `Moi_Truong_Moi` | `varchar(24)` | YES | `NULL` | — | Nhãn phân loại môi trường dữ liệu sau khi thay đổi. |
| 8 | `Trang_Thai_Cu` | `varchar(24)` | YES | `NULL` | — | Trạng thái trước khi chuyển đổi. |
| 9 | `Trang_Thai_Moi` | `varchar(24)` | YES | `NULL` | — | Trạng thái mới sau khi chuyển đổi. |
| 10 | `Ly_Do` | `varchar(255)` | NO | NULL | — | Lý do thực hiện thao tác/thay đổi. |
| 11 | `Nguoi_Thuc_Hien` | `int(11)` | YES | `NULL` | — | Mã người thực hiện thao tác. |
| 12 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

#### Bảng `lich_su_kiem_duyet_khachsan`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `10` | **Số cột:** `9` | **Indexes:** `3` | **PK:** `Ma_Kiem_Duyet` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Nhật ký kiểm duyệt hồ sơ khách sạn (duyệt hiển thị, ẩn danh mục, từ chối).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Kiem_Duyet` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký kiểm duyệt. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | FK → `khachsan.Ma_Khach_San` | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Ma_Nguoi_Duyet` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã quản trị viên phê duyệt. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 4 | `Hanh_Dong` | `enum('approved','rejected','need_info')` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 5 | `Trang_Thai_Truoc` | `varchar(30)` | NO | NULL | — | Trạng thái trước thao tác kiểm toán. |
| 6 | `Trang_Thai_Sau` | `varchar(30)` | NO | NULL | — | Trạng thái sau thao tác kiểm toán. |
| 7 | `Da_Xac_Minh_Thuc_Te` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận khách sạn/dữ liệu đã được xác minh thực tế. |
| 8 | `Ly_Do` | `text` | NO | NULL | — | Lý do thực hiện thao tác/thay đổi. |
| 9 | `Ngay_Xu_Ly` | `datetime` | NO | `current_timestamp()` | — | Thời điểm xử lý yêu cầu/hoàn tiền. |

#### Bảng `lich_su_kiem_duyet_loai_phong`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `124` | **Số cột:** `14` | **Indexes:** `3` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký kiểm duyệt hạng phòng (thông số, hình ảnh, quyền mở bán).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Loai_Phong` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh loại phòng. |
| 3 | `Ma_Khach_San` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 4 | `Ten_Loai_Phong` | `varchar(150)` | NO | NULL | — | Tên hạng phòng/loại phòng. |
| 5 | `Hanh_Dong` | `varchar(40)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 6 | `Trang_Thai_Truoc` | `varchar(30)` | YES | `NULL` | — | Trạng thái trước thao tác kiểm toán. |
| 7 | `Trang_Thai_Sau` | `varchar(30)` | NO | NULL | — | Trạng thái sau thao tác kiểm toán. |
| 8 | `Nguon_Du_Lieu` | `varchar(500)` | YES | `NULL` | — | Nguồn gốc xuất xứ dữ liệu (operational, seed, crawl, migration...). |
| 9 | `Xac_Nhan_Thong_So` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận thông số kỹ thuật loại phòng đã kiểm duyệt. |
| 10 | `Xac_Nhan_Quyen_Hinh_Anh` | `tinyint(1)` | NO | `0` | — | Cờ xác nhận quyền sử dụng hình ảnh hợp pháp khi kiểm duyệt. |
| 11 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | — | Mã người thực hiện thao tác kiểm toán. |
| 12 | `Vai_Tro_Thuc_Hien` | `varchar(40)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 13 | `Ghi_Chu` | `text` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 14 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

#### Bảng `lich_su_chinh_sach_thanh_toan`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `9` | **Indexes:** `2` | **PK:** `Ma_Lich_Su` | **UNIQUE:** — | **Physical FKs:** `0`
- **Vai trò nghiệp vụ:** Nhật ký thay đổi và phê duyệt chính sách đặt cọc/thanh toán của khách sạn.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Lich_Su` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi lịch sử/kiểm toán. |
| 2 | `Ma_Khach_San` | `int(11)` | NO | NULL | — | Khóa chính/khóa ngoại định danh khách sạn. |
| 3 | `Hanh_Dong` | `varchar(40)` | NO | NULL | — | Loại hành động kiểm toán/nghiệp vụ được thực hiện. |
| 4 | `Chinh_Sach_Truoc` | `text` | YES | `NULL` | — | Nội dung/loại chính sách trước khi thay đổi. |
| 5 | `Chinh_Sach_Sau` | `text` | NO | NULL | — | Nội dung/loại chính sách sau khi thay đổi. |
| 6 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | — | Mã người thực hiện thao tác kiểm toán. |
| 7 | `Vai_Tro_Thuc_Hien` | `varchar(40)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 8 | `Ghi_Chu` | `varchar(500)` | YES | `NULL` | — | Ghi chú nghiệp vụ bổ sung. |
| 9 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

#### Bảng `lich_su_ho_tro_don`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `0` | **Số cột:** `15` | **Indexes:** `3` | **PK:** `Ma_Ho_Tro` | **UNIQUE:** — | **Physical FKs:** `2`
- **Vai trò nghiệp vụ:** Nhật ký can thiệp hỗ trợ đơn hàng từ đội vận hành (đổi ngày, xác nhận khách sạn, điều chỉnh giá).

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Ho_Tro` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký hỗ trợ đơn hàng. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Ma_Nguoi_Thuc_Hien` | `int(11)` | NO | NULL | FK → `nguoidung.Ma_Nguoi_Dung` | Mã người thực hiện thao tác kiểm toán. (Tham chiếu `nguoidung.Ma_Nguoi_Dung`). |
| 4 | `Vai_Tro_Thuc_Hien` | `varchar(30)` | NO | NULL | — | Vai trò của người thực hiện thao tác kiểm toán. |
| 5 | `Thao_Tac` | `enum('cancel','change_date')` | NO | NULL | — | Loại thao tác quản trị được ghi nhận. |
| 6 | `Ngay_Nhan_Truoc` | `date` | YES | `NULL` | — | Ngày nhận phòng trước khi hỗ trợ đổi lịch. |
| 7 | `Ngay_Tra_Truoc` | `date` | YES | `NULL` | — | Ngày trả phòng trước khi hỗ trợ đổi lịch. |
| 8 | `Ngay_Nhan_Sau` | `date` | YES | `NULL` | — | Ngày nhận phòng sau khi hỗ trợ đổi lịch. |
| 9 | `Ngay_Tra_Sau` | `date` | YES | `NULL` | — | Ngày trả phòng sau khi hỗ trợ đổi lịch. |
| 10 | `Tong_Tien_Truoc` | `decimal(12,2)` | NO | `0.00` | — | Tổng tiền đơn hàng trước khi điều chỉnh hỗ trợ (VNĐ). |
| 11 | `Tong_Tien_Sau` | `decimal(12,2)` | NO | `0.00` | — | Tổng tiền đơn hàng sau khi điều chỉnh hỗ trợ (VNĐ). |
| 12 | `Chenh_Lech_Tien` | `decimal(12,2)` | NO | `0.00` | — | Số tiền chênh lệch phát sinh sau điều chỉnh (VNĐ). |
| 13 | `Da_Thanh_Toan` | `decimal(12,2)` | NO | `0.00` | — | Số tiền hoặc trạng thái đã thanh toán. |
| 14 | `Ly_Do` | `text` | NO | NULL | — | Lý do thực hiện thao tác/thay đổi. |
| 15 | `Ngay_Thuc_Hien` | `datetime` | NO | `current_timestamp()` | — | Thời điểm thực hiện thao tác kiểm toán. |

#### Bảng `email_log`

- **Phân loại:** `Audit/History/Security/Ops` | **Số bản ghi sống:** `14` | **Số cột:** `9` | **Indexes:** `3` | **PK:** `Ma_Email_Log` | **UNIQUE:** `Khoa_Chong_Trung` | **Physical FKs:** `1`
- **Vai trò nghiệp vụ:** Nhật ký gửi email thông báo hệ thống (xác nhận đơn, hủy đơn, đặt lại mật khẩu) kèm trạng thái và lỗi.

| # | Tên cột | Kiểu dữ liệu | Null | Mặc định | Khóa / Ràng buộc | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- | :--- | :--- |
| 1 | `Ma_Email_Log` | `int(11)` | NO | NULL | **PK**, AI | Khóa chính bản ghi nhật ký gửi email. |
| 2 | `Ma_Dat_Phong` | `int(11)` | NO | NULL | FK → `datphong.Ma_Dat_Phong` | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 3 | `Loai_Email` | `varchar(40)` | NO | `'booking_created'` | — | Phân loại mẫu email gửi đi (xác nhận đơn, hủy đơn, quên mật khẩu...). |
| 4 | `Khoa_Chong_Trung` | `varchar(120)` | NO | NULL | UNIQUE | Khóa nghiệp vụ chống tạo bản ghi trùng lặp. |
| 5 | `Email_Nhan` | `varchar(150)` | NO | NULL | — | Địa chỉ email người nhận thông báo. |
| 6 | `Tieu_De` | `varchar(255)` | NO | NULL | — | Tiêu đề email, đánh giá hoặc bài viết cẩm nang. |
| 7 | `Trang_Thai` | `enum('sent','failed','skipped')` | NO | NULL | — | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 8 | `Thong_Bao_Loi` | `varchar(500)` | YES | `NULL` | — | Thông báo lỗi trả về từ máy chủ SMTP hoặc cổng thanh toán. |
| 9 | `Ngay_Gui` | `datetime` | NO | `current_timestamp()` | — | Thời điểm gửi email hoặc gửi hồ sơ hợp tác. |

## 5. Đặc tả 3 Physical SQL Views

- **Sơ đồ phụ thuộc View:** [`images/erd_08_views_dependency.png`](./images/erd_08_views_dependency.png) | [`images/erd_08_views_dependency.svg`](./images/erd_08_views_dependency.svg)

### View `view_datphong_gan_day`

- **Mô tả nghiệp vụ:** VIEW tổng hợp danh sách đơn đặt phòng gần đây nhất kèm tên khách sạn (JOIN `datphong` & `khachsan`).
- **Bảng cơ sở phụ thuộc:** `datphong`, `khachsan` | **Số cột đầu ra:** `12`

| # | Tên cột đầu ra | Kiểu dữ liệu | Null | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- |
| 1 | `Ma_Dat_Phong` | `int(11)` | NO | Khóa chính/khóa ngoại định danh đơn đặt phòng. |
| 2 | `Ma_Don_Dat_Phong` | `varchar(50)` | NO | Mã đơn đặt phòng công khai hiển thị cho khách hàng (ví dụ: BK...). |
| 3 | `Ten_Nguoi_Lien_He` | `varchar(100)` | NO | Họ tên người liên hệ của đơn đặt phòng. |
| 4 | `Email_Lien_He` | `varchar(100)` | YES | Địa chỉ email người liên hệ đặt phòng. |
| 5 | `So_Dien_Thoai_Lien_He` | `varchar(20)` | NO | Số điện thoại liên hệ của đơn đặt phòng. |
| 6 | `Ten_Khach_San` | `varchar(200)` | NO | Tên khách sạn. |
| 7 | `Ngay_Nhan_Phong` | `date` | NO | Ngày nhận phòng (Check-in) của đơn đặt phòng. |
| 8 | `Ngay_Tra_Phong` | `date` | NO | Ngày trả phòng (Check-out) của đơn đặt phòng. |
| 9 | `Tong_Tien` | `decimal(12,2)` | YES | Tổng giá trị thanh toán cuối cùng của đơn đặt phòng (VNĐ). |
| 10 | `Trang_Thai_Dat_Phong` | `enum('cho_xac_nhan','da_xac_nhan','da_nhan_phong','da_tra_phong','da_huy')` | YES | Trạng thái vòng đời đơn đặt phòng (cho_xac_nhan, da_xac_nhan, da_nhan_phong, da_tra_phong, da_huy...). |
| 11 | `Trang_Thai_Thanh_Toan` | `enum('chua_thanh_toan','cho_xac_nhan_coc','dat_coc','da_thanh_toan','that_bai','hoan_tien')` | YES | Trạng thái thanh toán của đơn (chua_thanh_toan, da_coc, da_thanh_toan, hoan_tien...). |
| 12 | `Ngay_Tao` | `datetime` | YES | Thời điểm khởi tạo bản ghi. |

<details>
<summary>Định nghĩa SQL gốc của <code>view_datphong_gan_day</code></summary>

```sql
select `dp`.`Ma_Dat_Phong` AS `Ma_Dat_Phong`,`dp`.`Ma_Don_Dat_Phong` AS `Ma_Don_Dat_Phong`,`dp`.`Ten_Nguoi_Lien_He` AS `Ten_Nguoi_Lien_He`,`dp`.`Email_Lien_He` AS `Email_Lien_He`,`dp`.`So_Dien_Thoai_Lien_He` AS `So_Dien_Thoai_Lien_He`,`ks`.`Ten_Khach_San` AS `Ten_Khach_San`,`dp`.`Ngay_Nhan_Phong` AS `Ngay_Nhan_Phong`,`dp`.`Ngay_Tra_Phong` AS `Ngay_Tra_Phong`,`dp`.`Tong_Tien` AS `Tong_Tien`,`dp`.`Trang_Thai_Dat_Phong` AS `Trang_Thai_Dat_Phong`,`dp`.`Trang_Thai_Thanh_Toan` AS `Trang_Thai_Thanh_Toan`,`dp`.`Ngay_Tao` AS `Ngay_Tao` from (`ql_datphongkhachsan`.`datphong` `dp` join `ql_datphongkhachsan`.`khachsan` `ks` on(`dp`.`Ma_Khach_San` = `ks`.`Ma_Khach_San`)) order by `dp`.`Ngay_Tao` desc
```

</details>

### View `view_doanh_thu_ngay`

- **Mô tả nghiệp vụ:** VIEW thống kê số giao dịch và tổng doanh thu thanh toán thành công theo từng ngày (GROUP BY `thanhtoan`).
- **Bảng cơ sở phụ thuộc:** `thanhtoan` | **Số cột đầu ra:** `3`

| # | Tên cột đầu ra | Kiểu dữ liệu | Null | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- |
| 1 | `Ngay` | `date` | YES | Ngày áp dụng tồn phòng hoặc ngày thống kê doanh thu. |
| 2 | `So_Giao_Dich` | `bigint(21)` | NO | Tổng số giao dịch thanh toán thành công trong ngày. |
| 3 | `Doanh_Thu` | `decimal(34,2)` | YES | Tổng doanh thu thanh toán thành công trong ngày (VNĐ). |

<details>
<summary>Định nghĩa SQL gốc của <code>view_doanh_thu_ngay</code></summary>

```sql
select cast(`ql_datphongkhachsan`.`thanhtoan`.`Ngay_Thanh_Toan` as date) AS `Ngay`,count(`ql_datphongkhachsan`.`thanhtoan`.`Ma_Thanh_Toan`) AS `So_Giao_Dich`,sum(`ql_datphongkhachsan`.`thanhtoan`.`So_Tien`) AS `Doanh_Thu` from `ql_datphongkhachsan`.`thanhtoan` where `ql_datphongkhachsan`.`thanhtoan`.`Trang_Thai` = 'thanh_cong' group by cast(`ql_datphongkhachsan`.`thanhtoan`.`Ngay_Thanh_Toan` as date)
```

</details>

### View `view_khachsan_gia_thap_nhat`

- **Mô tả nghiệp vụ:** VIEW danh mục khách sạn kèm tỉnh thành và mức giá phòng thấp nhất hiện hành theo quy tắc BL-05 (`khachsan`, `tinh_thanh`, `loai_phong`, `gia_phong`).
- **Bảng cơ sở phụ thuộc:** `khachsan`, `tinh_thanh`, `loai_phong`, `gia_phong` | **Số cột đầu ra:** `11`

| # | Tên cột đầu ra | Kiểu dữ liệu | Null | Ý nghĩa nghiệp vụ |
| :-: | :--- | :--- | :-: | :--- |
| 1 | `Ma_Khach_San` | `int(11)` | NO | Khóa chính/khóa ngoại định danh khách sạn. |
| 2 | `Ten_Khach_San` | `varchar(200)` | NO | Tên khách sạn. |
| 3 | `Slug` | `varchar(220)` | NO | Định danh URL thân thiện SEO (duy nhất). |
| 4 | `Dia_Chi` | `varchar(255)` | NO | Địa chỉ chi tiết của khách sạn/đối tác. |
| 5 | `So_Sao` | `int(11)` | YES | Hạng sao tiêu chuẩn của khách sạn (1 đến 5 sao). |
| 6 | `Diem_Danh_Gia` | `decimal(3,1)` | YES | Điểm đánh giá trung bình (thang 5 hoặc thang 10). |
| 7 | `So_Luong_Danh_Gia` | `int(11)` | YES | Tổng số đánh giá hợp lệ của khách sạn. |
| 8 | `Noi_Bat` | `tinyint(4)` | YES | Cờ đánh dấu nổi bật hiển thị ưu tiên trên trang chủ. |
| 9 | `Trang_Thai` | `enum('active','inactive','pending','reference')` | YES | Trạng thái hiện tại của bản ghi theo vòng đời nghiệp vụ. |
| 10 | `Ten_Tinh_Thanh` | `varchar(100)` | NO | Tên tỉnh/thành phố. |
| 11 | `Gia_Thap_Nhat` | `decimal(12,2)` | YES | Mức giá phòng thấp nhất hiện hành của khách sạn theo quy tắc BL-05 (VNĐ). |

<details>
<summary>Định nghĩa SQL gốc của <code>view_khachsan_gia_thap_nhat</code></summary>

```sql
select `ks`.`Ma_Khach_San` AS `Ma_Khach_San`,`ks`.`Ten_Khach_San` AS `Ten_Khach_San`,`ks`.`Slug` AS `Slug`,`ks`.`Dia_Chi` AS `Dia_Chi`,`ks`.`So_Sao` AS `So_Sao`,`ks`.`Diem_Danh_Gia` AS `Diem_Danh_Gia`,`ks`.`So_Luong_Danh_Gia` AS `So_Luong_Danh_Gia`,`ks`.`Noi_Bat` AS `Noi_Bat`,`ks`.`Trang_Thai` AS `Trang_Thai`,`tt`.`Ten_Tinh_Thanh` AS `Ten_Tinh_Thanh`,case when `ks`.`Trang_Thai` = 'active' then (select min(case when `gp`.`Gia_Khuyen_Mai` is not null and `gp`.`Gia_Khuyen_Mai` > 0 and `gp`.`Gia_Khuyen_Mai` < `gp`.`Gia_Moi_Dem` then `gp`.`Gia_Khuyen_Mai` else `gp`.`Gia_Moi_Dem` end) from (`ql_datphongkhachsan`.`loai_phong` `lp` join `ql_datphongkhachsan`.`gia_phong` `gp` on(`gp`.`Ma_Loai_Phong` = `lp`.`Ma_Loai_Phong`)) where `lp`.`Ma_Khach_San` = `ks`.`Ma_Khach_San` and `lp`.`Trang_Thai` = 'active' and `gp`.`Trang_Thai` = 'active' and `gp`.`Gia_Moi_Dem` > 0 and (coalesce(`ks`.`An_Danh_Muc_Chinh`,0) = 1 or coalesce(`gp`.`Nguon_Cap_Nhat`,'legacy_seed') <> 'legacy_seed') and `gp`.`Ngay_Ap_Dung` = (select max(`gp2`.`Ngay_Ap_Dung`) from `ql_datphongkhachsan`.`gia_phong` `gp2` where `gp2`.`Ma_Loai_Phong` = `lp`.`Ma_Loai_Phong` and `gp2`.`Trang_Thai` = 'active' and `gp2`.`Gia_Moi_Dem` > 0 and (coalesce(`ks`.`An_Danh_Muc_Chinh`,0) = 1 or coalesce(`gp2`.`Nguon_Cap_Nhat`,'legacy_seed') <> 'legacy_seed') and `gp2`.`Ngay_Ap_Dung` <= curdate())) else NULL end AS `Gia_Thap_Nhat` from (`ql_datphongkhachsan`.`khachsan` `ks` join `ql_datphongkhachsan`.`tinh_thanh` `tt` on(`ks`.`Ma_Tinh_Thanh` = `tt`.`Ma_Tinh_Thanh`))
```

</details>
