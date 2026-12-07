import json, os

BASE_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
CACHE_DIR = os.path.join(BASE_DIR, "_html_cache")

with open(os.path.join(BASE_DIR, "fetch_summary.json"), encoding="utf-8") as f:
    fs = json.load(f)

print("=== NON-FETCHED HOTELS (27) ===")
for r in fs:
    if r["status"] != "fetched":
        print(f"{r['Ma_Khach_San']} | {r['region_group']} | {r['Ten_Khach_San']} | {r['status']} | {r.get('official_url')} | {r.get('error','')}")

print("\n=== CHECKING THIN HOTELS BUNDLE SIZES & TITLES ===")
for r in fs:
    if r["status"] == "fetched" and not (r["total_sqm_hits"] > 0 or r["total_bed_hits"] > 2):
        p = os.path.join(CACHE_DIR, f"{r['Ma_Khach_San']}_rooms_bundle.txt")
        sz = os.path.getsize(p) if os.path.exists(p) else 0
        pages = [pg["url"] for pg in r["pages_fetched"][:5]]
        print(f"{r['Ma_Khach_San']} | {r['Ten_Khach_San']} | sz={sz} | pages={pages}")
