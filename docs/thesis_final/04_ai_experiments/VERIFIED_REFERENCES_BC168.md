# Danh Mục Tài Liệu Tham Khảo Đã Kiểm Chứng (BC168 — Mô-đun AI & Hệ Tư Vấn)

> **Nguyên tắc liêm chính trích dẫn:** Toàn bộ 06 tài liệu dưới đây đều là công trình khoa học thật, được xác minh trực tiếp nguồn xuất bản hoặc đọc trực tiếp tệp PDF gốc trong kho tài liệu đầu vào của đồ án. Tuyệt đối **không** tự bịa DOI, tên tạp chí, số trang hay bài báo không tồn tại.

---

## Tài liệu tiếng Việt

1. **Nguyễn Hùng Dũng và Nguyễn Thái Nghe (2014).** *"Hệ thống gợi ý sản phẩm trong bán hàng trực tuyến sử dụng kỹ thuật lọc cộng tác"* (English title: *Building a product recommender system in an online shopping system using collaborative filtering technique*). **Tạp chí Khoa học Trường Đại học Cần Thơ**, Phần A: Khoa học Tự nhiên, Công nghệ và Môi trường, Số 31 (2014), trang 36–51.
   - *Nguồn kiểm chứng trực tiếp trên đĩa:* `D:\Do_An_Tot_Nghiep\DưLieuDauvao\5_BaoCaoHeTuVan.pdf` (đã đối chiếu trang bìa, tóm tắt, mô hình kiến trúc web tích hợp hệ gợi ý, và phương pháp khắc phục khởi đầu lạnh cho người dùng mới / sản phẩm mới).

---

## Tài liệu tiếng Anh

2. **Antonio, N., de Almeida, A., & Nunes, L. (2019).** *Hotel booking demand datasets*. **Data in Brief**, Volume 22, February 2019, Pages 41–49. Elsevier.
   - *Phạm vi sử dụng trong khóa luận:* Nguồn học thuật chính thức của bộ dữ liệu công khai *Kaggle Hotel Booking Demand* (`119,390` dòng gốc, hai khách sạn tại Bồ Đào Nha 2015–2017, đơn vị EUR) dùng cho thực nghiệm benchmark hồi quy ADR (Mục 4.4).

3. **Breiman, L. (2001).** *Random Forests*. **Machine Learning**, Volume 45, Issue 1, Pages 5–32. Springer.
   - *Phạm vi sử dụng trong khóa luận:* Cơ sở lý thuyết cho mô hình rừng ngẫu nhiên `RandomForestRegressor` trong thực nghiệm so sánh dự đoán giá ADR (Mục 4.4).

4. **Chen, T., & Guestrin, C. (2016).** *XGBoost: A Scalable Tree Boosting System*. **Proceedings of the 22nd ACM SIGKDD International Conference on Knowledge Discovery and Data Mining (KDD '16)**, August 2016, Pages 785–794. ACM, New York, NY, USA.
   - *Phạm vi sử dụng trong khóa luận:* Cơ sở lý thuyết cho thuật toán tăng cường độ dốc trên cây quyết định `XGBRegressor` (`tree_method="hist"`) đạt hiệu năng cao nhất trên tập Test Holdout (Mục 4.4).

5. **Pedregosa, F., Varoquaux, G., Gramfort, A., Michel, V., Thirion, B., Grisel, O., Blondel, M., Prettenhofer, P., Weiss, R., Dubourg, V., Vanderplas, J., Passos, A., Cournapeau, D., Brucher, M., Perrot, M., & Duchesnay, É. (2011).** *Scikit-learn: Machine Learning in Python*. **Journal of Machine Learning Research (JMLR)**, Volume 12, Pages 2825–2830.
   - *Phạm vi sử dụng trong khóa luận:* Thư viện lõi triển khai `cosine_similarity`, `ColumnTransformer`, `DummyRegressor`, `RandomForestRegressor`, và `HistGradientBoostingRegressor` trong `BookingOne_AI`.

6. **Ricci, F., Rokach, L., & Shapira, B. (Eds.) (2015).** *Recommender Systems Handbook* (2nd Edition). **Springer**, Boston, MA, USA.
   - *Phạm vi sử dụng trong khóa luận:* Nền tảng lý thuyết về hệ tư vấn lọc dựa trên nội dung (*Content-Based Filtering*), hệ tư vấn kết hợp (*Hybrid Recommender Systems*), vấn đề khởi đầu lạnh (*cold-start*), và đánh giá ngoại tuyến bằng độ đo xếp hạng (*Precision@K*, *NDCG@K*).
