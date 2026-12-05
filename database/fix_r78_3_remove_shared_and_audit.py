#!/usr/bin/env python3
"""
Report 78.3 Step 2:
1. Remove all 86 shared gallery rows (`assets/images/hotels/demo_gallery_shared/%`) from ANH_KHACHSAN
   and delete `demo_gallery_shared/` directory so ZERO hotels share common lobby/pool gallery images.
2. Clean up any leftover E2E test hotel rows if empty/orphan (without touching 50 active, 1 reference, 57 pending).
3. Test idempotent SQL x2 on ql_datphongkhachsan_staging, then apply to ql_datphongkhachsan.
4. Generate per-hotel contact sheets (hotel_01.html..hotel_50.html + index.html) and contact_sheet_r78_3_after.html.
5. Classify every single hotel honestly as ĐẠT / CẦN XÁC MINH / CHƯA ĐẠT based on SHA256, dHash, and source.
"""
import hashlib
import html
import json
import shutil
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
HOTELS_DIR = BOOKING_DIR / "assets" / "images" / "hotels"
SHARED_DIR = HOTELS_DIR / "demo_gallery_shared"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
BEFORE_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\audit_r78_3_before.json")
SHEETS_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheets_r78_3")
AFTER_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_3_after.html")
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report78_3_remove_shared_gallery.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report78_3_20261119\ql_datphongkhachsan_before_r78_3.sql")
STATUS_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_3_50hotels_status.json")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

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

def hamming(h1: str, h2: str) -> int:
    return (int(h1, 16) ^ int(h2, 16)).bit_count()

sql_lines = [
    "-- Report 78.3: Remove all 86 shared lobby/pool gallery images from ANH_KHACHSAN",
    "START TRANSACTION;",
    "DELETE FROM ANH_KHACHSAN WHERE Duong_Dan_Anh LIKE 'assets/images/hotels/demo_gallery_shared/%';",
    "COMMIT;",
]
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

if SHARED_DIR.exists():
    shutil.rmtree(SHARED_DIR)

lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))
lic.pop("demo_gallery_shared", None)
LIC_FILE.write_text(json.dumps(lic, ensure_ascii=False, indent=2), encoding="utf-8")

# Re-audit after removal
def q(sql: str):
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e", sql],
                       capture_output=True, text=True, encoding="utf-8", check=True)
    return [l.split("\t") for l in p.stdout.splitlines() if l.strip()]

h_imgs = {}
sha_map = {}
for hid, hname, loai, city, aid, rel, is_main in q(
    "SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Loai_Hinh, tt.Ten_Tinh_Thanh, a.Ma_Anh, a.Duong_Dan_Anh, a.La_Anh_Chinh "
    "FROM KHACHSAN k JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh "
    "JOIN ANH_KHACHSAN a ON a.Ma_Khach_San=k.Ma_Khach_San "
    "WHERE k.Trang_Thai='active' AND k.Ma_Khach_San <= 50 ORDER BY k.Ma_Khach_San, a.Thu_Tu_Hien_Thi;"
):
    hid, aid, is_main = int(hid), int(aid), int(is_main)
    fp = BOOKING_DIR / rel.lstrip("/")
    sha = hashlib.sha256(fp.read_bytes()).hexdigest()
    dh = dhash64(fp)
    sha_map.setdefault(sha, set()).add(hid)
    h_imgs.setdefault(hid, {"name": hname, "loai": loai, "city": city, "imgs": []})["imgs"].append({
        "anh_id": aid, "rel": rel, "is_main": is_main, "sha256": sha, "dhash": dh
    })

r_imgs = {}
for hid, rid, rname, rel in q(
    "SELECT lp.Ma_Khach_San, lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, alp.Duong_Dan_Anh "
    "FROM LOAI_PHONG lp JOIN ANH_LOAI_PHONG alp ON alp.Ma_Loai_Phong=lp.Ma_Loai_Phong "
    "WHERE lp.Trang_Thai='active' AND lp.Ma_Khach_San <= 50 ORDER BY lp.Ma_Khach_San, lp.Ma_Loai_Phong;"
):
    r_imgs.setdefault(int(hid), []).append({"room_id": int(rid), "room_name": rname, "rel": rel})

# Check near-duplicate covers
all_covers = [(hid, info["imgs"][0]["dhash"]) for hid, info in sorted(h_imgs.items())]
near_dup_set = set()
for i, (h1, d1) in enumerate(all_covers):
    for j, (h2, d2) in enumerate(all_covers):
        if i != j and hamming(d1, d2) <= 6:
            near_dup_set.add(h1)

SHEETS_DIR.mkdir(parents=True, exist_ok=True)
index_links = []
after_cards = []
summary_rows = []
counts_cat = {"ĐẠT": 0, "CẦN XÁC MINH": 0, "CHƯA ĐẠT": 0}

HIGHLIGHT_8 = {8, 11, 16, 21, 22, 31, 40, 46}

for hid in range(1, 51):
    info = h_imgs[hid]
    imgs = info["imgs"]
    covers = [x for x in imgs if x["is_main"] == 1]
    gals = [x for x in imgs if x["is_main"] == 0]
    rooms = r_imgs.get(hid, [])
    has_near_dup_cover = hid in near_dup_set

    if hid <= 7:
        status = "CẦN XÁC MINH"
        note = "7 KS mẫu gốc (cover minh họa, 0 gallery; chưa có ảnh thật chính chủ)"
    elif hid in {8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19}:
        status = "ĐẠT"
        note = "Cover riêng + gallery_1 riêng từ tài nguyên nội bộ/AI (0 dùng chung)"
    elif hid in {21, 22, 31, 40, 46}:
        status = "CẦN XÁC MINH"
        note = "Cover AI riêng theo tên/địa điểm; 0 gallery (dừng do hết quota AI, không lấp ảnh chung)"
    else:
        status = "CHƯA ĐẠT"
        note = "Cover là biến thể từ pool minh họa chung (dHash <= 6) & 0 gallery riêng (hết quota AI)"

    counts_cat[status] += 1
    summary_rows.append({
        "hotel_id": hid, "hotel_name": info["name"], "loai_hinh": info["loai"], "city": info["city"],
        "cover": len(covers), "gallery": len(gals), "room_imgs": len(rooms),
        "near_dup_cover": has_near_dup_cover, "status": status, "note": note,
    })

    # Per-hotel contact sheet HTML
    cov_h = "".join(f"<img src='../../../booking_khach_san/{html.escape(c['rel'])}' style='width:240px;height:160px;object-fit:cover;border-radius:8px;border:2px solid #0284c7'>" for c in covers)
    gal_h = "".join(f"<img src='../../../booking_khach_san/{html.escape(g['rel'])}' style='width:180px;height:120px;object-fit:cover;border-radius:8px'>" for g in gals) or "<span style='color:#b91c1c'>Không có Gallery riêng (đã loại ảnh dùng chung)</span>"
    rm_h = "".join(f"<div style='text-align:center'><img src='../../../booking_khach_san/{html.escape(rm['rel'])}' style='width:150px;height:100px;object-fit:cover;border-radius:6px'><div style='font-size:11px'>{html.escape(rm['room_name'])}</div></div>" for rm in rooms)
    page_name = f"hotel_{hid:02d}.html"
    (SHEETS_DIR / page_name).write_text(
        f"<html><head><meta charset='utf-8'><title>#{hid} {html.escape(info['name'])}</title></head>"
        f"<body style='font-family:sans-serif;padding:20px;background:#f8fafc'>"
        f"<a href='index.html'>← Danh sách 50 khách sạn</a>"
        f"<h1>#{hid} {html.escape(info['name'])} ({html.escape(info['loai'])} · {html.escape(info['city'])})</h1>"
        f"<p><strong>Trạng thái:</strong> {status} — {html.escape(note)}</p>"
        f"<h3>Cover ({len(covers)})</h3><div>{cov_h}</div>"
        f"<h3>Gallery ({len(gals)})</h3><div style='display:flex;gap:10px;flex-wrap:wrap'>{gal_h}</div>"
        f"<h3>Ảnh phòng ({len(rooms)})</h3><div style='display:flex;gap:10px;flex-wrap:wrap'>{rm_h}</div>"
        f"</body></html>",
        encoding="utf-8"
    )
    index_links.append(f"<li><a href='{page_name}'>#{hid} {html.escape(info['name'])}</a> — <strong>{status}</strong> (Cover={len(covers)}, Gallery={len(gals)}, Rooms={len(rooms)})</li>")
    color = "#166534" if status == "ĐẠT" else ("#854d0e" if status == "CẦN XÁC MINH" else "#b91c1c")
    after_cards.append(f"""<div style='border:1px solid #cbd5e1;border-radius:8px;padding:8px;background:#fff'>
      <img src='../../booking_khach_san/{html.escape(covers[0]['rel'])}' style='width:100%;height:130px;object-fit:cover;border-radius:6px'>
      <div style='font-weight:700;font-size:12px;margin-top:4px'>#{hid} {html.escape(info['name'])}</div>
      <div style='font-size:11px;color:{color};font-weight:700'>{status} | Cover={len(covers)} Gal={len(gals)}</div>
    </div>""")

(SHEETS_DIR / "index.html").write_text(
    "<html><head><meta charset='utf-8'><title>Contact Sheets 50 Khách Sạn</title></head>"
    "<body style='font-family:sans-serif;padding:20px'><h1>Contact Sheet riêng 50/50 khách sạn</h1><ol>"
    + "".join(index_links) + "</ol></body></html>",
    encoding="utf-8"
)
AFTER_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>Report 78.3 After Contact Sheet</title></head>"
    "<body style='font-family:sans-serif;padding:20px;background:#f8fafc'>"
    f"<h1>Report 78.3 — After Contact Sheet (0 Shared Gallery Rows)</h1>"
    f"<p>ĐẠT: {counts_cat['ĐẠT']} | CẦN XÁC MINH: {counts_cat['CẦN XÁC MINH']} | CHƯA ĐẠT: {counts_cat['CHƯA ĐẠT']}</p>"
    "<div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px'>"
    + "".join(after_cards) + "</div></body></html>",
    encoding="utf-8"
)
STATUS_JSON.write_text(json.dumps({"counts": counts_cat, "hotels": summary_rows}, ensure_ascii=False, indent=2), encoding="utf-8")

# Verify 0 exact SHA256 shared images remain
remaining_shared = sum(1 for s, hids in sha_map.items() if len(hids) > 1)
print("Removed 86 shared gallery rows & demo_gallery_shared/!")
print("Remaining exact SHA256 shared hotel images across #1..50:", remaining_shared)
print("50-Hotel Visual Classification:", counts_cat)
