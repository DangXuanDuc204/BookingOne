"""
Kiểm thử và đánh giá toàn diện mô hình Random Forest dự đoán giá phòng tham khảo
(`BookingOne_AI/models/bookingone_price_model.joblib`) và đối chiếu baseline,
dữ liệu Hotel Booking Demand (Bồ Đào Nha - EUR) với dữ liệu thực tế BookingOne (VNĐ).
"""

from __future__ import annotations

import json
import math
import os
import subprocess
import sys
from typing import Any, Dict, List

import joblib
import numpy as np
import pandas as pd
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import train_test_split

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(CURRENT_DIR)
SRC_DIR = os.path.join(PROJECT_ROOT, "src")
if PROJECT_ROOT not in sys.path:
    sys.path.insert(0, PROJECT_ROOT)
if SRC_DIR not in sys.path:
    sys.path.insert(0, SRC_DIR)

from src.xu_ly_du_lieu import xu_ly_du_lieu_khach_san
from src.goi_y_theo_noi_dung import DEFAULT_PHP_CLI, DEFAULT_DB_HOST, DEFAULT_DB_NAME, DEFAULT_DB_USER, DEFAULT_DB_PASS


def load_mysql_room_prices_vnd() -> List[float]:
    php_bin = DEFAULT_PHP_CLI if os.path.exists(DEFAULT_PHP_CLI) else "php"
    script = (
        "$pdo = new PDO('mysql:host=' . $argv[1] . ';dbname=' . $argv[2] . ';charset=utf8mb4', $argv[3], $argv[4]);"
        "$rows = $pdo->query(\"SELECT COALESCE(Gia_Khuyen_Mai, Gia_Moi_Dem) AS p FROM GIA_PHONG WHERE Trang_Thai='active'\")->fetchAll(PDO::FETCH_COLUMN);"
        "echo json_encode(array_map('floatval', $rows));"
    )
    proc = subprocess.run(
        [php_bin, "-r", script, DEFAULT_DB_HOST, DEFAULT_DB_NAME, DEFAULT_DB_USER, DEFAULT_DB_PASS],
        capture_output=True,
        text=True,
        encoding="utf-8",
        check=True,
    )
    return json.loads(proc.stdout)


def main() -> int:
    rf_path = os.path.join(PROJECT_ROOT, "models", "bookingone_price_model.joblib")
    base_path = os.path.join(PROJECT_ROOT, "models", "baseline_model.joblib")
    csv_path = os.path.join(PROJECT_ROOT, "data", "hotel_bookings.csv")
    metrics_path = os.path.join(PROJECT_ROOT, "models", "bookingone_price_metrics.json")

    rf_model = joblib.load(rf_path)
    base_model = joblib.load(base_path)
    with open(metrics_path, "r", encoding="utf-8") as f:
        saved_metrics = json.load(f)

    print("=== 1. CẤU TRÚC MÔ HÌNH RANDOM FOREST ===")
    rf_step = rf_model.named_steps["regressor"]
    pre_step = rf_model.named_steps["preprocessor"]
    expected_features = list(rf_model.feature_names_in_)
    print(f"Pipeline steps: {list(rf_model.named_steps.keys())}")
    print(f"RandomForest params: n_estimators={rf_step.n_estimators}, max_depth={rf_step.max_depth}, "
          f"min_samples_split={rf_step.min_samples_split}, min_samples_leaf={rf_step.min_samples_leaf}")
    print(f"Số đặc trưng đầu vào: {len(expected_features)}")
    print(f"Danh sách 17 đặc trưng: {expected_features}")

    print("\n=== 2. ĐÁNH GIÁ LẠI TRÊN TẬP TRAIN/TEST ĐỘC LẬP & ĐỐI CHIẾU BASELINE ===")
    X, y, df_clean = xu_ly_du_lieu_khach_san(csv_path, remove_outliers=True, outlier_threshold=1000.0)
    X_train, X_test, y_train, y_test = train_test_split(X, y, test_size=0.2, random_state=42)

    y_train_pred = rf_model.predict(X_train)
    y_test_pred = rf_model.predict(X_test)
    y_base_pred = base_model.predict(X_test)

    train_mae = mean_absolute_error(y_train, y_train_pred)
    train_rmse = float(np.sqrt(mean_squared_error(y_train, y_train_pred)))
    train_r2 = r2_score(y_train, y_train_pred)

    test_mae = mean_absolute_error(y_test, y_test_pred)
    test_rmse = float(np.sqrt(mean_squared_error(y_test, y_test_pred)))
    test_r2 = r2_score(y_test, y_test_pred)

    base_mae = mean_absolute_error(y_test, y_base_pred)
    base_rmse = float(np.sqrt(mean_squared_error(y_test, y_base_pred)))
    base_r2 = r2_score(y_test, y_base_pred)

    print(f"Train (n={len(X_train)}): MAE={train_mae:.4f} EUR | RMSE={train_rmse:.4f} EUR | R2={train_r2:.4f}")
    print(f"Test  (n={len(X_test)}):  MAE={test_mae:.4f} EUR | RMSE={test_rmse:.4f} EUR | R2={test_r2:.4f}")
    print(f"Dummy (n={len(X_test)}):  MAE={base_mae:.4f} EUR | RMSE={base_rmse:.4f} EUR | R2={base_r2:.6f}")
    print(f"Overfitting gap (Test R2 - Train R2): {test_r2 - train_r2:.4f} | (Test MAE - Train MAE): {test_mae - train_mae:.4f} EUR")

    print("\n=== 3. KIỂM TRA ĐƠN VỊ TIỀN TỆ & PHÂN PHỐI DỮ LIỆU ===")
    print(f"ADR (Hotel Booking Demand - Bồ Đào Nha, năm {sorted(X['arrival_date_year'].unique().tolist())}): "
          f"min={y.min():.2f} EUR, median={y.median():.2f} EUR, mean={y.mean():.2f} EUR, max={y.max():.2f} EUR")
    vnd_prices = load_mysql_room_prices_vnd()
    print(f"GIA_PHONG thực tế BookingOne (Việt Nam - VNĐ, n={len(vnd_prices)}): "
          f"min={min(vnd_prices):,.0f} đ, mean={np.mean(vnd_prices):,.0f} đ, max={max(vnd_prices):,.0f} đ")

    print("\n=== 4. KIỂM TRA ĐẶC TRƯNG WEBSITE CÓ vs MÔ HÌNH YÊU CẦU ===")
    website_available_inputs = {
        "adults (so_nguoi_lon)",
        "children (so_tre_em)",
        "stays_in_weekend_nights + stays_in_week_nights (tu ngay nhan/tra)",
        "arrival_date_year, arrival_date_month, arrival_date_day_of_month (tu thoi diem luu tru)",
    }
    missing_from_website = [
        "hotel ('Resort Hotel' / 'City Hotel' - mô hình chỉ biết 2 khách sạn ở Bồ Đào Nha, không phải khách sạn VN)",
        "lead_time (số ngày đặt trước - nếu dùng trực tiếp cần tính từ ngày hiện tại)",
        "babies",
        "meal ('BB', 'FB', 'HB', 'SC')",
        "market_segment ('Online TA', 'Direct', 'Corporate', ...)",
        "distribution_channel ('TA/TO', 'Direct', 'Corporate')",
        "is_repeated_guest",
        "customer_type ('Transient', 'Contract', ...)",
        "required_car_parking_spaces",
        "total_of_special_requests",
    ]
    print("Website có thể cung cấp trực tiếp:", sorted(website_available_inputs))
    print("Đặc trưng mô hình yêu cầu nhưng website CHƯA có / không tương thích:", missing_from_website)

    print("\n=== 5. VÍ DỤ DỰ ĐOÁN TRỰC TIẾP & KIỂM TRA ĐẦU VÀO KHÔNG HỢP LỆ ===")
    sample_row = X_test.iloc[[0]].copy()
    pred_sample = float(rf_model.predict(sample_row)[0])
    actual_sample = float(y_test.iloc[0])
    print(f"Ví dụ 1 (mẫu hợp lệ từ tập test Bồ Đào Nha): hotel={sample_row['hotel'].iloc[0]}, "
          f"year={sample_row['arrival_date_year'].iloc[0]}, month={sample_row['arrival_date_month'].iloc[0]}, "
          f"adults={sample_row['adults'].iloc[0]}, Dự đoán={pred_sample:.2f} EUR, Thực tế={actual_sample:.2f} EUR")

    # Ví dụ 2: Thời điểm lưu trú 2026 ở Việt Nam (ngoài phạm vi 2015-2017 của tập huấn luyện)
    sample_2026 = sample_row.copy()
    sample_2026["arrival_date_year"] = 2026
    sample_2026["arrival_date_month"] = "December"
    pred_2026 = float(rf_model.predict(sample_2026)[0])
    print(f"Ví dụ 2 (ngoại suy năm 2026 trên mẫu đó): Dự đoán={pred_2026:.2f} EUR (vẫn là EUR Bồ Đào Nha, không phải VNĐ)")

    # Kiểm tra đầu vào thiếu cột bắt buộc (không tự điền giá trị giả)
    results = []

    def record(tc: str, passed: bool, detail: str) -> None:
        results.append((tc, passed, detail))
        print(f"[{'PASS' if passed else 'FAIL'}] {tc}: {detail}")

    tc01 = abs(test_mae - saved_metrics["random_forest"]["mae"]) < 1e-6 and abs(test_r2 - saved_metrics["random_forest"]["r2"]) < 1e-6
    record("TC01 - Tái lập chính xác MAE, RMSE, R2 trên tập test độc lập", tc01,
           f"MAE={test_mae:.4f} EUR, RMSE={test_rmse:.4f} EUR, R2={test_r2:.4f}")

    tc02 = test_mae < base_mae and test_r2 > base_r2
    record("TC02 - Random Forest vượt trội DummyRegressor baseline", tc02,
           f"RF MAE={test_mae:.4f} vs Dummy MAE={base_mae:.4f} (-{(1 - test_mae/base_mae)*100:.2f}%)")

    tc03 = (train_r2 - test_r2) < 0.15
    record("TC03 - Kiểm tra mức độ overfitting (Train R2 vs Test R2)", tc03,
           f"Train R2={train_r2:.4f}, Test R2={test_r2:.4f}, Gap={train_r2 - test_r2:.4f} (lưu ý chênh lệch ~0.075)")

    # TC04: Đầu vào thiếu cột -> scikit-learn phải báo lỗi ValueError (không tự bịa)
    incomplete_df = pd.DataFrame([{"adults": 2, "children": 0}])
    incomplete_rejected = False
    try:
        rf_model.predict(incomplete_df)
    except Exception as exc:
        incomplete_rejected = True
        incomplete_err = f"{type(exc).__name__}: {str(exc)[:120]}"
    else:
        incomplete_err = "Không báo lỗi"
    record("TC04 - Từ chối đầu vào thiếu đặc trưng website chưa có (không tự bịa giá trị giả)", incomplete_rejected, incomplete_err)

    # TC05: Xác nhận không tương thích tiền tệ & miền dữ liệu (EUR Bồ Đào Nha vs VNĐ Việt Nam)
    currency_mismatch_verified = (y.mean() < 500.0 and min(vnd_prices) > 100000.0)
    record("TC05 - Xác minh chênh lệch đơn vị tiền tệ (ADR EUR vs GIA_PHONG VNĐ)", currency_mismatch_verified,
           f"ADR_mean={y.mean():.2f} EUR vs GIA_PHONG_min={min(vnd_prices):,.0f} VNĐ")

    passed = sum(1 for _, ok, _ in results if ok)
    print(f"\n=== TỔNG KẾT KIỂM THỬ RANDOM FOREST: {passed}/{len(results)} PASS ===")
    print("KẾT LUẬN TÍCH HỢP WEBSITE BOOKINGONE: CHƯA ĐỦ ĐIỀU KIỆN TÍCH HỢP TRỰC TIẾP (do lệch tiền tệ EUR vs VNĐ, dữ liệu Bồ Đào Nha 2015-2017 và thiếu đặc trưng đầu vào trên website).")
    return 0 if passed == len(results) else 1


if __name__ == "__main__":
    raise SystemExit(main())
