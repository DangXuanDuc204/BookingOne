import json
import os
import requests

MANIFEST_PATH = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc176\03_hotel_expansion\HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json"
OUT_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
os.makedirs(OUT_DIR, exist_ok=True)

with open(MANIFEST_PATH, encoding="utf-8") as f:
    data = json.load(f)

nc = [h for h in data["hotels"] if h["region_group"] in ("Hà Nội", "Đà Lạt", "Đà Nẵng")]
print(f"Loaded {len(nc)} North & Central hotels.")

qids = [h["Wikidata_Qid"] for h in nc if h.get("Wikidata_Qid")]
print(f"Querying Wikidata P856 for {len(qids)} QIDs...")

wd_websites = {}
headers = {"User-Agent": "BookingOne-Academic-OTA-Research/1.0"}
for i in range(0, len(qids), 40):
    batch = qids[i:i+40]
    url = "https://www.wikidata.org/w/api.php"
    params = {
        "action": "wbgetentities",
        "ids": "|".join(batch),
        "props": "claims",
        "format": "json"
    }
    try:
        r = requests.get(url, params=params, headers=headers, timeout=15)
        r.raise_for_status()
        ents = r.json().get("entities", {})
        for qid, ent in ents.items():
            p856 = ent.get("claims", {}).get("P856", [])
            urls = []
            for claim in p856:
                val = claim.get("mainsnak", {}).get("datavalue", {}).get("value")
                if isinstance(val, str):
                    urls.append(val)
            if urls:
                wd_websites[qid] = urls
    except Exception as e:
        print(f"Wikidata batch error: {e}")

hotels_out = []
for h in nc:
    qid = h.get("Wikidata_Qid")
    osm_web = h.get("Website_Nguon")
    wd_webs = wd_websites.get(qid, [])
    rec = {
        "Ma_Khach_San": h["Ma_Khach_San"],
        "Ten_Khach_San": h["Ten_Khach_San"],
        "Loai_Hinh": h["Loai_Hinh"],
        "region_group": h["region_group"],
        "Khu_Vuc_Du_Lich": h.get("Khu_Vuc_Du_Lich"),
        "tourist_zone": h.get("tourist_zone"),
        "Dia_Chi": h.get("Dia_Chi"),
        "Osm_Id": h.get("Osm_Id"),
        "Wikidata_Qid": qid,
        "Website_OSM": osm_web,
        "Website_Wikidata": wd_webs,
    }
    hotels_out.append(rec)

with open(os.path.join(OUT_DIR, "nc_88_hotels_base.json"), "w", encoding="utf-8") as f:
    json.dump(hotels_out, f, ensure_ascii=False, indent=2)

print("\n=== Hotels with Wikidata P856 discovered ===")
for h in hotels_out:
    if h["Website_Wikidata"]:
        print(f"{h['Ma_Khach_San']} | {h['region_group']} | {h['Ten_Khach_San']} | OSM={h['Website_OSM']} | WD={h['Website_Wikidata']}")

print("\n=== Hotels STILL needing official website ===")
NON_OFFICIAL_DOMAINS = ("facebook.com", "booking.com", "agoda.com", "traveloka.com", "airbtc.online", "instagram.com")
for h in hotels_out:
    w = (h["Website_OSM"] or "").lower()
    is_non_off = any(d in w for d in NON_OFFICIAL_DOMAINS) or not w
    if is_non_off and not h["Website_Wikidata"]:
        print(f"{h['Ma_Khach_San']} | {h['region_group']} | {h['Loai_Hinh']} | {h['Ten_Khach_San']} | OSM={h['Website_OSM']}")
