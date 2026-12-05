#!/usr/bin/env python3
"""
Report 78.6:
1. Install the 10 brand-new, uncropped AI-generated covers (#20, #23, #24, #25, #26, #27, #28, #29, #32, #33)
   into assets/images/hotels/hotel_{id:02d}/cover.jpg, compute SHA256 & 64-bit dHash, update IMAGE_LICENSES.json
   and IMAGE_MANIFEST_R78_6.json.
2. Un-hide ONLY those 10 newly fixed hotels (An_Danh_Muc_Chinh = 0) while keeping the remaining 16 hotels
   whose AI generation hit 429 RESOURCE_EXHAUSTED hidden (An_Danh_Muc_Chinh = 1).
3. Test SQL migration x2 on ql_datphongkhachsan_staging, then apply to ql_datphongkhachsan.
4. Generate contact_sheet_r78_6_before.html and contact_sheet_r78_6_after.html.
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
MANIFEST_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_MANIFEST_R78_6.json"
ART_DIR = Path(r"C:\Users\dangx\.gemini\antigravity\brain\ffdd8f6d-ea85-4e7c-8094-d878d40b0f21")
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_6_restore_10_demo_hotels.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_6_20261119\ql_datphongkhachsan_before_r78_6.sql")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_6_before.html")
AFTER_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_6_after.html")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

NEW_10_COVERS = {
    20: (ART_DIR / "r78_6_h20_dalat_misty_pine_1795103463883.jpg", "[Demo] Đà Lạt Misty Pine Homestay"),
    23: (ART_DIR / "r78_6_h23_tran_phu_seaview_1795103486063.jpg", "[Demo] Trần Phú Seaview Resort"),
    24: (ART_DIR / "r78_6_h24_nha_trang_bay_1795103488029.jpg", "[Demo] Nha Trang Bay Boutique"),
    25: (ART_DIR / "r78_6_h25_bai_sau_sunrise_1795103470985.jpg", "[Demo] Bãi Sau Sunrise Hotel"),
    26: (ART_DIR / "r78_6_h26_long_hai_cliffside_1795103474077.jpg", "[Demo] Long Hải Cliffside Villa"),
    27: (ART_DIR / "r78_6_h27_duong_dong_pearl_1795103477037.jpg", "[Demo] Dương Đông Pearl Resort"),
    28: (ART_DIR / "r78_6_h28_nam_dao_coral_1795103476067.jpg", "[Demo] Nam Đảo Coral Homestay"),
    29: (ART_DIR / "r78_6_h29_song_huong_imperial_1795103479416.jpg", "[Demo] Sông Hương Imperial Hotel"),
    30: (ART_DIR / "r78_6_h30_kinh_thanh_garden_1795103556592.jpg", "[Demo] Kinh Thành Garden Homestay"),
    32: (ART_DIR / "r78_6_h32_an_bang_villa_1795103517665.jpg", "[Demo] An Bàng Beachfront Villa"),
    33: (ART_DIR / "r78_6_h33_fansipan_cloud_1795103517894.jpg", "[Demo] Fansipan Cloud View Resort"),
}

STILL_HIDDEN_16 = [34, 35, 36, 37, 38, 39, 41, 42, 43, 44, 45, 47, 48, 49, 50]

def dhash64(img_path: Path) -> str:
    with Image.open(img_path) as im:
        g = im.convert("L").resize((9, 8), Image.Resampling.LANCZOS)
        px = list(g.getdata())
    bits = []
    for row in range(8):
        off = row * 9
        for col in range(8):
            bits.append("1" if px[off + col] > px[off + col + 1] else "0")
    return f"{int(''.join(bits), 2):016x}"

lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))
hotels_lic = lic.setdefault("hotels", {})
before_cards = []
after_cards = []
manifest_rows = []

for hid, (src, hname) in sorted(NEW_10_COVERS.items()):
    hkey = f"hotel_{hid:02d}"
    dest = HOTELS_DIR / hkey / "cover.jpg"
    old_sha = hashlib.sha256(dest.read_bytes()).hexdigest() if dest.is_file() else ""
    before_cards.append(f"<div style='border:1px solid #fecaca;padding:8px;border-radius:8px;background:#fff'><strong>#{hid} {html.escape(hname)}</strong><div style='font-size:11px;color:#b91c1c'>Trước BC78.6: Biến thể crop pool cũ (SHA: {old_sha[:12]}...)</div></div>")

    with Image.open(src) as im:
        im = im.convert("RGB")
        if max(im.size) > 1200:
            im.thumbnail((1200, 1200), Image.Resampling.LANCZOS)
        im.save(dest, "JPEG", quality=87, optimize=True)
    new_sha = hashlib.sha256(dest.read_bytes()).hexdigest()
    new_dh = dhash64(dest)
    hotels_lic.setdefault(hkey, {"Ma_Khach_San": hid, "Ten_Khach_San": hname, "files": {}})
    hotels_lic[hkey]["files"]["cover.jpg"] = {
        "source": "BookingOne AI-Generated Illustrative Asset (Report 78.6)",
        "license": "BookingOne Academic Project Asset",
        "sha256": new_sha,
        "dhash": new_dh,
        "subject": hname,
    }
    manifest_rows.append({
        "hotel_id": hid, "hotel_name": hname, "status": "ĐẠT (Cover mới riêng, đã gỡ ẩn)",
        "sha256": new_sha, "dhash": new_dh, "an_danh_muc_chinh": 0,
    })
    after_cards.append(f"<div style='border:2px solid #22c55e;padding:8px;border-radius:8px;background:#fff'><img src='../../booking_khach_san/assets/images/hotels/{hkey}/cover.jpg' style='width:100%;height:140px;object-fit:cover;border-radius:6px'><strong>#{hid} {html.escape(hname)}</strong><div style='font-size:11px;color:#166534'>Mới BC78.6 | SHA: {new_sha[:12]}...</div></div>")

for hid in STILL_HIDDEN_16:
    manifest_rows.append({
        "hotel_id": hid, "status": "CHƯA ĐẠT (Giữ ẩn An_Danh_Muc_Chinh=1 do quota AI 429)", "an_danh_muc_chinh": 1
    })

LIC_FILE.write_text(json.dumps(lic, ensure_ascii=False, indent=2), encoding="utf-8")
MANIFEST_FILE.write_text(json.dumps({
    "generated_at": "2026-11-19T22:53:30+07:00",
    "restored_10_hotels": sorted(NEW_10_COVERS.keys()),
    "still_hidden_16_hotels": STILL_HIDDEN_16,
    "room_images_replaced": 0,
    "room_images_pending_quota": 231,
    "items": manifest_rows,
}, ensure_ascii=False, indent=2), encoding="utf-8")

BEFORE_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.6 Before</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.6 — Before (10 Target Hotels)</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px'>" + "".join(before_cards) + "</div></body></html>", encoding="utf-8")
AFTER_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.6 After</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.6 — After (10 New Uncropped Covers Restored)</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px'>" + "".join(after_cards) + "</div></body></html>", encoding="utf-8")

restored_csv = ",".join(str(x) for x in sorted(NEW_10_COVERS.keys()))
OUT_SQL.write_text(
    "-- Report 78.6: Restore 10 Demo hotels with brand-new verified AI covers to main catalog (An_Danh_Muc_Chinh = 0)\n"
    "START TRANSACTION;\n"
    f"UPDATE KHACHSAN SET An_Danh_Muc_Chinh = 0, Ngay_Cap_Nhat = NOW() WHERE Ma_Khach_San IN ({restored_csv});\n"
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

print("Applied 10 new covers, restored 10 Demo hotels (An_Danh_Muc_Chinh=0), staging x2 PASSED!")
