import json
import time
import urllib.parse
import urllib.request
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
HEADERS = {"User-Agent": "BookingOne-BC181-VerifiedDataResearch/1.0 (academic-thesis-project)"}

HOTELS = [
    (362, "Renaissance Riverside Hotel Saigon"),
    (371, "JW Marriott Hotel Saigon"),
    (435, "Hilton Garden Inn Hanoi"),
    (460, "Hyatt Regency West Hanoi"),
    (493, "Four Points by Sheraton Danang"),
    (494, "Hilton Garden Inn Da Nang"),
    (505, "Hyatt Regency Danang"),
    (507, "Danang Marriott Resort"),
    (517, "Green Plaza Hotel Da Nang"),
    (421, "The Wind Boutique Hotel Vung Tau"),
    (468, "Osaka Village Dalat"),
]


def commons_search(q: str):
    url = "https://commons.wikimedia.org/w/api.php?" + urllib.parse.urlencode({
        "action": "query",
        "generator": "search",
        "gsrnamespace": 6,
        "gsrsearch": q,
        "gsrlimit": 3,
        "prop": "imageinfo",
        "iiprop": "url|extmetadata|mime|size",
        "format": "json",
    })
    req = urllib.request.Request(url, headers=HEADERS)
    with urllib.request.urlopen(req, timeout=15) as resp:
        data = json.loads(resp.read().decode("utf-8"))
    pages = (data.get("query") or {}).get("pages") or {}
    out = []
    for p in pages.values():
        ii = (p.get("imageinfo") or [{}])[0]
        meta = ii.get("extmetadata") or {}
        out.append({
            "title": p.get("title"),
            "url": ii.get("url"),
            "descriptionurl": ii.get("descriptionurl"),
            "mime": ii.get("mime"),
            "width": ii.get("width"),
            "height": ii.get("height"),
            "license": (meta.get("LicenseShortName") or {}).get("value"),
            "artist": (meta.get("Artist") or {}).get("value"),
        })
    return out


def main():
    res = {}
    for hid, name in HOTELS:
        try:
            hits = commons_search(f'"{name}"')
        except Exception as e:
            hits = [{"error": str(e)}]
        res[str(hid)] = {"hotel_name": name, "hits": hits}
        print(f"#{hid} {name}: {len(hits)} hits")
        for h in hits:
            if "error" not in h:
                print(f"   -> {h['title']} | {h['mime']} {h['width']}x{h['height']} | {h['license']} | {h['url']}")
        time.sleep(0.5)
    (OUT_DIR / "wikimedia_photos_check.json").write_text(
        json.dumps(res, ensure_ascii=False, indent=2), encoding="utf-8"
    )


if __name__ == "__main__":
    main()
