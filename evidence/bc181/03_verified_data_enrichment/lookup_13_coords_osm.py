import json
import math
import time
import urllib.parse
import urllib.request
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
TARGETS = json.loads((OUT_DIR / "targets_extracted.json").read_text(encoding="utf-8"))["est_coords_public"]

HEADERS = {"User-Agent": "BookingOne-BC181-VerifiedDataResearch/1.0 (academic-thesis-project)"}

# Search queries tailored for each of the 13 Muong Thanh properties (using both name and pre-2025/current city names for OSM matching)
SEARCH_QUERIES = {
    237: ["Muong Thanh Luxury Dien Bien", "Mường Thanh Điện Biên"],
    244: ["Muong Thanh Luxury Xuan Thanh", "Mường Thanh Xuân Thành Hà Tĩnh"],
    246: ["Muong Thanh Luxury Khanh Hoa", "Mường Thanh Khánh Hòa Nha Trang"],
    249: ["Muong Thanh Lai Chau", "113 Lê Duẩn Lai Châu"],
    256: ["Muong Thanh Dien Chau", "Mường Thanh Diễn Châu Nghệ An"],
    257: ["Muong Thanh Grand Cua Lo", "232 Bình Minh Cửa Lò"],
    259: ["Muong Thanh Grand Phuong Dong", "Mường Thanh Phương Đông Vinh"],
    265: ["Muong Thanh Luxury Ha Nam", "Mường Thanh Hà Nam Phủ Lý"],
    266: ["Muong Thanh Luxury Ninh Binh", "Mường Thanh Ninh Bình"],
    268: ["Muong Thanh Grand Bai Chay", "20 Hạ Long Bãi Cháy"],
    270: ["Muong Thanh Holiday Suoi Mo", "Mường Thanh Suối Mơ Bãi Cháy"],
    272: ["Muong Thanh Luxury Ha Long Centre", "Mường Thanh Hạ Long Centre"],
    276: ["Muong Thanh Luxury Nhat Le", "121 Trương Pháp Đồng Hới"],
}


def haversine_m(lat1, lon1, lat2, lon2):
    R = 6371000.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp = math.radians(lat2 - lat1)
    dl = math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * R * math.asin(math.sqrt(a))


def nominatim_search(q: str):
    url = "https://nominatim.openstreetmap.org/search?" + urllib.parse.urlencode({
        "q": q,
        "format": "jsonv2",
        "countrycodes": "vn",
        "addressdetails": 1,
        "extratags": 1,
        "limit": 5,
    })
    req = urllib.request.Request(url, headers=HEADERS)
    with urllib.request.urlopen(req, timeout=20) as resp:
        return json.loads(resp.read().decode("utf-8"))


def main():
    results = []
    for h in TARGETS:
        hid = h["Ma_Khach_San"]
        old_lat = float(h["Vi_Do"])
        old_lng = float(h["Kinh_Do"])
        queries = SEARCH_QUERIES.get(hid, [h["Ten_Khach_San"]])
        hits = []
        for q in queries:
            try:
                data = nominatim_search(q)
                for item in data:
                    lat = float(item["lat"])
                    lng = float(item["lon"])
                    hits.append({
                        "query": q,
                        "osm_type": item.get("osm_type"),
                        "osm_id": item.get("osm_id"),
                        "category": item.get("category"),
                        "type": item.get("type"),
                        "name": item.get("name"),
                        "display_name": item.get("display_name"),
                        "lat": lat,
                        "lng": lng,
                        "delta_m_from_old": round(haversine_m(old_lat, old_lng, lat, lng), 1),
                    })
            except Exception as e:
                hits.append({"query": q, "error": str(e)})
            time.sleep(1.1)  # Polite 1 req/sec Nominatim throttle

        results.append({
            "Ma_Khach_San": hid,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "Dia_Chi": h["Dia_Chi"],
            "Ten_Tinh_Thanh": h["Ten_Tinh_Thanh"],
            "old_lat": old_lat,
            "old_lng": old_lng,
            "Website_Nguon": h["Website_Nguon"],
            "nominatim_hits": hits,
        })
        best = [x for x in hits if "error" not in x][:2]
        print(f"#{hid} {h['Ten_Khach_San']}: {len(hits)} hits")
        for b in best:
            print(f"   -> [{b['osm_type']}/{b['osm_id']}] {b['category']}/{b['type']} | {b['name']} | ({b['lat']}, {b['lng']}) delta={b['delta_m_from_old']}m | {b['display_name'][:90]}")

    (OUT_DIR / "osm_nominatim_13_results.json").write_text(
        json.dumps(results, ensure_ascii=False, indent=2), encoding="utf-8"
    )
    print("Saved osm_nominatim_13_results.json")


if __name__ == "__main__":
    main()
