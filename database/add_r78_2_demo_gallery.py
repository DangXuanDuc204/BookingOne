#!/usr/bin/env python3
"""
Report 78.2 Step 2:
1. Add the 2 visually-verified distinct gallery angles (Lobby + Pool/Courtyard) to Demo hotels #8..#50
   where missing (never using cropped cover variants, and keeping #1..#7 real hotels free of unverified gallery).
2. Test idempotent SQL x2 on ql_datphongkhachsan_staging, then apply to ql_datphongkhachsan.
3. Generate comprehensive single-screen HTML review page:
   D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\review_50_hotels_r78_2.html
   showing all 50 active hotels (cover, gallery, room images, name, location, source).
"""
import hashlib
import html
import json
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
HOTELS_DIR = BOOKING_DIR / "assets" / "images" / "hotels"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
ART_DIR = Path(r"C:\Users\dangx\.gemini\antigravity\brain\ffdd8f6d-ea85-4e7c-8094-d878d40b0f21")
REVIEW_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\review_50_hotels_r78_2.html")
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_2_demo_gallery.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_2_20261119\ql_datphongkhachsan_before_r78_2.sql")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

GALLERY_ASSETS = {
    "gallery_lobby.jpg": (
        ART_DIR / "r78_2_gallery_lobby_1795084449421.jpg",
        "BookingOne AI-Generated Gallery Angle: Lobby & Reception (Report 78.2)"
    ),
    "gallery_pool.jpg": (
        ART_DIR / "r78_2_gallery_pool_1795084453650.jpg",
        "BookingOne AI-Generated Gallery Angle: Pool & Courtyard (Report 78.2)"
    ),
}

# Store shared verified gallery angles in assets/images/hotels/demo_gallery_shared/
SHARED_DIR = HOTELS_DIR / "demo_gallery_shared"
SHARED_DIR.mkdir(parents=True, exist_ok=True)
shared_info = {}
for fname, (src_fp, src_label) in GALLERY_ASSETS.items():
    dest = SHARED_DIR / fname
    with Image.open(src_fp) as im:
        im = im.convert("RGB")
        if max(im.size) > 1200:
            im.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
        im.save(dest, "JPEG", quality=87, optimize=True)
    sha = hashlib.sha256(dest.read_bytes()).hexdigest()
    shared_info[fname] = {
        "rel_path": f"assets/images/hotels/demo_gallery_shared/{fname}",
        "source": src_label,
        "sha256": sha,
    }

lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))
lic["demo_gallery_shared"] = shared_info
LIC_FILE.write_text(json.dumps(lic, ensure_ascii=False, indent=2), encoding="utf-8")

sql_lines = [
    "-- Report 78.2: Add visually-verified Lobby & Pool/Courtyard gallery angles to Demo hotels #8..#50",
    "START TRANSACTION;",
]
for hid in range(8, 51):
    for idx, (fname, info) in enumerate(shared_info.items(), start=2):
        rel = info["rel_path"]
        sql_lines.append(
            f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
            f"SELECT {hid}, '{rel}', 0, {idx + 1} FROM DUAL "
            f"WHERE EXISTS (SELECT 1 FROM KHACHSAN WHERE Ma_Khach_San = {hid} AND Trang_Thai = 'active') "
            f"AND NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN WHERE Ma_Khach_San = {hid} AND Duong_Dan_Anh = '{rel}');"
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

# Build comprehensive single-screen HTML review page for all 50 active hotels
p_hotels = subprocess.run(
    [MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
     "SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Loai_Hinh, tt.Ten_Tinh_Thanh "
     "FROM KHACHSAN k JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh "
     "WHERE k.Trang_Thai='active' ORDER BY k.Ma_Khach_San;"],
    capture_output=True, text=True, encoding="utf-8"
)
p_imgs = subprocess.run(
    [MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
     "SELECT Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh FROM ANH_KHACHSAN ORDER BY Ma_Khach_San, Thu_Tu_Hien_Thi;"],
    capture_output=True, text=True, encoding="utf-8"
)
p_rimgs = subprocess.run(
    [MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
     "SELECT lp.Ma_Khach_San, lp.Ten_Loai_Phong, alp.Duong_Dan_Anh "
     "FROM LOAI_PHONG lp JOIN ANH_LOAI_PHONG alp ON alp.Ma_Loai_Phong=lp.Ma_Loai_Phong "
     "WHERE lp.Trang_Thai='active' ORDER BY lp.Ma_Khach_San, lp.Ma_Loai_Phong, alp.Thu_Tu_Hien_Thi;"],
    capture_output=True, text=True, encoding="utf-8"
)

h_imgs = {}
for l in p_imgs.stdout.splitlines():
    if l.strip():
        hid, rel, main = l.split("\t")
        h_imgs.setdefault(int(hid), []).append((rel, int(main)))

r_imgs = {}
for l in p_rimgs.stdout.splitlines():
    if l.strip():
        hid, rname, rel = l.split("\t")
        r_imgs.setdefault(int(hid), []).append((rname, rel))

sections = []
for l in p_hotels.stdout.splitlines():
    if not l.strip():
        continue
    hid, hname, loai, city = l.split("\t")
    hid = int(hid)
    imgs = h_imgs.get(hid, [])
    covers = [x[0] for x in imgs if x[1] == 1]
    gals = [x[0] for x in imgs if x[1] == 0]
    rooms = r_imgs.get(hid, [])
    cov_html = "".join(f"<img src='../../booking_khach_san/{html.escape(c)}' style='width:180px;height:120px;object-fit:cover;border-radius:6px;border:2px solid #0284c7' title='Cover'>" for c in covers)
    gal_html = "".join(f"<img src='../../booking_khach_san/{html.escape(g)}' style='width:140px;height:100px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1' title='Gallery'>" for g in gals)
    rm_html = "".join(f"<img src='../../booking_khach_san/{html.escape(r[1])}' style='width:110px;height:80px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0' title='{html.escape(r[0])}'>" for r in rooms[:4])
    sections.append(f"""<div style='background:#fff;border:1px solid #cbd5e1;border-radius:10px;padding:14px;margin-bottom:14px'>
      <div style='display:flex;justify-content:space-between;align-items:center;margin-bottom:8px'>
        <div><strong>#{hid} {html.escape(hname)}</strong> · {html.escape(loai)} · {html.escape(city)}</div>
        <div style='font-size:12px;color:#0369a1'>Cover: {len(covers)} | Gallery: {len(gals)} | Room Imgs: {len(rooms)}</div>
      </div>
      <div style='display:flex;flex-wrap:wrap;gap:8px;align-items:center'>
        {cov_html}{gal_html}<span style='border-left:2px solid #e2e8f0;height:80px;margin:0 4px'></span>{rm_html}
      </div>
    </div>""")

REVIEW_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>Report 78.2 — 50 Hotels Visual Review</title></head>"
    "<body style='font-family:sans-serif;background:#f8fafc;padding:20px'>"
    "<h1>Report 78.2 — 50 Active Hotels Comprehensive Visual Review (Cover + Gallery + Rooms)</h1>"
    + "".join(sections) + "</body></html>",
    encoding="utf-8"
)
print("Staging x2 PASSED, Production updated, and review_50_hotels_r78_2.html generated!")
