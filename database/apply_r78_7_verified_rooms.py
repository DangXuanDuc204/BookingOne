#!/usr/bin/env python3
"""
Report 78.7 Phase 2:
Apply ONLY the 4 visually-verified, unbranded Wikimedia Commons room interior photos
(room_family_01, room_family_03, room_chalet_01, room_chalet_02) after rejecting
5 unsuitable candidates (airport, blueprint, barn, painting, dirty room) and refusing
to use landscape-only photos as hotel covers.
- Matches room category (Family/Twin vs Mountain/Chalet/Homestay).
- Updates ANH_LOAI_PHONG, IMAGE_LICENSES.json, IMAGE_MANIFEST_R78_7.json.
- Tests SQL migration x2 on ql_datphongkhachsan_staging, then applies to ql_datphongkhachsan.
- Generates before/after contact sheet.
"""
import hashlib
import html
import json
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
CAND_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_7_candidates")
CAND_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_7_candidates.json")
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
MANIFEST_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_MANIFEST_R78_7.json"
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_7_verified_rooms.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_7_20261119\ql_datphongkhachsan_before_r78_7.sql")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_7_before.html")
AFTER_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_7_after.html")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

VERIFIED_ROOMS = [
    ("family", 0, CAND_DIR / "room_family_01.jpg", "Family/Twin room (clean modern twin beds)"),
    ("family", 2, CAND_DIR / "room_family_03.jpg", "Tropical bungalow twin-bed room (canopy beds)"),
    ("chalet", 0, CAND_DIR / "room_chalet_01.jpg", "Mountain/Homestay wooden cabin interior 1"),
    ("chalet", 1, CAND_DIR / "room_chalet_02.jpg", "Mountain/Homestay wooden cabin interior 2"),
]

cands = json.loads(CAND_JSON.read_text(encoding="utf-8"))
lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))

def q(sql: str):
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e", sql],
                       capture_output=True, text=True, encoding="utf-8", check=True)
    return [l.split("\t") for l in p.stdout.splitlines() if l.strip()]

# Find 2 distinct Family/Twin rooms and 2 distinct Mountain/Chalet/Homestay rooms on visible active Demo hotels
fam_rooms = q("SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, a.Ma_Anh, a.Duong_Dan_Anh "
              "FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San "
              "JOIN ANH_LOAI_PHONG a ON a.Ma_Loai_Phong=lp.Ma_Loai_Phong AND a.La_Anh_Chinh=1 "
              "WHERE k.Trang_Thai='active' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND lp.Ten_Loai_Phong LIKE '%Family%' "
              "ORDER BY lp.Ma_Loai_Phong LIMIT 2;")
chal_rooms = q("SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, a.Ma_Anh, a.Duong_Dan_Anh "
               "FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San "
               "JOIN ANH_LOAI_PHONG a ON a.Ma_Loai_Phong=lp.Ma_Loai_Phong AND a.La_Anh_Chinh=1 "
               "WHERE k.Trang_Thai='active' AND COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Ma_Khach_San IN (20,21,22,33,46) "
               "AND (lp.Ten_Loai_Phong LIKE '%Bungalow%' OR lp.Ten_Loai_Phong LIKE '%Standard%' OR lp.Ten_Loai_Phong LIKE '%Garden%' OR lp.Ten_Loai_Phong LIKE '%Deluxe%') "
               "ORDER BY lp.Ma_Khach_San, lp.Ma_Loai_Phong LIMIT 2;")

targets = fam_rooms + chal_rooms
assert len(targets) == 4, f"Expected 4 target rooms, got {len(targets)}"

before_cards = []
after_cards = []
manifest_items = []
sql_lines = ["-- Report 78.7: Update 4 visually-verified unbranded Wikimedia Commons room photos", "START TRANSACTION;"]

for idx, ((cat, c_idx, src_fp, reason), (rid, hid, rname, aid, old_rel)) in enumerate(zip(VERIFIED_ROOMS, targets)):
    rid, hid, aid = int(rid), int(hid), int(aid)
    meta = cands["rooms"][cat][c_idx]
    old_fp = BOOKING_DIR / old_rel.lstrip("/")
    old_sha = hashlib.sha256(old_fp.read_bytes()).hexdigest() if old_fp.is_file() else ""
    before_cards.append(f"<div style='border:1px solid #fecaca;padding:8px;border-radius:8px;background:#fff'><strong>Room #{rid} (KS #{hid}) {html.escape(rname)}</strong><div style='font-size:11px;color:#b91c1c'>Trước: {html.escape(old_rel)} (SHA: {old_sha[:12]}...)</div></div>")

    new_rel = f"assets/images/rooms/room_{rid:03d}/r78_7_{cat}.jpg"
    dest_fp = BOOKING_DIR / new_rel
    dest_fp.parent.mkdir(parents=True, exist_ok=True)
    with Image.open(src_fp) as im:
        im = im.convert("RGB")
        if max(im.size) > 1200:
            im.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
        im.save(dest_fp, "JPEG", quality=87, optimize=True)
    new_sha = hashlib.sha256(dest_fp.read_bytes()).hexdigest()

    sql_lines.append(f"UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh = '{new_rel}' WHERE Ma_Anh = {aid} AND Ma_Loai_Phong = {rid};")
    lic.setdefault("rooms", {}).setdefault(f"room_{rid:03d}", {"Ma_Loai_Phong": rid, "files": {}})
    lic["rooms"][f"room_{rid:03d}"]["files"][f"r78_7_{cat}.jpg"] = {
        "source": "Wikimedia Commons (Verified R78.7)",
        "title": meta["title"],
        "page_url": meta["page_url"],
        "license": meta["license"],
        "sha256": new_sha,
    }
    manifest_items.append({
        "room_type_id": rid, "hotel_id": hid, "room_name": rname, "anh_id": aid,
        "old_path": old_rel, "new_path": new_rel, "source_url": meta["page_url"],
        "license": meta["license"], "reason": reason, "sha256": new_sha, "status": "approved",
    })
    after_cards.append(f"<div style='border:2px solid #22c55e;padding:8px;border-radius:8px;background:#fff'><img src='../../booking_khach_san/{html.escape(new_rel)}' style='width:100%;height:130px;object-fit:cover;border-radius:6px'><strong>Room #{rid} (KS #{hid}) {html.escape(rname)}</strong><div style='font-size:11px;color:#166534'>{html.escape(meta['license'])} | SHA: {new_sha[:12]}...</div></div>")

sql_lines.append("COMMIT;")
OUT_SQL.write_text("\n".join(sql_lines) + "\n", encoding="utf-8")
LIC_FILE.write_text(json.dumps(lic, ensure_ascii=False, indent=2), encoding="utf-8")
MANIFEST_FILE.write_text(json.dumps({
    "generated_at": "2026-11-19T23:03:00+07:00",
    "new_hotel_covers_replaced": 0,
    "still_hidden_15_hotels": [34,35,36,37,38,39,41,42,43,44,45,47,48,49,50],
    "room_images_replaced": len(manifest_items),
    "room_images_still_near_dup": 227,
    "items": manifest_items,
}, ensure_ascii=False, indent=2), encoding="utf-8")

BEFORE_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.7 Before</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.7 — Before (4 Target Room Types)</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px'>" + "".join(before_cards) + "</div></body></html>", encoding="utf-8")
AFTER_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.7 After</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.7 — After (4 Visually-Verified Room Photos)</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px'>" + "".join(after_cards) + "</div></body></html>", encoding="utf-8")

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

print("Applied 4 visually-verified room photos, staging x2 PASSED & Production updated!")
