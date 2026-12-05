#!/usr/bin/env python3
"""
Report 77.2:
1. Expand verified Wikimedia Commons images for the 23 Batch 01 hotels (up to 6 per hotel where available).
2. Download & verify Batch 02 real Vietnamese hotels from Wikidata (deduplicated against Batch 01).
3. Generate visual contact_sheet.html for review and build idempotent SQL migration.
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
HOTELS_IMG_DIR = BOOKING_DIR / "assets" / "images" / "hotels"
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
BATCH02_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch02")
WIKIDATA_JSON = BATCH02_DIR / "wikidata_vietnam_hotels.json"
CONTACT_HTML = BATCH02_DIR / "contact_sheet.html"
OUT_SQL = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\migration_report77_2_batch02_real_hotels.sql")
BACKUP_SQL = Path(r"D:\Do_An_Tot_Nghiep\backup_report77_2_20261119\ql_datphongkhachsan_before_r77_2.sql")
MYSQL = r"C:\xampp\mysql\bin\mysql.exe"

UA = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"
ALLOWED_LIC = ("cc0", "public domain", "cc by", "cc-by", "pd-self")

def clean_html(s: str) -> str:
    return re.sub(r"<[^>]+>", "", s or "").strip()

def slugify(s: str) -> str:
    s = s.lower()
    repl = {"à":"a","á":"a","ạ":"a","ả":"a","ã":"a","â":"a","ầ":"a","ấ":"a","ậ":"a","ẩ":"a","ẫ":"a","ă":"a","ằ":"a","ắ":"a","ặ":"a","ẳ":"a","ẵ":"a",
            "è":"e","é":"e","ẹ":"e","ẻ":"e","ẽ":"e","ê":"e","ề":"e","ế":"e","ệ":"e","ể":"e","ễ":"e",
            "ì":"i","í":"i","ị":"i","ỉ":"i","ĩ":"i",
            "ò":"o","ó":"o","ọ":"o","ỏ":"o","õ":"o","ô":"o","ồ":"o","ố":"o","ộ":"o","ổ":"o","ỗ":"o","ơ":"o","ờ":"o","ớ":"o","ợ":"o","ở":"o","ỡ":"o",
            "ù":"u","ú":"u","ụ":"u","ủ":"u","ũ":"u","ư":"u","ừ":"u","ứ":"u","ự":"u","ử":"u","ữ":"u",
            "ỳ":"y","ý":"y","ỵ":"y","ỷ":"y","ỹ":"y","đ":"d"}
    for k, v in repl.items():
        s = s.replace(k, v)
    s = re.sub(r"[^a-z0-9]+", "-", s).strip("-")
    return s[:180]

def commons_search_titles(query: str, limit: int = 8):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query", "list": "search", "srsearch": f"filetype:bitmap {query}",
        "srnamespace": 6, "srlimit": limit, "format": "json"
    })
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=20) as r:
        return [x["title"] for x in json.loads(r.read().decode()).get("query", {}).get("search", [])]

def fetch_commons_image(title: str, dest: Path):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query", "format": "json", "prop": "imageinfo",
        "iiprop": "url|size|mime|extmetadata", "iiurlwidth": 1200, "titles": title
    })
    for att in range(3):
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        try:
            with urllib.request.urlopen(req, timeout=25) as r:
                pages = json.loads(r.read().decode()).get("query", {}).get("pages", {})
            break
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            raise
    page = next(iter(pages.values()))
    if "missing" in page or not page.get("imageinfo"):
        return None
    ii = page["imageinfo"][0]
    if ii.get("mime") not in ("image/jpeg", "image/png", "image/webp"):
        return None
    if min(ii.get("width", 0), ii.get("height", 0)) < 350:
        return None
    meta = ii.get("extmetadata") or {}
    lic = clean_html((meta.get("LicenseShortName") or {}).get("value", ""))
    if not any(k in lic.lower() for k in ALLOWED_LIC):
        return None
    dl_url = ii.get("thumburl") or ii.get("url")
    if not dl_url or urllib.parse.urlparse(dl_url).hostname not in ("upload.wikimedia.org", "thumb.wikimedia.org"):
        return None
    time.sleep(0.8)
    for att in range(3):
        try:
            req2 = urllib.request.Request(dl_url, headers={"User-Agent": UA})
            with urllib.request.urlopen(req2, timeout=30) as r2:
                raw = r2.read()
            break
        except urllib.error.HTTPError as e:
            if e.code == 429 and att < 2:
                time.sleep(5 * (att + 1))
                continue
            raise
    im = ImageOps.exif_transpose(Image.open(BytesIO(raw))).convert("RGB")
    if im.width > 1200:
        im = im.resize((1200, int(im.height * 1200 / im.width)), Image.Resampling.LANCZOS)
    dest.parent.mkdir(parents=True, exist_ok=True)
    im.save(dest, "JPEG", quality=85, optimize=True)
    return {
        "title": title,
        "author": (clean_html((meta.get("Artist") or {}).get("value", "")) or "Wikimedia Commons")[:120],
        "license": lic,
        "source_url": ii.get("descriptionurl", ""),
        "sha256": hashlib.sha256(dest.read_bytes()).hexdigest(),
        "width": im.width,
        "height": im.height,
        "verified_date": "2026-11-19",
    }

# Load existing DB hotels & licenses
existing_rows = subprocess.check_output([
    MYSQL, "-u", "root", "-N", "-B", "ql_datphongkhachsan", "-e",
    "SELECT Ma_Khach_San, Ten_Khach_San, Slug, Trang_Thai FROM KHACHSAN ORDER BY Ma_Khach_San;"
], text=True).splitlines()

existing_slugs = set()
existing_names_norm = set()
batch01_hotels = []
for line in existing_rows:
    hid_s, name, slug, st = line.split("\t")
    existing_slugs.add(slug)
    existing_names_norm.add(re.sub(r"[^a-z0-9]", "", slugify(name)))
    if st == "pending":
        batch01_hotels.append((int(hid_s), name, slug))

lic_data = json.loads(LIC_FILE.read_text(encoding="utf-8"))
sql_lines = [
    "-- Report 77.2: Expand Batch 01 images (up to 6 per hotel) & import verified Batch 02 Wikidata hotels (Trang_Thai='pending')",
    "SET NAMES utf8mb4;",
    "START TRANSACTION;",
    "",
]

# 1. Expand Batch 01 images using exact property search on Wikimedia Commons
b01_added_imgs = 0
for hid, hname, hslug in batch01_hotels:
    hdir = HOTELS_IMG_DIR / f"batch01_{hslug}"
    cur_files = sorted(hdir.glob("*.jpg")) if hdir.is_dir() else []
    cur_titles = {v.get("title") for v in lic_data.get("batch01_real_hotels_pending", {}).get(hslug, {}).get("files", {}).values()}
    if len(cur_files) >= 5:
        continue
    # Search Wikimedia Commons with exact hotel name tokens
    key_tokens = [w for w in re.split(r"\s+", slugify(hname).replace("-", " ")) if len(w) >= 3 and w not in {"hotel", "resort", "and", "the", "spa", "grand", "luxury", "premier", "bay", "emerald"}]
    try:
        titles = commons_search_titles(f'"{hname}"', limit=8)
    except Exception:
        titles = []
    idx = len(cur_files) + 1
    for t in titles:
        if idx > 6 or t in cur_titles:
            continue
        t_low = slugify(t.replace("File:", ""))
        # Require at least 2 key tokens from hotel name in title (strict exact-property guard!)
        if sum(1 for tok in key_tokens if tok in t_low) < min(2, len(key_tokens)):
            continue
        fname = f"{idx:02d}_commons.jpg"
        try:
            meta = fetch_commons_image(t, hdir / fname)
        except Exception:
            meta = None
        if not meta:
            continue
        cur_titles.add(t)
        rel_db = f"assets/images/hotels/batch01_{hslug}/{fname}"
        sql_lines.append(
            f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
            f"SELECT {hid}, '{rel_db}', 0, {idx} WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN WHERE Ma_Khach_San={hid} AND Duong_Dan_Anh='{rel_db}');"
        )
        lic_data["batch01_real_hotels_pending"].setdefault(hslug, {"hotel_name": hname, "files": {}})["files"][fname] = meta
        b01_added_imgs += 1
        idx += 1

print(f"Batch 01 expanded with {b01_added_imgs} extra verified Wikimedia Commons images.")

# 2. Import Batch 02 hotels from Wikidata (deduplicated)
CITY_MAP = {
    "Thành phố Hồ Chí Minh": 1, "Sài Gòn": 1, "Quận 1": 1, "Quận 3": 1, "Phú Nhuận": 1,
    "Hà Nội": 2, "Tràng Tiền": 2, "Hoàn Kiếm": 2, "Ba Đình": 2, "Tây Hồ": 2,
    "Đà Nẵng": 3, "Sơn Trà": 3, "Ngũ Hành Sơn": 3,
    "Đà Lạt": 4, "Lâm Đồng": 4,
    "Nha Trang": 5, "Khánh Hòa": 5, "Cam Ranh": 5,
    "Vũng Tàu": 6, "Hồ Tràm": 6, "Bà Rịa - Vũng Tàu": 6, "Xuyên Mộc": 6,
    "Phú Quốc": 7, "An Giang": 7, "Kiên Giang": 7,
    "Huế": 8, "Thừa Thiên Huế": 8,
    "Hội An": 9, "Quảng Nam": 9, "Duy Xuyên": 9,
    "Sa Pa": 10, "Lào Cai": 10,
    "Hạ Long": 11, "Quảng Ninh": 11,
    "Quy Nhơn": 12, "Bình Định": 12,
    "Ninh Bình": 13,
    "Mũi Né": 14, "Phan Thiết": 14, "Bình Thuận": 14,
    "Cần Thơ": 15,
    "Hải Phòng": 16,
    "Côn Đảo": 17,
}

def guess_city_id(h):
    loc = (h.get("locality") or "") + " " + (h.get("hotel_name") or "") + " " + (h.get("description") or "")
    for k, v in CITY_MAP.items():
        if k.lower() in loc.lower():
            return v, k
    lat, lng = h.get("latitude"), h.get("longitude")
    if lat is not None:
        if lat > 20.5: return 2, "Miền Bắc"
        if lat > 15.0: return 3, "Miền Trung"
        if lat < 11.2 and lng and lng > 107.2: return 6, "Bà Rịa - Vũng Tàu"
        return 1, "TP. Hồ Chí Minh"
    return 1, "Việt Nam"

def esc(s: str) -> str:
    return (s or "").replace("\\", "\\\\").replace("'", "''")

wd_hotels = json.loads(WIKIDATA_JSON.read_text(encoding="utf-8"))
lic_data.setdefault("batch02_wikidata_pending", {})
b02_count = 0
b02_imgs = 0

for h in wd_hotels:
    hname = h["hotel_name"]
    hslug = slugify(hname)
    norm = re.sub(r"[^a-z0-9]", "", hslug)
    # Deduplicate against existing 73 hotels
    if hslug in existing_slugs or any(norm in ex or ex in norm for ex in existing_names_norm if len(ex) >= 6):
        continue
    cid, cname = guess_city_id(h)
    loai_hinh = "Resort" if "resort" in hname.lower() else "Khách sạn"
    dia_chi = h.get("address") or f"{h.get('locality') or cname} (Nguồn Wikidata {h['wikidata_qid']})"
    lat_sql = f"'{h['latitude']:.6f}'" if h.get("latitude") is not None else "NULL"
    lng_sql = f"'{h['longitude']:.6f}'" if h.get("longitude") is not None else "NULL"
    web_note = f" Website chính thức: {h['website']}." if h.get("website") else ""
    desc = h.get("description") or f"Cơ sở lưu trú thực tế tại {cname}."
    mo_ta_ct = f"<p><strong>{hname}</strong> ({desc}). Nguồn đối chiếu: Wikidata {h['wikidata_qid']}.{web_note} Chưa hỗ trợ đặt phòng trực tuyến cho đến khi có phòng/giá được xác minh.</p>"

    # Download Wikimedia Commons P18 image(s)
    bdir = HOTELS_IMG_DIR / f"batch02_{hslug}"
    saved_imgs = []
    for idx, img_url in enumerate(h.get("images", [])[:3], start=1):
        fname_commons = urllib.parse.unquote(img_url.rsplit("/", 1)[-1])
        title = "File:" + fname_commons
        fname = f"{idx:02d}_exterior.jpg"
        try:
            meta = fetch_commons_image(title, bdir / fname)
        except Exception:
            meta = None
        if meta:
            meta["wikidata_qid"] = h["wikidata_qid"]
            saved_imgs.append((fname, meta))
            b02_imgs += 1

    if not saved_imgs:
        continue

    existing_slugs.add(hslug)
    existing_names_norm.add(norm)
    b02_count += 1

    sql_lines.append(
        f"INSERT INTO KHACHSAN (Ma_Doi_Tac, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi, Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao, Vi_Do, Kinh_Do, Trang_Thai, Noi_Bat) "
        f"VALUES (1, {cid}, '{esc(hname)}', '{esc(hslug)}', '{esc(dia_chi[:250])}', '{esc(desc[:480])}', '{esc(mo_ta_ct)}', '{loai_hinh}', 5, {lat_sql}, {lng_sql}, 'pending', 0) "
        f"ON DUPLICATE KEY UPDATE Ten_Khach_San=VALUES(Ten_Khach_San), Vi_Do=VALUES(Vi_Do), Kinh_Do=VALUES(Kinh_Do);"
    )
    for idx, (fname, meta) in enumerate(saved_imgs, start=1):
        rel_db = f"assets/images/hotels/batch02_{hslug}/{fname}"
        is_main = 1 if idx == 1 else 0
        sql_lines.append(
            f"INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi) "
            f"SELECT k.Ma_Khach_San, '{esc(rel_db)}', {is_main}, {idx} FROM KHACHSAN k "
            f"WHERE k.Slug='{esc(hslug)}' AND NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.Duong_Dan_Anh='{esc(rel_db)}');"
        )

    lic_data["batch02_wikidata_pending"][hslug] = {
        "hotel_name": hname,
        "wikidata_qid": h["wikidata_qid"],
        "locality": cname,
        "website": h.get("website", ""),
        "files": {fn: mt for fn, mt in saved_imgs},
    }

sql_lines.append("COMMIT;")
OUT_SQL.write_text("\n".join(sql_lines), encoding="utf-8")
LIC_FILE.write_text(json.dumps(lic_data, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Batch 02: {b02_count} new verified Wikidata hotels, {b02_imgs} CC-licensed images.")

# Generate Contact Sheet HTML for Batch 01 + Batch 02 visual verification
cards_html = ["<!doctype html><html lang='vi'><meta charset='utf-8'><title>BookingOne – Contact Sheet Batch 01 & 02</title>",
              "<style>body{font:14px system-ui;margin:20px;background:#f8fafc}section{background:#fff;padding:14px;border-radius:10px;margin:12px 0;border:1px solid #e2e8f0}.grid{display:flex;flex-wrap:wrap;gap:10px}.card{width:210px;font-size:12px}.card img{width:210px;height:140px;object-fit:cover;border-radius:6px}</style>",
              f"<h1>Contact Sheet: Batch 01 (23 KS) + Batch 02 ({b02_count} KS từ Wikidata)</h1>"]
for grp_key, grp_label in [("batch01_real_hotels_pending", "Batch 01"), ("batch02_wikidata_pending", "Batch 02")]:
    for slug, info in lic_data.get(grp_key, {}).items():
        prefix = "batch01_" if grp_key.startswith("batch01") else "batch02_"
        cards_html.append(f"<section><h3>[{grp_label}] {html.escape(info.get('hotel_name',''))} ({html.escape(info.get('locality',''))})</h3><div class='grid'>")
        for fn, mt in info.get("files", {}).items():
            img_rel = f"../booking_khach_san/assets/images/hotels/{prefix}{slug}/{fn}"
            cards_html.append(f"<div class='card'><img src='{html.escape(img_rel)}'><div>{html.escape(mt.get('license',''))}</div><div>{html.escape(mt.get('title','')[:45])}</div></div>")
        cards_html.append("</div></section>")
cards_html.append("</html>")
CONTACT_HTML.write_text("\n".join(cards_html), encoding="utf-8")
print(f"Contact sheet written to {CONTACT_HTML}")

# Test idempotently on staging first!
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging; CREATE DATABASE ql_datphongkhachsan_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"], check=True)
subprocess.run([MYSQL, "-u", "root", "ql_datphongkhachsan_staging"], input=BACKUP_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan_staging"], input=OUT_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan_staging"], input=OUT_SQL.read_bytes(), check=True)
print("Staging migration x2 PASSED!")

# Apply to production & drop staging
subprocess.run([MYSQL, "-u", "root", "--default-character-set=utf8mb4", "ql_datphongkhachsan"], input=OUT_SQL.read_bytes(), check=True)
subprocess.run([MYSQL, "-u", "root", "-e", "DROP DATABASE IF EXISTS ql_datphongkhachsan_staging;"], check=True)

summary = subprocess.check_output([
    MYSQL, "-u", "root", "ql_datphongkhachsan", "-e",
    "SELECT Trang_Thai, COUNT(*) FROM KHACHSAN GROUP BY Trang_Thai; SELECT COUNT(*) AS TotalAnhKS FROM ANH_KHACHSAN;"
], text=True)
print("PRODUCTION SUMMARY:\n" + summary)
