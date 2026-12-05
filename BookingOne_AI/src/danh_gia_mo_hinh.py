"""
Module đánh giá và trực quan hóa mô hình dự đoán giá phòng
"""

import os
import json
import joblib
import numpy as np
import pandas as pd
import matplotlib.pyplot as plt
import seaborn as sns
from pathlib import Path
from typing import Dict, Any, Tuple

from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

# Cấu hình matplotlib để hiển thị tiếng Việt
plt.rcParams['font.family'] = ['DejaVu Sans', 'Arial']
plt.rcParams['axes.unicode_minus'] = False


class ModelEvaluator:
    """
    Class đánh giá và trực quan hóa mô hình
    """
    
    def __init__(self, model_dir: str = "../models", output_dir: str = "../outputs/plots"):
        """
        Args:
            model_dir: Thư mục chứa mô hình
            output_dir: Thư mục lưu biểu đồ
        """
        self.model_dir = Path(model_dir)
        self.output_dir = Path(output_dir)
        self.output_dir.mkdir(parents=True, exist_ok=True)
        
        self.model = None
        self.baseline_model = None
        self.metrics = None
    
    def load_model(self, model_name: str = "bookingone_price_model.joblib"):
        """
        Tải mô hình đã lưu
        
        Args:
            model_name: Tên file mô hình
        """
        model_path = self.model_dir / model_name
        if not model_path.exists():
            raise FileNotFoundError(f"Không tìm thấy mô hình: {model_path}")
        
        self.model = joblib.load(model_path)
        print(f"Đã tải mô hình: {model_path}")
    
    def load_baseline(self, model_name: str = "baseline_model.joblib"):
        """
        Tải baseline model
        
        Args:
            model_name: Tên file mô hình baseline
        """
        model_path = self.model_dir / model_name
        if model_path.exists():
            self.baseline_model = joblib.load(model_path)
            print(f"Đã tải baseline model: {model_path}")
        else:
            print(f"Không tìm thấy baseline model: {model_path}")
    
    def load_metrics(self, metrics_name: str = "bookingone_price_metrics.json"):
        """
        Tải metrics đã lưu
        
        Args:
            metrics_name: Tên file metrics
        """
        metrics_path = self.model_dir / metrics_name
        if not metrics_path.exists():
            print(f"Không tìm thấy metrics: {metrics_path}")
            return
        
        with open(metrics_path, 'r', encoding='utf-8') as f:
            self.metrics = json.load(f)
        print(f"Đã tải metrics: {metrics_path}")
    
    def predict(self, X: pd.DataFrame) -> np.ndarray:
        """
        Dự đoán với mô hình chính
        
        Args:
            X: DataFrame đặc trưng
            
        Returns:
            Array dự đoán
        """
        if self.model is None:
            raise ValueError("Chưa tải mô hình. Gọi load_model() trước.")
        
        return self.model.predict(X)
    
    def evaluate_on_data(
        self,
        X: pd.DataFrame,
        y: pd.Series
    ) -> Dict[str, float]:
        """
        Đánh giá mô hình trên dữ liệu mới
        
        Args:
            X: DataFrame đặc trưng
            y: Series mục tiêu thực tế
            
        Returns:
            Dictionary chứa metrics
        """
        y_pred = self.predict(X)
        
        metrics = {
            'mae': mean_absolute_error(y, y_pred),
            'rmse': np.sqrt(mean_squared_error(y, y_pred)),
            'r2': r2_score(y, y_pred),
            'n_samples': len(y)
        }
        
        print("\n=== KẾT QUẢ ĐÁNH GIÁ ===")
        print(f"Số mẫu: {metrics['n_samples']}")
        print(f"MAE:  {metrics['mae']:.4f}")
        print(f"RMSE: {metrics['rmse']:.4f}")
        print(f"R²:   {metrics['r2']:.4f}")
        
        return metrics
    
    def plot_actual_vs_predicted(
        self,
        y_true: np.ndarray,
        y_pred: np.ndarray,
        title: str = "Actual vs Predicted Prices",
        filename: str = "actual_vs_predicted.png"
    ):
        """
        Vẽ biểu đồ so sánh giá thực tế vs dự đoán
        
        Args:
            y_true: Giá thực tế
            y_pred: Giá dự đoán
            title: Tiêu đề biểu đồ
            filename: Tên file lưu
        """
        plt.figure(figsize=(10, 6))
        
        # Scatter plot
        plt.scatter(y_true, y_pred, alpha=0.5, s=20)
        
        # Perfect prediction line
        min_val = min(y_true.min(), y_pred.min())
        max_val = max(y_true.max(), y_pred.max())
        plt.plot([min_val, max_val], [min_val, max_val], 'r--', lw=2, label='Perfect Prediction')
        
        plt.xlabel('Actual Price (ADR)', fontsize=12)
        plt.ylabel('Predicted Price (ADR)', fontsize=12)
        plt.title(title, fontsize=14, fontweight='bold')
        plt.legend()
        plt.grid(True, alpha=0.3)
        plt.tight_layout()
        
        # Lưu
        output_path = self.output_dir / filename
        plt.savefig(output_path, dpi=300, bbox_inches='tight')
        print(f"Đã lưu biểu đồ: {output_path}")
        plt.close()
    
    def plot_residuals(
        self,
        y_true: np.ndarray,
        y_pred: np.ndarray,
        filename: str = "residuals.png"
    ):
        """
        Vẽ biểu đồ phân tích residuals
        
        Args:
            y_true: Giá thực tế
            y_pred: Giá dự đoán
            filename: Tên file lưu
        """
        residuals = y_true - y_pred
        
        fig, axes = plt.subplots(1, 2, figsize=(14, 5))
        
        # Residuals vs Predicted
        axes[0].scatter(y_pred, residuals, alpha=0.5, s=20)
        axes[0].axhline(y=0, color='r', linestyle='--', lw=2)
        axes[0].set_xlabel('Predicted Price (ADR)', fontsize=12)
        axes[0].set_ylabel('Residuals', fontsize=12)
        axes[0].set_title('Residuals vs Predicted', fontsize=13, fontweight='bold')
        axes[0].grid(True, alpha=0.3)
        
        # Histogram of Residuals
        axes[1].hist(residuals, bins=50, edgecolor='black', alpha=0.7)
        axes[1].axvline(x=0, color='r', linestyle='--', lw=2)
        axes[1].set_xlabel('Residuals', fontsize=12)
        axes[1].set_ylabel('Frequency', fontsize=12)
        axes[1].set_title('Distribution of Residuals', fontsize=13, fontweight='bold')
        axes[1].grid(True, alpha=0.3, axis='y')
        
        plt.tight_layout()
        
        output_path = self.output_dir / filename
        plt.savefig(output_path, dpi=300, bbox_inches='tight')
        print(f"Đã lưu biểu đồ: {output_path}")
        plt.close()
    
    def plot_model_comparison(
        self,
        metrics: Dict[str, Dict[str, float]],
        filename: str = "model_comparison.png"
    ):
        """
        Vẽ biểu đồ so sánh các mô hình
        
        Args:
            metrics: Dictionary chứa metrics của các mô hình
            filename: Tên file lưu
        """
        if not metrics:
            print("Không có metrics để vẽ")
            return
        
        models = list(metrics.keys())
        mae_values = [metrics[m]['mae'] for m in models]
        rmse_values = [metrics[m]['rmse'] for m in models]
        r2_values = [metrics[m]['r2'] for m in models]
        
        fig, axes = plt.subplots(1, 3, figsize=(15, 5))
        
        # MAE
        axes[0].bar(models, mae_values, color=['#FF6B6B', '#4ECDC4'])
        axes[0].set_ylabel('MAE', fontsize=12)
        axes[0].set_title('Mean Absolute Error', fontsize=13, fontweight='bold')
        axes[0].grid(True, alpha=0.3, axis='y')
        for i, v in enumerate(mae_values):
            axes[0].text(i, v + 1, f'{v:.2f}', ha='center', fontweight='bold')
        
        # RMSE
        axes[1].bar(models, rmse_values, color=['#FF6B6B', '#4ECDC4'])
        axes[1].set_ylabel('RMSE', fontsize=12)
        axes[1].set_title('Root Mean Squared Error', fontsize=13, fontweight='bold')
        axes[1].grid(True, alpha=0.3, axis='y')
        for i, v in enumerate(rmse_values):
            axes[1].text(i, v + 2, f'{v:.2f}', ha='center', fontweight='bold')
        
        # R²
        axes[2].bar(models, r2_values, color=['#FF6B6B', '#4ECDC4'])
        axes[2].set_ylabel('R² Score', fontsize=12)
        axes[2].set_title('R² Score', fontsize=13, fontweight='bold')
        axes[2].set_ylim([0, 1])
        axes[2].grid(True, alpha=0.3, axis='y')
        for i, v in enumerate(r2_values):
            axes[2].text(i, v + 0.02, f'{v:.4f}', ha='center', fontweight='bold')
        
        plt.tight_layout()
        
        output_path = self.output_dir / filename
        plt.savefig(output_path, dpi=300, bbox_inches='tight')
        print(f"Đã lưu biểu đồ: {output_path}")
        plt.close()
    
    def plot_feature_importance(
        self,
        feature_names: list,
        top_n: int = 15,
        filename: str = "feature_importance.png"
    ):
        """
        Vẽ biểu đồ tầm quan trọng của đặc trưng
        
        Args:
            feature_names: Danh sách tên đặc trưng
            top_n: Số đặc trưng quan trọng nhất để hiển thị
            filename: Tên file lưu
        """
        if self.model is None:
            print("Chưa tải mô hình")
            return
        
        # Lấy feature importance từ Random Forest
        try:
            rf_model = self.model.named_steps['regressor']
            importances = rf_model.feature_importances_
            
            # Lấy tên đặc trưng sau khi transform (bao gồm one-hot encoded)
            preprocessor = self.model.named_steps['preprocessor']
            feature_names_transformed = []
            
            # Lấy tên từ numeric features
            numeric_features = preprocessor.transformers_[0][2]
            feature_names_transformed.extend(numeric_features)
            
            # Lấy tên từ categorical features (sau one-hot encoding)
            try:
                cat_pipeline = preprocessor.transformers_[1][1]
                onehot = cat_pipeline.named_steps['onehot']
                cat_features = onehot.get_feature_names_out(preprocessor.transformers_[1][2])
                feature_names_transformed.extend(cat_features)
            except:
                pass
            
            # Tạo DataFrame
            importance_df = pd.DataFrame({
                'feature': feature_names_transformed[:len(importances)],
                'importance': importances
            }).sort_values('importance', ascending=False).head(top_n)
            
            # Vẽ biểu đồ
            plt.figure(figsize=(10, 8))
            plt.barh(range(len(importance_df)), importance_df['importance'], color='#4ECDC4')
            plt.yticks(range(len(importance_df)), importance_df['feature'])
            plt.xlabel('Importance', fontsize=12)
            plt.ylabel('Feature', fontsize=12)
            plt.title(f'Top {top_n} Important Features', fontsize=14, fontweight='bold')
            plt.gca().invert_yaxis()
            plt.grid(True, alpha=0.3, axis='x')
            plt.tight_layout()
            
            output_path = self.output_dir / filename
            plt.savefig(output_path, dpi=300, bbox_inches='tight')
            print(f"Đã lưu biểu đồ: {output_path}")
            plt.close()
            
        except Exception as e:
            print(f"Lỗi khi vẽ feature importance: {e}")
    
    def generate_full_report(
        self,
        X_test: pd.DataFrame,
        y_test: pd.Series,
        feature_names: list
    ):
        """
        Tạo báo cáo đầy đủ với tất cả biểu đồ
        
        Args:
            X_test: Dữ liệu test
            y_test: Giá test
            feature_names: Danh sách tên đặc trưng
        """
        print("\n=== TẠO BÁO CÁO ĐÁNH GIÁ ===")
        
        # Dự đoán
        y_pred = self.predict(X_test)
        
        # Vẽ các biểu đồ
        self.plot_actual_vs_predicted(y_test.values, y_pred)
        self.plot_residuals(y_test.values, y_pred)
        
        # So sánh mô hình nếu có metrics
        if self.metrics:
            comparison_metrics = {
                'Baseline': self.metrics['baseline'],
                'Random Forest': self.metrics['random_forest']
            }
            self.plot_model_comparison(comparison_metrics)
        
        # Feature importance
        self.plot_feature_importance(feature_names)
        
        print(f"\nTất cả biểu đồ đã được lưu tại: {self.output_dir}")


def main():
    """
    Hàm chính để chạy đánh giá
    """
    print("=" * 60)
    print("BOOKINGONE - ĐÁNH GIÁ MÔ HÌNH DỰ ĐOÁN GIÁ PHÒNG")
    print("=" * 60)
    
    # Khởi tạo evaluator
    evaluator = ModelEvaluator()
    
    # Tải mô hình và metrics
    evaluator.load_model()
    evaluator.load_baseline()
    evaluator.load_metrics()
    
    # Tải dữ liệu để đánh giá
    print("\nĐang tải dữ liệu...")
    from xu_ly_du_lieu import xu_ly_du_lieu_khach_san
    
    data_path = os.path.join("..", "data", "hotel_bookings.csv")
    if not os.path.exists(data_path):
        print(f"Không tìm thấy file: {data_path}")
        return
    
    X, y, summary = xu_ly_du_lieu_khach_san(data_path)
    
    # Chia train/test với cùng random_state như khi huấn luyện
    from sklearn.model_selection import train_test_split
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.2, random_state=42
    )
    
    # Tạo báo cáo
    evaluator.generate_full_report(X_test, y_test, summary['features'])
    
    print("\n" + "=" * 60)
    print("HOÀN THÀNH!")
    print("=" * 60)


if __name__ == "__main__":
    main()
