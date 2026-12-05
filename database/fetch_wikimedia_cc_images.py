#!/usr/bin/env python3
"""
Fetch verified CC0 / CC-BY / CC-BY-SA / Public Domain hospitality & room images
from Wikimedia Commons API for BookingOne Report 75.
Records exact title, author, license, source_url for every downloaded file.
"""

import json
import re
import urllib.parse
import urllib.request
from io import BytesIO
from pathlib import Path
from PIL import Image

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\database\wikimedia_pool")
OUT_DIR.mkdir(parents=True, exist_ok=True)
META_FILE = OUT_DIR / "licenses.json"

ALLOWED_LICENSES = ("cc0", "public domain", "cc by", "cc-by")

QUERIES = {
    "beach_resort": [
        "beach resort infinity pool vietnam",
        "tropical resort swimming pool palm trees",
        "coastal resort architecture bungalow",
    ],
    "mountain_lodge": [
        "sapa homestay mountain view vietnam",
        "da lat pine villa architecture",
        "wooden eco lodge mountain terrace",
    ],
    "heritage_boutique": [
        "hoi an lantern boutique courtyard",
        "indochine hotel architecture vietnam",
        "hue traditional garden house",
    ],
    "city_hotel": [
        "modern hotel building facade lobby",
        "boutique hotel exterior evening",
        "highrise hotel architecture",
    ],
    "villa_garden": [
        "luxury garden villa private pool",
        "tropical courtyard villa terrace",
    ],
    "room_standard": [
        "modern hotel bedroom queen bed",
        "clean standard hotel room interior",
    ],
    "room_deluxe": [
        "luxury hotel room balcony view",
        "boutique hotel bedroom wooden decor",
    ],
    "room_suite_family": [
        "hotel suite living room king bed",
        "twin beds family hotel room",
    ],
    "amenity_pool_dining": [
        "hotel restaurant breakfast buffet",
        "hotel spa massage room",
    ],
}


def clean_html(s: str) -> str:
    return re.sub(r"<[^>]+>", "", s or "").strip()


def search_commons(query: str, limit: int = 12):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query",
        "generator": "search",
        "gsrsearch": f"filetype:bitmap {query}",
        "gsrnamespace": 6,
        "gsrlimit": limit,
        "prop": "imageinfo",
        "iiprop": "url|extmetadata|size|mime",
        "iiurlwidth": 1200,
        "format": "json",
    })
    req = urllib.request.Request(url, headers={"User-Agent": "BookingOneAcademicProject/1.0 (student@tdmu.edu.vn)"})
    with urllib.request.urlopen(req, timeout=20) as r:
        return json.loads(r.read().decode()).get("query", {}).get("pages", {})


def main():
    catalog = {}
    seen_titles = set()
    total_saved = 0

    for cat, qlist in QUERIES.items():
        cat_dir = OUT_DIR / cat
        cat_dir.mkdir(exist_ok=True)
        cat_items = []
        for q in qlist:
            try:
                pages = search_commons(q, limit=12)
            except Exception as e:
                print(f"WARN query '{q}': {e}")
                continue
            for _, p in pages.items():
                title = p.get("title", "")
                if title in seen_titles:
                    continue
                ii = p.get("imageinfo", [{}])[0]
                mime = ii.get("mime", "")
                w, h = ii.get("width", 0), ii.get("height", 0)
                if mime not in ("image/jpeg", "image/png", "image/webp") or w < 700 or h < 450 or w < h:
                    continue
                meta = ii.get("extmetadata", {})
                lic = clean_html(meta.get("LicenseShortName", {}).get("value", ""))
                if not any(k in lic.lower() for k in ALLOWED_LICENSES):
                    continue
                author = clean_html(meta.get("Artist", {}).get("value", "")) or "Wikimedia Commons Contributor"
                dl_url = ii.get("thumburl") or ii.get("url")
                desc_url = ii.get("descriptionurl", "")
                if not dl_url:
                    continue
                fname = f"{cat}_{len(cat_items) + 1:02d}.jpg"
                fpath = cat_dir / fname
                try:
                    req = urllib.request.Request(dl_url, headers={"User-Agent": "BookingOneAcademicProject/1.0"})
                    with urllib.request.urlopen(req, timeout=20) as img_resp:
                        raw = img_resp.read()
                    im = Image.open(BytesIO(raw)).convert("RGB")
                    if im.width > 1200:
                        nh = int(im.height * (1200 / im.width))
                        im = im.resize((1200, nh), Image.Resampling.LANCZOS)
                    im.save(fpath, "JPEG", quality=84, optimize=True)
                except Exception as e:
                    print(f"WARN download {title}: {e}")
                    continue

                seen_titles.add(title)
                rec = {
                    "local_path": f"{cat}/{fname}",
                    "title": title,
                    "author": author[:120],
                    "license": lic,
                    "source_url": desc_url,
                    "width": im.width,
                    "height": im.height,
                    "verified_date": "2026-11-19",
                }
                cat_items.append(rec)
                total_saved += 1
                if len(cat_items) >= 10:
                    break
            if len(cat_items) >= 10:
                break
        catalog[cat] = cat_items
        print(f"Category {cat:20s}: {len(cat_items)} verified CC images")

    META_FILE.write_text(json.dumps(catalog, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"TOTAL VERIFIED WIKIMEDIA CC IMAGES SAVED: {total_saved}")


if __name__ == "__main__":
    main()
