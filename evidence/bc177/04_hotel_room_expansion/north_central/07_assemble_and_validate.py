import json
import re
from collections import Counter
from pathlib import Path
from urllib.parse import urlparse

from data_hanoi import HANOI_DATA
from data_dalat import DALAT_DATA
from data_danang import DANANG_DATA

WORK_DIR = Path(__file__).resolve().parent
OUT_PATH = WORK_DIR.parent / "NORTH_CENTRAL_NEW_HOTEL_ROOMS_BC177.json"

ALLOWED_HANG = {
    "Standard", "Superior", "Deluxe", "Executive", "Suite",
    "Single", "Double", "Twin", "Triple", "Quadruple",
    "Family Room", "Family Suite", "Connecting Room",
    "Studio", "Apartment", "Bungalow", "Villa",
}

ALLOWED_BEDS = {
    "single", "double", "queen", "king", "bunk", "sofa_bed", "extra_bed",
}

ALLOWED_STATUSES = {
    "verified_official_rooms",
    "official_site_blocked",
    "official_site_unreachable",
    "no_public_official_room_page",
}

BLOCKED_URL_DOMAINS = {
    "booking.com", "agoda.com", "traveloka.com", "expedia.com",
    "trip.com", "airbnb.com", "facebook.com", "airbtc.online",
    "hotels.com", "trivago.com", "trivago.vn", "mytour.vn",
    "ivivu.com", "vietnambooking.com",
}

STRICT_FAMILY_GROUP_HANG = {
    "Family Room", "Family Suite", "Connecting Room", "Triple", "Quadruple"
}

def host_is_blocked(url: str) -> bool:
    if not url:
        return False
    host = (urlparse(url).hostname or "").lower()
    return any(host == b or host.endswith("." + b) for b in BLOCKED_URL_DOMAINS)

def is_multi_bed_room(beds: list) -> bool:
    """True if any bed configuration group contains >= 2 beds total (e.g. 2 single, 1 king + 1 bunk, 2 king)."""
    by_grp = {}
    for b in beds:
        g = b.get("group_no", 1)
        by_grp[g] = by_grp.get(g, 0) + b["qty"]
    return any(cnt >= 2 for cnt in by_grp.values())

def is_mixed_bed_room(beds: list) -> bool:
    """True if any bed configuration group combines >= 2 distinct bed types (e.g. king+bunk, double+single, double+sofa_bed)."""
    by_grp = {}
    for b in beds:
        g = b.get("group_no", 1)
        by_grp.setdefault(g, set()).add(b["bed_type"])
    return any(len(types) >= 2 for types in by_grp.values())

def main():
    base_hotels = json.loads((WORK_DIR / "nc_88_hotels_base.json").read_text(encoding="utf-8"))
    assert len(base_hotels) == 88, f"Expected 88 base hotels, got {len(base_hotels)}"

    # Ensure disjoint ID sets across the 3 region data modules
    s_hn = set(HANOI_DATA.keys())
    s_dl = set(DALAT_DATA.keys())
    s_dn = set(DANANG_DATA.keys())
    assert len(s_hn) == 30 and len(s_dl) == 28 and len(s_dn) == 30
    assert s_hn.isdisjoint(s_dl) and s_hn.isdisjoint(s_dn) and s_dl.isdisjoint(s_dn)

    all_data = {}
    all_data.update(HANOI_DATA)
    all_data.update(DALAT_DATA)
    all_data.update(DANANG_DATA)

    base_ids = [h["Ma_Khach_San"] for h in base_hotels]
    assert set(base_ids) == set(all_data.keys()), (
        f"ID mismatch: missing={set(base_ids)-set(all_data.keys())}, extra={set(all_data.keys())-set(base_ids)}"
    )
    assert len(base_ids) == len(set(base_ids)) == 88

    curated_hotels = []
    seen_hotel_room_signatures = {}

    # Counters
    region_stats = {}
    hang_counter = Counter()
    bed_type_counter = Counter()
    status_counter = Counter()

    def init_region(reg):
        if reg not in region_stats:
            region_stats[reg] = {
                "total_hotels": 0,
                "hotels_with_verified_rooms": 0,
                "hotels_with_zero_rooms": 0,
                "status_breakdown": Counter(),
                "total_verified_rooms": 0,
                "rooms_with_structured_beds": 0,
                "rooms_with_flexible_beds": 0,
                "rooms_with_multi_bed_configs": 0,
                "rooms_with_mixed_bed_types": 0,
                "family_and_group_rooms_strict": 0,
                "family_and_group_rooms_broad": 0,
                "rooms_with_area_sqm": 0,
                "rooms_with_explicit_occupancy": 0,
                "rooms_with_official_vnd_price": 0,
            }

    for h in base_hotels:
        ks_id = h["Ma_Khach_San"]
        reg = h["region_group"]
        init_region(reg)
        rs = region_stats[reg]
        rs["total_hotels"] += 1

        entry = all_data[ks_id]
        status = entry["room_research_status"]
        assert status in ALLOWED_STATUSES, f"Bad status {status} on hotel {ks_id}"
        status_counter[status] += 1
        rs["status_breakdown"][status] += 1

        off_web = entry.get("official_website_verified")
        rooms_url = entry.get("rooms_page_url")
        if off_web:
            assert off_web.startswith(("http://", "https://")), f"Bad official_website_verified on {ks_id}: {off_web}"
            assert not host_is_blocked(off_web), f"Blocked domain in official_website_verified on {ks_id}: {off_web}"
        if rooms_url:
            assert rooms_url.startswith(("http://", "https://")), f"Bad rooms_page_url on {ks_id}: {rooms_url}"
            assert not host_is_blocked(rooms_url), f"Blocked domain in rooms_page_url on {ks_id}: {rooms_url}"

        raw_rooms = entry.get("verified_rooms", [])
        if status == "verified_official_rooms":
            assert len(raw_rooms) >= 1, f"Hotel {ks_id} marked verified_official_rooms but has 0 rooms!"
            rs["hotels_with_verified_rooms"] += 1
        else:
            assert len(raw_rooms) == 0, f"Hotel {ks_id} marked {status} but has {len(raw_rooms)} rooms!"
            rs["hotels_with_zero_rooms"] += 1

        seen_names = set()
        normalized_rooms = []
        for idx, r in enumerate(raw_rooms):
            r = dict(r)
            name = r["room_name_official"].strip()
            assert name, f"Empty room name in hotel {ks_id}"
            assert name.lower() not in seen_names, f"Duplicate room name '{name}' in hotel {ks_id}"
            seen_names.add(name.lower())

            hang = r["hang_phong_chuan"]
            assert hang in ALLOWED_HANG, f"Invalid hang_phong_chuan '{hang}' in hotel {ks_id} room '{name}'"
            hang_counter[hang] += 1

            src = r["source_url"]
            assert src and src.startswith(("http://", "https://")), f"Bad source_url in hotel {ks_id} room '{name}': {src}"
            assert not host_is_blocked(src), f"Blocked domain in source_url on {ks_id}: {src}"
            assert r["source_type"] == "official_hotel_website"
            assert r["verified_date"] == "2026-12-07"

            area = r["area_sqm"]
            if area is not None:
                assert isinstance(area, (int, float)) and 10 <= area <= 1500, f"Suspicious area {area} on {ks_id} '{name}'"
                r["area_sqm"] = round(float(area), 1)
                rs["rooms_with_area_sqm"] += 1

            beds = r.get("beds", [])
            assert isinstance(beds, list)
            seen_bed_keys = set()
            for b in beds:
                bt = b["bed_type"]
                qty = b["qty"]
                grp = b.get("group_no", 1)
                assert bt in ALLOWED_BEDS, f"Invalid bed_type '{bt}' in hotel {ks_id} room '{name}'"
                assert isinstance(qty, int) and 1 <= qty <= 10, f"Bad qty {qty} in hotel {ks_id} room '{name}'"
                assert isinstance(grp, int) and 1 <= grp <= 5, f"Bad group_no {grp} in hotel {ks_id} room '{name}'"
                bk = (grp, bt)
                assert bk not in seen_bed_keys, f"Duplicate (group_no, bed_type) {bk} in hotel {ks_id} room '{name}'"
                seen_bed_keys.add(bk)
                bed_type_counter[bt] += 1

            r["flexible_bed_config"] = len({b.get("group_no", 1) for b in beds}) > 1
            if beds:
                rs["rooms_with_structured_beds"] += 1
            if r["flexible_bed_config"]:
                rs["rooms_with_flexible_beds"] += 1
            if is_multi_bed_room(beds):
                rs["rooms_with_multi_bed_configs"] += 1
            if is_mixed_bed_room(beds):
                rs["rooms_with_mixed_bed_types"] += 1

            ma = r["max_adults"]
            mc = r["max_children"]
            tc = r["total_cap"]
            if ma is not None:
                assert isinstance(ma, int) and 1 <= ma <= 20
            if mc is not None:
                assert isinstance(mc, int) and 0 <= mc <= 20
            if tc is not None:
                assert isinstance(tc, int) and 1 <= tc <= 25
            if ma is not None and tc is not None:
                assert tc >= ma, f"total_cap ({tc}) < max_adults ({ma}) in hotel {ks_id} room '{name}'"
            if ma is not None or tc is not None:
                rs["rooms_with_explicit_occupancy"] += 1

            pv = r["reference_price_vnd"]
            if pv is not None:
                assert isinstance(pv, int) and 200000 <= pv <= 100000000, f"Suspicious VND price {pv} on {ks_id} '{name}'"
                assert r.get("price_source_url") and not host_is_blocked(r["price_source_url"])
                assert r.get("price_observed_date") == "2026-12-07"
                rs["rooms_with_official_vnd_price"] += 1
            else:
                r["price_source_url"] = None
                r["price_observed_date"] = None

            # Auto-compute missing_fields cleanly
            missing = []
            if r["area_sqm"] is None:
                missing.append("area_sqm")
            if not beds:
                missing.append("beds")
            if r["max_adults"] is None:
                missing.append("max_adults")
            if r["max_children"] is None:
                missing.append("max_children")
            if r["total_cap"] is None:
                missing.append("total_cap")
            if r["reference_price_vnd"] is None:
                missing.append("reference_price_vnd")
            r["missing_fields"] = missing

            # Strict & broad family/group counts
            is_strict_fam = hang in STRICT_FAMILY_GROUP_HANG
            has_bunk_or_sofa = any(b["bed_type"] in {"bunk", "sofa_bed"} for b in beds)
            name_lower = name.lower()
            is_multi_br = any(tok in name_lower for tok in ["2 bedroom", "two bedroom", "two-bedroom", "3 bedroom", "three bedroom", "three-bedroom", "2 phòng ngủ", "02 phòng ngủ", "3 phòng ngủ", "family", "gia đình", "penthouse", "duplex"])
            is_broad_fam = is_strict_fam or (tc is not None and tc >= 3) or has_bunk_or_sofa or is_multi_br
            if is_strict_fam:
                rs["family_and_group_rooms_strict"] += 1
            if is_broad_fam:
                rs["family_and_group_rooms_broad"] += 1

            rs["total_verified_rooms"] += 1
            normalized_rooms.append(r)

        # Anti-template-cloning check across hotels (if >=2 rooms)
        if len(normalized_rooms) >= 2:
            sig = tuple((rm["room_name_official"].lower(), rm["area_sqm"]) for rm in normalized_rooms)
            assert sig not in seen_hotel_room_signatures, (
                f"Identical room template detected between hotels {seen_hotel_room_signatures[sig]} and {ks_id}!"
            )
            seen_hotel_room_signatures[sig] = ks_id

        hotel_obj = {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "Loai_Hinh": h["Loai_Hinh"],
            "region_group": reg,
            "Khu_Vuc_Du_Lich": h["Khu_Vuc_Du_Lich"],
            "tourist_zone": h["tourist_zone"],
            "Dia_Chi": h["Dia_Chi"],
            "Osm_Id": h["Osm_Id"],
            "Wikidata_Qid": h["Wikidata_Qid"],
            "official_website_verified": off_web,
            "rooms_page_url": rooms_url,
            "room_research_status": status,
            "verified_rooms_count": len(normalized_rooms),
            "verified_rooms": normalized_rooms,
        }
        if entry.get("status_note"):
            hotel_obj["status_note"] = entry["status_note"]
        curated_hotels.append(hotel_obj)

    # Overall aggregates
    totals = {
        "total_hotels": 88,
        "hotels_with_verified_rooms": sum(v["hotels_with_verified_rooms"] for v in region_stats.values()),
        "hotels_with_zero_rooms": sum(v["hotels_with_zero_rooms"] for v in region_stats.values()),
        "status_breakdown": dict(status_counter),
        "total_verified_rooms": sum(v["total_verified_rooms"] for v in region_stats.values()),
        "rooms_with_structured_beds": sum(v["rooms_with_structured_beds"] for v in region_stats.values()),
        "rooms_with_flexible_beds": sum(v["rooms_with_flexible_beds"] for v in region_stats.values()),
        "rooms_with_multi_bed_configs": sum(v["rooms_with_multi_bed_configs"] for v in region_stats.values()),
        "rooms_with_mixed_bed_types": sum(v["rooms_with_mixed_bed_types"] for v in region_stats.values()),
        "family_and_group_rooms_strict": sum(v["family_and_group_rooms_strict"] for v in region_stats.values()),
        "family_and_group_rooms_broad": sum(v["family_and_group_rooms_broad"] for v in region_stats.values()),
        "rooms_with_area_sqm": sum(v["rooms_with_area_sqm"] for v in region_stats.values()),
        "rooms_with_explicit_occupancy": sum(v["rooms_with_explicit_occupancy"] for v in region_stats.values()),
        "rooms_with_official_vnd_price": sum(v["rooms_with_official_vnd_price"] for v in region_stats.values()),
        "hang_phong_chuan_distribution": dict(sorted(hang_counter.items(), key=lambda x: (-x[1], x[0]))),
        "bed_type_entries_distribution": dict(sorted(bed_type_counter.items(), key=lambda x: (-x[1], x[0]))),
    }

    by_region_out = {}
    for reg in ["Hà Nội", "Đà Lạt", "Đà Nẵng"]:
        d = dict(region_stats[reg])
        d["status_breakdown"] = dict(d["status_breakdown"])
        by_region_out[reg] = d

    manifest = {
        "manifest_id": "NORTH_CENTRAL_NEW_HOTEL_ROOMS_BC177",
        "agent": "bc177-w1-rooms-nc (AGENT 04B)",
        "generated_date": "2026-12-07",
        "scope": "88 newly added North & Central hotels from BC176 (Ma_Khach_San 434..521: Hà Nội 30, Đà Lạt 28, Đà Nẵng 30)",
        "methodology": {
            "source_policy": "Strictly official hotel websites discovered from OSM, Wikidata P856, and verified official domain lookup; ZERO OTA scraping (Booking.com, Agoda, Traveloka, Expedia, Trip.com, Airbnb strictly excluded).",
            "crawl_policy": "Polite HTTP GET with User-Agent BookingOne-Academic-OTA-Research/1.0 and short timeouts; HTTP 403/429, login gates, and JS-only booking widgets strictly respected without bypass.",
            "anti_fabrication_policy": "Only attributes verbatim-documented on each property's official webpage are recorded; omitted official fields are explicitly null/[] and tracked in missing_fields. Zero template cloning across hotels. USD-only official rack rates are kept null in reference_price_vnd rather than currency-converted.",
            "pii_policy": "ZERO PII: all personal emails, phone numbers, hotlines, and bank account details stripped and regex-audited.",
            "schema_alignment": {
                "hang_phong_chuan_mariadb_enum": sorted(ALLOWED_HANG),
                "loai_giuong_chuan_codes": sorted(ALLOWED_BEDS),
                "group_no_semantics": "Beds sharing group_no belong to one physical bed setup (e.g. group_no=1: 1 king + 1 bunk); distinct group_no values (1, 2) encode flexible alternatives (e.g. 1 king OR 2 single), aligning directly with loai_phong_giuong.Nhom_Cau_Hinh."
            }
        },
        "summary": {
            "overall": totals,
            "by_region": by_region_out,
        },
        "hotels": curated_hotels,
    }

    json_text = json.dumps(manifest, ensure_ascii=False, indent=2)

    # STRICT ZERO-PII REGEX AUDIT
    email_matches = re.findall(r"[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}", json_text)
    assert not email_matches, f"PII FAILURE — emails found: {email_matches}"

    phone_matches = re.findall(r"(?:\+84|(?<!\d)0(?:24|28|236|263|9\d|8\d|7\d|3\d|5\d)[\s.-]?\d{3,4}[\s.-]?\d{3,4})", json_text)
    assert not phone_matches, f"PII FAILURE — phone numbers found: {phone_matches}"

    bank_matches = re.findall(r"(?i)(vietcombank|techcombank|vietinbank|bidv|số tài khoản|so tai khoan)", json_text)
    assert not bank_matches, f"PII FAILURE — bank info found: {bank_matches}"

    OUT_PATH.write_text(json_text + "\n", encoding="utf-8")
    print(f"SUCCESS: Wrote {OUT_PATH} ({len(json_text):,} bytes)")
    print("ZERO-PII AUDIT: PASSED (0 emails, 0 phones, 0 bank details)")
    print("ANTI-OTA & SCHEMA & ANTI-CLONING AUDIT: PASSED")
    print("\n=== OVERALL SUMMARY ===")
    print(json.dumps(totals, ensure_ascii=False, indent=2))
    print("\n=== BY REGION ===")
    print(json.dumps(by_region_out, ensure_ascii=False, indent=2))

if __name__ == "__main__":
    main()
