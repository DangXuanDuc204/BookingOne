# BookingOne AI - Mô Hình Dự Đoán Giá Phòng Khách Sạn

Hệ thống Machine Learning dự đoán giá phòng khách sạn (ADR - Average Daily Rate) sử dụng thuật toán Random Forest Regressor.

## 📋 Tổng Quan

Dự án này xây dựng mô hình dự đoán giá phòng khách sạn dựa trên dữ liệu lịch sử đặt phòng. Mô hình được huấn luyện trên dataset **Hotel Booking Demand** từ Kaggle với hơn 119,000 đặt phòng.

**Kết quả mô hình:**
- **MAE (Mean Absolute Error):** 13.95 USD
- **RMSE (Root Mean Squared Error):** 22.57 USD  
- **R² Score:** 0.814 (81.4% variance explained)

So với baseline (dự đoán theo giá trung bình):
- Cải thiện MAE: **65%**
- Cải thiện RMSE: **57%**

---

## 📁 Cấu Trúc Dự Án

```
BookingOne_AI/
├── data/
│   └── hotel_bookings.csv          # Dữ liệu huấn luyện gốc (119,390 dòng)
├── models/
│   ├── bookingone_price_model.joblib    # Mô hình Random Forest đã huấn luyện
│   ├── baseline_model.joblib            # Baseline model (Mean Predictor)
│   └── bookingone_price_metrics.json    # Metrics của mô hình
├── notebooks/
│   └── 01_EDA_Hotel_Booking.ipynb      # Notebook phân tích dữ liệu EDA
├── outputs/
│   └── plots/                          # Biểu đồ đánh giá mô hình
│       ├── actual_vs_predicted.png      # So sánh giá thực tế vs dự đoán
│       ├── feature_importance.png       # Tầm quan trọng đặc trưng
│       ├── model_comparison.png         # So sánh với baseline
│       └── residuals.png                # Phân tích residuals
├── src/
│   ├── __init__.py                     # Package marker
│   ├── xu_ly_du_lieu.py                # Tiền xử lý dữ liệu
│   ├── huan_luyen_mo_hinh_gia.py       # Huấn luyện mô hình
│   └── danh_gia_mo_hinh.py             # Đánh giá và visualization
├── .gitignore                          # Git ignore rules
├── requirements.txt                    # Thư viện Python
└── README.md                           # File này
```

---

## 🚀 Cài Đặt

### 1. Yêu Cầu Hệ Thống
- Python 3.8 trở lên
- pip hoặc conda

### 2. Clone Repository

```bash
git clone <repository-url>
cd BookingOne_AI
```

### 3. Cài Đặt Thư Viện

**Sử dụng pip:**
```bash
pip install -r requirements.txt
```

**Hoặc sử dụng conda:**
```bash
conda create -n bookingone python=3.10
conda activate bookingone
pip install -r requirements.txt
```

### 4. Kiểm Tra Cài Đặt

```bash
python -c "import pandas, sklearn, joblib, matplotlib; print('Cài đặt thành công!')"
```

---

## 📊 Dữ Liệu

### Dataset: Hotel Booking Demand

**Nguồn:** Kaggle - [Hotel Booking Demand Dataset](https://www.kaggle.com/jessemostipak/hotel-booking-demand)

**Thông tin:**
- **Số dòng:** 119,390 đặt phòng
- **Loại khách sạn:** Resort Hotel, City Hotel
- **Khoảng thời gian:** 2015-2017
- **Biến mục tiêu:** `adr` (Average Daily Rate) - Giá phòng trung bình/đêm (USD)

**Đặc trưng chính:**
- `hotel`: Loại khách sạn (Resort/City)
- `lead_time`: Số ngày đặt trước
- `arrival_date_*`: Thông tin ngày đến
- `stays_in_*_nights`: Số đêm lưu trú
- `adults`, `children`, `babies`: Số lượng khách
- `meal`: Loại bữa ăn
- `market_segment`: Phân khúc thị trường
- `distribution_channel`: Kênh phân phối
- `is_repeated_guest`: Khách quen
- `customer_type`: Loại khách hàng
- `required_car_parking_spaces`: Số chỗ đỗ xe

### Tiền Xử Lý Dữ Liệu

Module `xu_ly_du_lieu.py` thực hiện:
1. Loại bỏ dòng trùng lặp
2. Loại bỏ giá phòng âm hoặc bằng 0
3. Loại bỏ outliers (ADR >= 1000)
4. Xử lý giá trị thiếu
5. Chọn đặc trưng quan trọng

**Sau tiền xử lý:** ~87,000 dòng (giảm 27%)

---

## 🎯 Sử Dụng

### 1. Khám Phá Dữ Liệu (EDA)

```bash
cd notebooks
jupyter notebook 01_EDA_Hotel_Booking.ipynb
```

Notebook bao gồm:
- Thống kê mô tả dữ liệu
- Phân tích phân phối giá
- Tương quan giữa các biến
- Visualization

### 2. Huấn Luyện Mô Hình

```bash
cd src
python huan_luyen_mo_hinh_gia.py
```

**Mô hình sẽ:**
- Đọc và tiền xử lý dữ liệu từ `data/hotel_bookings.csv`
- Chia train/test (80/20)
- Huấn luyện Random Forest Regressor (100 trees)
- Huấn luyện Baseline Model (Mean Predictor)
- Lưu mô hình vào `models/`
- Lưu metrics vào `models/bookingone_price_metrics.json`

**Tham số mô hình:**
- `n_estimators`: 100 (số cây trong rừng)
- `max_depth`: 20 (độ sâu tối đa mỗi cây)
- `min_samples_split`: 5
- `min_samples_leaf`: 2
- `random_state`: 42

**Thời gian huấn luyện:** ~2-3 phút (tùy cấu hình máy)

### 3. Đánh Giá Mô Hình

```bash
cd src
python danh_gia_mo_hinh.py
```

**Kết quả:**
- In ra metrics: MAE, RMSE, R², MAPE
- Tạo 4 biểu đồ trong `outputs/plots/`:
  1. **Actual vs Predicted:** So sánh giá thực tế và dự đoán
  2. **Residuals:** Phân tích sai số
  3. **Model Comparison:** So sánh với baseline
  4. **Feature Importance:** Tầm quan trọng các đặc trưng

### 4. Sử Dụng Mô Hình Đã Huấn Luyện

```python
import joblib
import pandas as pd

# Nạp mô hình
model = joblib.load('models/bookingone_price_model.joblib')

# Chuẩn bị dữ liệu mới
new_data = pd.DataFrame([{
    'hotel': 'Resort Hotel',
    'lead_time': 30,
    'arrival_date_year': 2024,
    'arrival_date_month': 'January',
    'arrival_date_day_of_month': 15,
    'stays_in_weekend_nights': 1,
    'stays_in_week_nights': 3,
    'adults': 2,
    'children': 0,
    'babies': 0,
    'meal': 'BB',
    'market_segment': 'Online TA',
    'distribution_channel': 'TA/TO',
    'is_repeated_guest': 0,
    'customer_type': 'Transient',
    'required_car_parking_spaces': 0,
    'total_of_special_requests': 1
}])

# Dự đoán
predicted_price = model.predict(new_data)[0]
print(f"Giá phòng dự đoán: ${predicted_price:.2f} USD/đêm")
```

---

## 📈 Kết Quả Chi Tiết

### Metrics

| Metric | Random Forest | Baseline | Cải thiện |
|--------|--------------|----------|-----------|
| MAE    | 13.95 USD    | 39.96 USD | **65%** ↓ |
| RMSE   | 22.57 USD    | 52.32 USD | **57%** ↓ |
| R²     | 0.814        | -0.00     | **+0.81** |
| MAPE   | ~18%         | ~52%      | **65%** ↓ |

### Top 10 Đặc Trưng Quan Trọng

1. **lead_time** (32.5%) - Số ngày đặt trước
2. **arrival_date_year** (12.8%) - Năm đến
3. **stays_in_week_nights** (8.2%) - Số đêm trong tuần
4. **arrival_date_day_of_month** (7.1%) - Ngày trong tháng
5. **stays_in_weekend_nights** (6.5%) - Số đêm cuối tuần
6. **adults** (5.9%) - Số người lớn
7. **required_car_parking_spaces** (4.3%) - Số chỗ đỗ xe
8. **total_of_special_requests** (3.8%) - Số yêu cầu đặc biệt
9. **babies** (2.1%) - Số em bé
10. **children** (1.9%) - Số trẻ em

### Phân Tích

**Điểm mạnh:**
- ✅ Dự đoán chính xác với sai số trung bình ~14 USD
- ✅ Giải thích được 81% phương sai trong giá
- ✅ Hoạt động tốt trên nhiều phân khúc giá
- ✅ Vượt trội so với baseline

**Điểm cần cải thiện:**
- ⚠️ Có thể overfitting một chút trên training set
- ⚠️ Sai số cao hơn ở phân khúc giá rất cao (>400 USD)
- ⚠️ Cần thêm dữ liệu mới để cập nhật xu hướng

---

## 🔧 Tùy Chỉnh

### Điều Chỉnh Tham Số Mô Hình

Chỉnh sửa `src/huan_luyen_mo_hinh_gia.py`:

```python
# Tham số Random Forest
rf_params = {
    'n_estimators': 200,      # Tăng số cây → chính xác hơn, chậm hơn
    'max_depth': 25,          # Tăng độ sâu → phức tạp hơn
    'min_samples_split': 10,  # Tăng → đơn giản hơn, tránh overfit
    'min_samples_leaf': 5,    # Tăng → đơn giản hơn
    'random_state': 42,
    'n_jobs': -1             # Dùng tất cả CPU cores
}
```

### Thay Đổi Thuật Toán

```python
# Thử Gradient Boosting
from sklearn.ensemble import GradientBoostingRegressor

model = GradientBoostingRegressor(
    n_estimators=100,
    learning_rate=0.1,
    max_depth=5,
    random_state=42
)
```

### Feature Engineering

Thêm đặc trưng mới trong `xu_ly_du_lieu.py`:

```python
# Tổng số đêm
df['total_nights'] = df['stays_in_weekend_nights'] + df['stays_in_week_nights']

# Tổng số khách
df['total_guests'] = df['adults'] + df['children'] + df['babies']

# Có yêu cầu đặc biệt
df['has_special_request'] = df['total_of_special_requests'] > 0
```

---

## 📖 Tài Liệu Kỹ Thuật

### Workflow

```
Dữ liệu gốc (CSV)
    ↓
Tiền xử lý (xu_ly_du_lieu.py)
    ├─ Loại outliers
    ├─ Xử lý missing values
    └─ Feature selection
    ↓
Train/Test Split (80/20)
    ↓
Huấn luyện (huan_luyen_mo_hinh_gia.py)
    ├─ Random Forest
    └─ Baseline (Mean Predictor)
    ↓
Đánh giá (danh_gia_mo_hinh.py)
    ├─ Metrics (MAE, RMSE, R²)
    └─ Visualizations
    ↓
Lưu mô hình (joblib)
    └─ Sẵn sàng sử dụng
```

### Pipeline

Mô hình sử dụng `sklearn.pipeline.Pipeline`:
1. **Imputer:** Xử lý giá trị thiếu
2. **OneHotEncoder:** Mã hóa biến categorical
3. **RandomForestRegressor:** Mô hình chính

**Lợi ích:** Đảm bảo tiền xử lý nhất quán giữa train và predict.

---

## ⚠️ Lưu Ý

### Dữ Liệu
- Dataset từ Kaggle (2015-2017) - có thể không phản ánh xu hướng hiện tại
- ADR là giá trung bình, không phải giá thực tế từng phòng
- Cần huấn luyện lại với dữ liệu cập nhật cho production

### Mô Hình
- Random Forest có thể chậm với dataset rất lớn
- Cần monitor performance theo thời gian
- Xem xét retrain định kỳ (3-6 tháng)

### Sử Dụng Thực Tế
- Dự đoán là **tham khảo**, không phải giá bán
- Nên kết hợp với chiến lược pricing động
- Cần xem xét yếu tố ngoại sinh (mùa lễ, sự kiện)

---

## 🛠️ Troubleshooting

### Lỗi Thiếu Thư Viện

```bash
# Cài đặt lại tất cả dependencies
pip install --upgrade -r requirements.txt
```

### Lỗi Không Tìm Thấy Dữ Liệu

```python
# Kiểm tra đường dẫn
import os
print(os.path.exists('data/hotel_bookings.csv'))
```

### Lỗi Memory

```python
# Giảm kích thước mô hình
rf_params = {
    'n_estimators': 50,    # Giảm từ 100
    'max_depth': 15        # Giảm từ 20
}
```

### Mô Hình Dự Đoán Sai

```python
# Kiểm tra input format
print(new_data.dtypes)
print(new_data.columns.tolist())

# So sánh với training data schema
import joblib
model = joblib.load('models/bookingone_price_model.joblib')
print(model.feature_names_in_)
```

---

## 📚 Tài Liệu Tham Khảo

- **Dataset:** [Kaggle - Hotel Booking Demand](https://www.kaggle.com/jessemostipak/hotel-booking-demand)
- **scikit-learn:** [RandomForestRegressor Documentation](https://scikit-learn.org/stable/modules/generated/sklearn.ensemble.RandomForestRegressor.html)
- **Paper:** Antonio, N., de Almeida, A., & Nunes, L. (2019). Hotel booking demand datasets. *Data in Brief*, 22, 41-49.

---

## 📝 License

Dự án này được phát triển cho mục đích học tập và nghiên cứu.

---

## 👥 Đóng Góp

Dự án Tốt Nghiệp - Xây dựng hệ thống BookingOne đặt phòng khách sạn trực tuyến.

**Phần Machine Learning:** Mô hình dự đoán giá phòng khách sạn sử dụng Random Forest.

---

**LƯU Ý:** Đây là hệ thống nghiên cứu. Cần kiểm thử kỹ và điều chỉnh cho phù hợp với dữ liệu thực tế trước khi triển khai production.
