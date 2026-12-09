import json
import math
import re
import time
import urllib.parse
import urllib.request
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
TARGETS = json.loads((OUT_DIR / "targets_extracted.json").read_text(encoding="utf-8"))["est_coords_public"]
HEADERS = {"User-Agent": "BookingOne-BC181-VerifiedDataResearch/1.0 (academic-thesis-project)"}


def haversine_m(lat1, lon1, lat2, lon2):
    R = 6371000.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp = math.radians(lat2 - lat1)
    dl = math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * R * math.asin(math.sqrt(a))


def query_overpass_muongthanh():
    # Single polite Overpass query for all Muong Thanh hotels/buildings in Vietnam
    ql = """
    [out:json][timeout:45];
    area["ISO3166-1"="VN"]->.vn;
    (
      node["name"~"Mường Thanh|Muong Thanh",i]["tourism"~"hotel|resort|motel|guest_house|apartment",i](area.vn);
      way["name"~"Mường Thanh|Muong Thanh",i]["tourism"~"hotel|resort|motel|guest_house|apartment",i](area.vn);
      relation["name"~"Mường Thanh|Muong Thanh",i]["tourism"~"hotel|resort|motel|guest_house|apartment",i](area.vn);
      node["name"~"Mường Thanh|Muong Thanh",i]["building"](area.vn);
      way["name"~"Mường Thanh|Muong Thanh",i]["building"](area.vn);
    );
    out center tags;
    """
    data = urllib.parse.urlencode({"data": ql}).encode("utf-8")
    req = urllib.request.Request("https://overpass-api.de/api/interpreter", data=data, headers=HEADERS)
    with urllib.request.urlopen(req, timeout=60) as resp:
        return json.loads(resp.read().decode("utf-8"))


def fetch_official_page_coords(url: str):
    if not url:
        return {"error": "no url"}
    try:
        req = urllib.request.Request(url, headers={
            "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"
        })
        with urllib.request.urlopen(req, timeout=20) as resp:
            html = resp.read().decode("utf-8", errors="ignore")
        found = {}
        # Look for google maps links, @lat,lng, q=lat,lng, ll=lat,lng, latitude/longitude json, data-lat/lng
        for pat_name, pat in [
            ("gmaps_at", r"@(1\d\.\d{3,8}|2\d\.\d{3,8}|[89]\.\d{3,8}),(10\d\.\d{3,8})"),
            ("gmaps_q", r"[?&](?:q|ll|destination)=(1\d\.\d{3,8}|2\d\.\d{3,8}|[89]\.\d{3,8})(?:%2C|,)(10\d\.\d{3,8})"),
            ("json_latlng", r'"(?:lat|latitude)"\s*:\s*"?(1\d\.\d{3,8}|2\d\.\d{3,8}|[89]\.\d{3,8})"?\s*,\s*"?(?:lng|lon|longitude)"?\s*:\s*"?(10\d\.\d{3,8})"?'),
            ("embed_pb", r"!2d(10\d\.\d{3,8})!3d(1\d\.\d{3,8}|2\d\.\d{3,8}|[89]\.\d{3,8})"),
        ]:
            m = re.findall(pat, html, re.I)
            if m:
                found[pat_name] = m[:5]
        # Also look for any google.com/maps url
        gurls = re.findall(r'https?://[^\s"\'<>]*(?:google\.com/maps|maps\.app\.goo\.gl|goo\.gl/maps)[^\s"\'<>]*', html, re.I)
        if gurls:
            found["gmaps_urls"] = list(dict.fromkeys(gurls))[:5]
        return {"status": 200, "html_len": len(html), "found": found}
    except Exception as e:
        return {"error": str(e)}


def main():
    print("1) Querying Overpass API for all Muong Thanh hotels in Vietnam...")
    try:
        ov = query_overpass_muongthanh()
        elements = ov.get("elements", [])
        print(f"   Overpass returned {len(elements)} elements")
        ov_clean = []
        for el in elements:
            lat = el.get("lat") or (el.get("center") or {}).get("lat")
            lng = el.get("lon") or (el.get("center") or {}).get("lon")
            tags = el.get("tags", {})
            ov_clean.append({
                "osm_type": el.get("type"),
                "osm_id": el.get("id"),
                "lat": lat,
                "lng": lng,
                "name": tags.get("name"),
                "tourism": tags.get("tourism"),
                "building": tags.get("building"),
                "addr_street": tags.get("addr:street"),
                "addr_housenumber": tags.get("addr:housenumber"),
                "addr_city": tags.get("addr:city") or tags.get("addr:province"),
                "website": tags.get("website"),
            })
        (OUT_DIR / "overpass_muongthanh_vn.json").write_text(
            json.dumps(ov_clean, ensure_ascii=False, indent=2), encoding="utf-8"
        )
    except Exception as e:
        print("   Overpass error:", e)
        ov_clean = []

    print("2) Checking official booking.muongthanh.com pages for the 13 hotels...")
    official_results = []
    for h in TARGETS:
        hid = h["Ma_Khach_San"]
        url = h["Website_Nguon"]
        res = fetch_official_page_coords(url)
        # Also find closest Overpass matches within 100km
        old_lat, old_lng = float(h["Vi_Do"]), float(h["Kinh_Do"])
        nearby = []
        for item in ov_clean:
            if item["lat"] is None or item["lng"] is None:
                continue
            d = haversine_m(old_lat, old_lng, float(item["lat"]), float(item["lng"]))
            if d < 120000:
                nearby.append({**item, "delta_m_from_old": round(d, 1)})
        nearby.sort(key=lambda x: x["delta_m_from_old"])
        official_results.append({
            "Ma_Khach_San": hid,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "Dia_Chi": h["Dia_Chi"],
            "old_lat": old_lat,
            "old_lng": old_lng,
            "Website_Nguon": url,
            "official_page": res,
            "overpass_nearby_120km": nearby[:5],
        })
        print(f"#{hid} {h['Ten_Khach_San']}: official={res.get('found') or res.get('error')} | ov_nearby={len(nearby)}")
        for n in nearby[:2]:
            print(f"   OV: [{n['osm_type']}/{n['osm_id']}] {n['name']} ({n['lat']}, {n['lng']}) delta={n['delta_m_from_old']}m")
        time.sleep(1.0)

    (OUT_DIR / "muongthanh_13_official_and_overpass.json").write_text(
        json.dumps(official_results, ensure_ascii=False, indent=2), encoding="utf-8"
    )
    print("Saved muongthanh_13_official_and_overpass.json")


if __name__ == "__main__":
    main()
