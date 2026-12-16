"""
Hệ thống Huấn luyện Mô hình Hệ tư vấn Khách sạn BookingOne (Hợp nhất 1 tệp duy nhất)
===================================================================================
Tệp này gom toàn bộ quy trình chuẩn bị dữ liệu và huấn luyện mô hình cho Hệ tư vấn:
  1. Trích xuất & hợp nhất dữ liệu thực từ MySQL (ql_datphongkhachsan) thành 1 tệp chuẩn:
     `data/bo_du_lieu_huan_luyen_he_tu_van.csv` (UTF-8 BOM, mở trực tiếp bằng Excel).
  2. Huấn luyện & đánh giá mô hình Gợi ý ngữ nghĩa (TF-IDF + LSA-64).
  3. Huấn luyện & đánh giá mô hình Phân tích chủ đề đánh giá tiếng Việt (NMF).
  4. Huấn luyện & đánh giá mô hình Dự đoán giá phòng (Random Forest Regressor — MAE, RMSE, R²).

Cách chạy demo / huấn luyện:
    python src/huan_luyen_he_tu_van.py
    python src/huan_luyen_he_tu_van.py --luu-mo-hinh
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import sys
import time
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import pymysql
from sklearn.decomposition import NMF, TruncatedSVD
from sklearn.ensemble import RandomForestRegressor
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import train_test_split

AI_ROOT = Path(__file__).resolve().parent.parent
DATA_DIR = AI_ROOT / "data"
MODELS_DIR = AI_ROOT / "models"
UNIFIED_DATASET_PATH = DATA_DIR / "bo_du_lieu_huan_luyen_he_tu_van.csv"


def ket_noi_mysql() -> pymysql.connections.Connection:
    """Kết nối trực tiếp tới CSDL BookingOne (ql_datphongkhachsan)."""
    return pymysql.connect(
        host=os.getenv("DB_HOST", "127.0.0.1"),
        port=int(os.getenv("DB_PORT", "3306")),
        user=os.getenv("DB_USER", "root"),
        password=os.getenv("DB_PASS", ""),
        database=os.getenv("DB_NAME", "ql_datphongkhachsan"),
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
    )


def xay_dung_bo_du_lieu_hop_nhat() -> pd.DataFrame:
    """
    Hợp nhất dữ liệu từ các bảng KHACHSAN, LOAI_PHONG, DANHGIA, DICHVU thành
    1 bảng dữ liệu phẳng duy nhất phục vụ huấn luyện toàn bộ Hệ tư vấn.
    """
    conn = ket_noi_mysql()
    try:
        with conn.cursor() as cur:
            cur.execute(
                """
                SELECT
                    lp.Ma_Loai_Phong,
                    k.Ma_Khach_San,
                    k.Ten_Khach_San,
                    COALESCE(k.Loai_Hinh, 'khach_san') AS Loai_Hinh_KS,
                    k.Dia_Chi,
                    COALESCE(k.So_Sao, 3) AS So_Sao,
                    COALESCE(k.Diem_Danh_Gia, 0) AS Diem_Danh_Gia_KS,
                    COALESCE(k.So_Luong_Danh_Gia, 0) AS So_Luot_Danh_Gia,
                    k.Vi_Do,
                    k.Kinh_Do,
                    lp.Ten_Loai_Phong,
                    COALESCE(
                        NULLIF(lp.Gia_Tham_Khao_VND, 0),
                        (SELECT AVG(gp.Gia_Moi_Dem) FROM GIA_PHONG gp WHERE gp.Ma_Loai_Phong = lp.Ma_Loai_Phong AND gp.Gia_Moi_Dem > 0),
                        0
                    ) AS Gia_Phong_VND,
                    COALESCE(lp.Dien_Tich_M2, 25) AS Dien_Tich_m2,
                    COALESCE(lp.Tong_Suc_Chua_Toi_Da, lp.So_Nguoi_Lon_Toi_Da, 2) AS Suc_Chua_Nguoi,
                    COALESCE(lp.Loai_Giuong, '') AS Loai_Giuong,
                    COALESCE(lp.Mo_Ta_Ngan, '') AS Mo_Ta_Phong,
                    COALESCE(k.Mo_Ta_Ngan, '') AS Mo_Ta_Khach_San,
                    (
                        SELECT GROUP_CONCAT(LEFT(dg.Noi_Dung, 160) SEPARATOR ' | ')
                        FROM (
                            SELECT Ma_Khach_San, Noi_Dung
                            FROM DANHGIA
                            WHERE Trang_Thai = 'active' AND Noi_Dung IS NOT NULL AND Noi_Dung <> ''
                            ORDER BY Ma_Danh_Gia DESC
                        ) dg
                        WHERE dg.Ma_Khach_San = k.Ma_Khach_San
                        LIMIT 1
                    ) AS Mau_Danh_Gia_Khach_Hang
                FROM LOAI_PHONG lp
                JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
                WHERE k.Trang_Thai IN ('active', 'reference')
                  AND lp.Trang_Thai = 'active'
                ORDER BY k.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
                """
            )
            rows = cur.fetchall()
    finally:
        conn.close()

    df = pd.DataFrame(rows)
    if df.empty:
        raise RuntimeError("Không lấy được dữ liệu từ CSDL ql_datphongkhachsan.")

    # Chuẩn hóa văn bản đầu vào cho mô hình NLP & Gợi ý nội dung
    df["Mau_Danh_Gia_Khach_Hang"] = (
        df["Mau_Danh_Gia_Khach_Hang"].fillna("").astype(str).str.slice(0, 400)
    )
    df["Van_Ban_Dac_Trung"] = (
        df["Ten_Khach_San"].fillna("").astype(str)
        + " "
        + df["Ten_Loai_Phong"].fillna("").astype(str)
        + " "
        + df["Loai_Giuong"].fillna("").astype(str)
        + " "
        + df["Dia_Chi"].fillna("").astype(str)
        + " "
        + df["Mo_Ta_Phong"].fillna("").astype(str)
    ).str.replace(r"\s+", " ", regex=True).str.strip()

    DATA_DIR.mkdir(parents=True, exist_ok=True)
    # Ghi UTF-8 BOM để mở trực tiếp trên Excel tiếng Việt không bị lỗi dấu
    df.to_csv(UNIFIED_DATASET_PATH, index=False, encoding="utf-8-sig", quoting=csv.QUOTE_MINIMAL)
    return df


def huan_luyen_goi_y_ngu_nghia(df: pd.DataFrame) -> dict:
    """Huấn luyện mô hình TF-IDF + LSA-64 biểu diễn ngữ nghĩa phòng & khách sạn."""
    t0 = time.perf_counter()
    corpus = df["Van_Ban_Dac_Trung"].fillna("").tolist()
    vectorizer = TfidfVectorizer(max_features=8000, ngram_range=(1, 2), sublinear_tf=True)
    X_tfidf = vectorizer.fit_transform(corpus)
    n_comp = min(64, max(2, min(X_tfidf.shape) - 1))
    svd = TruncatedSVD(n_components=n_comp, random_state=42)
    X_lsa = svd.fit_transform(X_tfidf)
    elapsed = round(time.perf_counter() - t0, 3)
    return {
        "vectorizer": vectorizer,
        "svd": svd,
        "so_van_ban": len(corpus),
        "so_dac_trung_tfidf": int(X_tfidf.shape[1]),
        "so_chieu_lsa": int(n_comp),
        "phuong_sai_giai_thich": round(float(svd.explained_variance_ratio_.sum()), 4),
        "thoi_gian_giay": elapsed,
    }


def huan_luyen_chu_de_danh_gia(df: pd.DataFrame) -> dict:
    """Huấn luyện mô hình NMF trích xuất chủ đề từ đánh giá tiếng Việt của khách hàng."""
    t0 = time.perf_counter()
    texts = [t for t in df["Mau_Danh_Gia_Khach_Hang"].fillna("").tolist() if len(t.strip()) >= 15]
    if len(texts) < 10:
        texts = df["Van_Ban_Dac_Trung"].fillna("").tolist()
    vec = TfidfVectorizer(max_features=3000, ngram_range=(1, 2), min_df=2)
    X = vec.fit_transform(texts)
    n_topics = min(6, max(2, X.shape[0] - 1))
    nmf = NMF(n_components=n_topics, random_state=42, max_iter=300)
    nmf.fit(X)
    elapsed = round(time.perf_counter() - t0, 3)
    return {
        "vectorizer": vec,
        "nmf": nmf,
        "so_mau_danh_gia": len(texts),
        "so_chu_de": int(n_topics),
        "sai_so_tai_tao": round(float(nmf.reconstruction_err_), 4),
        "thoi_gian_giay": elapsed,
    }


def huan_luyen_du_doan_gia(df: pd.DataFrame) -> dict:
    """Huấn luyện & đánh giá Random Forest dự đoán mức giá phòng tham chiếu (VNĐ)."""
    t0 = time.perf_counter()
    sub = df[pd.to_numeric(df["Gia_Phong_VND"], errors="coerce").fillna(0) > 100000].copy()
    feat_cols = ["So_Sao", "Diem_Danh_Gia_KS", "Dien_Tich_m2", "Suc_Chua_Nguoi", "So_Luot_Danh_Gia"]
    for c in feat_cols:
        sub[c] = pd.to_numeric(sub[c], errors="coerce").fillna(0.0)
    y = pd.to_numeric(sub["Gia_Phong_VND"], errors="coerce").astype(float)
    X = sub[feat_cols]

    X_tr, X_te, y_tr, y_te = train_test_split(X, y, test_size=0.2, random_state=42)
    rf = RandomForestRegressor(n_estimators=150, max_depth=12, random_state=42, n_jobs=-1)
    rf.fit(X_tr, y_tr)
    preds = rf.predict(X_te)

    mae = float(mean_absolute_error(y_te, preds))
    rmse = float(np.sqrt(mean_squared_error(y_te, preds)))
    r2 = float(r2_score(y_te, preds))
    elapsed = round(time.perf_counter() - t0, 3)
    return {
        "model": rf,
        "so_mau_huan_luyen": int(len(X_tr)),
        "so_mau_kiem_thu": int(len(X_te)),
        "mae_vnd": round(mae, 0),
        "rmse_vnd": round(rmse, 0),
        "r2": round(r2, 4),
        "thoi_gian_giay": elapsed,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description="Huấn luyện hợp nhất Hệ tư vấn BookingOne")
    parser.add_argument("--luu-mo-hinh", action="store_true", help="Lưu bản mô hình huấn luyện mới vào models/ban_huan_luyen_moi/")
    args = parser.parse_args()

    print("=================================================================")
    print("  HE THONG HUAN LUYEN MO HINH HE TU VAN KHACH SAN BOOKINGONE")
    print("=================================================================")

    print("[1/4] Dang hop nhat du lieu tu MySQL -> data/bo_du_lieu_huan_luyen_he_tu_van.csv ...")
    df = xay_dung_bo_du_lieu_hop_nhat()
    print(
        f"      -> Hoan tat: {len(df)} hang phong | {df['Ma_Khach_San'].nunique()} khach san "
        f"| {UNIFIED_DATASET_PATH.stat().st_size / 1024:.1f} KB"
    )

    print("[2/4] Dang huan luyen mo hinh Goi y ngu nghia (TF-IDF + LSA-64) ...")
    res_lsa = huan_luyen_goi_y_ngu_nghia(df)
    print(
        f"      -> TF-IDF={res_lsa['so_dac_trung_tfidf']} dac trung | LSA={res_lsa['so_chieu_lsa']} chieu "
        f"| Phuong sai giai thich={res_lsa['phuong_sai_giai_thich']:.2%} ({res_lsa['thoi_gian_giay']}s)"
    )

    print("[3/4] Dang huan luyen mo hinh Chu de danh gia tieng Viet (NMF) ...")
    res_nmf = huan_luyen_chu_de_danh_gia(df)
    print(
        f"      -> {res_nmf['so_mau_danh_gia']} mau | {res_nmf['so_chu_de']} chu de "
        f"| Sai so tai tao={res_nmf['sai_so_tai_tao']} ({res_nmf['thoi_gian_giay']}s)"
    )

    print("[4/4] Dang huan luyen & danh gia mo hinh Du doan gia phong (Random Forest) ...")
    res_price = huan_luyen_du_doan_gia(df)
    print(
        f"      -> Train={res_price['so_mau_huan_luyen']} | Test={res_price['so_mau_kiem_thu']} "
        f"| MAE={res_price['mae_vnd']:,.0f} VND | RMSE={res_price['rmse_vnd']:,.0f} VND "
        f"| R2={res_price['r2']} ({res_price['thoi_gian_giay']}s)"
    )

    if args.luu_mo_hinh:
        out_dir = MODELS_DIR / "ban_huan_luyen_moi"
        out_dir.mkdir(parents=True, exist_ok=True)
        joblib.dump({"vectorizer": res_lsa["vectorizer"], "svd": res_lsa["svd"]}, out_dir / "tuong_dong_ngu_nghia_tfidf_lsa64.joblib")
        joblib.dump({"vectorizer": res_nmf["vectorizer"], "nmf": res_nmf["nmf"]}, out_dir / "chu_de_danh_gia_tieng_viet_nmf.joblib")
        joblib.dump(res_price["model"], out_dir / "mo_hinh_gia_random_forest.joblib")
        print(f"[LUU] Da luu bo mo hinh moi tai: {out_dir}")

    print("=================================================================")
    print("  HOAN TAT HUAN LUYEN VA XUAT DU LIEU THANH CONG!")
    print("=================================================================")


if __name__ == "__main__":
    main()
