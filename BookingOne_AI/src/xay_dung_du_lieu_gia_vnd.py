"""
Khảo sát, trích xuất, làm sạch và chuẩn hóa bộ dữ liệu giá phòng VNĐ/đêm
từ MySQL `QL_DatPhongKhachSan` thành dataset nghiên cứu riêng
(`BookingOne_AI/data/bookingone_vnd_price_dataset.csv`).

Nguyên tắc bắt buộc:
- Chỉ đọc (SELECT) từ MySQL gốc, không sửa CSDL và không sinh dữ liệu giả.
- Chỉ dùng các đặc trưng xác thực biết được tại thời điểm khách tìm phòng.
- Phân biệt rõ giá niêm yết (`Gia_Moi_Dem`), giá bán thực tế (`COALESCE(Gia_Khuyen_Mai, Gia_Moi_Dem)`)
  và giá đơn đã thanh toán (`DATPHONG_PHONG.Gia_Moi_Dem` khi `Trang_Thai_Thanh_Toan = 'da_thanh_toan'`);
  tuyệt đối không lấy `DATPHONG.Tong_Tien` nhiều đêm hoặc tiền dịch vụ làm giá 1 đêm.
- Đánh giá định lượng xem đã đủ dữ liệu để huấn luyện Random Forest VNĐ hay chưa;
  giữ nguyên mô hình Random Forest EUR hiện tại để đối chứng học thuật.
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
from datetime import datetime
from typing import Any, Dict, List, Optional, Tuple

import numpy as np
import pandas as pd

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)

from src.goi_y_theo_noi_dung import (
    BUSINESS_TZ_NAME,
    BUSINESS_TZ_OFFSET,
    DEFAULT_DB_HOST,
    DEFAULT_DB_NAME,
    DEFAULT_DB_PASS,
    DEFAULT_DB_USER,
    DEFAULT_PHP_CLI,
    _resolve_db_config,
    get_business_now,
)

DEFAULT_DATASET_CSV = os.path.join(PROJECT_ROOT, "data", "bookingone_vnd_price_dataset.csv")
DEFAULT_QUALITY_JSON = os.path.join(PROJECT_ROOT, "data", "bookingone_vnd_price_quality_report.json")

# Ngưỡng tối thiểu hợp lý để huấn luyện Random Forest dự đoán giá VNĐ tổng quát
# Tuyệt đối KHÔNG hạ ngưỡng và KHÔNG đếm lịch giá phẳng nội bộ lặp lại để giả đạt ngưỡng.
MIN_RECOMMENDED_SAMPLES = 200
MIN_RECOMMENDED_HOTELS = 20
MIN_RECOMMENDED_DATES = 12
MIN_RECOMMENDED_REAL_PAID_BOOKINGS = 10

SANDBOX_ENV_VALUES = {"sandbox", "staging", "test", "simulation"}
SANDBOX_SOURCE_VALUES = {"sandbox", "vnpay_sandbox", "test", "fixture", "simulation"}
HISTORICAL_DEMO_ENV_VALUES = {"historical_demo", "demo", "seed"}
HISTORICAL_DEMO_SOURCE_VALUES = {"seed_r73_demo", "seed_hidden_hotel", "seed_demo", "demo"}


def classify_booking_payment_scope(row: Dict[str, Any]) -> str:
    """
    Phân loại phạm vi nguồn dữ liệu đơn đặt phòng đồng bộ 100% với PHP
    `includes/data-scope-functions.php` (`boBuildBookingScopeWhere`) & Tài chính BC163:
    1. `commercial_verified` : `Moi_Truong_Du_Lieu = 'production'` AND `Trang_Thai_Xac_Minh_Du_Lieu = 'da_xac_minh'`
    2. `historical_demo`     : KS ẩn (`An_Danh_Muc_Chinh = 1`), `[Demo]`, `R73-DEMO-%`, hoặc gắn nhãn demo/seed
    3. `sandbox`             : `Moi_Truong_Du_Lieu` / `Nguon_Du_Lieu_Giao_Dich` thuộc staging/sandbox/test/simulation
                               (hoặc có giao dịch thanh toán Sandbox thành công)
    4. `internal_thesis`     : Đơn công khai nội bộ cũ chưa xác minh thương mại (VD: `#2` BK002 `env=NULL`)
    """
    env = str(row.get("Moi_Truong_Du_Lieu") or "").strip().lower()
    verif = str(row.get("Trang_Thai_Xac_Minh_Du_Lieu") or "").strip().lower()
    src = str(row.get("Nguon_Du_Lieu_Giao_Dich") or "").strip().lower()
    an_dm = int(row.get("An_Danh_Muc_Chinh") or 0)
    ten_ks = str(row.get("Ten_Khach_San") or "")
    ma_don = str(row.get("Ma_Don_Dat_Phong") or "")
    sandbox_tx_cnt = int(row.get("So_GD_Sandbox_Thanh_Cong") or 0)

    if env == "production" and verif == "da_xac_minh":
        return "commercial_verified"

    if (
        an_dm == 1
        or ten_ks.startswith("[Demo]")
        or ma_don.startswith("R73-DEMO-")
        or env in HISTORICAL_DEMO_ENV_VALUES
        or src in HISTORICAL_DEMO_SOURCE_VALUES
    ):
        return "historical_demo"

    if env in SANDBOX_ENV_VALUES or src in SANDBOX_SOURCE_VALUES or sandbox_tx_cnt > 0:
        return "sandbox"

    return "internal_thesis"


def _season_from_month(month: int) -> str:
    if month in (5, 6, 7, 8):
        return "cao_diem_he"
    if month in (1, 2, 12):
        return "le_tet_dong"
    return "binh_thuong"


def fetch_raw_price_sources_from_mysql(
    host: Optional[str] = None,
    database: Optional[str] = None,
    user: Optional[str] = None,
    password: Optional[str] = None,
) -> Dict[str, List[Dict[str, Any]]]:
    """Đọc dữ liệu thô (chỉ SELECT) từ GIA_PHONG, LOAI_PHONG, KHACHSAN, TINH_THANH, TIENNGHI, DATPHONG."""
    db_host, db_name, db_user, db_pass = _resolve_db_config(host, database, user, password)
    sql_catalog = """
        SELECT gp.Ma_Gia_Phong,
               gp.Ma_Loai_Phong,
               gp.Ngay_Ap_Dung,
               gp.Gia_Moi_Dem        AS Gia_Niem_Yet_VND,
               gp.Gia_Khuyen_Mai     AS Gia_Khuyen_Mai_VND,
               COALESCE(gp.Gia_Khuyen_Mai, gp.Gia_Moi_Dem) AS Gia_Ban_Thuc_Te_VND,
               gp.Trang_Thai         AS Gia_Trang_Thai,
               COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') AS Nguon_Cap_Nhat,
               lp.Ma_Khach_San,
               lp.Ten_Loai_Phong,
               lp.Dien_Tich_M2,
               lp.So_Nguoi_Lon_Toi_Da,
               lp.So_Tre_Em_Toi_Da,
               lp.So_Luong_Phong,
               lp.Trang_Thai         AS LP_Trang_Thai,
               k.Ten_Khach_San,
               k.Ma_Tinh_Thanh,
               tt.Ten_Tinh_Thanh,
               k.Loai_Hinh,
               k.So_Sao,
               k.Diem_Danh_Gia,
               k.So_Luong_Danh_Gia,
               k.Trang_Thai          AS KS_Trang_Thai,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               (SELECT COUNT(*) FROM KHACHSAN_TIENNGHI ktn WHERE ktn.Ma_Khach_San = k.Ma_Khach_San) AS So_Tien_Nghi_KS,
               (SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI ltn WHERE ltn.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Tien_Nghi_LP
        FROM   GIA_PHONG gp
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
        JOIN   KHACHSAN k    ON k.Ma_Khach_San   = lp.Ma_Khach_San
        JOIN   TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        ORDER  BY gp.Ma_Gia_Phong ASC
    """
    sql_bookings = """
        SELECT dp.Ma_Dat_Phong,
               dp.Ma_Don_Dat_Phong,
               dp.Ma_Khach_San,
               dp.Ngay_Nhan_Phong,
               dp.Ngay_Tra_Phong,
               dp.So_Dem,
               dp.Tam_Tinh,
               dp.Tong_Tien,
               dp.Trang_Thai_Dat_Phong,
               dp.Trang_Thai_Thanh_Toan,
               dp.Moi_Truong_Du_Lieu,
               dp.Trang_Thai_Xac_Minh_Du_Lieu,
               dp.Nguon_Du_Lieu_Giao_Dich,
               (
                   SELECT COUNT(*)
                   FROM   THANHTOAN tt
                   WHERE  tt.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  tt.Trang_Thai = 'thanh_cong'
               ) AS So_GD_Thanh_Cong,
               (
                   SELECT COALESCE(SUM(tt.So_Tien), 0)
                   FROM   THANHTOAN tt
                   WHERE  tt.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  tt.Trang_Thai = 'thanh_cong'
               ) AS Tong_Tien_Da_Thu_VND,
               (
                   SELECT COUNT(*)
                   FROM   THANHTOAN tt
                   WHERE  tt.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  tt.Trang_Thai = 'thanh_cong'
                     AND  COALESCE(tt.Moi_Truong_Du_Lieu, '') = 'production'
                     AND  COALESCE(tt.Trang_Thai_Xac_Minh_Du_Lieu, '') = 'da_xac_minh'
               ) AS So_GD_Thuong_Mai_Xac_Minh,
               (
                   SELECT COUNT(*)
                   FROM   THANHTOAN tt
                   WHERE  tt.Ma_Dat_Phong = dp.Ma_Dat_Phong
                     AND  tt.Trang_Thai = 'thanh_cong'
                     AND  (
                         COALESCE(tt.Moi_Truong_Du_Lieu, '') IN ('sandbox', 'staging', 'test', 'simulation')
                         OR COALESCE(tt.Nguon_Du_Lieu_Giao_Dich, '') IN ('sandbox', 'vnpay_sandbox', 'test', 'fixture', 'simulation')
                     )
               ) AS So_GD_Sandbox_Thanh_Cong,
               dpp.Ma_Loai_Phong,
               dpp.So_Luong_Phong,
               dpp.So_Nguoi_Lon,
               dpp.So_Tre_Em,
               dpp.Gia_Moi_Dem       AS Gia_Phong_1Dem_VND,
               dpp.Thanh_Tien        AS Thanh_Tien_Phong_VND,
               lp.Ten_Loai_Phong,
               lp.Dien_Tich_M2,
               lp.So_Nguoi_Lon_Toi_Da,
               lp.So_Tre_Em_Toi_Da,
               lp.So_Luong_Phong     AS Tong_Phong_Loai,
               k.Ten_Khach_San,
               k.Ma_Tinh_Thanh,
               tt.Ten_Tinh_Thanh,
               k.Loai_Hinh,
               k.So_Sao,
               k.Diem_Danh_Gia,
               k.So_Luong_Danh_Gia,
               COALESCE(k.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
               (SELECT COUNT(*) FROM KHACHSAN_TIENNGHI ktn WHERE ktn.Ma_Khach_San = k.Ma_Khach_San) AS So_Tien_Nghi_KS,
               (SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI ltn WHERE ltn.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS So_Tien_Nghi_LP
        FROM   DATPHONG dp
        JOIN   DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
        JOIN   LOAI_PHONG lp      ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
        JOIN   KHACHSAN k         ON k.Ma_Khach_San   = dp.Ma_Khach_San
        JOIN   TINH_THANH tt      ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        ORDER  BY dp.Ma_Dat_Phong ASC
    """

    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(
            host=db_host,
            user=db_user,
            password=db_pass,
            database=db_name,
            charset="utf8mb4",
            cursorclass=pymysql.cursors.DictCursor,
        )
        with conn:
            with conn.cursor() as cur:
                cur.execute(f"SET time_zone = '{BUSINESS_TZ_OFFSET}'")
                cur.execute("SELECT @@session.time_zone AS session_tz")
                tz_row = cur.fetchone() or {}
                mysql_session_tz = tz_row.get("session_tz")
                cur.execute(sql_catalog)
                catalog_rows = list(cur.fetchall())
                cur.execute(sql_bookings)
                booking_rows = list(cur.fetchall())
        return {
            "mysql_session_tz": mysql_session_tz,
            "catalog_prices": catalog_rows,
            "booking_prices": booking_rows,
        }
    except ImportError:
        pass

    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    php_script = (
        "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $argv[4], "
        "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);"
        "$pdo->exec(\"SET time_zone = '+07:00'\");"
        "$out = ["
        "'mysql_session_tz' => $pdo->query('SELECT @@session.time_zone')->fetchColumn(),"
        "'catalog_prices' => $pdo->query(" + json.dumps(" ".join(sql_catalog.split())) + ")->fetchAll(PDO::FETCH_ASSOC),"
        "'booking_prices' => $pdo->query(" + json.dumps(" ".join(sql_bookings.split())) + ")->fetchAll(PDO::FETCH_ASSOC)"
        "];"
        "echo json_encode($out, JSON_UNESCAPED_UNICODE);"
    )
    proc = subprocess.run(
        [php_bin, "-r", php_script, db_host, db_name, db_user, db_pass],
        capture_output=True,
        text=True,
        encoding="utf-8",
        check=True,
    )
    return json.loads(proc.stdout)


def build_vnd_price_dataset(raw_sources: Dict[str, List[Dict[str, Any]]]) -> Tuple[pd.DataFrame, Dict[str, Any]]:
    """
    Làm sạch, chuẩn hóa và hợp nhất thành DataFrame nghiên cứu giá phòng VNĐ/đêm.
    Không tự tạo mẫu giả; phân biệt rõ giá niêm yết, giá bán thực tế và giá đơn đã thanh toán.
    """
    records: List[Dict[str, Any]] = []
    skipped_rows: List[Dict[str, Any]] = []

    # 1. Nguồn GIA_PHONG (giá niêm yết & giá bán thực tế theo ngày áp dụng)
    for row in raw_sources.get("catalog_prices", []):
        if str(row.get("Gia_Trang_Thai")) != "active" or str(row.get("LP_Trang_Thai")) != "active" or str(row.get("KS_Trang_Thai")) != "active":
            skipped_rows.append({"nguon": "GIA_PHONG", "id": row.get("Ma_Gia_Phong"), "ly_do": "inactive"})
            continue

        gia_niem_yet = float(row["Gia_Niem_Yet_VND"])
        gia_km = float(row["Gia_Khuyen_Mai_VND"]) if row.get("Gia_Khuyen_Mai_VND") is not None else None
        gia_ban_thuc_te = float(row["Gia_Ban_Thuc_Te_VND"])
        if gia_ban_thuc_te <= 0:
            skipped_rows.append({"nguon": "GIA_PHONG", "id": row.get("Ma_Gia_Phong"), "ly_do": "non_positive_price"})
            continue

        ngay_str = str(row["Ngay_Ap_Dung"])
        dt = datetime.strptime(ngay_str, "%Y-%m-%d")
        an_danh_muc = int(row.get("An_Danh_Muc_Chinh") or 0)
        nguon_cn = str(row.get("Nguon_Cap_Nhat") or "legacy_seed")
        ten_ks = str(row.get("Ten_Khach_San") or "")
        is_demo_row = 1 if (an_danh_muc == 1 or ten_ks.startswith("[Demo]") or nguon_cn == "legacy_seed") else 0

        records.append({
            "nguon_du_lieu": "GIA_PHONG",
            "ma_ban_ghi_nguon": int(row["Ma_Gia_Phong"]),
            "ma_khach_san": int(row["Ma_Khach_San"]),
            "ma_loai_phong": int(row["Ma_Loai_Phong"]),
            "ma_tinh_thanh": int(row["Ma_Tinh_Thanh"]),
            "ten_tinh_thanh": str(row["Ten_Tinh_Thanh"]),
            "loai_hinh": str(row.get("Loai_Hinh") or "Khách sạn"),
            "so_sao": int(row["So_Sao"]),
            "diem_danh_gia": float(row["Diem_Danh_Gia"] or 0.0),
            "so_luong_danh_gia": int(row["So_Luong_Danh_Gia"] or 0),
            "dien_tich_m2": float(row["Dien_Tich_M2"]) if row.get("Dien_Tich_M2") is not None else np.nan,
            "so_nguoi_lon_toi_da": int(row["So_Nguoi_Lon_Toi_Da"]),
            "so_tre_em_toi_da": int(row["So_Tre_Em_Toi_Da"]),
            "so_luong_phong_loai": int(row["So_Luong_Phong"]),
            "so_tien_nghi_ks": int(row["So_Tien_Nghi_KS"]),
            "so_tien_nghi_lp": int(row["So_Tien_Nghi_LP"]),
            "ngay_ap_dung": ngay_str,
            "thang_luu_tru": dt.month,
            "la_cuoi_tuan": 1 if dt.weekday() in (4, 5) else 0,
            "mua_vu": _season_from_month(dt.month),
            "so_dem_dat": 1,
            "so_khach_tim": int(row["So_Nguoi_Lon_Toi_Da"]),
            "gia_niem_yet_vnd": round(gia_niem_yet, 2),
            "gia_khuyen_mai_vnd": round(gia_km, 2) if gia_km is not None else np.nan,
            "gia_1dem_thuc_te_vnd": round(gia_ban_thuc_te, 2),
            "gia_da_thanh_toan_1dem_vnd": np.nan,
            "trang_thai_don": "catalog_active",
            "trang_thai_thanh_toan": "not_applicable",
            "don_vi_tien_te": "VND",
            "an_danh_muc_chinh": an_danh_muc,
            "nguon_cap_nhat": nguon_cn,
            "is_demo": is_demo_row,
            "pham_vi_du_lieu": "historical_demo" if is_demo_row == 1 else "internal_thesis",
            "moi_truong_du_lieu": None,
            "trang_thai_xac_minh_du_lieu": None,
            "co_giao_dich_thanh_cong": 0,
            "co_giao_dich_thuong_mai_xac_minh": 0,
            "tong_tien_da_thu_vnd": 0.0,
        })

    # 2. Nguồn DATPHONG + DATPHONG_PHONG (chỉ lấy đơn chưa hủy, sử dụng đúng DATPHONG_PHONG.Gia_Moi_Dem)
    for row in raw_sources.get("booking_prices", []):
        st_dp = str(row.get("Trang_Thai_Dat_Phong") or "")
        if st_dp == "da_huy":
            skipped_rows.append({"nguon": "DATPHONG", "id": row.get("Ma_Dat_Phong"), "ly_do": "cancelled_booking"})
            continue

        gia_1dem = float(row["Gia_Phong_1Dem_VND"])
        if gia_1dem <= 0:
            skipped_rows.append({"nguon": "DATPHONG", "id": row.get("Ma_Dat_Phong"), "ly_do": "non_positive_price"})
            continue

        ngay_str = str(row["Ngay_Nhan_Phong"])
        dt = datetime.strptime(ngay_str, "%Y-%m-%d")
        st_tt = str(row.get("Trang_Thai_Thanh_Toan") or "chua_thanh_toan")
        paid_1dem = round(gia_1dem, 2) if st_tt == "da_thanh_toan" else np.nan

        an_danh_muc = int(row.get("An_Danh_Muc_Chinh") or 0)
        ten_ks = str(row.get("Ten_Khach_San") or "")
        ma_don = str(row.get("Ma_Don_Dat_Phong") or "")
        booking_scope = classify_booking_payment_scope(row)
        is_demo_bk = 1 if booking_scope == "historical_demo" else 0
        raw_tx_ok = row.get("So_GD_Thanh_Cong")
        if raw_tx_ok is not None:
            has_successful_tx = 1 if int(raw_tx_ok or 0) > 0 else 0
        else:
            has_successful_tx = 1 if st_tt in ("da_thanh_toan", "dat_coc") else 0
        raw_comm_tx = row.get("So_GD_Thuong_Mai_Xac_Minh")
        if raw_comm_tx is not None:
            has_verified_comm_tx = 1 if (booking_scope == "commercial_verified" and int(raw_comm_tx or 0) > 0) else 0
        else:
            has_verified_comm_tx = 1 if (booking_scope == "commercial_verified" and st_tt in ("da_thanh_toan", "dat_coc")) else 0
        collected_vnd = round(float(row.get("Tong_Tien_Da_Thu_VND") or 0.0), 2)

        records.append({
            "nguon_du_lieu": "DATPHONG_PHONG",
            "ma_ban_ghi_nguon": int(row["Ma_Dat_Phong"]),
            "ma_khach_san": int(row["Ma_Khach_San"]),
            "ma_loai_phong": int(row["Ma_Loai_Phong"]),
            "ma_tinh_thanh": int(row["Ma_Tinh_Thanh"]),
            "ten_tinh_thanh": str(row["Ten_Tinh_Thanh"]),
            "loai_hinh": str(row.get("Loai_Hinh") or "Khách sạn"),
            "so_sao": int(row["So_Sao"]),
            "diem_danh_gia": float(row["Diem_Danh_Gia"] or 0.0),
            "so_luong_danh_gia": int(row["So_Luong_Danh_Gia"] or 0),
            "dien_tich_m2": float(row["Dien_Tich_M2"]) if row.get("Dien_Tich_M2") is not None else np.nan,
            "so_nguoi_lon_toi_da": int(row["So_Nguoi_Lon_Toi_Da"]),
            "so_tre_em_toi_da": int(row["So_Tre_Em_Toi_Da"]),
            "so_luong_phong_loai": int(row["Tong_Phong_Loai"]),
            "so_tien_nghi_ks": int(row["So_Tien_Nghi_KS"]),
            "so_tien_nghi_lp": int(row["So_Tien_Nghi_LP"]),
            "ngay_ap_dung": ngay_str,
            "thang_luu_tru": dt.month,
            "la_cuoi_tuan": 1 if dt.weekday() in (4, 5) else 0,
            "mua_vu": _season_from_month(dt.month),
            "so_dem_dat": int(row["So_Dem"]),
            "so_khach_tim": int(row["So_Nguoi_Lon"]) + int(row["So_Tre_Em"]),
            "gia_niem_yet_vnd": np.nan,
            "gia_khuyen_mai_vnd": np.nan,
            "gia_1dem_thuc_te_vnd": round(gia_1dem, 2),
            "gia_da_thanh_toan_1dem_vnd": paid_1dem,
            "trang_thai_don": st_dp,
            "trang_thai_thanh_toan": st_tt,
            "don_vi_tien_te": "VND",
            "an_danh_muc_chinh": an_danh_muc,
            "nguon_cap_nhat": "booking_record",
            "is_demo": is_demo_bk,
            "pham_vi_du_lieu": booking_scope,
            "moi_truong_du_lieu": row.get("Moi_Truong_Du_Lieu"),
            "trang_thai_xac_minh_du_lieu": row.get("Trang_Thai_Xac_Minh_Du_Lieu"),
            "co_giao_dich_thanh_cong": has_successful_tx,
            "co_giao_dich_thuong_mai_xac_minh": has_verified_comm_tx,
            "tong_tien_da_thu_vnd": collected_vnd,
        })

    df = pd.DataFrame(records)
    audit = audit_dataset_quality(df, skipped_rows)
    if raw_sources.get("mysql_session_tz") is not None:
        audit["mysql_session_tz"] = raw_sources.get("mysql_session_tz")
    return df, audit


def audit_dataset_quality(df: pd.DataFrame, skipped_rows: List[Dict[str, Any]]) -> Dict[str, Any]:
    """Kiểm định chất lượng dữ liệu, phân bố giá, rò rỉ train/test và kết luận đủ/chưa đủ dữ liệu."""
    if df.empty:
        return {
            "total_rows": 0,
            "readiness": "CHUA_DU_DU_LIEU",
            "reason": "Không có mẫu giá hợp lệ nào.",
        }

    catalog_df = df[df["nguon_du_lieu"] == "GIA_PHONG"]
    booking_df = df[df["nguon_du_lieu"] == "DATPHONG_PHONG"]
    paid_booking_df = booking_df[booking_df["gia_da_thanh_toan_1dem_vnd"].notna()]

    # Kiểm tra trùng lặp theo (ma_loai_phong, ngay_ap_dung, gia_1dem_thuc_te_vnd)
    dup_room_price = int(df.duplicated(subset=["ma_loai_phong", "gia_1dem_thuc_te_vnd"]).sum())

    # Thống kê phân bố giá VNĐ/đêm trên tập mẫu duy nhất theo loại phòng (GIA_PHONG)
    prices = catalog_df["gia_1dem_thuc_te_vnd"].astype(float)
    q1 = float(prices.quantile(0.25))
    q3 = float(prices.quantile(0.75))
    iqr = q3 - q1
    outliers_cnt = int(((prices < q1 - 1.5 * iqr) | (prices > q3 + 1.5 * iqr)).sum())

    missing_rates = {
        col: round(float(df[col].isna().mean() * 100.0), 2)
        for col in df.columns
        if df[col].isna().any()
    }

    distinct_hotels = int(df["ma_khach_san"].nunique())
    distinct_room_types = int(df["ma_loai_phong"].nunique())
    distinct_cities = int(df["ma_tinh_thanh"].nunique())
    distinct_catalog_dates = int(catalog_df["ngay_ap_dung"].nunique())
    distinct_all_dates = int(df["ngay_ap_dung"].nunique())

    # Đánh giá khả năng chia train/test không rò rỉ theo nhóm Ma_Khach_San (80/20)
    train_hotels = int(round(distinct_hotels * 0.8))
    test_hotels = distinct_hotels - train_hotels

    is_demo_mask = (df["is_demo"] == 1) if "is_demo" in df.columns else (df["ma_khach_san"] >= 8)
    real_catalog_df = catalog_df[~((catalog_df["is_demo"] == 1) if "is_demo" in catalog_df.columns else (catalog_df["ma_khach_san"] >= 8))]

    # BC163 Finance-Aligned Payment Source Classification (đồng bộ 100% với includes/data-scope-functions.php & Tài chính)
    has_scope_col = "pham_vi_du_lieu" in booking_df.columns
    has_tx_col = "co_giao_dich_thanh_cong" in booking_df.columns
    any_paid_booking_df = (
        booking_df[booking_df["co_giao_dich_thanh_cong"] == 1]
        if (not booking_df.empty and has_tx_col)
        else paid_booking_df
    )

    if not booking_df.empty and has_scope_col:
        comm_paid_df = booking_df[
            (booking_df["pham_vi_du_lieu"] == "commercial_verified")
            & (
                (booking_df["co_giao_dich_thuong_mai_xac_minh"] == 1)
                if "co_giao_dich_thuong_mai_xac_minh" in booking_df.columns
                else booking_df["gia_da_thanh_toan_1dem_vnd"].notna()
            )
        ]
        sandbox_any_paid_df = any_paid_booking_df[any_paid_booking_df["pham_vi_du_lieu"] == "sandbox"]
        sandbox_full_paid_df = paid_booking_df[paid_booking_df["pham_vi_du_lieu"] == "sandbox"]
        sandbox_confirmed_paid_df = sandbox_any_paid_df[sandbox_any_paid_df["trang_thai_don"] != "cho_xac_nhan"]
        sandbox_pending_paid_df = sandbox_any_paid_df[sandbox_any_paid_df["trang_thai_don"] == "cho_xac_nhan"]

        internal_any_paid_df = any_paid_booking_df[any_paid_booking_df["pham_vi_du_lieu"] == "internal_thesis"]
        internal_full_paid_df = paid_booking_df[paid_booking_df["pham_vi_du_lieu"] == "internal_thesis"]

        hist_demo_full_paid_df = paid_booking_df[paid_booking_df["pham_vi_du_lieu"] == "historical_demo"]
        hist_demo_any_paid_df = any_paid_booking_df[any_paid_booking_df["pham_vi_du_lieu"] == "historical_demo"]
        hist_demo_deposit_paid_df = hist_demo_any_paid_df[hist_demo_any_paid_df["trang_thai_thanh_toan"] == "dat_coc"]
    else:
        comm_paid_df = booking_df.iloc[0:0]
        sandbox_any_paid_df = booking_df.iloc[0:0]
        sandbox_full_paid_df = booking_df.iloc[0:0]
        sandbox_confirmed_paid_df = booking_df.iloc[0:0]
        sandbox_pending_paid_df = booking_df.iloc[0:0]
        internal_any_paid_df = paid_booking_df[~((paid_booking_df["is_demo"] == 1) if "is_demo" in paid_booking_df.columns else (paid_booking_df["ma_khach_san"] >= 8))]
        internal_full_paid_df = internal_any_paid_df
        hist_demo_full_paid_df = paid_booking_df[(paid_booking_df["is_demo"] == 1) if "is_demo" in paid_booking_df.columns else (paid_booking_df["ma_khach_san"] >= 8)]
        hist_demo_any_paid_df = hist_demo_full_paid_df
        hist_demo_deposit_paid_df = booking_df.iloc[0:0]

    verified_commercial_paid_rows = int(len(comm_paid_df))
    sandbox_paid_rows = int(len(sandbox_any_paid_df))
    sandbox_confirmed_paid_rows = int(len(sandbox_confirmed_paid_df))
    sandbox_pending_confirm_paid_rows = int(len(sandbox_pending_paid_df))
    sandbox_fully_paid_rows = int(len(sandbox_full_paid_df))
    legacy_unverified_public_paid_rows = int(len(internal_any_paid_df))
    historical_demo_paid_rows = int(len(hist_demo_full_paid_df))
    historical_demo_deposit_paid_rows = int(len(hist_demo_deposit_paid_df))
    historical_demo_any_paid_rows = int(len(hist_demo_any_paid_df))

    def _sum_collected(frame: pd.DataFrame) -> float:
        if frame.empty or "tong_tien_da_thu_vnd" not in frame.columns:
            return 0.0
        return round(float(frame.drop_duplicates(subset=["ma_ban_ghi_nguon"])["tong_tien_da_thu_vnd"].sum()), 2)

    def _ids_list(frame: pd.DataFrame) -> List[int]:
        if frame.empty:
            return []
        return sorted({int(x) for x in frame["ma_ban_ghi_nguon"].tolist()})

    payment_source_breakdown = {
        "commercial_verified": {
            "paid_booking_rows": verified_commercial_paid_rows,
            "booking_ids": _ids_list(comm_paid_df),
            "collected_vnd": _sum_collected(comm_paid_df),
            "eligible_for_vnd_ml_readiness": True,
            "rule": "Moi_Truong_Du_Lieu = 'production' AND Trang_Thai_Xac_Minh_Du_Lieu = 'da_xac_minh' AND THANHTOAN.Trang_Thai = 'thanh_cong'",
        },
        "sandbox": {
            "paid_booking_rows": sandbox_paid_rows,
            "confirmed_deposit_or_paid_rows": sandbox_confirmed_paid_rows,
            "pending_confirm_deposit_rows": sandbox_pending_confirm_paid_rows,
            "fully_paid_rows": sandbox_fully_paid_rows,
            "booking_ids": _ids_list(sandbox_any_paid_df),
            "confirmed_booking_ids": _ids_list(sandbox_confirmed_paid_df),
            "pending_confirm_booking_ids": _ids_list(sandbox_pending_paid_df),
            "collected_vnd": _sum_collected(sandbox_any_paid_df),
            "eligible_for_vnd_ml_readiness": False,
            "rule": "Moi_Truong_Du_Lieu IN ('sandbox','staging','test','simulation') — VNPAY Sandbox, loại khỏi sẵn sàng ML thương mại",
        },
        "internal_thesis_unverified": {
            "paid_booking_rows": legacy_unverified_public_paid_rows,
            "fully_paid_rows": int(len(internal_full_paid_df)),
            "booking_ids": _ids_list(internal_any_paid_df),
            "collected_vnd": _sum_collected(internal_any_paid_df),
            "eligible_for_vnd_ml_readiness": False,
            "rule": "Đơn công khai cũ (env=NULL, Trang_Thai_Xac_Minh_Du_Lieu='chua_xac_minh', VD: #2 BK002) — nguồn gốc số đếm 1 của BC162, loại khỏi sẵn sàng ML thương mại",
        },
        "historical_demo": {
            "fully_paid_rows": historical_demo_paid_rows,
            "deposit_paid_rows": historical_demo_deposit_paid_rows,
            "any_paid_booking_rows": historical_demo_any_paid_rows,
            "collected_vnd": _sum_collected(hist_demo_any_paid_df),
            "eligible_for_vnd_ml_readiness": False,
            "rule": "Khách sạn ẩn KS #5..#50 (An_Danh_Muc_Chinh=1) / R73-DEMO — kho lịch sử mẫu, loại khỏi sẵn sàng ML",
        },
        "total_non_cancelled_any_paid_rows": int(len(any_paid_booking_df)),
        "total_collected_vnd_all_scopes": round(
            _sum_collected(comm_paid_df)
            + _sum_collected(sandbox_any_paid_df)
            + _sum_collected(internal_any_paid_df)
            + _sum_collected(hist_demo_any_paid_df),
            2,
        ),
    }

    # Đánh giá trung thực trên tập KHÔNG PHẢI DEMO (An_Danh_Muc_Chinh = 0, loại trừ legacy_seed/[Demo])
    # và chống ảo giác từ lịch giá phẳng nội bộ (ví dụ 2,190 dòng 365 ngày lặp nguyên 6 mức giá nền).
    real_distinct_hotels = int(real_catalog_df["ma_khach_san"].nunique()) if not real_catalog_df.empty else 0
    real_distinct_room_types = int(real_catalog_df["ma_loai_phong"].nunique()) if not real_catalog_df.empty else 0
    real_distinct_catalog_dates = int(real_catalog_df["ngay_ap_dung"].nunique()) if not real_catalog_df.empty else 0
    real_unique_price_df = real_catalog_df.drop_duplicates(subset=["ma_loai_phong", "gia_1dem_thuc_te_vnd"]) if not real_catalog_df.empty else real_catalog_df
    real_distinct_price_points = int(len(real_unique_price_df))
    internal_flat_dup_rows = int(len(real_catalog_df) - real_distinct_price_points)

    # Số mốc ngày có biến động giá thực sự so với giá nền từng loại phòng (nếu cả 365 ngày phẳng thì = 0)
    real_dates_with_price_variation = 0
    if not real_catalog_df.empty:
        per_room_unique_prices = real_catalog_df.groupby("ma_loai_phong")["gia_1dem_thuc_te_vnd"].nunique()
        varying_rooms = per_room_unique_prices[per_room_unique_prices > 1].index.tolist()
        if varying_rooms:
            real_dates_with_price_variation = int(
                real_catalog_df[real_catalog_df["ma_loai_phong"].isin(varying_rooms)]["ngay_ap_dung"].nunique()
            )

    real_train_hotels = int(round(real_distinct_hotels * 0.8))
    real_test_hotels = real_distinct_hotels - real_train_hotels

    reasons_insufficient: List[str] = []
    if real_distinct_price_points < MIN_RECOMMENDED_SAMPLES:
        reasons_insufficient.append(
            f"Số điểm giá độc lập không phải Demo (loại trừ An_Danh_Muc_Chinh=1, legacy_seed và {internal_flat_dup_rows} dòng lịch phẳng nội bộ trùng giá) "
            f"chỉ có {real_distinct_price_points} điểm giá trên {len(real_catalog_df)} dòng GIA_PHONG công khai, "
            f"thấp hơn ngưỡng tối thiểu {MIN_RECOMMENDED_SAMPLES} mẫu giá thị trường thực tế."
        )
    if real_distinct_hotels < MIN_RECOMMENDED_HOTELS:
        reasons_insufficient.append(
            f"Số khách sạn công khai (An_Danh_Muc_Chinh=0) có giá chỉ có {real_distinct_hotels} khách sạn và {real_distinct_room_types} loại phòng "
            f"(ngưỡng tối thiểu {MIN_RECOMMENDED_HOTELS} khách sạn; trong {distinct_hotels} KS tổng cộng có {distinct_hotels - real_distinct_hotels} KS Demo/ẩn); "
            f"chia train/test 80/20 theo nhóm khách sạn thực chỉ còn {real_test_hotels} khách sạn ở tập test."
        )
    if real_distinct_catalog_dates < MIN_RECOMMENDED_DATES or real_dates_with_price_variation < MIN_RECOMMENDED_DATES:
        reasons_insufficient.append(
            f"GIA_PHONG công khai có {real_distinct_catalog_dates} mốc ngày áp dụng nhưng chỉ có {real_dates_with_price_variation} mốc ngày có biến động giá thực tế "
            f"(ngưỡng tối thiểu {MIN_RECOMMENDED_DATES} mốc có biến động mùa vụ/cuối tuần; lịch phẳng nội bộ không thay thế dữ liệu giá thương mại lịch sử)."
        )
    if verified_commercial_paid_rows < MIN_RECOMMENDED_REAL_PAID_BOOKINGS:
        reasons_insufficient.append(
            f"Số đơn đặt phòng thương mại đã xác minh thanh toán (verified_commercial_paid_rows; "
            f"Moi_Truong_Du_Lieu='production' & Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh') "
            f"là {verified_commercial_paid_rows} đơn ({int(round(payment_source_breakdown['commercial_verified']['collected_vnd'])):,} đ; "
            f"ngưỡng tối thiểu {MIN_RECOMMENDED_REAL_PAID_BOOKINGS} đơn; đồng bộ 100% với Tài chính 0 đ; "
            f"đã tách riêng legacy_unverified_public_paid_rows={legacy_unverified_public_paid_rows} "
            f"[{payment_source_breakdown['internal_thesis_unverified']['booking_ids']}], "
            f"sandbox_paid_rows={sandbox_paid_rows} "
            f"[{payment_source_breakdown['sandbox']['booking_ids']}: {sandbox_confirmed_paid_rows} đã xác nhận / {sandbox_pending_confirm_paid_rows} chờ xác nhận] "
            f"và historical_demo_any_paid_rows={historical_demo_any_paid_rows}).".replace(",", ".")
        )

    readiness = "DU_DU_LIEU" if not reasons_insufficient else "CHUA_DU_DU_LIEU"
    flat_inflation_ratio = round(
        float(len(real_catalog_df)) / float(max(1, real_distinct_price_points)),
        2,
    ) if not real_catalog_df.empty else 0.0

    paid_rows_terminology = {
        "verified_commercial_paid_rows": {
            "count": verified_commercial_paid_rows,
            "collected_vnd": payment_source_breakdown["commercial_verified"]["collected_vnd"],
            "booking_ids": payment_source_breakdown["commercial_verified"]["booking_ids"],
            "eligible_for_vnd_ml_readiness": True,
            "alias": "real_paid_booking_rows",
            "definition": "Đơn thương mại xác minh (Moi_Truong_Du_Lieu='production' AND Trang_Thai_Xac_Minh_Du_Lieu='da_xac_minh', khớp 100% Tài chính 0 đ).",
        },
        "legacy_unverified_public_paid_rows": {
            "count": legacy_unverified_public_paid_rows,
            "collected_vnd": payment_source_breakdown["internal_thesis_unverified"]["collected_vnd"],
            "booking_ids": payment_source_breakdown["internal_thesis_unverified"]["booking_ids"],
            "eligible_for_vnd_ml_readiness": False,
            "definition": "Đơn công khai nội bộ cũ chưa xác minh thương mại (VD: #2 BK002, env=NULL, chua_xac_minh); tách riêng khỏi thương mại.",
        },
        "sandbox_paid_rows": {
            "count": sandbox_paid_rows,
            "confirmed_count": sandbox_confirmed_paid_rows,
            "pending_confirm_count": sandbox_pending_confirm_paid_rows,
            "collected_vnd": payment_source_breakdown["sandbox"]["collected_vnd"],
            "booking_ids": payment_source_breakdown["sandbox"]["booking_ids"],
            "eligible_for_vnd_ml_readiness": False,
            "definition": "Đơn đặt cọc VNPAY Sandbox staging (VD: #427 đã xác nhận, #429 chờ xác nhận); tách riêng khỏi thương mại.",
        },
        "historical_demo_any_paid_rows": {
            "count": historical_demo_any_paid_rows,
            "fully_paid_count": historical_demo_paid_rows,
            "deposit_count": historical_demo_deposit_paid_rows,
            "collected_vnd": payment_source_breakdown["historical_demo"]["collected_vnd"],
            "eligible_for_vnd_ml_readiness": False,
            "definition": "Đơn lịch sử mẫu của 46 khách sạn Demo ẩn (KS #5..#50, An_Danh_Muc_Chinh=1); loại khỏi sẵn sàng ML.",
        },
    }

    return {
        "generated_at": get_business_now().isoformat(),
        "timezone": BUSINESS_TZ_NAME,
        "anti_inflation_guard_active": True,
        "finance_source_alignment_version": "BC164",
        "flat_schedule_inflation_ratio": flat_inflation_ratio,
        "total_rows_combined": int(len(df)),
        "demo_rows": int(is_demo_mask.sum()),
        "demo_detection_rule": "An_Danh_Muc_Chinh = 1 OR Ten_Khach_San LIKE '[Demo]%' OR Nguon_Cap_Nhat = 'legacy_seed' OR Ma_Don_Dat_Phong LIKE 'R73-DEMO-%' OR Moi_Truong_Du_Lieu IN ('historical_demo','demo','seed')",
        "real_catalog_price_rows": int(len(real_catalog_df)),
        "real_distinct_hotels": real_distinct_hotels,
        "real_distinct_room_types": real_distinct_room_types,
        "real_distinct_price_points": real_distinct_price_points,
        "real_distinct_catalog_dates": real_distinct_catalog_dates,
        "real_dates_with_price_variation": real_dates_with_price_variation,
        "internal_flat_schedule_duplicate_rows": internal_flat_dup_rows,
        "verified_commercial_paid_rows": verified_commercial_paid_rows,
        "real_paid_booking_rows": verified_commercial_paid_rows,
        "sandbox_paid_rows": sandbox_paid_rows,
        "sandbox_confirmed_paid_rows": sandbox_confirmed_paid_rows,
        "sandbox_pending_confirm_paid_rows": sandbox_pending_confirm_paid_rows,
        "sandbox_fully_paid_rows": sandbox_fully_paid_rows,
        "legacy_unverified_public_paid_rows": legacy_unverified_public_paid_rows,
        "historical_demo_paid_rows": historical_demo_paid_rows,
        "historical_demo_deposit_paid_rows": historical_demo_deposit_paid_rows,
        "historical_demo_any_paid_rows": historical_demo_any_paid_rows,
        "payment_source_breakdown": payment_source_breakdown,
        "paid_rows_terminology": paid_rows_terminology,
        "catalog_price_rows": int(len(catalog_df)),
        "booking_price_rows_non_cancelled": int(len(booking_df)),
        "paid_booking_rows": int(len(paid_booking_df)),
        "any_successful_payment_booking_rows": int(len(any_paid_booking_df)),
        "skipped_rows": skipped_rows,
        "distinct_hotels": distinct_hotels,
        "distinct_room_types": distinct_room_types,
        "distinct_cities": distinct_cities,
        "distinct_catalog_dates": distinct_catalog_dates,
        "distinct_all_dates": distinct_all_dates,
        "date_min": str(df["ngay_ap_dung"].min()),
        "date_max": str(df["ngay_ap_dung"].max()),
        "duplicate_room_price_rows": dup_room_price,
        "missing_rates_percent": missing_rates,
        "iqr_outlier_count_catalog": outliers_cnt,
        "currency_unit": "VND",
        "price_distribution_catalog_vnd": {
            "min": round(float(prices.min()), 2),
            "p25": round(q1, 2),
            "median": round(float(prices.median()), 2),
            "mean": round(float(prices.mean()), 2),
            "p75": round(q3, 2),
            "max": round(float(prices.max()), 2),
            "std": round(float(prices.std(ddof=1)), 2) if len(prices) > 1 else 0.0,
        },
        "group_split_80_20_hotels": {"train_hotels": train_hotels, "test_hotels": test_hotels},
        "real_group_split_80_20_hotels": {"train_hotels": real_train_hotels, "test_hotels": real_test_hotels},
        "thresholds": {
            "min_samples": MIN_RECOMMENDED_SAMPLES,
            "min_hotels": MIN_RECOMMENDED_HOTELS,
            "min_dates_with_variation": MIN_RECOMMENDED_DATES,
            "min_real_paid_bookings": MIN_RECOMMENDED_REAL_PAID_BOOKINGS,
        },
        "readiness": readiness,
        "insufficiency_reasons": reasons_insufficient,
    }


def export_research_dataset(
    output_csv: str = DEFAULT_DATASET_CSV,
    output_json: str = DEFAULT_QUALITY_JSON,
) -> Dict[str, Any]:
    raw = fetch_raw_price_sources_from_mysql()
    df, audit = build_vnd_price_dataset(raw)
    os.makedirs(os.path.dirname(output_csv), exist_ok=True)
    df.to_csv(output_csv, index=False, encoding="utf-8-sig")
    with open(output_json, "w", encoding="utf-8") as f:
        json.dump(audit, f, ensure_ascii=False, indent=2)
    return audit


if __name__ == "__main__":
    summary = export_research_dataset()
    print(json.dumps(summary, ensure_ascii=False, indent=2))
