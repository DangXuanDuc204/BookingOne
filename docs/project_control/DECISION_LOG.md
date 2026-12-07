# DECISION LOG — CÁC VẤN ĐỀ CẦN CHỦ DỰ ÁN QUYẾT ĐỊNH (CẬP NHẬT BC178)
- Cập nhật: `2026-12-07T23:12:00+07:00` (`bc178-qa-director`) | Không hỏi lại các quyết định đã phê duyệt (`OA-01`, `OA-02`, `OA-03`, `OA-13`).

## Quyết định đang chờ Chủ dự án (Open Owner Decisions)

### DEC-01 — OA-07: Đơn tiền mặt `#3` & `#4` (`TX #3/#4`, tổng `5.280.000đ`)
- **Trạng thái:** `NEED_OWNER_CONFIRMATION` (bảo toàn 100%, không tự động sửa đổi).
- **Khuyến nghị:** Chủ dự án xác nhận bằng văn bản trạng thái thu tiền mặt ngoài hệ thống nếu muốn đóng sổ.

### DEC-02 — Kích hoạt thương mại mã giảm giá, hạng thành viên & cổng thanh toán
- **Trạng thái:** `NEED_OWNER_DECISION` (`0` mã `DEMO10/15/20` active, `0/4` hạng thành viên active, `KHUYENMAI.Tu_Dong_Ap_Dung=0`, `VNPAY_ALLOW_PRODUCTION=0`).

### DEC-03 — VNPAY Sandbox QueryDR `code=99` & Public HTTPS IPN URL (`WR-BOOK-014` / `GATE 24/25`)
- **Trạng thái:** `BLOCKED_EXTERNAL` (đã xác minh cục bộ `VNP-GAP-01/02/04/05` qua 5 kịch bản MariaDB TX rollback: `RspCode=97`, `04`, `00->02`, `ResponseCode=24`, Criterion 9; `0` lần gọi lại QueryDR `99`).
- **Khuyến nghị:** Chủ dự án điền thông tin liên hệ + `TmnCode` 8 ký tự và gửi ticket sẵn sàng 100% tại `evidence/bc174/03_oauth_vnpay_audit/VNPAY_SANDBOX_SUPPORT_TICKET_VN.md`; cấu hình Named Tunnel/HTTPS domain khi cần kiểm thử S2S IPN live.

### DEC-04 — 11/12 Hạng mục chặn Thương mại hóa Go-Live (`GATE 42` / `COMM-01..12`)
- **Trạng thái:** `BLOCKED_EXTERNAL_COMMERCIAL_SCOPE` (`commercial_verified=0 VND`, `HOP_DONG_DOI_TAC=0`, `CAU_HINH_HOA_HONG=0`, `0/1.865` ảnh có hợp đồng bản quyền thương mại đối tác, chưa có pháp nhân/MOIT Nghị định 52/85/DPO chính thức/E-Invoice/tên miền/SSL).

### DEC-05 — Hồ sơ Học thuật `docs/thesis_final/` & Nghiệm thu Chủ dự án
- **Trạng thái:** `PAUSED` (`0` diff) | `owner_acceptance_status = PENDING_OWNER_REVIEW` | Xuất PDF 100% theo Mục XXXI: `PROHIBITED`.

### DEC-06 — 4 Yêu cầu Word `NEED_OWNER_DECISION` (bảo toàn nguyên vẹn mẫu số 145)
- `WR-SRCH-008`: Mua API bản đồ/định tuyến đường bộ thương mại (Google/Goong/VietMap) trên nền `W2-MAP-03` TTL cache hay giữ MapLibre + Haversine.
- `WR-NFR-009`: Quản trị chuỗi đa chi nhánh chuyên sâu (vượt ngoài `PHONG`/`admin/phong/` + 17 điểm PMS đã kiểm chứng live).
- `WR-NFR-010`: Tích hợp riêng ví MoMo/ZaloPay/cổng thẻ quốc tế ngoài VNPAY.
- `WR-NFR-011`: Native Mobile App, Chatbot AI hội thoại & OTA Channel Manager (Agoda/Booking.com/Traveloka).

## Nhật ký Quyết định Kỹ thuật Đã Đóng (BC171–BC178)
- **DEC-BC171-01..04:** Tích hợp `queryVnpayTransactionDr()`, chứng minh QueryDR `99` ngoại biên, bổ sung `statistical_reference_vnd` (`is_ml_prediction=false`), khóa chuẩn danh mục chức năng.
- **DEC-BC172-01..03:** Xác nhận 3 bộ tài liệu Word gốc `OWNER_ORIGINAL` (`145` yêu cầu nguyên tử), triển khai Waitress WSGI + bảo mật OWASP + tuân thủ cấm xuất PDF 100% khi còn blocker ngoại biên.
- **DEC-BC173..177:** Đóng `102/102` CSP nghiêm ngặt `script-src-attr 'none'`, hoàn thiện đa loại phòng `WR-BOOK-002`, bảng phòng vật lý `PHONG` + sơ đồ tầng/khu vực 2D, hàng đợi email bất đồng bộ (`BookingOne_ProcessEmailQueue`), mã hóa sao lưu `AES-256-GCM`, chuyển đổi 100% ảnh chụp thật Wikimedia Commons CC/PD + khóa HTTP `422` Guard 1E.
- **DEC-BC178-01 (Hoàn nguyên trung thực tọa độ `#257` & `#265`):** Kiểm định độc lập đa nguồn (Official Embed + Wikidata + OSM Overpass/Nominatim) giữ 7/9 nâng cấp Mường Thanh và hoàn nguyên trung thực `#257` Mường Thanh Grand Cửa Lò (lệch `1.658,9m`) & `#265` Mường Thanh Luxury Hà Nam (lệch `42,35km` + nằm nam Cầu Hồng Phú) sang `Toa_Do_Uoc_Luong=1` / `phuong_xa` → `283/296 (95,61%)` chính xác, `13` ước lượng.
- **DEC-BC178-02 (Hợp đồng sức chứa 4 trạng thái xuyên 8 tầng):** Loại bỏ hoàn toàn fallback `COALESCE` ngầm/mặc định `2`; thống nhất `VERIFIED_FIT / CONDITIONAL_FIT / UNKNOWN_CAPACITY / NOT_FIT` với độ khớp `7.578/7.578 (100%)` PHP==Python trên `1.263` phòng (`758 / 247 / 258`), chỉ mở đặt ngay khi `VERIFIED_FIT` & `mo_ban`.
- **DEC-BC178-03 (Chính sách `PHONG=0` & Nghiệm thu PMS 17 điểm live):** Xác minh đầy đủ 17 điểm PMS thực tế trên Chrome (đơn `#768`, phòng tạm `QA-101/102/201`) rồi dọn sạch khôi phục nguyên trạng `PHONG=0` (không để phòng ảo tồn dư).
- **DEC-BC178-04 (`WR-AUTH-006` Localhost Live vs Production External):** Xác nhận bằng chứng nhật ký `SECURITY_AUDIT_LOG #234` & `#266` cho 2 phiên đăng nhập Google OAuth RS256 JWKS thành công trên localhost; tách bạch trạng thái thành `LOCALHOST_VERIFIED_LIVE__PRODUCTION_BLOCKED_EXTERNAL`.
- **DEC-BC178-05 (Tách 3 tầng độ trễ AI & Tối ưu `W3-PERF-01`):** Tách rõ Tier 1 Cold / Tier 2 Warm / Tier 3 Waitress E2E; tối ưu truy vấn phản thực tế `H07` tăng tốc `24,68×` trên Waitress `:5000` (`351,43ms -> 14,24ms`; Warm `N=50` `p50=24,42ms / p95=45,30ms < 150ms PASS`).
- **DEC-BC178-06 (100% MapLibre GL JS & Ảnh thật 4 bảng):** Chuyển đổi màn hình cuối `hop-tac.php` sang MapLibre GL JS v4.7.1 (`0` Leaflet, `0` `maps.googleapis.com` trong CSP), thay toàn bộ `15` ảnh AI trong `TINH_THANH` (`23/23` thật), tách `bunk_bed/sofa_bed/extra_bed` & nâng cấp `family_suite` (`18` nhóm / `74` ảnh), khóa đối soát 3 chiều `1.865 == 1.865 == 1.865` (`v2.4-bc178`).
