"""
Module xử lý dữ liệu cho mô hình dự đoán giá phòng BookingOne
"""

import pandas as pd
import numpy as np
from typing import Tuple, List


class HotelDataPreprocessor:
    """
    Class xử lý dữ liệu hotel bookings
    
    Quy trình xử lý:
    1. Loại bỏ dòng trùng lặp
    2. Loại bỏ giá phòng âm
    3. Xử lý dữ liệu thiếu
    4. Loại bỏ outliers
    5. Chọn đặc trưng
    """
    
    def __init__(self, remove_outliers: bool = True, outlier_threshold: float = 1000.0):
        """
        Args:
            remove_outliers: Có loại bỏ outliers hay không
            outlier_threshold: Ngưỡng giá để coi là outlier (>= ngưỡng này)
        """
        self.remove_outliers = remove_outliers
        self.outlier_threshold = outlier_threshold
        
        # Các đặc trưng sử dụng cho mô hình dự đoán giá
        self.feature_columns = [
            'hotel', 'lead_time', 'arrival_date_year', 'arrival_date_month',
            'arrival_date_day_of_month', 'stays_in_weekend_nights',
            'stays_in_week_nights', 'adults', 'children', 'babies', 'meal',
            'market_segment', 'distribution_channel', 'is_repeated_guest',
            'customer_type', 'required_car_parking_spaces',
            'total_of_special_requests'
        ]
        
        self.target_column = 'adr'
    
    def load_data(self, filepath: str) -> pd.DataFrame:
        """
        Đọc dữ liệu từ file CSV
        
        Args:
            filepath: Đường dẫn đến file CSV
            
        Returns:
            DataFrame với dữ liệu gốc
        """
        df = pd.read_csv(filepath)
        print(f"Đã đọc {len(df)} dòng từ {filepath}")
        return df
    
    def remove_duplicates(self, df: pd.DataFrame) -> pd.DataFrame:
        """
        Loại bỏ các dòng trùng lặp hoàn toàn
        
        Args:
            df: DataFrame đầu vào
            
        Returns:
            DataFrame sau khi loại trùng
        """
        before = len(df)
        df = df.drop_duplicates()
        after = len(df)
        print(f"Đã loại bỏ {before - after} dòng trùng lặp")
        return df
    
    def handle_negative_prices(self, df: pd.DataFrame) -> pd.DataFrame:
        """
        Loại bỏ các dòng có giá phòng âm
        
        Args:
            df: DataFrame đầu vào
            
        Returns:
            DataFrame sau khi loại giá âm
        """
        before = len(df)
        df = df[df[self.target_column] >= 0].copy()
        after = len(df)
        print(f"Đã loại bỏ {before - after} dòng có giá âm")
        return df
    
    def handle_missing_values(self, df: pd.DataFrame) -> pd.DataFrame:
        """
        Xử lý dữ liệu thiếu:
        - Bỏ cột 'company' và 'agent' (thiếu quá nhiều)
        - Điền 'Unknown' cho 'country' thiếu
        - Điền 0 cho 'children' thiếu
        
        Args:
            df: DataFrame đầu vào
            
        Returns:
            DataFrame sau khi xử lý dữ liệu thiếu
        """
        # Bỏ cột thiếu quá nhiều
        columns_to_drop = ['company', 'agent']
        existing_cols = [col for col in columns_to_drop if col in df.columns]
        if existing_cols:
            df = df.drop(columns=existing_cols)
            print(f"Đã bỏ các cột: {existing_cols}")
        
        # Xử lý country
        if 'country' in df.columns:
            missing_country = df['country'].isnull().sum()
            if missing_country > 0:
                df['country'] = df['country'].fillna('Unknown')
                print(f"Đã điền 'Unknown' cho {missing_country} giá trị country thiếu")
        
        # Xử lý children
        if 'children' in df.columns:
            missing_children = df['children'].isnull().sum()
            if missing_children > 0:
                df['children'] = df['children'].fillna(0)
                print(f"Đã điền 0 cho {missing_children} giá trị children thiếu")
        
        return df
    
    def remove_price_outliers(self, df: pd.DataFrame) -> pd.DataFrame:
        """
        Loại bỏ outliers giá phòng (giá quá cao bất thường)
        
        Args:
            df: DataFrame đầu vào
            
        Returns:
            DataFrame sau khi loại outliers
        """
        if not self.remove_outliers:
            return df
        
        before = len(df)
        df = df[df[self.target_column] < self.outlier_threshold].copy()
        after = len(df)
        print(f"Đã loại bỏ {before - after} dòng có giá >= {self.outlier_threshold}")
        return df
    
    def select_features(self, df: pd.DataFrame) -> Tuple[pd.DataFrame, pd.Series]:
        """
        Chọn các đặc trưng và biến mục tiêu
        
        Args:
            df: DataFrame đầu vào
            
        Returns:
            Tuple (X, y) với X là DataFrame đặc trưng, y là Series mục tiêu
        """
        # Kiểm tra các cột cần thiết có tồn tại không
        missing_features = [col for col in self.feature_columns if col not in df.columns]
        if missing_features:
            print(f"CẢNH BÁO: Các cột sau không tồn tại trong dữ liệu: {missing_features}")
            # Chỉ lấy các cột tồn tại
            available_features = [col for col in self.feature_columns if col in df.columns]
        else:
            available_features = self.feature_columns
        
        if self.target_column not in df.columns:
            raise ValueError(f"Cột mục tiêu '{self.target_column}' không tồn tại trong dữ liệu")
        
        X = df[available_features].copy()
        y = df[self.target_column].copy()
        
        print(f"Đã chọn {len(available_features)} đặc trưng và {len(y)} mẫu")
        return X, y
    
    def preprocess(self, df: pd.DataFrame) -> Tuple[pd.DataFrame, pd.Series]:
        """
        Thực hiện toàn bộ quy trình tiền xử lý
        
        Args:
            df: DataFrame gốc
            
        Returns:
            Tuple (X, y) đã xử lý
        """
        print("\n=== BẮT ĐẦU TIỀN XỬ LÝ DỮ LIỆU ===")
        print(f"Kích thước ban đầu: {df.shape}")
        
        # Bước 1: Loại trùng
        df = self.remove_duplicates(df)
        
        # Bước 2: Loại giá âm
        df = self.handle_negative_prices(df)
        
        # Bước 3: Xử lý dữ liệu thiếu
        df = self.handle_missing_values(df)
        
        # Bước 4: Loại outliers
        df = self.remove_price_outliers(df)
        
        # Loại trùng lần nữa sau các bước xử lý
        df = self.remove_duplicates(df)
        
        print(f"Kích thước sau xử lý: {df.shape}")
        
        # Bước 5: Chọn đặc trưng
        X, y = self.select_features(df)
        
        print("=== HOÀN THÀNH TIỀN XỬ LÝ ===\n")
        return X, y
    
    def get_data_summary(self, X: pd.DataFrame, y: pd.Series) -> dict:
        """
        Tạo báo cáo tóm tắt về dữ liệu
        
        Args:
            X: DataFrame đặc trưng
            y: Series mục tiêu
            
        Returns:
            Dictionary chứa thông tin tóm tắt
        """
        summary = {
            'n_samples': len(X),
            'n_features': len(X.columns),
            'features': list(X.columns),
            'target': self.target_column,
            'target_stats': {
                'mean': float(y.mean()),
                'std': float(y.std()),
                'min': float(y.min()),
                'max': float(y.max()),
                'median': float(y.median())
            },
            'missing_values': {
                col: int(X[col].isnull().sum()) 
                for col in X.columns if X[col].isnull().sum() > 0
            }
        }
        return summary


def xu_ly_du_lieu_khach_san(
    filepath: str,
    remove_outliers: bool = True,
    outlier_threshold: float = 1000.0
) -> Tuple[pd.DataFrame, pd.Series, dict]:
    """
    Ham tien ich de xu ly du lieu hotel bookings
    
    Args:
        filepath: Đường dẫn đến file CSV
        remove_outliers: Có loại bỏ outliers hay không
        outlier_threshold: Ngưỡng giá để coi là outlier
        
    Returns:
        Tuple (X, y, summary) với:
        - X: DataFrame đặc trưng đã xử lý
        - y: Series mục tiêu
        - summary: Dictionary thông tin tóm tắt
    """
    preprocessor = HotelDataPreprocessor(
        remove_outliers=remove_outliers,
        outlier_threshold=outlier_threshold
    )
    
    # Đọc và xử lý dữ liệu
    df = preprocessor.load_data(filepath)
    X, y = preprocessor.preprocess(df)
    
    # Tạo báo cáo
    summary = preprocessor.get_data_summary(X, y)
    
    return X, y, summary


if __name__ == "__main__":
    # Test module
    import os
    
    data_path = os.path.join("..", "data", "hotel_bookings.csv")
    
    if os.path.exists(data_path):
        X, y, summary = xu_ly_du_lieu_khach_san(data_path)
        
        print("\n=== THÔNG TIN DỮ LIỆU ===")
        print(f"Số mẫu: {summary['n_samples']}")
        print(f"Số đặc trưng: {summary['n_features']}")
        print(f"\nThống kê giá phòng ({summary['target']}):")
        for key, value in summary['target_stats'].items():
            print(f"  {key}: {value:.2f}")
        
        if summary['missing_values']:
            print(f"\nDữ liệu thiếu: {summary['missing_values']}")
        else:
            print("\nKhông còn dữ liệu thiếu")
    else:
        print(f"Không tìm thấy file: {data_path}")
