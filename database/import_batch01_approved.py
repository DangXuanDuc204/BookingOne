#!/usr/bin/env python3
"""
Report 77.1: Import 23 real hotels (status='pending', NO fake rooms/prices/coords/inventory)
and 40 verified Wikimedia Commons CC-licensed images into BookingOne.
Tests idempotently on ql_datphongkhachsan_staging first before applying to ql_datphongkhachsan.
"""

import json
import shutil
import subprocess
from pathlib import Path

BATCH_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch01\bookingone_hotel_data_batch01")
DL_DIR = BATCH_DIR / "downloaded_images"
SRC_JSON = json.loads((BATCH_DIR / "hotel_image_sources.json").read_text(encoding="utf-8"))
DL_RES = json.loads((DL_DIR / "download_results.json").read_text(encoding="utf-8"))

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
HOTELS_IMG_DIR = BOOKING_DIR / "assets" / "images" / "hotels"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report77_1_batch01_real_hotels.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report77_1_20261119\ql_datphongkhachsan_before_r77_1.sql")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

LOCALITY_MAP = {
    "Thành phố Hồ Chí Minh": 1,
    "Hà Nội": 2,
    "Đà Nẵng": 3,
    "Đà Lạt": 4,
    "Nha Trang": 5,
    "Vũng Tàu": 6,
    "Phú Quốc": 7,
    "Huế": 8,
    "Hội An": 9,
    "Sa Pa": 10,
    "Côn Đảo": 17,
}

def esc(s: str) -> str:
    return (s or "").replace("\\", "\\\\").replace("'", "''")

# Group downloaded images by hotel_slug
imgs_by_slug = {}
for r in DL_RES:
    if r.get("status", "").startswith("downloaded") and r.get("local_file"):
        imgs_by_slug.setdefault(r["hotel_slug"], []).append(r)

lic_data = json.loads(LIC_FILE.read_text(encoding="utf-8")) if LIC_FILE.is_file() else {"hotels": {}, "rooms": {}}
lic_data.setdefault("batch01_real_hotels_pending", {})

sql_lines = [
    "-- Report 77.1: Idempotent import of 23 verified real hotels (Trang_Thai='pending') and 40 CC images",
    "-- Does NOT create rooms, prices, coordinates, services, or PHONG_TON.",
    "SET NAMES utf8mb4;",
    "START TRANSACTION;",
    "",
]

copied_files = 0
for h in SRC_JSON["hotels"]:
    slug = h["slug"]
    name = h["hotel_name"]
    loc = h["locality"]
    cid = LOCALITY_MAP[loc]
    loai_hinh = "Resort" if "resort" in name.lower() else "Khách sạn"
    dia_chi = f"{loc} (Chờ xác minh địa chỉ chi tiết)"
    mo_ta_ngan = f"Hồ sơ khách sạn thực tế tại {loc} đang chờ kiểm duyệt thông tin, phòng và giá."
    mo_ta_ct = (
        f"<p><strong>{name}</strong> ({loc}) được nhập từ nguồn kiểm duyệt Batch 01. "
        f"Thông tin chi tiết phòng, giá và tồn kho đang ở trạng thái chờ đối tác và vận hành xác minh.</p>"
    )

    sql_lines.append(
        f"INSERT INTO KHACHSAN (Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi, Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao, Vi_Do, Kinh_Do, Trang_Thai, Noi_Bat) "
        f"VALUES (1, {cid}, '{esc(name)}', '{esc(slug)}', '{esc(dia_chi)}', '{esc(mo_ta_ngan)}', '{esc(mo_ta_ct)}', '{loai_hinh}', 5, NULL, NULL, 'pending', 0) "
        f"ON DUPLICATE KEY UPDATE Ten_Khach_San=VALUES(Ten_Khach_San), Trang_Thai=Trang_Thai;"
    )

    dst_dir = HOTELS_IMG_DIR / f"batch01_{slug}"
    dst_dir.mkdir(parents=True, exist_ok=True)
    hotel_imgs = imgs_by_slug.get(slug, [])
    lic_files = {}

    for idx, im in enumerate(hotel_imgs, start=1):
        src_path = DL_DIR / im["local_file"]
        fname = f"{idx:02d}_{im['content_tag']}.jpg"
        dst_path = dst_dir / fname
        shutil.copy2(src_path, dst_path)
        copied_files += 1
        rel_db = f"assets/images/hotels/batch01_{slug}/{fname}"
        is_main = 1 if idx == 1 else 0

        sql_lines.append(
            f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
            f"SELECT k.Ma_Khach_San, '{esc(rel_db)}', {is_main}, {idx} FROM KHACHSAN k "
            f"WHERE k.Slug='{esc(slug)}' AND NOT EXISTS ("
            f"SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.Duong_Dan_Anh='{esc(rel_db)}');"
        )

        lic_files[fname] = {
            "source": "Wikimedia Commons (Batch 01)",
            "title": im["file_title"],
            "author": im.get("author", ""),
            "license": im.get("license", ""),
            "source_url": im.get("file_page", ""),
            "sha256": im.get("sha256", ""),
            "review_status": "approved_real_hotel_pending",
            "verified_date": "2026-11-19",
        }

    lic_data["batch01_real_hotels_pending"][slug] = {
        "hotel_name": name,
        "locality": loc,
        "status": "pending",
        "files": lic_files,
    }

sql_lines.append("COMMIT;")
OUT_SQL.write_text("\n".join(sql_lines), encoding="utf-8")
LIC_FILE.write_text(json.dumps(lic_data, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Copied {copied_files} approved Batch 01 images to assets/images/hotels/batch01_*/")

# Test idempotently on staging DB first!
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging; CREATE DATABASE ql_datphongkhachsan_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"], check=True)
subprocess.run([MYSQL, "-u", "root", "ql_datphongkhachsan_staging"], input=BACKUP_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan_staging"], input=OUT_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan_staging"], input=OUT_SQL.read_bytes(), check=True)

stg_check = subprocess.check_output([
    MYSQL, "-u", "root", "ql_datphongkhachsan_staging", "-e",
    "SELECT Trang_Thai, COUNT(*) FROM KHACHSAN GROUP BY Trang_Thai; "
    "SELECT COUNT(*) AS TotalAnhKS FROM ANH_KHACHSAN; "
    "SELECT COUNT(*) AS TotalRooms FROM LOAI_PHONG; "
    "SELECT COUNT(*) AS TotalBookings FROM DATPHONG;"
], text=True)
print("STAGING CHECK:\n" + stg_check)

# Apply to production & drop staging
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan"], input=OUT_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging;"], check=True)
print("Production import complete and staging dropped.")
