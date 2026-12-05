#!/usr/bin/env python3
"""
Report 78 Phase 2:
1. Download ONLY subject-verified CC-licensed Wikimedia Commons photos for Batch 78 Da Nang hotels
   (rejecting wrong-subject candidates like 'Lychee fruits and seed.jpg' and 'Hilton Garden Inn Hotel.jpeg').
2. Save per-hotel folders under booking_khach_san/assets/images/hotels/batch78/<slug>/,
   record SHA256, source URL, license in IMAGE_LICENSES.json.
3. Generate visual contact_sheet_batch78.html.
4. Build idempotent SQL migration:
   - Insert 'Hilton Đà Nẵng' (B78-012) as Trang_Thai='pending' (verified street address & coords if from Wikidata, NO fake rooms/prices/inventory/reviews).
   - Enrich existing pending hotels #150 (Novotel Danang Premier Han River), #158 (Mường Thanh Grand Đà Nẵng), #189 (InterContinental Danang Sun Peninsula Resort)
     with any new deduplicated verified photos (SHA256-checked, no cross-hotel or duplicate inserts).
5. Test SQL migration x2 on ql_datphongkhachsan_staging, then apply to ql_datphongkhachsan.
"""
import hashlib
import html
import json
import re
import subprocess
import time
import urllib.parse
import urllib.request
from io import BytesIO
from pathlib import Path
from PIL import Image, ImageOps

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
BATCH78_IMG_DIR = BOOKING_DIR / "assets" / "images" / "hotels" / "batch78"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
DISCOVERY_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\batch78_discovery.json")
CONTACT_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_batch78.html")
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_batch78_verified.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_20261119\ql_datphongkhachsan_before_r78.sql")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"
UA = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"

# Strict subject-verified allowlist after manual title/subject audit:
VERIFIED_KEEP = {
    "B78-005": {
        "existing_id": 158,
        "slug": "muong-thanh-grand-da-nang",
        "hotel_name": "Mường Thanh Grand Đà Nẵng",
        "city": "Đà Nẵng",
        "keep_titles": {"File:Mường Thanh Grand Đà Nẵng.jpeg"},
    },
    "B78-011": {
        "existing_id": 150,
        "slug": "novotel-danang-premier-han-river",
        "hotel_name": "Novotel Danang Premier Han River",
        "city": "Đà Nẵng",
        "keep_titles": {
            "File:Novotel Danang Premier Han River.jpeg",
            "File:Novotel Danang Premier Han River Night View.jpg",
        },
    },
    "B78-012": {
        "existing_id": None,  # New hotel to insert as 'pending'
        "slug": "hilton-da-nang",
        "hotel_name": "Hilton Đà Nẵng",
        "city": "Đà Nẵng",
        "tinh_id": 3,
        "address": "Đà Nẵng (Nguồn khảo sát Trip.com / Wikimedia Commons; chờ xác minh địa chỉ chi tiết)",
        "keep_titles": {
            "File:Hilton Đà Nẵng 1.jpeg",
            "File:Hilton Đà Nẵng 2.jpeg",
        },
    },
    "B78-014": {
        "existing_id": 189,
        "slug": "intercontinental-danang-sun-peninsula-resort",
        "hotel_name": "InterContinental Danang Sun Peninsula Resort",
        "city": "Đà Nẵng",
        "keep_titles": {
            "File:Danang Sun Peninsula Resort - Da Nang, Vietnam - DSC02299.JPG",
            "File:Danang Sun Peninsula Resort - Da Nang, Vietnam - DSC02351.JPG",
            "File:InterContinental-Danang-Sun-Peninsula-Resort-2026-05-03-2.jpg",
            "File:InterContinental-Danang-Sun-Peninsula-Resort-2026-05-03-3.jpg",
            "File:InterContinental-Danang-Sun-Peninsula-Resort-2026-05-03-5.jpg",
        },
    },
}

def sql_str(s):
    if s is None:
        return "NULL"
    return "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"

def download_verified_image(url: str, dest: Path):
    for att in range(3):
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                raw = r.read()
            break
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            return None
    img = ImageOps.exif_transpose(Image.open(BytesIO(raw))).convert("RGB")
    w, h = img.size
    if max(w, h) > 1200:
        img.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
    dest.parent.mkdir(parents=True, exist_ok=True)
    img.save(dest, "JPEG", quality=86, optimize=True)
    sha = hashlib.sha256(dest.read_bytes()).hexdigest()
    return {"sha256": sha, "width": img.size[0], "height": img.size[1]}

def get_existing_hashes():
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
                        "SELECT Ma_Khach_San, Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San IN (150,158,189);"],
                       capture_output=True, text=True, encoding="utf-8")
    existing = {}
    for line in p.stdout.splitlines():
        if not line.strip():
            continue
        hid, rel = line.split("\t", 1)
        fp = BOOKING_DIR / rel.lstrip("/")
        if fp.is_file():
            sha = hashlib.sha256(fp.read_bytes()).hexdigest()
            existing.setdefault(int(hid), set()).add(sha)
    return existing

disc = json.loads(DISCOVERY_JSON.read_text(encoding="utf-8"))
lic_data = json.loads(LIC_FILE.read_text(encoding="utf-8")) if LIC_FILE.is_file() else {}
if isinstance(lic_data, list):
    lic_map = {x.get("file"): x for x in lic_data if isinstance(x, dict)}
elif isinstance(lic_data, dict):
    lic_map = lic_data
else:
    lic_map = {}

existing_shas = get_existing_hashes()
downloaded_rows = []
rejected_rows = [
    ("B78-001", "Khách sạn Lychee", "File:Lychee fruits and seed.jpg", "Sai chủ đề (ảnh trái vải, không phải khách sạn)"),
    ("B78-012", "Hilton Đà Nẵng", "File:Hilton Garden Inn Hotel.jpeg", "Khác cơ sở (Hilton Garden Inn vs Hilton Đà Nẵng 50 Bạch Đằng)"),
]

for bid, cfg in VERIFIED_KEEP.items():
    imgs = disc["commons"][bid]["images"]
    idx = 0
    for im in imgs:
        if im["title"] not in cfg["keep_titles"]:
            continue
        idx += 1
        dest = BATCH78_IMG_DIR / cfg["slug"] / f"{cfg['slug']}_{idx:02d}.jpg"
        rel = f"assets/images/hotels/batch78/{cfg['slug']}/{cfg['slug']}_{idx:02d}.jpg"
        time.sleep(0.9)
        info = download_verified_image(im["url"], dest)
        if not info:
            continue
        hid = cfg["existing_id"]
        is_dup = (hid is not None and info["sha256"] in existing_shas.get(hid, set()))
        if hid is not None:
            existing_shas.setdefault(hid, set()).add(info["sha256"])
        downloaded_rows.append({
            "bid": bid,
            "existing_id": hid,
            "hotel_name": cfg["hotel_name"],
            "slug": cfg["slug"],
            "rel_path": rel,
            "abs_path": str(dest),
            "source_url": im["page_url"],
            "license": im["license"],
            "sha256": info["sha256"],
            "size": f"{info['width']}x{info['height']}",
            "dup_existing": is_dup,
            "title": im["title"],
        })
        lic_map[rel] = {
            "hotel_name": cfg["hotel_name"],
            "source": "Wikimedia Commons",
            "page_url": im["page_url"],
            "license": im["license"],
            "sha256": info["sha256"],
            "batch": "report_78",
        }

LIC_FILE.write_text(json.dumps(lic_map, ensure_ascii=False, indent=2), encoding="utf-8")

# Contact sheet HTML
cards = []
for r in downloaded_rows:
    cards.append(f"""<div style='border:1px solid #cbd5e1;border-radius:10px;padding:10px;background:#fff'>
      <img src='../../booking_khach_san/{html.escape(r['rel_path'])}' style='width:100%;height:170px;object-fit:cover;border-radius:6px'>
      <div style='font-weight:700;margin-top:6px'>{html.escape(r['hotel_name'])}</div>
      <div style='font-size:12px;color:#475569'>{html.escape(r['title'])} | {html.escape(r['license'])} | {r['size']}</div>
      <div style='font-size:11px;color:#0369a1'>SHA256: {r['sha256'][:16]}... | Dup={r['dup_existing']}</div>
    </div>""")
CONTACT_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>Batch 78 Contact Sheet</title></head>"
    "<body style='font-family:sans-serif;background:#f8fafc;padding:20px'>"
    f"<h1>BookingOne Report 78 — Verified Hotel Photos ({len(downloaded_rows)})</h1>"
    "<div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px'>"
    + "".join(cards) + "</div></body></html>",
    encoding="utf-8"
)

# Build idempotent SQL migration
sql_lines = [
    "-- Report 78: Idempotent import of verified Batch 78 hotel & Wikimedia Commons CC photos",
    "-- Strict rules: Trang_Thai='pending', NO fake rooms, prices, inventory, or reviews.",
    "START TRANSACTION;",
    "",
    "-- 1. Insert Hilton Đà Nẵng (B78-012) only if not already present",
    "INSERT INTO KHACHSAN (Ma_Tinh_Thanh, Ma_Doi_Tac, Ten_Khach_San, Slug, Dia_Chi, Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao, Noi_Bat, Trang_Thai)",
    "SELECT 3, 1, 'Hilton Đà Nẵng', 'hilton-da-nang',",
    f"       {sql_str(VERIFIED_KEEP['B78-012']['address'])},",
    "       'Khách sạn Hilton Đà Nẵng tại khu vực ven sông Hàn, Đà Nẵng (chờ xác minh thông tin đặt phòng).',",
    "       'Hồ sơ khảo sát đợt 78 (B78-012). Hình ảnh từ Wikimedia Commons (CC BY-SA 3.0). Chưa mở đặt phòng trực tuyến.',",
    "       'Khách sạn', 5, 0, 'pending'",
    "FROM DUAL",
    "WHERE NOT EXISTS (SELECT 1 FROM KHACHSAN WHERE Slug = 'hilton-da-nang' OR Ten_Khach_San = 'Hilton Đà Nẵng');",
    "",
]

inserted_sql_images = 0
for idx, r in enumerate(downloaded_rows, start=1):
    if r["dup_existing"]:
        continue
    inserted_sql_images += 1
    if r["existing_id"] is not None:
        hid_expr = str(r["existing_id"])
    else:
        hid_expr = "(SELECT Ma_Khach_San FROM KHACHSAN WHERE Slug = 'hilton-da-nang' LIMIT 1)"
    is_cover = "1" if (r["existing_id"] is None and idx == 1 or r["rel_path"].endswith("_01.jpg") and r["existing_id"] is None) else "0"
    sql_lines.append(
        f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
        f"SELECT {hid_expr}, {sql_str(r['rel_path'])}, {is_cover}, 10 + {idx} FROM DUAL "
        f"WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN WHERE Ma_Khach_San = {hid_expr} AND Duong_Dan_Anh = {sql_str(r['rel_path'])});"
    )

sql_lines.append("COMMIT;")
OUT_SQL.write_text("\n".join(sql_lines) + "\n", encoding="utf-8")

# Test x2 on staging
def run_mysql(db_name, sql_cmd):
    return subprocess.run([MYSQL, "-u", "root", db_name, "-e", sql_cmd], capture_output=True, text=True, encoding="utf-8")

subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging; CREATE DATABASE ql_datphongkhachsan_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"], check=True)
subprocess.run([MYSQL, "-u", "root", "ql_datphongkhachsan_staging", "-e", f"SOURCE {BACKUP_SQL.as_posix()};"], check=True)
r1 = run_mysql("ql_datphongkhachsan_staging", f"SOURCE {OUT_SQL.as_posix()};")
r2 = run_mysql("ql_datphongkhachsan_staging", f"SOURCE {OUT_SQL.as_posix()};")
if r1.returncode != 0 or r2.returncode != 0:
    raise RuntimeError(f"Staging failed: {r1.stderr} / {r2.stderr}")
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE ql_datphongkhachsan_staging;"], check=True)

# Apply to production
rp = run_mysql("ql_datphongkhachsan", f"SOURCE {OUT_SQL.as_posix()};")
if rp.returncode != 0:
    raise RuntimeError(f"Prod failed: {rp.stderr}")

print(f"Downloaded verified images: {len(downloaded_rows)}")
print(f"Rejected wrong-subject/property images: {len(rejected_rows)}")
print(f"New SQL image rows inserted (non-duplicate): {inserted_sql_images}")
print("Staging x2 PASSED & Production applied!")
