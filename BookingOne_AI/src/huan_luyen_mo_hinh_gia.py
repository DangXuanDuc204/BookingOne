"""
Module huấn luyện mô hình dự đoán giá phòng với baseline comparison
"""

import os
import json
import joblib
import numpy as np
import pandas as pd
from pathlib import Path
from typing import Tuple, Dict, Any

from sklearn.model_selection import train_test_split
from sklearn.pipeline import Pipeline
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import OneHotEncoder
from sklearn.impute import SimpleImputer
from sklearn.ensemble import RandomForestRegressor
from sklearn.dummy import DummyRegressor
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

from xu_ly_du_lieu import xu_ly_du_lieu_khach_san


class PriceModelTrainer:
    """
    Class huấn luyện mô hình dự đoán giá phòng
    Bao gồm baseline model để so sánh
    """
    
    def __init__(
        self,
        test_size: float = 0.2,
        random_state: int = 42,
        model_params: Dict[str, Any] = None
    ):
        """
        Args:
            test_size: Tỷ lệ dữ liệu test
            random_state: Seed cho reproducibility
            model_params: Tham số cho RandomForestRegressor
        """
        self.test_size = test_size
        self.random_state = random_state
        
        # Tham số mặc định cho Random Forest
        if model_params is None:
            self.model_params = {
                'n_estimators': 100,
                'max_depth': 20,
                'min_samples_split': 5,
                'min_samples_leaf': 2,
                'random_state': random_state,
                'n_jobs': -1,
                'verbose': 0
            }
        else:
            self.model_params = model_params
        
        self.model = None
        self.baseline_model = None
        self.preprocessor = None
        self.feature_names = None
    
    def create_preprocessor(self, X: pd.DataFrame) -> ColumnTransformer:
        """
        Tạo preprocessor với SimpleImputer và OneHotEncoder
        
        Args:
            X: DataFrame đặc trưng
            
        Returns:
            ColumnTransformer đã cấu hình
        """
        # Phân loại cột số và cột chữ
        numeric_features = X.select_dtypes(include=['int64', 'float64']).columns.tolist()
        categorical_features = X.select_dtypes(include=['object']).columns.tolist()
        
        print(f"Đặc trưng số: {len(numeric_features)} cột")
        print(f"Đặc trưng phân loại: {len(categorical_features)} cột")
        
        # Pipeline cho cột số: chỉ impute
        numeric_transformer = Pipeline(steps=[
            ('imputer', SimpleImputer(strategy='median'))
        ])
        
        # Pipeline cho cột chữ: impute + one-hot encoding
        categorical_transformer = Pipeline(steps=[
            ('imputer', SimpleImputer(strategy='most_frequent')),
            ('onehot', OneHotEncoder(handle_unknown='ignore', sparse_output=False))
        ])
        
        # Kết hợp
        preprocessor = ColumnTransformer(
            transformers=[
                ('num', numeric_transformer, numeric_features),
                ('cat', categorical_transformer, categorical_features)
            ]
        )
        
        return preprocessor
    
    def split_data(
        self,
        X: pd.DataFrame,
        y: pd.Series
    ) -> Tuple[pd.DataFrame, pd.DataFrame, pd.Series, pd.Series]:
        """
        Chia dữ liệu thành train/test
        
        Args:
            X: DataFrame đặc trưng
            y: Series mục tiêu
            
        Returns:
            Tuple (X_train, X_test, y_train, y_test)
        """
        X_train, X_test, y_train, y_test = train_test_split(
            X, y,
            test_size=self.test_size,
            random_state=self.random_state
        )
        
        print(f"\nĐã chia dữ liệu:")
        print(f"  Train: {len(X_train)} mẫu")
        print(f"  Test: {len(X_test)} mẫu")
        
        return X_train, X_test, y_train, y_test
    
    def train_baseline(
        self,
        X_train: pd.DataFrame,
        y_train: pd.Series
    ) -> Pipeline:
        """
        Huấn luyện baseline model (dự đoán theo trung bình)
        
        Args:
            X_train: Dữ liệu train
            y_train: Giá train
            
        Returns:
            Pipeline baseline model
        """
        print("\n=== HUẤN LUYỆN BASELINE MODEL ===")
        
        preprocessor = self.create_preprocessor(X_train)
        
        baseline_pipeline = Pipeline(steps=[
            ('preprocessor', preprocessor),
            ('regressor', DummyRegressor(strategy='mean'))
        ])
        
        baseline_pipeline.fit(X_train, y_train)
        print("Đã huấn luyện Baseline Model (dự đoán theo trung bình)")
        
        return baseline_pipeline
    
    def train_model(
        self,
        X_train: pd.DataFrame,
        y_train: pd.Series
    ) -> Pipeline:
        """
        Huấn luyện Random Forest model
        
        Args:
            X_train: Dữ liệu train
            y_train: Giá train
            
        Returns:
            Pipeline model đã huấn luyện
        """
        print("\n=== HUẤN LUYỆN RANDOM FOREST MODEL ===")
        
        self.preprocessor = self.create_preprocessor(X_train)
        self.feature_names = X_train.columns.tolist()
        
        model_pipeline = Pipeline(steps=[
            ('preprocessor', self.preprocessor),
            ('regressor', RandomForestRegressor(**self.model_params))
        ])
        
        print(f"Tham số mô hình: {self.model_params}")
        print("Đang huấn luyện...")
        
        model_pipeline.fit(X_train, y_train)
        
        print("Đã huấn luyện xong Random Forest Model!")
        
        return model_pipeline
    
    def evaluate(
        self,
        model: Pipeline,
        X_test: pd.DataFrame,
        y_test: pd.Series,
        model_name: str = "Model"
    ) -> Dict[str, float]:
        """
        Đánh giá mô hình
        
        Args:
            model: Model đã huấn luyện
            X_test: Dữ liệu test
            y_test: Giá test
            model_name: Tên mô hình để hiển thị
            
        Returns:
            Dictionary chứa các chỉ số đánh giá
        """
        y_pred = model.predict(X_test)
        
        mae = mean_absolute_error(y_test, y_pred)
        rmse = np.sqrt(mean_squared_error(y_test, y_pred))
        r2 = r2_score(y_test, y_pred)
        
        metrics = {
            'mae': mae,
            'rmse': rmse,
            'r2': r2
        }
        
        print(f"\n=== ĐÁNH GIÁ {model_name.upper()} ===")
        print(f"MAE:  {mae:.4f}")
        print(f"RMSE: {rmse:.4f}")
        print(f"R²:   {r2:.4f}")
        
        return metrics
    
    def train_and_evaluate(
        self,
        X: pd.DataFrame,
        y: pd.Series
    ) -> Dict[str, Any]:
        """
        Quy trình đầy đủ: chia dữ liệu, huấn luyện và đánh giá cả 2 mô hình
        
        Args:
            X: DataFrame đặc trưng
            y: Series mục tiêu
            
        Returns:
            Dictionary chứa kết quả và mô hình
        """
        # Chia dữ liệu
        X_train, X_test, y_train, y_test = self.split_data(X, y)
        
        # Huấn luyện baseline
        self.baseline_model = self.train_baseline(X_train, y_train)
        baseline_metrics = self.evaluate(
            self.baseline_model, X_test, y_test, "Baseline"
        )
        
        # Huấn luyện Random Forest
        self.model = self.train_model(X_train, y_train)
        model_metrics = self.evaluate(
            self.model, X_test, y_test, "Random Forest"
        )
        
        # So sánh
        print("\n=== SO SÁNH MÔ HÌNH ===")
        print(f"Cải thiện MAE:  {((baseline_metrics['mae'] - model_metrics['mae']) / baseline_metrics['mae'] * 100):.2f}%")
        print(f"Cải thiện RMSE: {((baseline_metrics['rmse'] - model_metrics['rmse']) / baseline_metrics['rmse'] * 100):.2f}%")
        print(f"R² Baseline:    {baseline_metrics['r2']:.4f}")
        print(f"R² Random Forest: {model_metrics['r2']:.4f}")
        
        # Lưu predictions để phân tích sau
        y_pred = self.model.predict(X_test)
        y_pred_baseline = self.baseline_model.predict(X_test)
        
        results = {
            'model': self.model,
            'baseline_model': self.baseline_model,
            'model_metrics': model_metrics,
            'baseline_metrics': baseline_metrics,
            'feature_names': self.feature_names,
            'test_predictions': {
                'y_test': y_test.values,
                'y_pred': y_pred,
                'y_pred_baseline': y_pred_baseline
            },
            'train_size': len(X_train),
            'test_size': len(X_test)
        }
        
        return results
    
    def save_models(
        self,
        results: Dict[str, Any],
        model_dir: str = "../models"
    ) -> None:
        """
        Lưu mô hình và metrics
        
        Args:
            results: Dictionary kết quả từ train_and_evaluate
            model_dir: Thư mục lưu mô hình
        """
        model_path = Path(model_dir)
        model_path.mkdir(parents=True, exist_ok=True)
        
        # Lưu Random Forest model
        rf_model_file = model_path / "bookingone_price_model.joblib"
        joblib.dump(results['model'], rf_model_file)
        print(f"\nĐã lưu Random Forest model: {rf_model_file}")
        
        # Lưu Baseline model
        baseline_model_file = model_path / "baseline_model.joblib"
        joblib.dump(results['baseline_model'], baseline_model_file)
        print(f"Đã lưu Baseline model: {baseline_model_file}")
        
        # Lưu metrics
        metrics_data = {
            'random_forest': {
                'model': 'RandomForestRegressor',
                'mae': float(results['model_metrics']['mae']),
                'rmse': float(results['model_metrics']['rmse']),
                'r2': float(results['model_metrics']['r2']),
                'train_samples': results['train_size'],
                'test_samples': results['test_size'],
                'features': results['feature_names']
            },
            'baseline': {
                'model': 'DummyRegressor (mean)',
                'mae': float(results['baseline_metrics']['mae']),
                'rmse': float(results['baseline_metrics']['rmse']),
                'r2': float(results['baseline_metrics']['r2']),
                'train_samples': results['train_size'],
                'test_samples': results['test_size']
            },
            'improvement': {
                'mae_reduction_percent': float(
                    (results['baseline_metrics']['mae'] - results['model_metrics']['mae']) / 
                    results['baseline_metrics']['mae'] * 100
                ),
                'rmse_reduction_percent': float(
                    (results['baseline_metrics']['rmse'] - results['model_metrics']['rmse']) / 
                    results['baseline_metrics']['rmse'] * 100
                ),
                'r2_improvement': float(
                    results['model_metrics']['r2'] - results['baseline_metrics']['r2']
                )
            }
        }
        
        metrics_file = model_path / "bookingone_price_metrics.json"
        with open(metrics_file, 'w', encoding='utf-8') as f:
            json.dump(metrics_data, f, indent=4, ensure_ascii=False)
        print(f"Đã lưu metrics: {metrics_file}")


def main():
    """
    Hàm chính để chạy toàn bộ quy trình huấn luyện
    """
    print("=" * 60)
    print("BOOKINGONE - HUẤN LUYỆN MÔ HÌNH DỰ ĐOÁN GIÁ PHÒNG")
    print("=" * 60)
    
    # Đường dẫn dữ liệu
    data_path = os.path.join("..", "data", "hotel_bookings.csv")
    
    if not os.path.exists(data_path):
        print(f"LỖI: Không tìm thấy file dữ liệu: {data_path}")
        return
    
    # Tiền xử lý dữ liệu
    print("\n1. TIỀN XỬ LÝ DỮ LIỆU")
    X, y, summary = xu_ly_du_lieu_khach_san(
        data_path,
        remove_outliers=True,
        outlier_threshold=1000.0
    )
    
    # Huấn luyện mô hình
    print("\n2. HUẤN LUYỆN MÔ HÌNH")
    trainer = PriceModelTrainer(
        test_size=0.2,
        random_state=42
    )
    
    results = trainer.train_and_evaluate(X, y)
    
    # Lưu mô hình
    print("\n3. LƯU MÔ HÌNH")
    trainer.save_models(results, model_dir="../models")
    
    print("\n" + "=" * 60)
    print("HOÀN THÀNH!")
    print("=" * 60)


if __name__ == "__main__":
    main()
