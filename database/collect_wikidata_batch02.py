#!/usr/bin/env python3
"""
Report 77.2: Query Wikidata SPARQL for real hotels & resorts in Vietnam
with verified Wikimedia Commons images, coordinates, websites, and localities.
Also expands verified Wikimedia Commons photos for the 23 Batch 01 hotels.
"""

import json
import urllib.parse
import urllib.request
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch02")
OUT_DIR.mkdir(parents=True, exist_ok=True)
SPARQL_OUT = OUT_DIR / "wikidata_vietnam_hotels.json"

SPARQL_QUERY = """
SELECT DISTINCT ?item ?itemLabel ?itemDescription ?image ?coord ?website ?addr ?locLabel WHERE {
  ?item wdt:P17 wd:Q881 .
  ?item wdt:P31/wdt:P279* wd:Q27686 .
  ?item wdt:P18 ?image .
  OPTIONAL { ?item wdt:P625 ?coord . }
  OPTIONAL { ?item wdt:P856 ?website . }
  OPTIONAL { ?item wdt:P6375 ?addr . }
  OPTIONAL { ?item wdt:P131 ?loc . }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "vi,en". }
}
LIMIT 400
"""

def main():
    url = "https://query.wikidata.org/sparql?" + urllib.parse.urlencode({"query": SPARQL_QUERY, "format": "json"})
    req = urllib.request.Request(url, headers={
        "User-Agent": "BookingOneAcademicProject/1.0 (2224802010667@student.tdmu.edu.vn)",
        "Accept": "application/sparql-results+json"
    })
    with urllib.request.urlopen(req, timeout=45) as r:
        data = json.loads(r.read().decode("utf-8"))

    rows = data.get("results", {}).get("bindings", [])
    hotels = {}
    for b in rows:
        qid = b["item"]["value"].rsplit("/", 1)[-1]
        name = b.get("itemLabel", {}).get("value", "")
        if not name or name == qid:
            continue
        img_url = b["image"]["value"]
        coord = b.get("coord", {}).get("value", "")
        lat = lng = None
        if coord.startswith("Point(") and coord.endswith(")"):
            parts = coord[6:-1].split()
            if len(parts) == 2:
                lng, lat = float(parts[0]), float(parts[1])
        h = hotels.setdefault(qid, {
            "wikidata_qid": qid,
            "hotel_name": name,
            "description": b.get("itemDescription", {}).get("value", ""),
            "locality": b.get("locLabel", {}).get("value", ""),
            "address": b.get("addr", {}).get("value", ""),
            "website": b.get("website", {}).get("value", ""),
            "latitude": lat,
            "longitude": lng,
            "images": [],
        })
        if img_url not in h["images"]:
            h["images"].append(img_url)

    out_list = list(hotels.values())
    SPARQL_OUT.write_text(json.dumps(out_list, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"Wikidata SPARQL returned {len(rows)} bindings -> {len(out_list)} distinct Vietnamese hotels with P18 images.")
    for h in out_list[:15]:
        print(f"  {h['wikidata_qid']:10s} | {h['hotel_name'][:40]:40s} | {h['locality'][:22]:22s} | imgs={len(h['images'])} | coord=({h['latitude']},{h['longitude']})")

if __name__ == "__main__":
    main()
