#!/usr/bin/env python3
"""
Report 78.5:
1. Enrich 10 top verified real hotels (#171, #168, #189, #170, #177, #173, #164, #166, #172, #195)
   with additional subject-verified CC-licensed Wikimedia Commons photos.
2. Add KHACHSAN.An_Danh_Muc_Chinh TINYINT(1) NOT NULL DEFAULT 0 and mark the 26 CHƯA ĐẠT Demo hotels
   (20, 23..30, 32..39, 41..45, 47..50) as An_Danh_Muc_Chinh = 1 (hidden from main public catalog,
   preserving Trang_Thai='active', bookings, inventory, and AI/E2E tests).
3. Test SQL migration x2 on ql_datphongkhachsan_staging, then apply to ql_datphongkhachsan.
4. Generate before/after contact sheet for Report 78.5.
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
REAL_IMG_DIR = BOOKING_DIR / "assets" / "images" / "hotels" / "real_r78_5"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_5_real_and_hidden.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_5_20261119\ql_datphongkhachsan_before_r78_5.sql")
SHEET_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_5_real_10.html")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"
UA = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"
ALLOWED_LIC = ("cc0", "public domain", "cc by", "cc-by", "pd-self")

TOP_10_REAL = [
    (171, "capella-hanoi", "Capella Hanoi", ["capella"]),
    (168, "sofitel-metropole-hanoi", "Sofitel Legend Metropole Hanoi", ["metropole", "hanoi"]),
    (189, "intercontinental-danang", "InterContinental Danang Sun Peninsula Resort", ["sun peninsula", "intercontinental"]),
    (170, "novotel-nha-trang", "Novotel Nha Trang", ["novotel", "nha trang"]),
    (177, "majestic-saigon", "Hotel Majestic Saigon", ["majestic", "saigon"]),
    (173, "new-world-saigon", "New World Saigon Hotel", ["new world", "saigon"]),
    (164, "liberty-central-saigon", "Liberty Central Saigon Citypoint", ["liberty central"]),
    (166, "pandanus-resort", "Pandanus Resort Mui Ne", ["pandanus"]),
    (172, "holiday-inn-ho-tram", "Holiday Inn Resort Ho Tram Beach", ["ho tram"]),
    (195, "saigon-morin-hue", "Saigon Morin Hotel Hue", ["saigon morin", "morin"]),
]

HIDDEN_DEMO_26 = [20, 23, 24, 25, 26, 27, 28, 29, 30, 32, 33, 34, 35, 36, 37, 38, 39, 41, 42, 43, 44, 45, 47, 48, 49, 50]

def clean_html(s: str) -> str:
    return re.sub(r"<[^>]+>", "", s or "").strip()

def sql_str(s: str) -> str:
    return "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"

def commons_search(query: str, limit: int = 8):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query", "list": "search", "srsearch": f"filetype:bitmap {query}",
        "srnamespace": 6, "srlimit": limit, "format": "json"
    })
    for att in range(3):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": UA}), timeout=20) as r:
                return [x["title"] for x in json.loads(r.read().decode()).get("query", {}).get("search", [])]
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            return []
    return []

def fetch_image(title: str, dest: Path, required_kws: list[str]):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query", "format": "json", "prop": "imageinfo",
        "iiprop": "url|size|mime|extmetadata", "iiurlwidth": 1200, "titles": title
    })
    for att in range(3):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": UA}), timeout=20) as r:
                pages = json.loads(r.read().decode()).get("query", {}).get("pages", {})
            break
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            return None
    page = next(iter(pages.values()))
    if "missing" in page or not page.get("imageinfo"):
        return None
    ii = page["imageinfo"][0]
    if ii.get("mime") not in ("image/jpeg", "image/png", "image/webp") or min(ii.get("width", 0), ii.get("height", 0)) < 400:
        return None
    meta = ii.get("extmetadata") or {}
    lic = clean_html((meta.get("LicenseShortName") or {}).get("value", ""))
    if not any(k in lic.lower() for k in ALLOWED_LIC):
        return None
    desc = clean_html((meta.get("ImageDescription") or {}).get("value", ""))
    hay = f"{title} {desc}".casefold()
    if not all(k in hay for k in required_kws):
        return None
    dl_url = ii.get("thumburl") or ii.get("url")
    if not dl_url or urllib.parse.urlparse(dl_url).hostname not in ("upload.wikimedia.org", "thumb.wikimedia.org"):
        return None
    time.sleep(0.8)
    for att in range(3):
        try:
            with urllib.request.urlopen(urllib.request.Request(dl_url, headers={"User-Agent": UA}), timeout=25) as r2:
                raw = r2.read()
            break
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            return None
    im = ImageOps.exif_transpose(Image.open(BytesIO(raw))).convert("RGB")
    if max(im.size) > 1200:
        im.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
    dest.parent.mkdir(parents=True, exist_ok=True)
    im.save(dest, "JPEG", quality=86, optimize=True)
    sha = hashlib.sha256(dest.read_bytes()).hexdigest()
    return {
        "title": title, "license": lic, "page_url": ii.get("descriptionurl", ""),
        "sha256": sha, "size": f"{im.size[0]}x{im.size[1]}"
    }

# Existing SHA256 per hotel
p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
                    f"SELECT Ma_Khach_San, Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San IN ({','.join(str(x[0]) for x in TOP_10_REAL)});"],
                   capture_output=True, text=True, encoding="utf-8", check=True)
existing_shas = {}
for l in p.stdout.splitlines():
    if l.strip():
        hid, rel = l.split("\t")
        fp = BOOKING_DIR / rel.lstrip("/")
        if fp.is_file():
            existing_shas.setdefault(int(hid), set()).add(hashlib.sha256(fp.read_bytes()).hexdigest())

lic_all = json.loads(LIC_FILE.read_text(encoding="utf-8"))
new_photos = []

for hid, slug, query, req_kws in TOP_10_REAL:
    titles = commons_search(query, limit=6)
    idx = 0
    for t in titles:
        if idx >= 3:
            break
        dest = REAL_IMG_DIR / slug / f"{slug}_{idx+1:02d}.jpg"
        rel = f"assets/images/hotels/real_r78_5/{slug}/{slug}_{idx+1:02d}.jpg"
        info = fetch_image(t, dest, req_kws)
        if not info:
            continue
        if info["sha256"] in existing_shas.get(hid, set()):
            dest.unlink(missing_ok=True)
            continue
        existing_shas.setdefault(hid, set()).add(info["sha256"])
        idx += 1
        new_photos.append({"hotel_id": hid, "slug": slug, "name": query, "rel": rel, **info})
        lic_all[rel] = {
            "hotel_id": hid, "hotel_name": query, "source": "Wikimedia Commons",
            "page_url": info["page_url"], "license": info["license"], "sha256": info["sha256"], "batch": "report_78_5"
        }
    print(f"Real hotel #{hid} ({query}): +{idx} new verified photos")

LIC_FILE.write_text(json.dumps(lic_all, ensure_ascii=False, indent=2), encoding="utf-8")

# Build idempotent SQL migration
hidden_csv = ",".join(str(x) for x in HIDDEN_DEMO_26)
sql_lines = [
    "-- Report 78.5: Add An_Danh_Muc_Chinh column, hide 26 incomplete Demo hotels from main public catalog, add verified real hotel photos",
    "SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='KHACHSAN' AND COLUMN_NAME='An_Danh_Muc_Chinh');",
    "SET @ddl := IF(@has_col = 0, 'ALTER TABLE KHACHSAN ADD COLUMN An_Danh_Muc_Chinh TINYINT(1) NOT NULL DEFAULT 0 AFTER Noi_Bat', 'SELECT 1');",
    "PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;",
    "",
    "START TRANSACTION;",
    f"UPDATE KHACHSAN SET An_Danh_Muc_Chinh = 1 WHERE Ma_Khach_San IN ({hidden_csv});",
]
for i, np in enumerate(new_photos, start=1):
    sql_lines.append(
        f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
        f"SELECT {np['hotel_id']}, {sql_str(np['rel'])}, 0, 20 + {i} FROM DUAL "
        f"WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN WHERE Ma_Khach_San = {np['hotel_id']} AND Duong_Dan_Anh = {sql_str(np['rel'])});"
    )
sql_lines.append("COMMIT;")
OUT_SQL.write_text("\n".join(sql_lines) + "\n", encoding="utf-8")

def run_mysql(db_name, sql_cmd):
    return subprocess.run([MYSQL, "-u", "root", db_name, "-e", sql_cmd], capture_output=True, text=True, encoding="utf-8")

subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging; CREATE DATABASE ql_datphongkhachsan_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"], check=True)
subprocess.run([MYSQL, "-u", "root", "ql_datphongkhachsan_staging", "-e", f"SOURCE {BACKUP_SQL.as_posix()};"], check=True)
r1 = run_mysql("ql_datphongkhachsan_staging", f"SOURCE {OUT_SQL.as_posix()};")
r2 = run_mysql("ql_datphongkhachsan_staging", f"SOURCE {OUT_SQL.as_posix()};")
if r1.returncode != 0 or r2.returncode != 0:
    raise RuntimeError(f"Staging failed: {r1.stderr} / {r2.stderr}")
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE ql_datphongkhachsan_staging;"], check=True)
rp = run_mysql("ql_datphongkhachsan", f"SOURCE {OUT_SQL.as_posix()};")
if rp.returncode != 0:
    raise RuntimeError(f"Prod failed: {rp.stderr}")

# Contact sheet for new real photos
cards = []
for np in new_photos:
    cards.append(f"""<div style='border:1px solid #cbd5e1;border-radius:8px;padding:8px;background:#fff'>
      <img src='../../booking_khach_san/{html.escape(np['rel'])}' style='width:100%;height:150px;object-fit:cover;border-radius:6px'>
      <div style='font-weight:700;font-size:13px;margin-top:4px'>#{np['hotel_id']} {html.escape(np['name'])}</div>
      <div style='font-size:11px;color:#475569'>{html.escape(np['title'])} | {html.escape(np['license'])} | {np['size']}</div>
    </div>""")
SHEET_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>R78.5 New Real Hotel Photos</title></head>"
    "<body style='font-family:sans-serif;padding:20px;background:#f8fafc'>"
    f"<h1>Report 78.5 — Verified New Real Hotel Photos ({len(new_photos)})</h1>"
    "<div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px'>"
    + "".join(cards) + "</div></body></html>",
    encoding="utf-8"
)
print(f"Total new verified real photos downloaded & inserted: {len(new_photos)}")
print("Staging x2 PASSED & Production updated!")
