# HANDOFF — BookingOne (Chốt Vận hành & Bảo vệ Đồ án BC167)

## 1. Trạng thái
- **Hệ thống chính:** `D:\Do_An_Tot_Nghiep\BookingOne` (Apache `:80`, MariaDB `:3306` DB `ql_datphongkhachsan` gồm `60` bảng vật lý + `3` view, Flask AI `:5000`, đồng bộ `+07:00`).
- **Kết luận 2 nhóm (`AUDIT_APPROVED` `20/20`, `0 FAIL`, `0 NOT_VERIFIED`, `auditor_zero_db_mutation=true`):** Nhóm A = **`READY_FOR_THESIS_DEFENSE_WITH_DOCUMENTED_LOCAL_LIMITATIONS`** (`0` chặn đồ án); Nhóm B = **`COMMERCIAL_GOLIVE_BLOCKED`** (`10` chặn thương mại giảm từ `14`, `commercial_verified=0đ`, `VNPAY_ALLOW_PRODUCTION=0`).
- **Git & Báo cáo duy nhất BC167:** Nhánh `main`, commit nội bộ sạch (`0` remote, `0` bí mật/PII, `0` BOM), siêu dữ liệu commit lưu tại `scratch/bc167/agent07/git_commit_bc167.json`. PDF báo cáo duy nhất: `D:\Do_An_Tot_Nghiep\tổng hợp các thống kê báo cáo\167_Swarm_Kich_Hoat_Van_Hanh_Theo_Phe_Duyet_Va_Chot_Phien_Ban_Bao_Ve_BookingOne.pdf`.

## 2. Đã xong
- **Thực thi 5 hạng mục Chủ dự án phê duyệt (BC167 Phase D–G):**
  - `OA-01 = LIVE_APPLY_NOOP`: `\BookingOne_ExtendRollingCalendar` (`Ready`, `--apply --acquire-lock --days=365 --max-rows=3000 --room-types=1,2,3,4,5,6`, Run 1/2 `RC=0`, phủ `365d` `2026-12-05..2027-12-04`, `2027-12-05=NULL`).
  - `OA-03 = PASS_DEPLOYED_DATA`: Đóng kiểm toán `#465 -> da_huy`, `TX #401 -> that_bai`, trả tồn `PHONG_TON #835 = 4/0/0/0/4`, `HUY_DATPHONG #150` (`0đ`), `LICH_SU_GIU_PHONG #276`, `HOA_HONG_DON #41787 -> da_huy_hoac_hoan` (lặp lại `409`).
  - `OA-02 = LIVE_APPLY_NOOP`: `\BookingOne_ReleaseExpiredHolds` bật **sau `OA-03`** (`Ready`, `--apply --acquire-lock --max-orders=50 --source=windows_task_scheduler`), quét sống `PT5M` đều `completed`, bảo toàn `#429` (`paid_protected=1`).
  - `OA-07 = NEED_OWNER_CONFIRMATION`: Giữ nguyên 100% đơn `#3/#4` & `TX #3/#4` (`cash`, `5.280.000đ`) vì thiếu xác nhận trực tiếp từ Chủ dự án về việc không thu tiền mặt ngoài hệ thống.
  - `OA-13 = PASS_DEPLOYED_DATA`: Đóng kiểm toán tư vấn `#62/#63/#64` & dịch vụ `#18 -> tu_choi`, `3` bản ghi `LICH_SU_YEU_CAU_DAT_PHONG`, `0` email (`EMAIL_LOG=14`).
- **Tài chính, Cảnh báo, Bảo mật & Tài liệu phát hành:** Đối soát `6/6` phạm vi & `18/18` export (`operational`: GMV `15.740.000đ`, Net Paid `5.378.000đ`, Receivable `10.362.000đ = 3.388.000đ + 6.974.000đ`); cảnh báo sống Admin Tổng `15->13`, Operator `9->7`, Hotel Admin `7->6`; hồi quy `177/177 PASS` + `pytest 47/47` + `10/10` ảnh PII-masked; phát hành `docs/RELEASE_GUIDE_BOOKINGONE_BC167.md`, `docs/release_manifest_bc167.json` (giữ nguyên `docs/AI_THESIS_ALIGNMENT_BC166.md`), backup ACL `backups/bc167_before_owner_approved_operations/backup_manifest_bc167.json`.

## 3. Bước tiếp theo
- **Hoàn thiện Khóa luận tốt nghiệp:** Dùng `docs/RELEASE_GUIDE_BOOKINGONE_BC167.md` & `docs/AI_THESIS_ALIGNMENT_BC166.md` cập nhật chương Thiết kế (UML 4 vai trò, Activity, Sequence `#96`/VNPAY IPN, ERD `60` bảng vật lý = `39` lõi + `21` kiểm toán/hỗ trợ + `3` view) và chương Thực nghiệm (`4_DangXuanDuc.docx`).
- **Slide & Diễn tập bảo vệ:** Dựng slide từ mục 7–8 `docs/RELEASE_GUIDE_BOOKINGONE_BC167.md` + `10` ảnh PII-masked BC167, diễn tập demo 4 vai trò (`10–12` phút), giữ nguyên `#2/#3/#4/#427/#429`.

## 4. Chờ chủ dự án quyết định
- **Xác nhận `OA-07` (`NEED_OWNER_CONFIRMATION`):** Chủ dự án xác nhận bằng văn bản rằng `#3/#4` (`TX #3/#4` tiền mặt `5.280.000đ`) không thu tiền thực tế ngoài hệ thống nếu muốn đóng sổ qua `rejectManagedBooking()`.
- **`10/17` hạng mục chặn thương mại Go-Live còn lại (`owner_approval_matrix_bc167.json`):** `OA-04` (`#429`), `OA-06` (`#2`), `OA-07` (`#3/#4`), `OA-08` (Hợp đồng `0`), `OA-09` (Hoa hồng `0`), `OA-10` (`POL-02`), `OA-12` (`DOITAC #39`), `OA-14` (`16` ảnh bản quyền), `OA-16` (`VNPAY_ALLOW_PRODUCTION=0`), `OA-17` (SMTP/OAuth/Maps sản xuất & xoay vòng `SEC-01..SEC-07`).

## 5. Bẫy đã gặp
- **ERD `35` vs `60` bảng:** BC166 Agent 08 chỉ băm tập con `35` bảng; CSDL thực tế `ql_datphongkhachsan` có đủ **`60` BASE TABLE + `3` VIEW** (`view_datphong_gan_day`, `view_doanh_thu_ngay`, `view_khachsan_gia_thap_nhat`) — phải dùng bộ `60+3` trong khóa luận.
- **Chống suy diễn `OA-07` & log cũ `OA-01`:** Không suy diễn `cho_thanh_toan` trong DB là bằng chứng không thu tiền mặt ngoài hệ thống (`OA-07` giữ `NEED_OWNER_CONFIRMATION`); `rolling_calendar_scheduler.log` có `4` dòng `key=value` cũ trước BC164 + `26/26` dòng JSONL mới hợp lệ; Flask `/api/price-model-status` cache đếm cũ `103` vs SQL `102` (tự cập nhật khi restart, `CHUA_DU_DU_LIEU` không đổi).
