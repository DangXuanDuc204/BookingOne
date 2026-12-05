#!/usr/bin/env python3
"""
Report 78.8 Phase 2:
1. Apply ONLY cand_01.jpg (visually verified unbranded modern boutique bedroom, CC BY 2.0)
   after rejecting 11 branded/street candidates (Banff, Disney Aulani, Sanctuary Ubud, Palazzo Las Vegas).
2. Update 1 matching Deluxe/Boutique room in ANH_LOAI_PHONG via staging x2 -> prod.
3. Generate contact_sheet_r78_8_before.html & contact_sheet_r78_8_after.html including the
   15 SQL-grounded visual design profiles (IMAGE_DESIGN_PROFILES_15_HIDDEN.json) and updated room.
"""
import hashlib
import html
import json
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
CAND_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_8_room_candidates.json")
CAND_IMG = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_8_room_candidates\cand_01.jpg")
PROFILES_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\IMAGE_DESIGN_PROFILES_15_HIDDEN.json")
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_8_verified_room.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_8_20261119\ql_datphongkhachsan_before_r78_8.sql")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_8_before.html")
AFTER_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_8_after.html")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

def q(sql: str):
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e", sql],
                       capture_output=True, text=True, encoding="utf-8", check=True)
    return [l.split("\t") for l in p.stdout.splitlines() if l.strip()]

row = q("SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, a.Ma_Anh, a.Duong_Dan_Anh "
        "FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San "
        "JOIN ANH_LOAI_PHONG a ON a.Ma_Loai_Phong=lp.Ma_Loai_Phong AND a.La_Anh_Chinh=1 "
        "WHERE k.Trang_Thai='active' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Ma_Khach_San >= 20 "
        "AND lp.Ten_Loai_Phong LIKE '%Deluxe%' AND a.Duong_Dan_Anh NOT LIKE '%r78_7%' "
        "ORDER BY lp.Ma_Loai_Phong LIMIT 1;")[0]

rid, hid, rname, aid, old_rel = int(row[0]), int(row[1]), row[2], int(row[3]), row[4]
new_rel = f"assets/images/rooms/room_{rid:03d}/r78_8_deluxe.jpg"
dest_fp = BOOKING_DIR / new_rel
dest_fp.parent.mkdir(parents=True, exist_ok=True)
with Image.open(CAND_IMG) as im:
    im = im.convert("RGB")
    if max(im.size) > 1200:
        im.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
    im.save(dest_fp, "JPEG", quality=87, optimize=True)
sha = hashlib.sha256(dest_fp.read_bytes()).hexdigest()

cands = json.loads(CAND_JSON.read_text(encoding="utf-8"))
meta = cands[0]
lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))
lic.setdefault("rooms", {}).setdefault(f"room_{rid:03d}", {"Ma_Loai_Phong": rid, "files": {}})
lic["rooms"][f"room_{rid:03d}"]["files"]["r78_8_deluxe.jpg"] = {
    "source": "Wikimedia Commons (Verified R78.8)",
    "title": meta["title"], "page_url": meta["page_url"], "license": meta["license"], "sha256": sha,
}
LIC_FILE.write_text(json.dumps(lic, ensure_ascii=False, indent=2), encoding="utf-8")

OUT_SQL.write_text(
    f"-- Report 78.8: Update Room #{rid} ({rname}) with verified unbranded CC BY 2.0 bedroom photo\n"
    "START TRANSACTION;\n"
    f"UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh = '{new_rel}' WHERE Ma_Anh = {aid} AND Ma_Loai_Phong = {rid};\n"
    "COMMIT;\n",
    encoding="utf-8"
)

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

profiles = json.loads(PROFILES_JSON.read_text(encoding="utf-8"))
prof_html = "".join(
    f"<div style='border:1px solid #cbd5e1;padding:10px;border-radius:8px;background:#fff'><strong>#{p['hotel_id']} {html.escape(p['name'])}</strong> ({html.escape(p['loai_hinh'])} · {html.escape(p['city'])})<div style='font-size:11px;color:#475569'>Gallery cho phép: {html.escape(', '.join(p['allowed_gallery_subjects']))} | Rooms: {len(p['room_types'])}</div></div>"
    for p in profiles
)
BEFORE_HTML.write_text(
    f"<html><head><meta charset='utf-8'><title>R78.8 Before</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.8 — Before</h1><p>Room #{rid} (KS #{hid}) {html.escape(rname)}: {html.escape(old_rel)}</p><h2>15 Hidden Demo Design Profiles</h2><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:10px'>{prof_html}</div></body></html>",
    encoding="utf-8"
)
AFTER_HTML.write_text(
    f"<html><head><meta charset='utf-8'><title>R78.8 After</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.8 — After</h1><div style='border:2px solid #22c55e;padding:10px;border-radius:8px;background:#fff;max-width:340px'><img src='../../booking_khach_san/{html.escape(new_rel)}' style='width:100%;height:180px;object-fit:cover;border-radius:6px'><strong>Room #{rid} (KS #{hid}) {html.escape(rname)}</strong><div style='font-size:11px;color:#166534'>{html.escape(meta['license'])} | SHA: {sha[:12]}...</div></div></body></html>",
    encoding="utf-8"
)
print(f"Updated Room #{rid} (KS #{hid}) -> {new_rel}, staging x2 PASSED!")
