#!/usr/bin/env python3
"""
Report 78.7 Phase 1:
1. Search Wikimedia Commons (CC0 / Public Domain / CC BY / CC BY-SA) for:
   - 15 distinct Vietnamese regional destination/lodging photos for the 15 hidden Demo hotels
     (#34, #35, #36, #37, #38, #39, #41, #42, #43, #44, #45, #47, #48, #49, #50)
     strictly excluding branded hotels, logos, foreign scenes, or snow.
   - Distinct unbranded hotel room / suite / villa / bungalow interior photos (CC0 / CC BY / CC BY-SA)
     to replace near-duplicate room images (dHash <= 6).
2. Download verified unique images into staging folder `data_import_batch78/r78_7_candidates/`
   and generate contact_sheet_r78_7_candidates.html for visual inspection BEFORE any SQL update.
"""
import hashlib
import html
import json
import re
import time
import urllib.parse
import urllib.request
from io import BytesIO
from pathlib import Path
from PIL import Image, ImageOps

CAND_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_7_candidates")
OUT_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_7_candidates.json")
SHEET_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_7_candidates.html")

UA = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"
ALLOWED_LIC = ("cc0", "public domain", "cc by", "cc-by", "pd-self")
BRAND_BLACKLIST = (
    "hilton", "marriott", "sheraton", "novotel", "sofitel", "intercontinental", "hyatt",
    "radisson", "westin", "pullman", "mercure", "ibis", "accor", "wyndham", "melia",
    "amantaka", "drake", "moana", "centennial", "napoleon", "hewitt", "mustel", "paradisus",
    "kaibab", "grindelwald", "ingonish", "usda", "portrait", "selfie", "map", "logo", "flag",
)

TARGETS_15 = [
    (34, "[Demo] Bản Cát Cát Timber Homestay", "Cat Cat village Sapa Vietnam wooden house"),
    (35, "[Demo] Bãi Cháy Bayview Hotel", "Bai Chay Ha Long Bay Vietnam"),
    (36, "[Demo] Tuần Châu Marina Resort", "Tuan Chau Ha Long Vietnam"),
    (37, "[Demo] Eo Gió Coastal Retreat", "Eo Gio Quy Nhon Vietnam"),
    (38, "[Demo] Quy Nhơn City Central", "Quy Nhon city Binh Dinh Vietnam"),
    (39, "[Demo] Tràng An Bamboo Ecolodge", "Trang An Ninh Binh Vietnam river"),
    (41, "[Demo] Mũi Né Golden Sand Resort", "Mui Ne beach Phan Thiet Vietnam"),
    (42, "[Demo] Hàm Tiến Palm Boutique", "Ham Tien Mui Ne palm Vietnam"),
    (43, "[Demo] Ninh Kiều Wharf Hotel", "Ninh Kieu Can Tho Vietnam"),
    (44, "[Demo] Lạch Tray Harbor Hotel", "Hai Phong Vietnam city harbor"),
    (45, "[Demo] Côn Sơn Bay Heritage Resort", "Con Dao Con Son bay Vietnam"),
    (47, "[Demo] Đồi Chè Mộc Châu Homestay", "Moc Chau tea hills Vietnam"),
    (48, "[Demo] Vịnh Lan Hạ Seascape Hotel", "Lan Ha Bay Cat Ba Vietnam"),
    (49, "[Demo] Đảo Ngọc Lý Sơn Stay", "Ly Son island Quang Ngai Vietnam"),
    (50, "[Demo] Ghềnh Đá Đĩa Ocean Resort", "Ganh Da Dia Phu Yen Vietnam"),
]

ROOM_QUERIES = [
    ("standard", "hotel room bed interior clean"),
    ("deluxe", "luxury hotel bedroom interior wooden"),
    ("suite", "modern hotel suite living room bedroom"),
    ("villa", "tropical resort bungalow bedroom interior"),
    ("family", "twin beds hotel room interior"),
    ("chalet", "wooden cabin bedroom interior"),
]

def clean_html(s: str) -> str:
    return re.sub(r"<[^>]+>", "", s or "").strip()

def dhash64_img(im: Image.Image) -> str:
    g = im.convert("L").resize((9, 8), Image.Resampling.LANCZOS)
    px = list(g.getdata())
    bits = []
    for row in range(8):
        off = row * 9
        for col in range(8):
            bits.append("1" if px[off + col] > px[off + col + 1] else "0")
    return f"{int(''.join(bits), 2):016x}"

def commons_search(query: str, limit: int = 10):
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

def fetch_and_save(title: str, dest: Path, seen_shas: set):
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
    if min(w, h) < 400 or w < h * 0.8:  # prefer landscape/balanced photos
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
    return {
        "title": title, "license": lic, "page_url": ii.get("descriptionurl", ""),
        "sha256": sha, "dhash": dhash64_img(im), "size": f"{im.size[0]}x{im.size[1]}",
        "file": str(dest), "rel_cand": dest.name,
    }

CAND_DIR.mkdir(parents=True, exist_ok=True)
seen_shas = set()
hotel_cands = {}
for hid, hname, q in TARGETS_15:
    titles = commons_search(q, limit=8)
    picked = None
    for t in titles:
        dest = CAND_DIR / f"hotel_{hid:02d}.jpg"
        info = fetch_and_save(t, dest, seen_shas)
        if info:
            picked = info
            break
    hotel_cands[str(hid)] = {"hotel_id": hid, "hotel_name": hname, "query": q, "image": picked}
    print(f"Hotel #{hid} ({hname}): {'FOUND ' + picked['title'] if picked else 'NONE'}")

room_cands = {}
for cat, q in ROOM_QUERIES:
    titles = commons_search(q, limit=18)
    items = []
    for idx, t in enumerate(titles, start=1):
        if len(items) >= 8:
            break
        dest = CAND_DIR / f"room_{cat}_{len(items)+1:02d}.jpg"
        info = fetch_and_save(t, dest, seen_shas)
        if info:
            items.append(info)
    room_cands[cat] = items
    print(f"Room category '{cat}': {len(items)} distinct CC images downloaded")

OUT_JSON.write_text(json.dumps({"hotels_15": hotel_cands, "rooms": room_cands}, ensure_ascii=False, indent=2), encoding="utf-8")

cards = []
for hid_s, hv in hotel_cands.items():
    im = hv["image"]
    if im:
        cards.append(f"<div style='border:1px solid #cbd5e1;padding:8px;border-radius:8px;background:#fff'><img src='r78_7_candidates/{html.escape(im['rel_cand'])}' style='width:100%;height:140px;object-fit:cover;border-radius:6px'><strong>#{hv['hotel_id']} {html.escape(hv['hotel_name'])}</strong><div style='font-size:11px;color:#475569'>{html.escape(im['title'])} | {html.escape(im['license'])}</div></div>")
for cat, items in room_cands.items():
    for im in items:
        cards.append(f"<div style='border:1px solid #bae6fd;padding:8px;border-radius:8px;background:#fff'><img src='r78_7_candidates/{html.escape(im['rel_cand'])}' style='width:100%;height:120px;object-fit:cover;border-radius:6px'><strong>Room [{cat}]</strong><div style='font-size:11px;color:#475569'>{html.escape(im['title'])} | {html.escape(im['license'])}</div></div>")
SHEET_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.7 Candidates</title></head><body style='font-family:sans-serif;padding:20px;background:#f8fafc'><h1>Report 78.7 — Wikimedia Commons CC Candidates</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px'>" + "".join(cards) + "</div></body></html>", encoding="utf-8")
print("Done collecting R78.7 Wikimedia Commons candidates!")
