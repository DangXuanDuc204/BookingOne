#!/usr/bin/env python3
import json, re, time, urllib.parse, urllib.request
from io import BytesIO
from pathlib import Path
from PIL import Image

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\wikimedia_pool")
META_FILE = OUT_DIR / "licenses.json"
catalog = json.loads(META_FILE.read_text(encoding="utf-8"))
ALLOWED = ("cc0", "public domain", "cc by", "cc-by")
REJECT_WORDS = ("postcard", "nby", "1920", "1930", "1940", "1950", "letter", "pasadena", "map", "diagram", "logo", "grave", "cemetery")

def clean_html(s):
    return re.sub(r"<[^>]+>", "", s or "").strip()

EXTRA_QUERIES = {
    "mountain_homestay": ["mountain cabin lodge forest", "wooden chalet mountain view", "eco lodge vietnam", "dalat pine forest house"],
    "villa_bungalow": ["tropical garden villa pool", "resort bungalow garden", "vietnam boutique hotel courtyard"],
    "room_interior": ["hotel bedroom interior modern", "resort bedroom ocean view", "luxury hotel suite bed"],
}

seen = {it["title"] for items in catalog.values() for it in items}

for cat, qlist in EXTRA_QUERIES.items():
    cat_dir = OUT_DIR / cat
    cat_dir.mkdir(exist_ok=True)
    items = catalog.get(cat, [])
    for q in qlist:
        url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
            "action": "query", "generator": "search", "gsrsearch": f"filetype:bitmap {q}",
            "gsrnamespace": 6, "gsrlimit": 12, "prop": "imageinfo",
            "iiprop": "url|extmetadata|size|mime", "iiurlwidth": 1200, "format": "json"
        })
        try:
            req = urllib.request.Request(url, headers={"User-Agent": "BookingOneAcademicProject/1.0"})
            with urllib.request.urlopen(req, timeout=20) as r:
                pages = json.loads(r.read().decode()).get("query", {}).get("pages", {})
        except Exception as e:
            print("WARN query", q, e)
            continue
        for _, p in pages.items():
            title = p.get("title", "")
            if title in seen or any(w in title.lower() for w in REJECT_WORDS):
                continue
            ii = p.get("imageinfo", [{}])[0]
            if ii.get("mime") not in ("image/jpeg", "image/png", "image/webp"):
                continue
            w, h = ii.get("width", 0), ii.get("height", 0)
            if w < 700 or h < 450 or w < h:
                continue
            meta = ii.get("extmetadata", {})
            lic = clean_html(meta.get("LicenseShortName", {}).get("value", ""))
            if not any(k in lic.lower() for k in ALLOWED):
                continue
            dl_url = ii.get("thumburl") or ii.get("url")
            if not dl_url:
                continue
            time.sleep(0.55)
            try:
                req = urllib.request.Request(dl_url, headers={"User-Agent": "BookingOneAcademicProject/1.0"})
                with urllib.request.urlopen(req, timeout=20) as resp:
                    raw = resp.read()
                im = Image.open(BytesIO(raw)).convert("RGB")
                if im.width > 1200:
                    im = im.resize((1200, int(im.height * 1200 / im.width)), Image.Resampling.LANCZOS)
                fname = f"{cat}_{len(items)+1:02d}.jpg"
                im.save(cat_dir / fname, "JPEG", quality=84, optimize=True)
            except Exception as e:
                print("WARN dl", title[:40], e)
                continue
            seen.add(title)
            items.append({
                "local_path": f"{cat}/{fname}", "title": title,
                "author": (clean_html(meta.get("Artist", {}).get("value", "")) or "Wikimedia Commons")[:120],
                "license": lic, "source_url": ii.get("descriptionurl", ""),
                "width": im.width, "height": im.height, "verified_date": "2026-11-19"
            })
            if len(items) >= 12:
                break
        if len(items) >= 12:
            break
    catalog[cat] = items
    print(f"Category {cat:20s}: {len(items)} images")

META_FILE.write_text(json.dumps(catalog, ensure_ascii=False, indent=2), encoding="utf-8")
