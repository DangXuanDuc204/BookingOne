#!/usr/bin/env python3
"""
Report 78.8 Phase 1:
1. Build formal Visual Design Profiles (`IMAGE_DESIGN_PROFILES_15_HIDDEN.json`) from MySQL
   for all 15 hidden Demo hotels (#34..#39, #41..#45, #47..#50), strictly honoring
   KHACHSAN_TIENNGHI (no pool/spa/restaurant unless declared in SQL).
2. Search Wikimedia Commons (CC0 / Public domain / CC BY / CC BY-SA) for unbranded
   modern hotel bedroom / suite / villa interior photos into `r78_8_room_candidates/`
   for visual inspection BEFORE any SQL update.
"""
import hashlib
import json
import re
import subprocess
import time
import urllib.parse
import urllib.request
from io import BytesIO
from pathlib import Path
from PIL import Image, ImageOps

PROFILES_OUT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\IMAGE_DESIGN_PROFILES_15_HIDDEN.json")
CAND_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_8_room_candidates")
CAND_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_8_room_candidates.json")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"
UA = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"
ALLOWED_LIC = ("cc0", "public domain", "cc by", "cc-by", "pd-self")
BRAND_BLACKLIST = (
    "hilton", "marriott", "sheraton", "novotel", "sofitel", "intercontinental", "hyatt",
    "radisson", "westin", "pullman", "mercure", "ibis", "accor", "wyndham", "melia",
    "amantaka", "drake", "moana", "centennial", "napoleon", "hewitt", "mustel", "paradisus",
    "kaibab", "grindelwald", "ingonish", "usda", "blueprint", "plan", "sketch", "painting",
    "drawing", "museum", "historic", "18", "19", "agatha", "barn", "crt", "prison", "hospital",
)

HIDDEN_15 = [34, 35, 36, 37, 38, 39, 41, 42, 43, 44, 45, 47, 48, 49, 50]

def q(sql: str):
    p = subprocess.run([MYSQL, "-u", "root", "-N", "ql_datphongkhachsan", "-e", sql],
                       capture_output=True, text=True, encoding="utf-8", check=True)
    return [l.split("\t") for l in p.stdout.splitlines() if l.strip()]

# 1. Build Design Profiles from SQL
profiles = []
for hid in HIDDEN_15:
    hrow = q(f"SELECT k.Ten_Khach_San, k.Loai_Hinh, tt.Ten_Tinh_Thanh, COALESCE(k.Mo_Ta_Ngan,'') FROM KHACHSAN k JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh=k.Ma_Tinh_Thanh WHERE k.Ma_Khach_San={hid};")[0]
    amen = [r[0] for r in q(f"SELECT t.Ten_Tien_Nghi FROM KHACHSAN_TIENNGHI kt JOIN TIENNGHI t ON t.Ma_Tien_Nghi=kt.Ma_Tien_Nghi WHERE kt.Ma_Khach_San={hid};")]
    rooms = [{"room_type_id": int(r[0]), "name": r[1], "bed": r[2], "adults": int(r[3])} for r in q(f"SELECT Ma_Loai_Phong, Ten_Loai_Phong, COALESCE(Loai_Giuong,''), So_Nguoi_Lon_Toi_Da FROM LOAI_PHONG WHERE Ma_Khach_San={hid} AND Trang_Thai='active';")]
    amen_low = " ".join(amen).casefold()
    allowed_gallery = ["exterior", "lobby_reception", "guestroom_preview"]
    if "hồ bơi" in amen_low or "bể bơi" in amen_low:
        allowed_gallery.append("swimming_pool")
    if "nhà hàng" in amen_low or "ăn sáng" in amen_low:
        allowed_gallery.append("restaurant_dining")
    if "spa" in amen_low:
        allowed_gallery.append("spa_wellness")
    profiles.append({
        "hotel_id": hid,
        "name": hrow[0],
        "loai_hinh": hrow[1],
        "city": hrow[2],
        "short_desc": hrow[3],
        "declared_amenities": amen,
        "allowed_gallery_subjects": allowed_gallery,
        "room_types": rooms,
        "status": "pending_ai_quota_reset_2026-11-19T20:24:05Z",
    })

PROFILES_OUT.write_text(json.dumps(profiles, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Built {len(profiles)} SQL-grounded visual design profiles!")

# 2. Search Wikimedia Commons for clean unbranded modern hotel room interiors
def clean_html(s: str) -> str:
    return re.sub(r"<[^>]+>", "", s or "").strip()

def commons_search(query: str, limit: int = 12):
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

def fetch_room(title: str, dest: Path, seen_shas: set):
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
    if ii.get("mime") not in ("image/jpeg", "image/png", "image/webp"):
        return None
    w, h = ii.get("width", 0), ii.get("height", 0)
    if min(w, h) < 500 or w < h:  # require landscape >= 500px short side
        return None
    meta = ii.get("extmetadata") or {}
    lic = clean_html((meta.get("LicenseShortName") or {}).get("value", ""))
    if not any(k in lic.lower() for k in ALLOWED_LIC):
        return None
    desc = clean_html((meta.get("ImageDescription") or {}).get("value", ""))
    hay = f"{title} {desc}".casefold()
    if any(b in hay for b in BRAND_BLACKLIST):
        return None
    dl_url = ii.get("thumburl") or ii.get("url")
    if not dl_url or urllib.parse.urlparse(dl_url).hostname not in ("upload.wikimedia.org", "thumb.wikimedia.org"):
        return None
    time.sleep(0.6)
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
    if sha in seen_shas:
        dest.unlink(missing_ok=True)
        return None
    seen_shas.add(sha)
    return {"title": title, "license": lic, "page_url": ii.get("descriptionurl", ""), "sha256": sha, "file": dest.name, "size": f"{im.size[0]}x{im.size[1]}"}

CAND_DIR.mkdir(parents=True, exist_ok=True)
seen_shas = set()
QUERIES = [
    "modern hotel bedroom interior",
    "boutique hotel room bed",
    "resort villa bedroom interior",
    "hotel suite bedroom king bed",
]
cands = []
for q_str in QUERIES:
    for t in commons_search(q_str, limit=10):
        if len(cands) >= 12:
            break
        dest = CAND_DIR / f"cand_{len(cands)+1:02d}.jpg"
        info = fetch_room(t, dest, seen_shas)
        if info:
            cands.append(info)
            print(f"Downloaded {info['file']}: {info['title']} ({info['license']})")
    if len(cands) >= 12:
        break

CAND_JSON.write_text(json.dumps(cands, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Total room candidates downloaded for visual review: {len(cands)}")
