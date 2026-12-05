#!/usr/bin/env python3
"""
Report 78.3 Step 1:
Comprehensive audit of all 50 active hotels (#1..#50) and 136 active room types:
- Exact SHA256 duplicates across hotels & rooms
- Perceptual dHash (Hamming <= 6) near-duplicates (catches crop/brightness variants)
- Pool gallery images attached to homestays or hotels without 'Hồ bơi' amenity
- Output JSON audit + Before Contact Sheet (`contact_sheet_r78_3_before.html`)
"""
import hashlib
import html
import json
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
OUT_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\audit_r78_3_before.json")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_3_before.html")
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

def q(sql: str):
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e", sql],
                       capture_output=True, text=True, encoding="utf-8", check=True)
    return [l.split("\t") for l in p.stdout.splitlines() if l.strip()]

# 1. Pool amenities per hotel
pool_hotels = set()
for hid, tname in q("SELECT kt.Ma_Khach_San, t.Ten_Tien_Nghi FROM KHACHSAN_TIENNGHI kt JOIN TIENNGHI t ON t.Ma_Tien_Nghi=kt.Ma_Tien_Nghi WHERE t.Ten_Tien_Nghi LIKE '%Hồ bơi%' OR t.Ten_Tien_Nghi LIKE '%Bể bơi%';"):
    pool_hotels.add(int(hid))

# 2. All active hotel images (#1..#50)
h_rows = []
sha_hotels = {}
for hid, hname, loai, city, aid, rel, is_main in q(
    "SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Loai_Hinh, tt.Ten_Tinh_Thanh, a.Ma_Anh, a.Duong_Dan_Anh, a.La_Anh_Chinh "
    "FROM KHACHSAN k JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh "
    "JOIN ANH_KHACHSAN a ON a.Ma_Khach_San=k.Ma_Khach_San "
    "WHERE k.Trang_Thai='active' AND k.Ma_Khach_San <= 50 ORDER BY k.Ma_Khach_San, a.Thu_Tu_Hien_Thi;"
):
    hid, aid, is_main = int(hid), int(aid), int(is_main)
    fp = BOOKING_DIR / rel.lstrip("/")
    sha = hashlib.sha256(fp.read_bytes()).hexdigest() if fp.is_file() else ""
    dh = dhash64(fp) if fp.is_file() else ""
    sha_hotels.setdefault(sha, set()).add(hid)
    h_rows.append({
        "hotel_id": hid, "hotel_name": hname, "loai_hinh": loai, "city": city,
        "has_pool_amenity": hid in pool_hotels,
        "anh_id": aid, "rel_path": rel, "is_main": is_main,
        "sha256": sha, "dhash": dh,
    })

# Flag exact SHA256 sharing, dHash near-dups (Hamming <= 6) across different hotels, and pool mismatch
shared_exact = []
pool_mismatch = []
near_dup_covers = []

for r in h_rows:
    others = sorted(sha_hotels.get(r["sha256"], set()) - {r["hotel_id"]})
    r["shared_with_hotels"] = others
    if others:
        shared_exact.append(r)
    if "gallery_pool" in r["rel_path"] and (not r["has_pool_amenity"] or "homestay" in r["loai_hinh"].casefold()):
        pool_mismatch.append(r)

covers = [r for r in h_rows if r["is_main"] == 1]
for i, c1 in enumerate(covers):
    near = []
    for j, c2 in enumerate(covers):
        if i != j and c1["dhash"] and c2["dhash"] and hamming(c1["dhash"], c2["dhash"]) <= 6:
            near.append(c2["hotel_id"])
    c1["near_dup_cover_hotels"] = near
    if near:
        near_dup_covers.append(c1)

# 3. Room images audit (136 rooms)
r_rows = []
sha_rooms = {}
for hid, hname, rid, rname, aid, rel, is_main in q(
    "SELECT lp.Ma_Khach_San, k.Ten_Khach_San, lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, alp.Ma_Anh, alp.Duong_Dan_Anh, alp.La_Anh_Chinh "
    "FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San "
    "JOIN ANH_LOAI_PHONG alp ON alp.Ma_Loai_Phong=lp.Ma_Loai_Phong "
    "WHERE lp.Trang_Thai='active' AND k.Trang_Thai='active' AND k.Ma_Khach_San <= 50 ORDER BY lp.Ma_Khach_San, lp.Ma_Loai_Phong;"
):
    hid, rid, aid, is_main = int(hid), int(rid), int(aid), int(is_main)
    fp = BOOKING_DIR / rel.lstrip("/")
    sha = hashlib.sha256(fp.read_bytes()).hexdigest() if fp.is_file() else ""
    dh = dhash64(fp) if fp.is_file() else ""
    sha_rooms.setdefault(sha, set()).add(hid)
    r_rows.append({
        "hotel_id": hid, "hotel_name": hname, "room_type_id": rid, "room_name": rname,
        "anh_id": aid, "rel_path": rel, "is_main": is_main, "sha256": sha, "dhash": dh,
    })

room_near_dups = 0
for i, r1 in enumerate(r_rows):
    if any(i != j and r1["hotel_id"] != r2["hotel_id"] and hamming(r1["dhash"], r2["dhash"]) <= 6 for j, r2 in enumerate(r_rows)):
        room_near_dups += 1

OUT_JSON.write_text(json.dumps({
    "total_hotel_images": len(h_rows),
    "shared_exact_count": len(shared_exact),
    "pool_mismatch_count": len(pool_mismatch),
    "near_dup_covers_count": len(near_dup_covers),
    "total_room_images": len(r_rows),
    "room_near_dups_across_hotels": room_near_dups,
    "hotel_images": h_rows,
    "room_images": r_rows,
}, ensure_ascii=False, indent=2), encoding="utf-8")

# Before Contact Sheet
cards = []
for r in h_rows:
    if r["shared_with_hotels"] or ("gallery_pool" in r["rel_path"] and not r["has_pool_amenity"]):
        cards.append(f"""<div style='border:2px solid #dc2626;border-radius:8px;padding:8px;background:#fff'>
          <img src='../../booking_khach_san/{html.escape(r['rel_path'])}' style='width:100%;height:120px;object-fit:cover;border-radius:6px'>
          <div style='font-weight:700;font-size:12px;margin-top:4px'>#{r['hotel_id']} {html.escape(r['hotel_name'])} (Ma_Anh #{r['anh_id']})</div>
          <div style='font-size:11px;color:#b91c1c'>Shared={len(r['shared_with_hotels'])} KS | PoolAmenity={r['has_pool_amenity']}</div>
        </div>""")
BEFORE_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>Report 78.3 Before Contact Sheet (Shared & Mismatched Gallery)</title></head>"
    "<body style='font-family:sans-serif;background:#f8fafc;padding:20px'>"
    f"<h1>Report 78.3 — Before Contact Sheet (Shared Exact={len(shared_exact)}, Pool Mismatch={len(pool_mismatch)})</h1>"
    "<div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px'>"
    + "".join(cards) + "</div></body></html>",
    encoding="utf-8"
)

print(f"Active hotel images (#1..50): {len(h_rows)}")
print(f"Exact SHA256 shared images across hotels: {len(shared_exact)}")
print(f"Pool gallery on hotels WITHOUT 'Hồ bơi' amenity or Homestay: {len(pool_mismatch)}")
print(f"Covers with dHash Hamming <= 6 (crop/brightness variants): {len(near_dup_covers)}")
print(f"Room images (#1..50): {len(r_rows)}, dHash near-dups across different hotels: {room_near_dups}")
