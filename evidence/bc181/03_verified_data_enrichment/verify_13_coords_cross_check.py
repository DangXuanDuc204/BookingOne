import json
import math
import re
import time
import urllib.parse
import urllib.request
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
DATA = json.loads((OUT_DIR / "muongthanh_13_official_and_overpass.json").read_text(encoding="utf-8"))
HEADERS = {"User-Agent": "BookingOne-BC181-VerifiedDataResearch/1.0 (academic-thesis-project)"}


def haversine_m(lat1, lon1, lat2, lon2):
    R = 6371000.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp = math.radians(lat2 - lat1)
    dl = math.radians(lon2 - lon1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * R * math.asin(math.sqrt(a))


def parse_embed_pb(url: str):
    m = re.search(r"!1d([\d.]+)!2d([\d.]+)!3d([\d.]+)", url)
    if not m:
        return None
    return {
        "zoom_dist_1d": float(m.group(1)),
        "lng": float(m.group(2)),
        "lat": float(m.group(3)),
    }


def nominatim_reverse(lat: float, lng: float):
    url = "https://nominatim.openstreetmap.org/reverse?" + urllib.parse.urlencode({
        "lat": lat,
        "lon": lng,
        "format": "jsonv2",
        "zoom": 18,
        "addressdetails": 1,
    })
    req = urllib.request.Request(url, headers=HEADERS)
    with urllib.request.urlopen(req, timeout=15) as resp:
        return json.loads(resp.read().decode("utf-8"))


EXTRA_CANDIDATES = {
    246: [(12.2589139, 109.1982489, "mapy.com Muong Thanh Luxury Khanh Hoa Con Tan Lap")],
    256: [(18.9778, 105.6011, "wikimapia Muong Thanh Dien Chau")],
    257: [(18.804539, 105.724974, "maptons Muong Thanh Grand Cua Lo 232 Binh Minh")],
    265: [(20.5411, 105.9108, "wikimapia Muong Thanh Luxury Ha Nam Cau Hong Phu")],
}


def main():
    out = []
    for item in DATA:
        hid = item["Ma_Khach_San"]
        old_lat, old_lng = item["old_lat"], item["old_lng"]
        gurls = (item.get("official_page") or {}).get("found", {}).get("gmaps_urls", [])
        embed = parse_embed_pb(gurls[0]) if gurls else None

        checks = []
        if embed:
            try:
                rev = nominatim_reverse(embed["lat"], embed["lng"])
            except Exception as e:
                rev = {"error": str(e)}
            time.sleep(1.1)
            checks.append({
                "source": "booking.muongthanh.com_embed",
                "embed_url": gurls[0],
                "zoom_dist_1d": embed["zoom_dist_1d"],
                "lat": embed["lat"],
                "lng": embed["lng"],
                "delta_m_from_old": round(haversine_m(old_lat, old_lng, embed["lat"], embed["lng"]), 1),
                "osm_reverse_display": rev.get("display_name") if isinstance(rev, dict) else None,
                "osm_reverse_name": rev.get("name") if isinstance(rev, dict) else None,
                "osm_reverse_osm": f"{rev.get('osm_type')}/{rev.get('osm_id')}" if isinstance(rev, dict) and rev.get("osm_id") else None,
            })

        for clat, clng, csrc in EXTRA_CANDIDATES.get(hid, []):
            try:
                rev = nominatim_reverse(clat, clng)
            except Exception as e:
                rev = {"error": str(e)}
            time.sleep(1.1)
            checks.append({
                "source": csrc,
                "lat": clat,
                "lng": clng,
                "delta_m_from_old": round(haversine_m(old_lat, old_lng, clat, clng), 1),
                "osm_reverse_display": rev.get("display_name") if isinstance(rev, dict) else None,
                "osm_reverse_name": rev.get("name") if isinstance(rev, dict) else None,
                "osm_reverse_osm": f"{rev.get('osm_type')}/{rev.get('osm_id')}" if isinstance(rev, dict) and rev.get("osm_id") else None,
            })

        rec = {
            "Ma_Khach_San": hid,
            "Ten_Khach_San": item["Ten_Khach_San"],
            "Dia_Chi": item["Dia_Chi"],
            "old_lat": old_lat,
            "old_lng": old_lng,
            "Website_Nguon": item["Website_Nguon"],
            "checks": checks,
        }
        out.append(rec)
        print(f"=== #{hid} {item['Ten_Khach_San']} ===")
        for c in checks:
            print(f"  [{c['source']}] ({c['lat']}, {c['lng']}) 1d={c.get('zoom_dist_1d')} delta={c['delta_m_from_old']}m")
            print(f"    OSM rev: {c['osm_reverse_osm']} | {c['osm_reverse_name']} | {str(c['osm_reverse_display'])[:110]}")

    (OUT_DIR / "muongthanh_13_crosscheck.json").write_text(
        json.dumps(out, ensure_ascii=False, indent=2), encoding="utf-8"
    )
    print("DONE")


if __name__ == "__main__":
    main()
