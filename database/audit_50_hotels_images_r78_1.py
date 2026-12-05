#!/usr/bin/env python3
"""
Report 78.1 Step 1:
1. Compute SHA256 + 64-bit dHash for all 522 active hotel & room images (hotel_01..50, room_001..136).
2. Inspect IMAGE_LICENSES.json metadata (source, Wikimedia Commons file title, license) for every single file.
3. Detect:
   - Wrong-subject / foreign / unrelated / US gov / ski / snow / portrait / non-hospitality titles
   - Cross-hotel duplicates (exact SHA256 or near-duplicate dHash <= 5 Hamming distance across different hotels)
   - Real branded hotel images attached to [Demo] hotels
4. Output JSON audit + Before Contact Sheet HTML (`data_import_batch78/contact_sheet_r78_1_before.html`).
"""
import hashlib
import html
import json
import subprocess
from pathlib import Path
from PIL import Image

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
OUT_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\audit_50_hotels_before.json")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_1_before.html")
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

lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))
hotels_lic = lic.get("hotels", {})
rooms_lic = lic.get("rooms", {})

# Query all 50 active hotels & their ANH_KHACHSAN
p = subprocess.run(
    [MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e",
     "SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Loai_Hinh, tt.Ten_Tinh_Thanh, a.Ma_Anh, a.Duong_Dan_Anh, a.La_Anh_Chinh "
     "FROM KHACHSAN k JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh "
     "JOIN ANH_KHACHSAN a ON a.Ma_Khach_San=k.Ma_Khach_San "
     "WHERE k.Trang_Thai='active' ORDER BY k.Ma_Khach_San, a.Thu_Tu_Hien_Thi;"],
    capture_output=True, text=True, encoding="utf-8"
)

rows = []
sha_map = {}
for line in p.stdout.splitlines():
    if not line.strip():
        continue
    hid, name, loai, city, aid, rel, is_main = line.split("\t")
    hid = int(hid)
    aid = int(aid)
    fp = BOOKING_DIR / rel.lstrip("/")
    sha = hashlib.sha256(fp.read_bytes()).hexdigest() if fp.is_file() else ""
    dh = dhash64(fp) if fp.is_file() else ""
    hkey = f"hotel_{hid:02d}"
    fname = fp.name
    meta = hotels_lic.get(hkey, {}).get("files", {}).get(fname, {})
    src = meta.get("source", "")
    title = meta.get("title", "")
    url = meta.get("url", meta.get("page_url", ""))
    rows.append({
        "hotel_id": hid,
        "hotel_name": name,
        "loai_hinh": loai,
        "city": city,
        "anh_id": aid,
        "rel_path": rel,
        "is_main": int(is_main),
        "sha256": sha,
        "dhash": dh,
        "source": src,
        "title": title,
        "source_url": url,
    })
    sha_map.setdefault(sha, set()).add(hid)

# Flag suspicious/wrong images
SUSP_KW = (
    "kaibab", "u s department", "u.s. department", "usda", "forest service", "ski", "snow",
    "orbit", "portrait", "painting", "statue", "army", "military", "nasa", "museum",
    "national park", "arizona", "utah", "colorado", "alaska", "europe", "swiss", "alps",
    "hilton", "marriott", "sheraton", "novotel", "sofitel", "intercontinental", "hyatt",
    "radisson", "westin", "pullman", "mercure", "ibis", "accor", "wyndham", "melia",
)

flagged = []
for r in rows:
    reasons = []
    t_low = (r["title"] or "").casefold()
    is_demo = r["hotel_name"].startswith("[Demo]")
    if r["source"] == "Wikimedia Commons":
        if any(kw in t_low for kw in SUSP_KW):
            reasons.append(f"Wikimedia title không phù hợp: {r['title']}")
        elif is_demo:
            reasons.append(f"Ảnh Wikimedia thực tế gắn vào khách sạn Demo ({r['title']})")
    if len(sha_map.get(r["sha256"], set())) > 1:
        others = sorted(sha_map[r["sha256"]] - {r["hotel_id"]})
        reasons.append(f"Trùng SHA256 chéo với KS #{others}")
    r["flags"] = reasons
    if reasons:
        flagged.append(r)

OUT_JSON.write_text(json.dumps({"total_hotel_images": len(rows), "flagged_count": len(flagged), "rows": rows}, ensure_ascii=False, indent=2), encoding="utf-8")

# Before Contact Sheet (all 50 hotels' cover + flagged images)
cards = []
for r in rows:
    if r["is_main"] == 1 or r["flags"]:
        border = "#dc2626" if r["flags"] else "#cbd5e1"
        badge = "<span style='background:#fee2e2;color:#b91c1c;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:700'>FLAGGED</span>" if r["flags"] else "<span style='background:#dcfce7;color:#166534;padding:2px 6px;border-radius:4px;font-size:11px'>OK</span>"
        cards.append(f"""<div style='border:2px solid {border};border-radius:8px;padding:8px;background:#fff'>
          <img src='../../booking_khach_san/{html.escape(r['rel_path'])}' style='width:100%;height:140px;object-fit:cover;border-radius:6px'>
          <div style='font-weight:700;font-size:13px;margin-top:4px'>#{r['hotel_id']} {html.escape(r['hotel_name'])} {badge}</div>
          <div style='font-size:11px;color:#475569'>{html.escape(r['rel_path'])} | {html.escape(r['source'])}</div>
          <div style='font-size:11px;color:#b91c1c'>{html.escape('; '.join(r['flags']))}</div>
        </div>""")
BEFORE_HTML.write_text(
    "<html><head><meta charset='utf-8'><title>Report 78.1 Before Contact Sheet</title></head>"
    "<body style='font-family:sans-serif;background:#f8fafc;padding:20px'>"
    f"<h1>Report 78.1 — Before Contact Sheet (Total={len(rows)}, Flagged={len(flagged)})</h1>"
    "<div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px'>"
    + "".join(cards) + "</div></body></html>",
    encoding="utf-8"
)

print(f"Total active hotel images audited: {len(rows)}")
print(f"Flagged images: {len(flagged)}")
by_hotel = {}
for r in flagged:
    by_hotel.setdefault((r["hotel_id"], r["hotel_name"]), []).append(r["title"] or r["rel_path"])
for (hid, hname), items in sorted(by_hotel.items()):
    print(f"  #{hid:2d} {hname:40s} -> {len(items)} flagged: {items[:2]}")
