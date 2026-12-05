#!/usr/bin/env python3
"""
Report 78 Phase 1:
1. Probe accessible Vietnamese sources (BestPrice, Chudu24, iVIVU) for Da Nang hotel detail pages & JSON-LD metadata.
2. Search Wikimedia Commons (CC0 / CC BY / CC BY-SA / PD) for the 14 Da Nang candidate hotels.
"""
import csv
import json
import re
import time
import urllib.parse
from pathlib import Path
import requests
from bs4 import BeautifulSoup

CAND_CSV = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\bookingone_source_batch_78\hotel_candidates.csv")
OUT_JSON = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\batch78_discovery.json")

UA_RESEARCH = "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)"
ALLOWED_LIC = ("cc0", "public domain", "cc by", "cc-by", "pd-self")

s = requests.Session()
s.headers.update({"User-Agent": UA_RESEARCH})

def clean_html(t: str) -> str:
    return re.sub(r"<[^>]+>", "", t or "").strip()

def search_commons_for_hotel(name: str):
    # Clean Vietnamese prefix for better Wikimedia search
    q = re.sub(r"^Khách sạn\s+", "", name, flags=re.I).strip()
    queries = [q]
    if "Đà Nẵng" not in q and "Da Nang" not in q and "Danang" not in q:
        queries.append(f"{q} Da Nang")
    found = []
    seen = set()
    for query in queries:
        try:
            r = s.get("https://commons.wikimedia.org/w/api.php", params={
                "action": "query", "list": "search", "srsearch": f"filetype:bitmap {query}",
                "srnamespace": 6, "srlimit": 6, "format": "json"
            }, timeout=15)
            if r.status_code != 200:
                continue
            titles = [x["title"] for x in r.json().get("query", {}).get("search", [])]
            if not titles:
                continue
            r2 = s.get("https://commons.wikimedia.org/w/api.php", params={
                "action": "query", "format": "json", "prop": "imageinfo",
                "iiprop": "url|size|mime|extmetadata", "iiurlwidth": 1200,
                "titles": "|".join(titles[:5])
            }, timeout=20)
            if r2.status_code != 200:
                continue
            for page in r2.json().get("query", {}).get("pages", {}).values():
                title = page.get("title", "")
                if title in seen or not page.get("imageinfo"):
                    continue
                ii = page["imageinfo"][0]
                if ii.get("mime") not in ("image/jpeg", "image/png", "image/webp"):
                    continue
                if min(ii.get("width", 0), ii.get("height", 0)) < 350:
                    continue
                meta = ii.get("extmetadata") or {}
                lic = clean_html((meta.get("LicenseShortName") or {}).get("value", ""))
                if not any(k in lic.lower() for k in ALLOWED_LIC):
                    continue
                # Verify hotel keyword overlap in title or description
                desc = clean_html((meta.get("ImageDescription") or {}).get("value", ""))
                hay = f"{title} {desc}".casefold()
                kws = [w for w in re.findall(r"\w+", q.casefold()) if len(w) > 2 and w not in ("hotel", "resort", "suite", "suites", "beach", "nang", "danang", "grand", "luxury", "central", "river", "front")]
                if not kws or not any(w in hay for w in kws):
                    continue
                seen.add(title)
                found.append({
                    "title": title,
                    "license": lic,
                    "url": ii.get("thumburl") or ii.get("url"),
                    "page_url": ii.get("descriptionurl") or f"https://commons.wikimedia.org/wiki/{urllib.parse.quote(title)}",
                    "width": ii.get("width"),
                    "height": ii.get("height"),
                    "desc": desc[:160],
                })
        except Exception:
            pass
        time.sleep(0.5)
    return found

def probe_ota_danang():
    results = {}
    targets = [
        ("BestPrice", "https://www.bestprice.vn/khach-san/da-nang.html"),
        ("Chudu24", "https://www.chudu24.com/khach-san-da-nang.html"),
        ("iVIVU", "https://www.ivivu.com/khach-san-da-nang"),
    ]
    for name, url in targets:
        try:
            r = s.get(url, timeout=15)
            soup = BeautifulSoup(r.text, "html.parser")
            links = []
            for a in soup.select("a[href]"):
                href = urllib.parse.urljoin(url, a["href"])
                txt = a.get_text(" ", strip=True)
                if any(k in txt.casefold() for k in ("novotel", "hilton", "tms", "intercontinental", "muong thanh", "mường thanh", "lychee", "davue", "herriott", "pariat", "doha")):
                    links.append({"text": txt[:80], "href": href})
            results[name] = {"http": r.status_code, "len": len(r.text), "matched_links": links[:15]}
        except Exception as e:
            results[name] = {"error": str(e)[:100]}
        time.sleep(1.5)
    return results

with CAND_CSV.open(encoding="utf-8-sig") as f:
    cands = list(csv.DictReader(f))

ota_probe = probe_ota_danang()
commons_matches = {}
for c in cands:
    imgs = search_commons_for_hotel(c["hotel_name"])
    commons_matches[c["source_record_id"]] = {
        "hotel_name": c["hotel_name"],
        "commons_count": len(imgs),
        "images": imgs,
    }
    print(f"{c['source_record_id']} | {c['hotel_name']:42s} | commons={len(imgs)}")

OUT_JSON.write_text(json.dumps({"ota_probe": ota_probe, "commons": commons_matches}, ensure_ascii=False, indent=2), encoding="utf-8")
print("OTA PROBE:", json.dumps({k: {"http": v.get("http"), "matched": len(v.get("matched_links", []))} for k, v in ota_probe.items()}, ensure_ascii=False))
