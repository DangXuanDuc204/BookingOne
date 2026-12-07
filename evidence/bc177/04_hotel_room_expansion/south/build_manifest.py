import json
import os
import re
import sys
from collections import Counter, defaultdict
from urllib.parse import urlparse

import pymysql

SOUTH_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\south"
sys.path.insert(0, SOUTH_DIR)

from data_hcm import HCM_HOTELS
from data_bd import BD_HOTELS
from data_vt import VT_HOTELS

MANIFEST_BC176_PATH = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc176\03_hotel_expansion\HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json"
OUTPUT_JSON_PATH = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\SOUTH_NEW_HOTEL_ROOMS_BC177.json"

CANONICAL_HANG_PHONG_17 = [
    "Standard",
    "Superior",
    "Deluxe",
    "Executive",
    "Suite",
    "Single Room",
    "Double Room",
    "Twin Room",
    "Triple Room",
    "Quadruple Room",
    "Family Room",
    "Family Suite",
    "Connecting Room",
    "Studio",
    "Apartment",
    "Bungalow",
    "Villa",
]
CANONICAL_HANG_SET = set(CANONICAL_HANG_PHONG_17)

CANONICAL_BEDS_7 = ["single", "double", "queen", "king", "bunk", "sofa_bed", "extra_bed"]
CANONICAL_BEDS_SET = set(CANONICAL_BEDS_7)

ALLOWED_STATUSES = {
    "verified_official_rooms",
    "no_public_official_room_page",
    "official_site_unreachable",
    "official_site_blocked",
}

FORBIDDEN_OTA_DOMAINS = [
    "booking.com",
    "agoda.com",
    "traveloka.com",
    "expedia.com",
    "expedia.com.vn",
    "trip.com",
    "tripadvisor.com",
    "tripadvisor.com.vn",
    "mytour.vn",
    "ivivu.com",
    "chudu24.com",
    "vntrip.vn",
    "hotels.com",
    "kayak.com",
    "trivago.com",
    "trivago.vn",
    "klook.com",
    "ibisstylesvungtau.com.vn",  # verified third-party travel agency site
    "hoteltrangan.com",          # different hotel in Thu Duc
    "lanrung.com.vn",            # Lan Rung Phuoc Hai (different property)
]


def check_forbidden_domain(url_val):
    host = (urlparse(url_val).hostname or "").lower()
    for bad in FORBIDDEN_OTA_DOMAINS:
        if host == bad or host.endswith("." + bad):
            return bad
    return None

FAMILY_GROUP_TYPES = {"Family Room", "Family Suite", "Triple Room", "Quadruple Room", "Connecting Room"}


def is_family_or_group_room(rm):
    if rm["hang_phong_chuan"] in FAMILY_GROUP_TYPES:
        return True
    name_l = rm["room_name_official"].lower()
    if any(kw in name_l for kw in ["family", "gia đình", "gia dinh", "connecting", "triple", "quad", "two-bedroom", "two bedroom", "2-bedroom", "2 bedroom", "2 phòng ngủ", "3 phòng ngủ", "three-bedroom", "three bedroom", "four-bedroom", "4 bedroom", "4 phòng ngủ", "5 bedroom", "5 phòng ngủ", "6 bedroom", "6 phòng ngủ"]):
        return True
    if rm.get("total_cap") is not None and rm["total_cap"] >= 3:
        return True
    if rm.get("max_adults") is not None and rm["max_adults"] >= 3:
        return True
    return False


def main():
    # 1. Load BC176 manifest (79 South hotels)
    with open(MANIFEST_BC176_PATH, encoding="utf-8") as f:
        bc176 = json.load(f)

    south_meta = [h for h in bc176["hotels"] if h.get("source_batch") == "SOUTH_HOTELS_AND_LANDMARKS_BC176"]
    assert len(south_meta) == 79, f"Expected 79 south hotels in BC176 manifest, got {len(south_meta)}"

    # 2. Cross-verify READ-ONLY against live MariaDB
    conn = pymysql.connect(
        host="127.0.0.1",
        port=3306,
        user="root",
        password="",
        database="ql_datphongkhachsan",
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
    )
    try:
        with conn.cursor() as cur:
            ids = [h["Ma_Khach_San"] for h in south_meta]
            fmt = ",".join(["%s"] * len(ids))
            cur.execute(
                f"SELECT Ma_Khach_San, Ten_Khach_San, Loai_Hinh, Khu_Vuc_Du_Lich, Website_Nguon, Wikidata_Qid, Osm_Id, Trang_Thai "
                f"FROM khachsan WHERE Ma_Khach_San IN ({fmt}) ORDER BY Ma_Khach_San",
                ids,
            )
            db_rows = cur.fetchall()
            assert len(db_rows) == 79, f"Expected 79 DB rows, got {len(db_rows)}"
            db_map = {row["Ma_Khach_San"]: row for row in db_rows}

            cur.execute(
                f"SELECT COUNT(*) AS cnt FROM loai_phong WHERE Ma_Khach_San IN ({fmt})",
                ids,
            )
            lp_cnt = cur.fetchone()["cnt"]
            assert lp_cnt == 0, f"Live DB loai_phong should have 0 rows for 355..433 (read-only guarantee), got {lp_cnt}"
            print(f"[DB READ-ONLY CHECK PASS] 79 hotels matched in KHACHSAN; loai_phong count for 355..433 = {lp_cnt}")
    finally:
        conn.close()

    # 3. Merge curated regional dicts
    merged_curated = {}
    for label, d in [("HCM", HCM_HOTELS), ("BD", BD_HOTELS), ("VT", VT_HOTELS)]:
        for mid, payload in d.items():
            assert mid not in merged_curated, f"Duplicate Ma_Khach_San {mid} across modules!"
            merged_curated[mid] = payload

    expected_ids = set(range(355, 434))
    assert set(merged_curated.keys()) == expected_ids, (
        f"ID mismatch! Missing={expected_ids - set(merged_curated.keys())}, "
        f"Extra={set(merged_curated.keys()) - expected_ids}"
    )
    assert set(h["Ma_Khach_San"] for h in south_meta) == expected_ids

    # 4. Assemble hotel entries & validate every single field
    hotels_out = []
    errors = []
    warnings = []

    region_stats = defaultdict(lambda: {
        "total_hotels": 0,
        "hotels_with_verified_rooms": 0,
        "hotels_without_verified_rooms": 0,
        "by_status": Counter(),
        "total_verified_rooms": 0,
        "rooms_with_structured_beds": 0,
        "rooms_with_flexible_bed_groups": 0,
        "rooms_with_area_sqm": 0,
        "rooms_with_capacity": 0,
        "rooms_with_reference_price_vnd": 0,
        "family_and_group_rooms": 0,
        "family_canonical_types": 0,
    })

    overall_status = Counter()
    overall_hang = Counter()
    overall_bed_types = Counter()
    room_signatures_per_hotel = {}

    for meta in sorted(south_meta, key=lambda x: x["Ma_Khach_San"]):
        mid = meta["Ma_Khach_San"]
        db_row = db_map[mid]
        cur = merged_curated[mid]

        region = meta["region_group"]
        status = cur["room_research_status"]
        if status not in ALLOWED_STATUSES:
            errors.append(f"[{mid}] Invalid room_research_status: {status}")

        rooms = cur.get("verified_rooms", [])
        if status == "verified_official_rooms" and len(rooms) == 0:
            errors.append(f"[{mid}] status is verified_official_rooms but verified_rooms is empty!")
        if status != "verified_official_rooms" and len(rooms) > 0:
            errors.append(f"[{mid}] status is {status} but verified_rooms is non-empty ({len(rooms)})!")

        db_web = db_row.get("Website_Nguon") or meta.get("Website_Nguon")
        used_web = cur.get("official_website_used")
        best_web = used_web or db_web

        # Check URLs for forbidden OTA domains
        for url_field, url_val in [("official_website_used", used_web)]:
            if url_val:
                bad = check_forbidden_domain(url_val)
                if bad:
                    errors.append(f"[{mid}] Forbidden domain '{bad}' in {url_field}: {url_val}")

        # Validate rooms
        seen_room_names = set()
        hotel_room_sigs = []

        for idx, rm in enumerate(rooms, 1):
            rname = rm.get("room_name_official", "").strip()
            if not rname:
                errors.append(f"[{mid}] room #{idx} empty room_name_official")
            if rname.lower() in seen_room_names:
                errors.append(f"[{mid}] duplicate room_name_official '{rname}'")
            seen_room_names.add(rname.lower())

            hang = rm.get("hang_phong_chuan")
            if hang not in CANONICAL_HANG_SET:
                errors.append(f"[{mid}] room '{rname}' invalid hang_phong_chuan: {hang}")
            else:
                overall_hang[hang] += 1

            # Check source_url & metadata
            surl = rm.get("source_url")
            if not surl or not surl.startswith(("http://", "https://")):
                errors.append(f"[{mid}] room '{rname}' invalid source_url: {surl}")
            else:
                bad = check_forbidden_domain(surl)
                if bad:
                    errors.append(f"[{mid}] room '{rname}' FORBIDDEN OTA domain '{bad}' in source_url: {surl}")

            if rm.get("source_type") != "official_hotel_website":
                errors.append(f"[{mid}] room '{rname}' wrong source_type: {rm.get('source_type')}")
            if rm.get("verified_date") != "2026-12-07":
                errors.append(f"[{mid}] room '{rname}' wrong verified_date: {rm.get('verified_date')}")

            # Check area_sqm
            area = rm.get("area_sqm")
            if area is not None:
                if not isinstance(area, (int, float)) or area <= 4 or area > 2000:
                    errors.append(f"[{mid}] room '{rname}' suspicious area_sqm: {area}")

            # Check beds
            beds = rm.get("beds", [])
            group_nos = set()
            for bed in beds:
                bt = bed.get("bed_type")
                qty = bed.get("qty")
                gno = bed.get("group_no")
                if bt not in CANONICAL_BEDS_SET:
                    errors.append(f"[{mid}] room '{rname}' invalid bed_type: {bt}")
                if not isinstance(qty, int) or qty < 1 or qty > 20:
                    errors.append(f"[{mid}] room '{rname}' invalid bed qty: {qty}")
                if not isinstance(gno, int) or gno < 1 or gno > 5:
                    errors.append(f"[{mid}] room '{rname}' invalid bed group_no: {gno}")
                group_nos.add(gno)
                overall_bed_types[bt] += 1

            # Check capacity consistency
            ma = rm.get("max_adults")
            mc = rm.get("max_children")
            tc = rm.get("total_cap")
            for cname, cval in [("max_adults", ma), ("max_children", mc), ("total_cap", tc)]:
                if cval is not None:
                    if not isinstance(cval, int) or cval < 0 or cval > 30:
                        errors.append(f"[{mid}] room '{rname}' invalid {cname}: {cval}")
            if ma is not None and tc is not None and tc < ma:
                errors.append(f"[{mid}] room '{rname}' total_cap ({tc}) < max_adults ({ma})")

            # Check price integrity
            price = rm.get("reference_price_vnd")
            purl = rm.get("price_source_url")
            pdate = rm.get("price_observed_date")
            if price is not None:
                if not isinstance(price, int) or price < 50000 or price > 500000000:
                    errors.append(f"[{mid}] room '{rname}' suspicious reference_price_vnd: {price}")
                if not purl or not purl.startswith(("http://", "https://")):
                    errors.append(f"[{mid}] room '{rname}' has reference_price_vnd={price} but missing/invalid price_source_url={purl}")
                else:
                    bad = check_forbidden_domain(purl)
                    if bad:
                        errors.append(f"[{mid}] room '{rname}' forbidden OTA domain '{bad}' in price_source_url: {purl}")
                if pdate != "2026-12-07":
                    errors.append(f"[{mid}] room '{rname}' has reference_price_vnd but price_observed_date={pdate}")
            else:
                if purl is not None or pdate is not None:
                    errors.append(f"[{mid}] room '{rname}' null price but non-null price_source_url/date")

            # Verify missing_fields matches null/empty fields exactly
            expected_missing = []
            if area is None:
                expected_missing.append("area_sqm")
            if not beds:
                expected_missing.append("beds")
            if ma is None:
                expected_missing.append("max_adults")
            if mc is None:
                expected_missing.append("max_children")
            if tc is None:
                expected_missing.append("total_cap")
            if not rm.get("amenities_verified"):
                expected_missing.append("amenities_verified")
            if price is None:
                expected_missing.append("reference_price_vnd")
            if rm.get("missing_fields") != expected_missing:
                errors.append(f"[{mid}] room '{rname}' missing_fields mismatch: got {rm.get('missing_fields')} expected {expected_missing}")

            # Stats accumulation
            rs = region_stats[region]
            rs["total_verified_rooms"] += 1
            if beds:
                rs["rooms_with_structured_beds"] += 1
            if any(g >= 2 for g in group_nos):
                rs["rooms_with_flexible_bed_groups"] += 1
            if area is not None:
                rs["rooms_with_area_sqm"] += 1
            if ma is not None or tc is not None:
                rs["rooms_with_capacity"] += 1
            if price is not None:
                rs["rooms_with_reference_price_vnd"] += 1
            if is_family_or_group_room(rm):
                rs["family_and_group_rooms"] += 1
            if hang in FAMILY_GROUP_TYPES:
                rs["family_canonical_types"] += 1

            bed_sig = tuple(sorted((b["group_no"], b["bed_type"], b["qty"]) for b in beds))
            hotel_room_sigs.append((rname.lower(), hang, area, bed_sig))

        # Region & overall hotel counters
        rs = region_stats[region]
        rs["total_hotels"] += 1
        rs["by_status"][status] += 1
        overall_status[status] += 1
        if rooms:
            rs["hotels_with_verified_rooms"] += 1
            room_signatures_per_hotel[mid] = tuple(hotel_room_sigs)
        else:
            rs["hotels_without_verified_rooms"] += 1

        entry = {
            "Ma_Khach_San": mid,
            "Ten_Khach_San": db_row["Ten_Khach_San"],
            "Slug": meta["Slug"],
            "Loai_Hinh": db_row["Loai_Hinh"],
            "Khu_Vuc_Du_Lich": db_row["Khu_Vuc_Du_Lich"],
            "region_group": region,
            "Website_Chinh_Thuc": best_web,
            "official_website_db_orig": db_web,
            "official_website_used": used_web,
            "Wikidata_Qid": db_row.get("Wikidata_Qid") or meta.get("Wikidata_Qid"),
            "Osm_Ref": db_row.get("Osm_Id") or meta.get("Osm_Id"),
            "room_research_status": status,
            "status_reason": cur["status_reason"],
        }
        if cur.get("rebrand_note"):
            entry["rebrand_note"] = cur["rebrand_note"]
        entry["verified_room_count"] = len(rooms)
        entry["verified_rooms"] = rooms
        hotels_out.append(entry)

    # 5. Cross-hotel cloning check
    sig_to_hotels = defaultdict(list)
    for mid, sig in room_signatures_per_hotel.items():
        sig_to_hotels[sig].append(mid)
    for sig, mids in sig_to_hotels.items():
        if len(mids) > 1:
            errors.append(f"CLONED ROOM LIST DETECTED across hotels {mids}!")

    # 6. Build summary block
    def finalize_region_stat(rs):
        return {
            "total_hotels": rs["total_hotels"],
            "hotels_with_verified_rooms": rs["hotels_with_verified_rooms"],
            "hotels_without_verified_rooms": rs["hotels_without_verified_rooms"],
            "by_status": dict(rs["by_status"]),
            "total_verified_rooms": rs["total_verified_rooms"],
            "rooms_with_structured_beds": rs["rooms_with_structured_beds"],
            "rooms_with_flexible_bed_groups": rs["rooms_with_flexible_bed_groups"],
            "rooms_with_area_sqm": rs["rooms_with_area_sqm"],
            "rooms_with_capacity": rs["rooms_with_capacity"],
            "rooms_with_reference_price_vnd": rs["rooms_with_reference_price_vnd"],
            "family_and_group_rooms": rs["family_and_group_rooms"],
            "family_canonical_types": rs["family_canonical_types"],
        }

    region_order = ["TP. Hồ Chí Minh", "Bình Dương", "Vũng Tàu"]
    by_region_out = {r: finalize_region_stat(region_stats[r]) for r in region_order}

    totals = {
        "total_south_hotels": 79,
        "hotels_with_verified_rooms": sum(v["hotels_with_verified_rooms"] for v in by_region_out.values()),
        "hotels_without_verified_rooms": sum(v["hotels_without_verified_rooms"] for v in by_region_out.values()),
        "by_room_research_status": dict(overall_status),
        "total_verified_rooms": sum(v["total_verified_rooms"] for v in by_region_out.values()),
        "rooms_with_structured_beds": sum(v["rooms_with_structured_beds"] for v in by_region_out.values()),
        "rooms_with_flexible_bed_groups": sum(v["rooms_with_flexible_bed_groups"] for v in by_region_out.values()),
        "rooms_with_area_sqm": sum(v["rooms_with_area_sqm"] for v in by_region_out.values()),
        "rooms_with_capacity": sum(v["rooms_with_capacity"] for v in by_region_out.values()),
        "rooms_with_reference_price_vnd": sum(v["rooms_with_reference_price_vnd"] for v in by_region_out.values()),
        "family_and_group_rooms": sum(v["family_and_group_rooms"] for v in by_region_out.values()),
        "family_canonical_types": sum(v["family_canonical_types"] for v in by_region_out.values()),
        "by_hang_phong_chuan": dict(sorted(overall_hang.items(), key=lambda kv: (-kv[1], kv[0]))),
        "bed_entries_by_loai_giuong_chuan": dict(sorted(overall_bed_types.items(), key=lambda kv: (-kv[1], kv[0]))),
        "by_region": by_region_out,
    }

    manifest_out = {
        "manifest_id": "SOUTH_NEW_HOTEL_ROOMS_BC177",
        "generated_by": "bc177-w1-rooms-south (AGENT 04A — Official-Source Real Room Catalog Researcher: 79 New South Hotels)",
        "verified_date": "2026-12-07",
        "source_hotel_manifest": "evidence/bc176/03_hotel_expansion/HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json",
        "target_ma_khach_san_range": [355, 433],
        "integrity_guarantees": {
            "official_hotel_websites_only": True,
            "zero_ota_scraping": True,
            "zero_waf_or_captcha_bypass": True,
            "zero_fabricated_rooms_areas_beds_capacities_prices_inventory": True,
            "zero_cross_hotel_room_cloning": True,
            "zero_pii_emails_or_phones": True,
            "read_only_on_live_db_and_product_code": True,
        },
        "schema_mapping_notes": {
            "hang_phong_chuan_canonical_17": CANONICAL_HANG_PHONG_17,
            "hang_phong_chuan_to_live_db_enum": {
                "Single Room": "Single",
                "Double Room": "Double",
                "Twin Room": "Twin",
                "Triple Room": "Triple",
                "Quadruple Room": "Quadruple",
                "note": "All other 12 canonical values match live ql_datphongkhachsan.LOAI_PHONG.Hang_Phong_Chuan ENUM verbatim.",
            },
            "loai_giuong_chuan_codes": {
                "1": "single",
                "2": "double",
                "3": "queen",
                "4": "king",
                "5": "bunk",
                "6": "sofa_bed",
                "7": "extra_bed",
            },
            "beds_group_no_semantics": "group_no=1 represents primary beds (AND within same group_no); group_no>=2 represents mutually exclusive alternative bed configurations (OR across distinct group_no, mapping 1:1 to loai_phong_giuong.Nhom_Cau_Hinh).",
            "verified_official_rebrands_documented": [
                {"Ma_Khach_San": 365, "db_name": "Silverland Charner Hotel", "current_official_brand": "Au Lac Charner Hotel", "official_domain": "aulaccharnerhotel.com"},
                {"Ma_Khach_San": 381, "db_name": "Parkroyal Saigon", "current_official_brand": "Garden Plaza Saigon (Formerly PARKROYAL Saigon)", "official_domain": "gardenplazahotel.vn"},
                {"Ma_Khach_San": 423, "db_name": "Lan Rừng Resort & Spa Vũng Tàu", "current_official_brand": "Mercure Vung Tau (03-06 Hạ Long)", "official_domain": "all.accor.com/hotel/B738/index.en.shtml"},
                {"Ma_Khach_San": 432, "db_name": "Anoasis Resort Long Hải", "current_official_brand": "Fleur de Lys Resort & Spa Long Hai", "official_domain": "fleurdelys.vn/resort-spa-long-hai/phong-nghi/"},
            ],
        },
        "summary": totals,
        "hotels": hotels_out,
    }

    serialized = json.dumps(manifest_out, ensure_ascii=False, indent=2)

    # 7. Zero-PII Regex Scan across entire serialized JSON
    email_matches = re.findall(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}", serialized)
    if email_matches:
        errors.append(f"PII EMAIL DETECTED in output JSON: {email_matches[:5]}")

    # Phone regex: Vietnamese +84 or 0-prefixed 9-11 digits (ignoring URL paths/slugs/dates/IDs)
    phone_matches = re.findall(r"(?:\+84[\s.-]?\d{1,3}[\s.-]?\d{3,4}[\s.-]?\d{3,4}|(?<![0-9A-Za-z/_-])0[235789]\d[\s.-]?\d{3,4}[\s.-]?\d{3,4}(?![0-9]))", serialized)
    if phone_matches:
        errors.append(f"PII PHONE DETECTED in output JSON: {phone_matches[:5]}")

    # Report errors/warnings
    if errors:
        print(f"\n[VALIDATION FAILED] {len(errors)} error(s):")
        for e in errors:
            print("  ERROR:", e)
        sys.exit(1)

    with open(OUTPUT_JSON_PATH, "w", encoding="utf-8") as f:
        f.write(serialized + "\n")

    print(f"\n[VALIDATION PASSED 100%] Wrote {OUTPUT_JSON_PATH} ({len(serialized):,} bytes)")
    print("\n=== SUMMARY ===")
    print(json.dumps(totals, ensure_ascii=False, indent=2))

    # Print per-hotel compact audit table
    print("\n=== PER-HOTEL ROOM COUNTS ===")
    for h in hotels_out:
        flag = "REBRAND" if h.get("rebrand_note") else ""
        print(
            f"[{h['Ma_Khach_San']}] ({h['region_group']:15s}) rooms={h['verified_room_count']:2d} "
            f"| status={h['room_research_status']:29s} | {h['Ten_Khach_San']} {flag}"
        )


if __name__ == "__main__":
    main()
