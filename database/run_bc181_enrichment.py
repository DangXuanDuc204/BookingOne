#!/usr/bin/env python3
"""
BC181 Wave 2 Worker 3 — Verified Official Data Migration Runner & SQL Generator
Generates idempotent SQL: database/bc181_01_verified_coords_and_rooms.sql
Executes against MariaDB `ql_datphongkhachsan` inside a single transaction,
runs an idempotency re-execution check (Run #2 = 0 duplicate rows),
and writes proof JSON: evidence/bc181/05_wave2_impl/W2_DB_ENRICHMENT_PROOF_BC181.json.

Strict data integrity guardrails:
- Updates ONLY the 11/13 verified coordinates (keeps #237 and #268 untouched as estimated).
- Inserts ONLY the 10/45 verified roomless hotels (50 verified room types),
  strictly Trang_Thai='active', Trang_Thai_Mo_Ban='tham_khao',
  Gia_Tham_Khao_VND=NULL, Nguon_Xac_Minh_Du_Lieu='verified_official'.
- NEVER touches DATPHONG, NGUOIDUNG, DANHGIA, GIA_PHONG, PHONG_TON,
  QUAN_TRI_BAN_QUYEN_ANH, anh_khachsan, or anh_loai_phong.
- NEVER prints or logs database credentials.
"""

from __future__ import annotations

import argparse
import datetime
import json
import os
import re
import subprocess
import sys
import unicodedata
from pathlib import Path
from typing import Any

ROOT = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
MANIFEST_PATH = (
    ROOT
    / "evidence"
    / "bc181"
    / "03_verified_data_enrichment"
    / "VERIFIED_DATA_ENRICHMENT_MANIFEST_BC181.json"
)
SQL_OUT_PATH = ROOT / "database" / "bc181_01_verified_coords_and_rooms.sql"
PROOF_OUT_PATH = (
    ROOT / "evidence" / "bc181" / "05_wave2_impl" / "W2_DB_ENRICHMENT_PROOF_BC181.json"
)
MYSQL_BIN = Path(os.environ.get("MYSQL_BIN", r"C:\xampp\mysql\bin\mysql.exe"))
DB_NAME = "ql_datphongkhachsan"
VERIFICATION_DATE = "2026-12-08"

HANG_PHONG_MAP = {
    "standard": "Standard",
    "superior": "Superior",
    "deluxe": "Deluxe",
    "executive": "Executive",
    "suite": "Suite",
    "single": "Single",
    "double": "Double",
    "twin": "Twin",
    "triple": "Triple",
    "quadruple": "Quadruple",
    "family": "Family Room",
    "family room": "Family Room",
    "family suite": "Family Suite",
    "connecting room": "Connecting Room",
    "studio": "Studio",
    "apartment": "Apartment",
    "bungalow": "Bungalow",
    "villa": "Villa",
}

EXPECTED_UNVERIFIED_COORD_IDS = {237, 268}


def sql_escape(val: Any) -> str:
    if val is None:
        return "NULL"
    s = str(val)
    s = s.replace("\\", "\\\\").replace("'", "''").replace("\r", " ").replace("\n", " ")
    return f"'{s}'"


def slugify_room(hotel_id: int, room_name: str) -> str:
    s = room_name.replace("đ", "d").replace("Đ", "D")
    s = unicodedata.normalize("NFKD", s).encode("ascii", "ignore").decode("ascii")
    s = re.sub(r"[^a-zA-Z0-9]+", "-", s.lower()).strip("-")
    slug = f"ks-{hotel_id}-{s}"
    return slug[:180]


def format_coord(val: float) -> str:
    return f"{float(val):.6f}"


def build_coord_source_note(entry: dict[str, Any]) -> str:
    method = (entry.get("verification_method") or "").strip()
    osm_ref = (entry.get("osm_reverse_ref") or "").strip()
    prefix = f"BC181 verified ({osm_ref}): " if osm_ref else "BC181 verified: "
    note = prefix + method
    if len(note) > 160:
        note = note[:157].rstrip() + "..."
    return note


def generate_sql(manifest: dict[str, Any]) -> tuple[str, dict[str, Any]]:
    coords_all = manifest["estimated_coordinate_hotels_13"]
    verified_coords = [c for c in coords_all if c.get("status") == "VERIFIED_FOR_UPDATE"]
    unverified_coords = [c for c in coords_all if c.get("status") != "VERIFIED_FOR_UPDATE"]

    assert len(coords_all) == 13, f"Expected 13 estimated coord hotels, got {len(coords_all)}"
    assert len(verified_coords) == 11, f"Expected 11 verified coords, got {len(verified_coords)}"
    assert {c["Ma_Khach_San"] for c in unverified_coords} == EXPECTED_UNVERIFIED_COORD_IDS, (
        f"Unexpected unverified coord IDs: {[c['Ma_Khach_San'] for c in unverified_coords]}"
    )

    roomless_all = manifest["roomless_public_hotels_45"]
    verified_hotels = [
        h for h in roomless_all if h.get("status") == "VERIFIED_FOR_INSERT_THAM_KHAO"
    ]
    assert len(roomless_all) == 45, f"Expected 45 roomless hotels, got {len(roomless_all)}"
    assert len(verified_hotels) == 10, f"Expected 10 verified roomless hotels, got {len(verified_hotels)}"

    lines: list[str] = [
        "-- ============================================================================",
        "-- BC181 Wave 2 Migration 01: Verified Official Coordinates (11/13)",
        "--                            & Verified Official Room Catalogs (10/45, 50 rooms)",
        "-- Target DB : ql_datphongkhachsan (MariaDB 10.4 / InnoDB / utf8mb4_unicode_ci)",
        "-- Source    : evidence/bc181/03_verified_data_enrichment/VERIFIED_DATA_ENRICHMENT_MANIFEST_BC181.json",
        "-- Safety    : 100% TRANSACTIONAL & IDEMPOTENT (0 duplicate rows on re-run).",
        "--             - Keeps #237 & #268 untouched as Toa_Do_Uoc_Luong = 1.",
        "--             - Strictly Trang_Thai='active', Trang_Thai_Mo_Ban='tham_khao',",
        "--               Gia_Tham_Khao_VND=NULL, Nguon_Xac_Minh_Du_Lieu='verified_official'.",
        "--             - ZERO writes to DATPHONG, NGUOIDUNG, DANHGIA, GIA_PHONG, PHONG_TON,",
        "--               QUAN_TRI_BAN_QUYEN_ANH, anh_khachsan, or anh_loai_phong.",
        "-- ============================================================================",
        "",
        "SET NAMES utf8mb4;",
        "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';",
        "",
        "START TRANSACTION;",
        "",
        "-- ----------------------------------------------------------------------------",
        "-- SECTION 1: Verified Exact Coordinates (11/13 Estimated Public Hotels)",
        "--            Keeps #237 (Dien Bien) & #268 (Grand Bai Chay) untouched (est=1).",
        "-- ----------------------------------------------------------------------------",
        "",
    ]

    for c in verified_coords:
        ks_id = int(c["Ma_Khach_San"])
        assert ks_id not in EXPECTED_UNVERIFIED_COORD_IDS
        new_ll = c["new_verified_lat_lng"]
        lat_s = format_coord(new_ll["lat"])
        lng_s = format_coord(new_ll["lng"])
        osm_ref = (c.get("osm_reverse_ref") or "")[:40] or None
        source_note = build_coord_source_note(c)

        lines.extend(
            [
                f"-- KS#{ks_id}: {c['Ten_Khach_San']} (delta={c.get('delta_meters')}m, osm={osm_ref})",
                "UPDATE KHACHSAN",
                f"SET Vi_Do = {sql_escape(lat_s)},",
                f"    Kinh_Do = {sql_escape(lng_s)},",
                "    Toa_Do_Uoc_Luong = 0,",
                "    Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac',",
                f"    Nguon_Toa_Do = {sql_escape(source_note)},",
                f"    Osm_Id = COALESCE(NULLIF({sql_escape(osm_ref)}, ''), Osm_Id),",
                f"    Ngay_Xac_Minh_Toa_Do = '{VERIFICATION_DATE} 00:00:00'",
                f"WHERE Ma_Khach_San = {ks_id}",
                "  AND (",
                "      Toa_Do_Uoc_Luong <> 0",
                f"      OR COALESCE(Vi_Do, '') <> {sql_escape(lat_s)}",
                f"      OR COALESCE(Kinh_Do, '') <> {sql_escape(lng_s)}",
                "      OR COALESCE(Muc_Do_Chinh_Xac_Toa_Do, '') <> 'chinh_xac'",
                f"      OR COALESCE(Nguon_Toa_Do, '') <> {sql_escape(source_note)}",
                "  );",
                "",
            ]
        )

    lines.extend(
        [
            "-- ----------------------------------------------------------------------------",
            "-- SECTION 2: Verified Official Room Types (10/45 Roomless Public Hotels, 50 Rooms)",
            "--            Strictly tham_khao, Gia_Tham_Khao_VND = NULL, verified_official.",
            "-- ----------------------------------------------------------------------------",
            "",
        ]
    )

    total_rooms = 0
    total_beds = 0
    total_amenities = 0
    seen_slugs: set[str] = set()

    for h in verified_hotels:
        ks_id = int(h["Ma_Khach_San"])
        hotel_name = h["Ten_Khach_San"]
        rooms = h["verified_rooms"]
        lines.append(f"-- === KS#{ks_id}: {hotel_name} ({len(rooms)} verified rooms) ===")
        lines.append("")

        for idx, r in enumerate(rooms, start=1):
            total_rooms += 1
            ten = r["Ten_Loai_Phong"].strip()
            raw_hang = (r.get("Hang_Phong_Chuan") or "").strip().lower()
            assert raw_hang in HANG_PHONG_MAP, f"Unmapped Hang_Phong_Chuan: {raw_hang}"
            hang = HANG_PHONG_MAP[raw_hang]

            # Strict policy assertions
            assert r.get("Trang_Thai_Mo_Ban") == "tham_khao", f"Unauthorized mo_ban on {ten}"
            assert r.get("Gia_Tham_Khao_VND") is None, f"Fabricated price on {ten}"

            slug = slugify_room(ks_id, ten)
            if slug in seen_slugs:
                slug = f"{slug}-{idx}"
            seen_slugs.add(slug)

            mo_ta_ngan = (r.get("Mo_Ta_Ngan") or "").strip()[:500] or None
            dien_tich = r.get("Dien_Tich_M2")
            dien_tich_sql = f"{float(dien_tich):.2f}" if dien_tich is not None else "NULL"
            adults = int(r["So_Nguoi_Lon_Toi_Da"]) if r.get("So_Nguoi_Lon_Toi_Da") is not None else 2
            children = int(r["So_Tre_Em_Toi_Da"]) if r.get("So_Tre_Em_Toi_Da") is not None else 0
            total_cap = (
                int(r["Tong_Suc_Chua_Toi_Da"])
                if r.get("Tong_Suc_Chua_Toi_Da") is not None
                else adults + children
            )
            loai_giuong = (r.get("Loai_Giuong") or "").strip()[:150] or None
            url_nguon = (r.get("Url_Nguon_Thong_So") or h.get("official_source_url") or "").strip()[:500]
            assert url_nguon.startswith("http"), f"Missing official URL for KS#{ks_id} {ten}"

            lines.extend(
                [
                    f"-- Room {total_rooms}: KS#{ks_id} / {ten}",
                    "INSERT INTO LOAI_PHONG (",
                    "    Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,",
                    "    Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,",
                    "    Tong_Suc_Chua_Toi_Da, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,",
                    "    Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,",
                    "    Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,",
                    "    Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh",
                    ")",
                    "SELECT",
                    f"    {ks_id}, {sql_escape(ten)}, {sql_escape(hang)}, {sql_escape(slug)},",
                    f"    {sql_escape(mo_ta_ngan)}, {dien_tich_sql}, {adults}, {children},",
                    f"    {total_cap}, {sql_escape(loai_giuong)}, 0, NULL,",
                    "    NULL, 0, 0,",
                    f"    'active', 'tham_khao', {sql_escape(url_nguon)}, 'verified_official',",
                    f"    {sql_escape(url_nguon)}, '{VERIFICATION_DATE}', 1, 0",
                    "FROM DUAL",
                    "WHERE NOT EXISTS (",
                    "    SELECT 1 FROM LOAI_PHONG",
                    f"    WHERE Ma_Khach_San = {ks_id} AND Ten_Loai_Phong = {sql_escape(ten)}",
                    ");",
                    f"SET @bc181_lp_id = (SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = {ks_id} AND Ten_Loai_Phong = {sql_escape(ten)} ORDER BY Ma_Loai_Phong ASC LIMIT 1);",
                ]
            )

            for bed in r.get("Cau_Hinh_Giuong", []):
                total_beds += 1
                code = bed["Ma_Code"].strip().lower()
                qty = int(bed["So_Luong"])
                assert qty > 0
                lines.append(
                    "INSERT IGNORE INTO loai_phong_giuong "
                    "(Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu) "
                    f"SELECT @bc181_lp_id, 1, lg.Ma_Loai_Giuong, {qty}, '', 'BC181 official spec' "
                    f"FROM LOAI_GIUONG_CHUAN lg WHERE lg.Ma_Code = {sql_escape(code)} AND @bc181_lp_id IS NOT NULL;"
                )

            tn_ids = sorted({int(x) for x in r.get("Tien_Nghi_IDs", [])})
            if tn_ids:
                total_amenities += len(tn_ids)
                vals = ", ".join(f"(@bc181_lp_id, {tid})" for tid in tn_ids)
                lines.append(
                    f"INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES {vals};"
                )
            lines.append("")

    assert total_rooms == 50, f"Expected 50 verified rooms, got {total_rooms}"

    lines.extend(
        [
            "COMMIT;",
            "",
            "SELECT 'bc181_01_verified_coords_and_rooms_done' AS migration_status;",
            "",
        ]
    )

    stats = {
        "verified_coord_updates": len(verified_coords),
        "unverified_coords_kept_estimated": sorted(EXPECTED_UNVERIFIED_COORD_IDS),
        "verified_roomless_hotels": len(verified_hotels),
        "verified_room_types": total_rooms,
        "verified_bed_rows": total_beds,
        "verified_amenity_links": total_amenities,
    }
    return "\n".join(lines), stats


def run_mysql(sql_text: str, readonly: bool = False) -> str:
    user = os.environ.get("DB_USER", "root")
    pwd = os.environ.get("DB_PASS", "")
    cmd = [
        str(MYSQL_BIN),
        f"-u{user}",
        "--default-character-set=utf8mb4",
        "-N",
        "-B",
        "-D",
        DB_NAME,
    ]
    if pwd:
        cmd.append(f"-p{pwd}")
    if readonly:
        sql_text = "SET SESSION TRANSACTION READ ONLY;\n" + sql_text
    proc = subprocess.run(
        cmd,
        input=sql_text,
        capture_output=True,
        text=True,
        encoding="utf-8",
        check=False,
    )
    if proc.returncode != 0:
        # Never echo command line (could contain credentials)
        raise RuntimeError(f"MySQL execution failed (rc={proc.returncode}): {proc.stderr.strip()}")
    return proc.stdout.strip()


def snapshot_metrics() -> dict[str, Any]:
    q = """
    SELECT 'KHACHSAN_PUBLIC_TOTAL', COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0
    UNION ALL SELECT 'COORDS_EXACT_PUBLIC', COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 0
    UNION ALL SELECT 'COORDS_EST_PUBLIC', COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1
    UNION ALL SELECT 'ROOMED_PUBLIC', COUNT(DISTINCT k.Ma_Khach_San) FROM KHACHSAN k INNER JOIN LOAI_PHONG lp ON lp.Ma_Khach_San = k.Ma_Khach_San WHERE k.Trang_Thai IN ('active','reference') AND k.An_Danh_Muc_Chinh = 0
    UNION ALL SELECT 'ROOMLESS_PUBLIC', COUNT(*) FROM KHACHSAN k LEFT JOIN LOAI_PHONG lp ON lp.Ma_Khach_San = k.Ma_Khach_San WHERE k.Trang_Thai IN ('active','reference') AND k.An_Danh_Muc_Chinh = 0 AND lp.Ma_Loai_Phong IS NULL
    UNION ALL SELECT 'LOAI_PHONG_TOTAL', COUNT(*) FROM LOAI_PHONG
    UNION ALL SELECT 'LOAI_PHONG_THAM_KHAO', COUNT(*) FROM LOAI_PHONG WHERE Trang_Thai_Mo_Ban = 'tham_khao'
    UNION ALL SELECT 'LOAI_PHONG_MO_BAN', COUNT(*) FROM LOAI_PHONG WHERE Trang_Thai_Mo_Ban = 'mo_ban'
    UNION ALL SELECT 'LOAI_PHONG_VERIFIED_OFFICIAL', COUNT(*) FROM LOAI_PHONG WHERE Nguon_Xac_Minh_Du_Lieu = 'verified_official'
    UNION ALL SELECT 'LOAI_PHONG_GIUONG_TOTAL', COUNT(*) FROM loai_phong_giuong
    UNION ALL SELECT 'LOAI_PHONG_TIENNGHI_TOTAL', COUNT(*) FROM LOAI_PHONG_TIENNGHI
    UNION ALL SELECT 'DATPHONG', COUNT(*) FROM DATPHONG
    UNION ALL SELECT 'NGUOIDUNG', COUNT(*) FROM NGUOIDUNG
    UNION ALL SELECT 'DANHGIA', COUNT(*) FROM DANHGIA
    UNION ALL SELECT 'GIA_PHONG', COUNT(*) FROM GIA_PHONG
    UNION ALL SELECT 'PHONG_TON', COUNT(*) FROM PHONG_TON
    UNION ALL SELECT 'QUAN_TRI_BAN_QUYEN_ANH', COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
    UNION ALL SELECT 'ANH_KHACHSAN', COUNT(*) FROM anh_khachsan
    UNION ALL SELECT 'ANH_LOAI_PHONG', COUNT(*) FROM anh_loai_phong;
    """
    out = run_mysql(q, readonly=True)
    metrics: dict[str, int] = {}
    for line in out.splitlines():
        if not line.strip():
            continue
        k, v = line.split("\t", 1)
        metrics[k] = int(v)

    est_q = """
    SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do
    FROM KHACHSAN
    WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1
    ORDER BY Ma_Khach_San;
    """
    est_rows = []
    for line in run_mysql(est_q, readonly=True).splitlines():
        if not line.strip():
            continue
        parts = line.split("\t")
        est_rows.append(
            {
                "Ma_Khach_San": int(parts[0]),
                "Ten_Khach_San": parts[1],
                "Vi_Do": parts[2],
                "Kinh_Do": parts[3],
                "Toa_Do_Uoc_Luong": int(parts[4]),
                "Muc_Do_Chinh_Xac_Toa_Do": parts[5],
            }
        )

    key_coords_q = """
    SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Osm_Id, Nguon_Toa_Do
    FROM KHACHSAN
    WHERE Ma_Khach_San IN (237, 244, 246, 249, 256, 257, 259, 265, 266, 268, 270, 272, 276)
    ORDER BY Ma_Khach_San;
    """
    coord_audit = []
    for line in run_mysql(key_coords_q, readonly=True).splitlines():
        if not line.strip():
            continue
        parts = line.split("\t")
        coord_audit.append(
            {
                "Ma_Khach_San": int(parts[0]),
                "Ten_Khach_San": parts[1],
                "Vi_Do": parts[2],
                "Kinh_Do": parts[3],
                "Toa_Do_Uoc_Luong": int(parts[4]),
                "Muc_Do_Chinh_Xac_Toa_Do": parts[5],
                "Osm_Id": parts[6] if len(parts) > 6 else None,
                "Nguon_Toa_Do": parts[7] if len(parts) > 7 else None,
            }
        )

    new_rooms_q = """
    SELECT lp.Ma_Khach_San,
           COUNT(*) AS room_cnt,
           SUM(CASE WHEN lp.Trang_Thai_Mo_Ban = 'tham_khao' THEN 1 ELSE 0 END) AS tham_khao_cnt,
           SUM(CASE WHEN lp.Trang_Thai_Mo_Ban = 'mo_ban' THEN 1 ELSE 0 END) AS mo_ban_cnt,
           SUM(CASE WHEN lp.Gia_Tham_Khao_VND IS NOT NULL THEN 1 ELSE 0 END) AS non_null_price_cnt,
           SUM(CASE WHEN lp.Trang_Thai = 'active' THEN 1 ELSE 0 END) AS active_cnt,
           SUM(CASE WHEN lp.Nguon_Xac_Minh_Du_Lieu = 'verified_official' THEN 1 ELSE 0 END) AS verified_official_cnt
    FROM LOAI_PHONG lp
    WHERE lp.Ma_Khach_San IN (362, 371, 421, 435, 460, 493, 494, 505, 507, 517)
    GROUP BY lp.Ma_Khach_San
    ORDER BY lp.Ma_Khach_San;
    """
    new_rooms_by_hotel = []
    for line in run_mysql(new_rooms_q, readonly=True).splitlines():
        if not line.strip():
            continue
        parts = line.split("\t")
        new_rooms_by_hotel.append(
            {
                "Ma_Khach_San": int(parts[0]),
                "room_cnt": int(parts[1]),
                "tham_khao_cnt": int(parts[2]),
                "mo_ban_cnt": int(parts[3]),
                "non_null_price_cnt": int(parts[4]),
                "active_cnt": int(parts[5]),
                "verified_official_cnt": int(parts[6]),
            }
        )

    return {
        "counts": metrics,
        "remaining_estimated_public_hotels": est_rows,
        "coord_13_audit": coord_audit,
        "target_10_hotels_rooms": new_rooms_by_hotel,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="BC181 Verified Data Enrichment Migration Runner")
    parser.add_argument(
        "--generate-only",
        action="store_true",
        help="Only generate database/bc181_01_verified_coords_and_rooms.sql without executing",
    )
    args = parser.parse_args()

    manifest = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))
    sql_text, gen_stats = generate_sql(manifest)
    SQL_OUT_PATH.parent.mkdir(parents=True, exist_ok=True)
    SQL_OUT_PATH.write_text(sql_text, encoding="utf-8", newline="\n")
    print(f"[OK] Generated {SQL_OUT_PATH} ({len(sql_text)} bytes): {json.dumps(gen_stats)}")

    if args.generate_only:
        return 0

    before = snapshot_metrics()
    print(f"[BEFORE] counts={json.dumps(before['counts'])}")

    # Run #1: Apply migration inside transaction
    out_run1 = run_mysql(sql_text, readonly=False)
    after_run1 = snapshot_metrics()
    print(f"[RUN 1] status={out_run1} counts={json.dumps(after_run1['counts'])}")

    # Run #2: Idempotency verification (must produce zero duplicates / identical counts)
    out_run2 = run_mysql(sql_text, readonly=False)
    after_run2 = snapshot_metrics()
    print(f"[RUN 2] status={out_run2} counts={json.dumps(after_run2['counts'])}")

    idempotent_pass = after_run1["counts"] == after_run2["counts"]
    c = after_run2["counts"]
    b = before["counts"]

    # Strict verification assertions
    checks = {
        "exact_coords_294_of_296": c["COORDS_EXACT_PUBLIC"] == 294 and c["KHACHSAN_PUBLIC_TOTAL"] == 296,
        "est_coords_2_of_296_only_237_268": (
            c["COORDS_EST_PUBLIC"] == 2
            and {r["Ma_Khach_San"] for r in after_run2["remaining_estimated_public_hotels"]} == {237, 268}
        ),
        "target_257_and_265_verified_exact": all(
            r["Toa_Do_Uoc_Luong"] == 0 and r["Muc_Do_Chinh_Xac_Toa_Do"] == "chinh_xac"
            for r in after_run2["coord_13_audit"]
            if r["Ma_Khach_San"] in (257, 265)
        ),
        "roomed_public_261_of_296": c["ROOMED_PUBLIC"] == 261 and c["ROOMLESS_PUBLIC"] == 35,
        "loai_phong_total_1313": c["LOAI_PHONG_TOTAL"] == 1313,
        "zero_unauthorized_mo_ban": (
            c["LOAI_PHONG_MO_BAN"] == b["LOAI_PHONG_MO_BAN"]
            and all(r["mo_ban_cnt"] == 0 for r in after_run2["target_10_hotels_rooms"])
        ),
        "zero_fabricated_prices": all(
            r["non_null_price_cnt"] == 0 for r in after_run2["target_10_hotels_rooms"]
        ),
        "all_50_rooms_tham_khao_active_verified": (
            sum(r["room_cnt"] for r in after_run2["target_10_hotels_rooms"]) == 50
            and sum(r["tham_khao_cnt"] for r in after_run2["target_10_hotels_rooms"]) == 50
            and sum(r["active_cnt"] for r in after_run2["target_10_hotels_rooms"]) == 50
            and sum(r["verified_official_cnt"] for r in after_run2["target_10_hotels_rooms"]) == 50
        ),
        "idempotent_rerun_zero_duplicates": idempotent_pass,
        "protected_tables_untouched": (
            c["DATPHONG"] == 140
            and c["NGUOIDUNG"] == 14
            and c["DANHGIA"] == 120
            and c["GIA_PHONG"] == b["GIA_PHONG"]
            and c["PHONG_TON"] == b["PHONG_TON"]
            and c["QUAN_TRI_BAN_QUYEN_ANH"] == b["QUAN_TRI_BAN_QUYEN_ANH"]
            and c["ANH_KHACHSAN"] == b["ANH_KHACHSAN"]
            and c["ANH_LOAI_PHONG"] == b["ANH_LOAI_PHONG"]
        ),
    }

    all_pass = all(checks.values())
    proof = {
        "campaign": "BC181",
        "worker": "bc181-w2-db-enrich",
        "executed_at_utc": datetime.datetime.now(datetime.timezone.utc).isoformat(),
        "source_manifest": str(MANIFEST_PATH),
        "migration_sql": str(SQL_OUT_PATH),
        "runner_script": str(Path(__file__).resolve()),
        "generation_summary": gen_stats,
        "photo_policy_note": (
            "Skipped QUAN_TRI_BAN_QUYEN_ANH / anh_khachsan / anh_loai_phong writes "
            "(manifest contains no downloadable photo entries; preserves 100% 3-way parity intact)."
        ),
        "schema_alignment_notes": {
            "KHACHSAN.Muc_Do_Chinh_Xac_Toa_Do": "Mapped to valid MariaDB ENUM value 'chinh_xac' (source details recorded in Nguon_Toa_Do & Osm_Id).",
            "LOAI_PHONG.Trang_Thai": "Uses valid MariaDB ENUM value 'active' (schema ENUM is 'pending','active','inactive').",
            "LOAI_PHONG.Nguon_Xac_Minh_Du_Lieu": "Mapped to valid MariaDB ENUM value 'verified_official' (official source URL recorded in Url_Nguon_Thong_So & Nguon_Du_Lieu).",
            "LOAI_PHONG.Hang_Phong_Chuan": "Mapped lowercase manifest values to exact MariaDB ENUM values (e.g. 'deluxe'->'Deluxe', 'family'->'Family Room').",
        },
        "before_migration": before["counts"],
        "after_run1": after_run1["counts"],
        "after_run2_idempotency": after_run2["counts"],
        "deltas_before_to_after": {
            k: after_run2["counts"][k] - before["counts"][k] for k in before["counts"]
        },
        "computed_ratios": {
            "exact_coords_public_pct": round(
                100.0 * c["COORDS_EXACT_PUBLIC"] / c["KHACHSAN_PUBLIC_TOTAL"], 2
            ),
            "roomed_public_pct": round(
                100.0 * c["ROOMED_PUBLIC"] / c["KHACHSAN_PUBLIC_TOTAL"], 2
            ),
        },
        "remaining_estimated_public_hotels": after_run2["remaining_estimated_public_hotels"],
        "coord_13_audit": after_run2["coord_13_audit"],
        "target_10_hotels_rooms": after_run2["target_10_hotels_rooms"],
        "verification_checks": checks,
        "overall_status": "PASS" if all_pass else "FAIL",
    }

    PROOF_OUT_PATH.parent.mkdir(parents=True, exist_ok=True)
    PROOF_OUT_PATH.write_text(
        json.dumps(proof, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    print(f"[PROOF] Wrote {PROOF_OUT_PATH} -> overall_status={proof['overall_status']}")
    for k, v in checks.items():
        print(f"  [{'PASS' if v else 'FAIL'}] {k}")

    return 0 if all_pass else 1


if __name__ == "__main__":
    sys.exit(main())
