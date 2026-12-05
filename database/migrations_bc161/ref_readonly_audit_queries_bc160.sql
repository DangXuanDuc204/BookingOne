-- BC160 Agent 04: STRICT READ-ONLY Audit Queries on ql_datphongkhachsan
-- ZERO WRITE STATEMENTS

SELECT '=== 1. PROD DB FINGERPRINT ===' AS section;
SELECT
    (SELECT COUNT(*) FROM DATPHONG) AS dp_cnt,
    (SELECT COALESCE(MAX(Ma_Dat_Phong),0) FROM DATPHONG) AS dp_max_id,
    (SELECT COALESCE(SUM(Tong_Tien),0) FROM DATPHONG) AS dp_sum_all,
    (SELECT COUNT(*) FROM THANHTOAN) AS tt_cnt,
    (SELECT COALESCE(MAX(Ma_Thanh_Toan),0) FROM THANHTOAN) AS tt_max_id,
    (SELECT COALESCE(SUM(So_Tien),0) FROM THANHTOAN) AS tt_sum_all,
    (SELECT COUNT(*) FROM HOA_HONG_DON) AS hhd_cnt,
    (SELECT COUNT(*) FROM CAU_HINH_HOA_HONG) AS chh_cnt,
    (SELECT COUNT(*) FROM HOANTIEN) AS ht_cnt,
    (SELECT COUNT(*) FROM KY_QUYET_TOAN_HOA_HONG) AS kqt_cnt,
    NOW() AS audit_ts,
    CURDATE() AS audit_date;

SELECT '=== 2. ALL 10 BC159 FINANCIAL NUMBERS ===' AS section;
-- 2a. Valid GMV & Booking breakdown
SELECT
    COUNT(*) AS total_bookings,
    SUM(CASE WHEN Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS valid_bookings,
    SUM(CASE WHEN Trang_Thai_Dat_Phong = 'da_huy' THEN 1 ELSE 0 END) AS cancelled_bookings,
    COALESCE(SUM(Tong_Tien), 0) AS gross_all_bookings,
    COALESCE(SUM(CASE WHEN Trang_Thai_Dat_Phong != 'da_huy' THEN Tong_Tien ELSE 0 END), 0) AS valid_gmv,
    COALESCE(SUM(CASE WHEN Trang_Thai_Dat_Phong = 'da_huy' THEN Tong_Tien ELSE 0 END), 0) AS cancelled_gmv
FROM DATPHONG;

-- 2b. THANHTOAN breakdown by Trang_Thai & Data Classification
SELECT
    tt.Trang_Thai,
    CASE
        WHEN COALESCE(tt.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh' THEN 'actual_commercial'
        WHEN COALESCE(tt.Moi_Truong_Du_Lieu,'') IN ('staging','test','simulation') OR COALESCE(tt.Nguon_Du_Lieu_Giao_Dich,'') IN ('test','fixture','simulation') THEN 'sandbox_test'
        ELSE 'historical_unverified'
    END AS data_class,
    COUNT(*) AS tx_cnt,
    COUNT(DISTINCT tt.Ma_Dat_Phong) AS distinct_bookings,
    COALESCE(SUM(tt.So_Tien), 0) AS sum_amount
FROM THANHTOAN tt
GROUP BY tt.Trang_Thai, data_class
ORDER BY tt.Trang_Thai, data_class;

-- 2c. THANHTOAN totals by Trang_Thai
SELECT
    Trang_Thai,
    COUNT(*) AS tx_cnt,
    COUNT(DISTINCT Ma_Dat_Phong) AS booking_cnt,
    COALESCE(SUM(So_Tien), 0) AS total_vnd
FROM THANHTOAN
GROUP BY Trang_Thai;

-- 2d. HOANTIEN count & sum
SELECT COUNT(*) AS hoantien_cnt, COALESCE(SUM(So_Tien_Hoan_Thuc_Te), 0) AS hoantien_completed_sum FROM HOANTIEN;

-- 2e. Commission (HOA_HONG_DON) totals
SELECT
    COUNT(*) AS hhd_rows,
    SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN 1 ELSE 0 END) AS valid_hhd_rows,
    COALESCE(SUM(hhd.Co_So_Tinh), 0) AS coso_all,
    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN hhd.Co_So_Tinh ELSE 0 END), 0) AS coso_valid,
    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_huy' THEN hhd.Co_So_Tinh ELSE 0 END), 0) AS coso_cancelled,
    COALESCE(SUM(hhd.Tien_Hoa_Hong_Du_Kien), 0) AS projected_commission_all,
    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN hhd.Tien_Hoa_Hong_Du_Kien ELSE 0 END), 0) AS projected_commission_valid,
    COALESCE(SUM(hhd.Tien_Hoa_Hong_Thuc_Nhan), 0) AS realized_commission_all,
    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong != 'da_huy' THEN hhd.Tien_Hoa_Hong_Thuc_Nhan ELSE 0 END), 0) AS realized_commission_valid
FROM HOA_HONG_DON hhd
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong;

-- 2f. Receivables (exact SQL matching getPaymentLedgerReconciliationSummary)
SELECT
    COALESCE(SUM(t.rem_amt), 0) AS total_receivables,
    COALESCE(SUM(CASE WHEN t.is_overdue = 0 THEN t.rem_amt ELSE 0 END), 0) AS upcoming_receivables,
    COALESCE(SUM(CASE WHEN t.is_overdue = 1 THEN t.rem_amt ELSE 0 END), 0) AS overdue_receivables,
    SUM(CASE WHEN t.rem_amt > 0.01 THEN 1 ELSE 0 END) AS bookings_with_receivable
FROM (
    SELECT
        dp.Ma_Dat_Phong,
        GREATEST(0,
            dp.Tong_Tien
            - COALESCE((SELECT SUM(htg.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htg WHERE htg.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htg.Trang_Thai = 'da_hoan_tien' AND htg.Loai_Hoan_Tien = 'boi_thuong_uu_dai'), 0)
            - GREATEST(0,
                COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0)
                - COALESCE((SELECT SUM(htr.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN htr WHERE htr.Ma_Dat_Phong = dp.Ma_Dat_Phong AND htr.Trang_Thai = 'da_hoan_tien'), 0)
            )
        ) AS rem_amt,
        CASE WHEN dp.Ngay_Tra_Phong < CURDATE()
               OR (dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(tp2.So_Tien) FROM THANHTOAN tp2 WHERE tp2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp2.Trang_Thai = 'thanh_cong'), 0) <= 0.01)
             THEN 1 ELSE 0 END AS is_overdue
    FROM DATPHONG dp
    WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
) t;

SELECT '=== 3. EXACT PROOF OF 2.200.000 VND GAP (Valid GMV vs Valid Commission Base) ===' AS section;
SELECT
    dp.Ma_Dat_Phong,
    dp.Ma_Don_Dat_Phong,
    dp.Ma_Khach_San,
    dp.Trang_Thai_Dat_Phong,
    dp.Trang_Thai_Thanh_Toan,
    dp.Ngay_Tao,
    dp.Ngay_Nhan_Phong,
    dp.Ngay_Tra_Phong,
    dp.Tam_Tinh,
    COALESCE((SELECT SUM(dv.Thanh_Tien) FROM DATPHONG_DICHVU dv WHERE dv.Ma_Dat_Phong = dp.Ma_Dat_Phong), 0) AS tien_dich_vu,
    COALESCE(dp.So_Tien_Giam, 0) AS so_tien_giam,
    dp.Tong_Tien,
    hhd.Co_So_Tinh,
    hhd.Ty_Le_Hoa_Hong,
    hhd.Tien_Hoa_Hong_Du_Kien,
    hhd.Tien_Hoa_Hong_Thuc_Nhan,
    hhd.Trang_Thai_Ghi_Nhan,
    (dp.Tong_Tien - COALESCE(hhd.Co_So_Tinh, 0)) AS gap_tong_minus_coso,
    (dp.Tam_Tinh + COALESCE((SELECT SUM(dv.Thanh_Tien) FROM DATPHONG_DICHVU dv WHERE dv.Ma_Dat_Phong = dp.Ma_Dat_Phong), 0) - COALESCE(dp.So_Tien_Giam, 0)) AS formula_coso,
    dp.Moi_Truong_Du_Lieu,
    dp.Nguon_Du_Lieu_Giao_Dich,
    dp.Trang_Thai_Xac_Minh_Du_Lieu
FROM DATPHONG dp
LEFT JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
  AND (hhd.Ma_Dat_Phong IS NULL OR ABS(dp.Tong_Tien - COALESCE(hhd.Co_So_Tinh, 0)) > 0.001)
ORDER BY dp.Ma_Dat_Phong;

-- Also check sum of all gaps across ALL valid bookings
SELECT
    COUNT(*) AS diff_booking_cnt,
    COALESCE(SUM(dp.Tong_Tien), 0) AS sum_tong_tien_diff_bookings,
    COALESCE(SUM(COALESCE(hhd.Co_So_Tinh, 0)), 0) AS sum_coso_diff_bookings,
    COALESCE(SUM(dp.Tong_Tien - COALESCE(hhd.Co_So_Tinh, 0)), 0) AS total_gap_vnd
FROM DATPHONG dp
LEFT JOIN HOA_HONG_DON hhd ON hhd.Ma_Dat_Phong = dp.Ma_Dat_Phong
WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
  AND (hhd.Ma_Dat_Phong IS NULL OR ABS(dp.Tong_Tien - COALESCE(hhd.Co_So_Tinh, 0)) > 0.001);

-- Also check if ANY booking (even cancelled) has Tong_Tien != Tam_Tinh + svc - discount
SELECT
    dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong,
    dp.Tam_Tinh,
    COALESCE((SELECT SUM(dv.Thanh_Tien) FROM DATPHONG_DICHVU dv WHERE dv.Ma_Dat_Phong = dp.Ma_Dat_Phong), 0) AS svc,
    COALESCE(dp.So_Tien_Giam, 0) AS disc,
    dp.Tong_Tien,
    (dp.Tong_Tien - (dp.Tam_Tinh + COALESCE((SELECT SUM(dv.Thanh_Tien) FROM DATPHONG_DICHVU dv WHERE dv.Ma_Dat_Phong = dp.Ma_Dat_Phong), 0) - COALESCE(dp.So_Tien_Giam, 0))) AS tax_fee_diff
FROM DATPHONG dp
WHERE ABS(dp.Tong_Tien - (dp.Tam_Tinh + COALESCE((SELECT SUM(dv.Thanh_Tien) FROM DATPHONG_DICHVU dv WHERE dv.Ma_Dat_Phong = dp.Ma_Dat_Phong), 0) - COALESCE(dp.So_Tien_Giam, 0))) > 0.001
ORDER BY dp.Ma_Dat_Phong;

SELECT '=== 4. DETAILED RECEIVABLES BREAKDOWN (Active Valid vs Overdue vs Historical) ===' AS section;
SELECT
    dp.Ma_Dat_Phong,
    dp.Ma_Don_Dat_Phong,
    dp.Ma_Khach_San,
    dp.Trang_Thai_Dat_Phong,
    dp.Trang_Thai_Thanh_Toan,
    dp.Ngay_Tao,
    dp.Ngay_Nhan_Phong,
    dp.Ngay_Tra_Phong,
    dp.Thoi_Han_Giu_Cho,
    dp.Thoi_Han_Thanh_Toan_Coc,
    dp.Tong_Tien,
    COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0) AS paid_ok,
    GREATEST(0, dp.Tong_Tien - COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0)) AS receivable_amt,
    CASE
        WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh' THEN 'actual'
        WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'') IN ('staging','test','simulation') OR COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') IN ('test','fixture','simulation') THEN 'test'
        ELSE 'historical'
    END AS data_class,
    CASE
        WHEN dp.Ngay_Tra_Phong < CURDATE() THEN 'overdue_past_checkout'
        WHEN dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(tp2.So_Tien) FROM THANHTOAN tp2 WHERE tp2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp2.Trang_Thai = 'thanh_cong'), 0) <= 0.01 THEN 'overdue_hold_expired'
        ELSE 'active_upcoming'
    END AS receivable_bucket
FROM DATPHONG dp
WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
HAVING receivable_amt > 0.01
ORDER BY receivable_bucket, data_class, dp.Ngay_Tra_Phong, dp.Ma_Dat_Phong;

SELECT
    receivable_bucket,
    data_class,
    COUNT(*) AS booking_cnt,
    COALESCE(SUM(Tong_Tien), 0) AS sum_gmv,
    COALESCE(SUM(paid_ok), 0) AS sum_paid,
    COALESCE(SUM(receivable_amt), 0) AS sum_receivable
FROM (
    SELECT
        dp.Ma_Dat_Phong,
        dp.Tong_Tien,
        COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0) AS paid_ok,
        GREATEST(0, dp.Tong_Tien - COALESCE((SELECT SUM(tp.So_Tien) FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong'), 0)) AS receivable_amt,
        CASE
            WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh' THEN 'actual'
            WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'') IN ('staging','test','simulation') OR COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') IN ('test','fixture','simulation') THEN 'test'
            ELSE 'historical'
        END AS data_class,
        CASE
            WHEN dp.Ngay_Tra_Phong < CURDATE() THEN 'overdue_past_checkout'
            WHEN dp.Trang_Thai_Dat_Phong = 'cho_xac_nhan' AND dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW() AND COALESCE((SELECT SUM(tp2.So_Tien) FROM THANHTOAN tp2 WHERE tp2.Ma_Dat_Phong = dp.Ma_Dat_Phong AND tp2.Trang_Thai = 'thanh_cong'), 0) <= 0.01 THEN 'overdue_hold_expired'
            ELSE 'active_upcoming'
        END AS receivable_bucket
    FROM DATPHONG dp
    WHERE dp.Trang_Thai_Dat_Phong != 'da_huy'
) x
WHERE receivable_amt > 0.01
GROUP BY receivable_bucket, data_class
ORDER BY receivable_bucket, data_class;

SELECT '=== 5. PENDING & FAILED TX BREAKDOWN ===' AS section;
SELECT
    tt.Trang_Thai,
    CASE
        WHEN tt.Trang_Thai='cho_thanh_toan' AND dp.Trang_Thai_Dat_Phong='da_huy' THEN 'pending_cancelled_booking'
        WHEN tt.Trang_Thai='cho_thanh_toan' AND EXISTS (SELECT 1 FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = tt.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong') THEN 'pending_superseded_paid'
        WHEN tt.Trang_Thai='cho_thanh_toan' AND ((dp.Thoi_Han_Giu_Cho IS NOT NULL AND dp.Thoi_Han_Giu_Cho < NOW()) OR (dp.Thoi_Han_Thanh_Toan_Coc IS NOT NULL AND dp.Thoi_Han_Thanh_Toan_Coc < NOW()) OR dp.Ngay_Tra_Phong < CURDATE()) THEN 'pending_expired'
        WHEN tt.Trang_Thai='cho_thanh_toan' THEN 'pending_active'
        WHEN tt.Trang_Thai='that_bai' AND EXISTS (SELECT 1 FROM THANHTOAN tp WHERE tp.Ma_Dat_Phong = tt.Ma_Dat_Phong AND tp.Trang_Thai = 'thanh_cong') THEN 'failed_superseded_paid'
        WHEN tt.Trang_Thai='that_bai' THEN 'failed_unrecovered'
        ELSE 'other'
    END AS sub_state,
    COUNT(*) AS tx_cnt,
    COUNT(DISTINCT tt.Ma_Dat_Phong) AS bk_cnt,
    COALESCE(SUM(tt.So_Tien), 0) AS sum_vnd
FROM THANHTOAN tt
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
WHERE tt.Trang_Thai IN ('cho_thanh_toan', 'that_bai')
GROUP BY tt.Trang_Thai, sub_state
ORDER BY tt.Trang_Thai, sub_state;

SELECT '=== 6. COMMISSION POLICY IMPACT: CASH-BASIS vs STAY-COMPLETION ===' AS section;
SELECT
    dp.Trang_Thai_Dat_Phong,
    dp.Trang_Thai_Thanh_Toan,
    hhd.Trang_Thai_Ghi_Nhan,
    CASE
        WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'')='production' AND COALESCE(dp.Trang_Thai_Xac_Minh_Du_Lieu,'')='da_xac_minh' THEN 'actual'
        WHEN COALESCE(dp.Moi_Truong_Du_Lieu,'') IN ('staging','test','simulation') OR COALESCE(dp.Nguon_Du_Lieu_Giao_Dich,'') IN ('test','fixture','simulation') THEN 'test'
        ELSE 'historical'
    END AS data_class,
    COUNT(*) AS cnt,
    COALESCE(SUM(dp.Tong_Tien), 0) AS sum_gmv,
    COALESCE(SUM(hhd.Co_So_Tinh), 0) AS sum_coso,
    COALESCE(SUM(hhd.Tien_Hoa_Hong_Du_Kien), 0) AS sum_du_kien,
    COALESCE(SUM(hhd.Tien_Hoa_Hong_Thuc_Nhan), 0) AS sum_thuc_nhan_cash_basis,
    COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong = 'da_tra_phong' THEN hhd.Tien_Hoa_Hong_Thuc_Nhan ELSE 0 END), 0) AS sum_thuc_nhan_stay_completion
FROM HOA_HONG_DON hhd
JOIN DATPHONG dp ON dp.Ma_Dat_Phong = hhd.Ma_Dat_Phong
GROUP BY dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, hhd.Trang_Thai_Ghi_Nhan, data_class
ORDER BY dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, hhd.Trang_Thai_Ghi_Nhan;

SELECT '=== 7. COMMISSION CONFIG, SETTLEMENTS, HISTORICAL REFUNDS & TEST ACCOUNTS ===' AS section;
SELECT COUNT(*) AS chh_cnt FROM CAU_HINH_HOA_HONG;
SELECT COUNT(*) AS kqt_cnt FROM KY_QUYET_TOAN_HOA_HONG;
SELECT DISTINCT Ty_Le_Hoa_Hong, COUNT(*) AS cnt FROM HOA_HONG_DON GROUP BY Ty_Le_Hoa_Hong;

SELECT Ma_Nguoi_Dung, Ho_Ten, Email, Vai_Tro, Trang_Thai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung IN (613, 614, 1065, 1066) ORDER BY Ma_Nguoi_Dung;
SELECT Ma_Khach_San, Ten_Khach_San, Ma_Doi_Tac, Ma_Quan_Ly, Trang_Thai, An_Danh_Muc_Chinh FROM KHACHSAN WHERE Ma_Quan_Ly IN (614, 1065, 1066) OR Ma_Khach_San IN (1, 239, 262, 271) LIMIT 20;
SELECT * FROM DOITAC LIMIT 10;
