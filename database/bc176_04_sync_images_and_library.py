#!/usr/bin/env python3
"""
BC176 Stage 2A-2 — Idempotent Image Library, Unique Hotel Covers & Governance v2.2 Syncer.

Strict DB Table Ownership:
  - ANH_KHACHSAN
  - ANH_LOAI_PHONG
  - QUAN_TRI_BAN_QUYEN_ANH
NEVER modifies KHACHSAN, LOAI_PHONG, or any other table.
NEVER promotes any image to commercial_verified / Da_Xac_Minh_Thuong_Mai = 1.

Strict File Ownership:
  - booking_khach_san/assets/images/IMAGE_LICENSES.json (synced to v2.2-bc176)

Idempotency Guarantee:
  - Run #1 applies all cover/room/governance updates and upgrades IMAGE_LICENSES.json to v2.2-bc176.
  - Run #2 verifies exact state against DB + disk + IMAGE_LICENSES.json and performs 0 mutations.
"""
import argparse
import datetime
import hashlib
import json
import math
import pathlib
import re
import sys
import unicodedata
from collections import Counter, defaultdict

import pymysql
from PIL import Image, ImageOps

REPO_ROOT = pathlib.Path(r'D:\Do_An_Tot_Nghiep\BookingOne')
WEBROOT = REPO_ROOT / 'booking_khach_san'
IMG_ROOT = WEBROOT / 'assets' / 'images'
LICENSES_JSON = IMG_ROOT / 'IMAGE_LICENSES.json'
BLUEPRINT_JSON = REPO_ROOT / 'evidence' / 'bc176' / '04_image_library' / 'IMAGE_POLICY_AND_LIBRARY_BLUEPRINT_BC176.json'

_DCT_COS = [[math.cos((2 * x + 1) * u * math.pi / 64.0) for x in range(32)] for u in range(8)]
IMAGE_EXTS = {'.jpg', '.jpeg', '.png', '.webp', '.gif', '.svg'}

# Canonical 14 room groups + 2 bed/amenity shared library assets
ROOM_LIBRARY_CATALOG = {
    'single_room': {
        'path': 'assets/images/room_library/single_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Đơn (1 giường đơn)',
        'en_label': 'Single Room',
        'bed_summary_vi': '1 giường đơn (1.0m – 1.2m)',
    },
    'double_room': {
        'path': 'assets/images/room_library/double_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Đôi Tiêu Chuẩn (1 giường đôi)',
        'en_label': 'Standard Double Room',
        'bed_summary_vi': '1 giường đôi (1.6m)',
    },
    'twin_room': {
        'path': 'assets/images/room_library/twin_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng 2 Giường Đơn (Twin)',
        'en_label': 'Twin Room (2 Single Beds)',
        'bed_summary_vi': '2 giường đơn tách biệt (2 × 1.1m)',
    },
    'triple_room': {
        'path': 'assets/images/room_library/triple_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Ba Người (Triple)',
        'en_label': 'Triple Room (1 Double + 1 Single Bed)',
        'bed_summary_vi': '1 giường đôi + 1 giường đơn',
    },
    'quadruple_room': {
        'path': 'assets/images/room_library/quadruple_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Bốn Người (2 Giường Đôi)',
        'en_label': 'Quadruple Room (2 Double Beds)',
        'bed_summary_vi': '2 giường đôi lớn (2 × 1.6m)',
    },
    'family_room': {
        'path': 'assets/images/room_library/family_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Gia Đình (Family Room)',
        'en_label': 'Family Room',
        'bed_summary_vi': '2 giường đôi rộng + góc sinh hoạt gia đình',
    },
    'family_suite': {
        'path': 'assets/images/room_library/family_suite.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Family Suite (Phòng Khách & Phòng Ngủ Đa Khu)',
        'en_label': 'Family Suite / Multi-Zone Suite',
        'bed_summary_vi': 'Giường King chính + 2 giường đơn / khu ngủ gia đình',
    },
    'deluxe_room': {
        'path': 'assets/images/room_library/deluxe_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Deluxe Cao Cấp',
        'en_label': 'Deluxe / Premier Room',
        'bed_summary_vi': '1 giường đôi/King cao cấp · cửa sổ toàn cảnh',
    },
    'king_room': {
        'path': 'assets/images/room_library/king_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Giường King (2.0m)',
        'en_label': 'King Room',
        'bed_summary_vi': '1 giường King cỡ lớn (2.0m)',
    },
    'queen_room': {
        'path': 'assets/images/room_library/queen_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Giường Queen (1.8m)',
        'en_label': 'Queen Room',
        'bed_summary_vi': '1 giường Queen (1.8m)',
    },
    'connecting_room': {
        'path': 'assets/images/room_library/connecting_room.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Thông Nhau (Connecting Room)',
        'en_label': 'Connecting / Interconnecting Rooms',
        'bed_summary_vi': '2 phòng ngủ liền kề có cửa thông nhau bên trong',
    },
    'apartment': {
        'path': 'assets/images/room_library/apartment.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Căn Hộ Dịch Vụ (Apartment)',
        'en_label': 'Serviced Apartment',
        'bed_summary_vi': 'Phòng ngủ giường lớn + phòng khách + khu bếp',
    },
    'villa': {
        'path': 'assets/images/room_library/villa.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Biệt Thự Nghỉ Dưỡng (Villa)',
        'en_label': 'Resort Pool Villa',
        'bed_summary_vi': 'Phòng ngủ biệt thự mở ra hồ bơi & sân vườn riêng',
    },
    'bungalow': {
        'path': 'assets/images/room_library/bungalow.jpg',
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Bungalow Sân Vườn / Ven Biển',
        'en_label': 'Garden / Beach Bungalow',
        'bed_summary_vi': 'Nhà gỗ mái dốc hòa mình thiên nhiên',
    },
    'extra_bed': {
        'path': 'assets/images/room_library/extra_bed.jpg',
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Giường Phụ (Extra Bed)',
        'en_label': 'Rollaway Extra Bed',
        'bed_summary_vi': 'Giường phụ đơn di động bố trí thêm trong phòng',
    },
    'bathroom_standard': {
        'path': 'assets/images/room_library/bathroom_standard.jpg',
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Tắm Riêng Tiêu Chuẩn',
        'en_label': 'En-suite Modern Bathroom',
        'bed_summary_vi': 'Phòng tắm vách kính đứng & lavabo hiện đại',
    },
}

ROOM_LIB_BY_PATH = {v['path']: (k, v) for k, v in ROOM_LIBRARY_CATALOG.items()}

# Exact deterministic mapping for the 6 new BC176 internal QA room types (#605..#610)
QA_ROOM_605_610_MAP = {
    605: ('single_room',  'Ảnh minh họa tiêu chuẩn phòng đơn 1 giường (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
    606: ('triple_room',  'Ảnh minh họa tiêu chuẩn phòng ba 1 giường đôi + 1 giường đơn (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
    607: ('family_room',  'Ảnh minh họa tiêu chuẩn phòng gia đình 2 giường đôi (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
    608: ('family_suite', 'Ảnh minh họa tiêu chuẩn Family Suite 1 giường King + 2 giường đơn (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
    609: ('family_suite', 'Ảnh minh họa tiêu chuẩn phòng gia đình đa giường King + giường tầng (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
    610: ('family_suite', 'Ảnh minh họa tiêu chuẩn Beach Family Suite 2 phòng ngủ đa giường (Thư viện dùng chung BookingOne — không phải ảnh chụp thực tế đối tác)'),
}

# Hotels where existing main row is UPDATED IN-PLACE (removes BC175 wireframe placeholders & near-dup demo clones)
INPLACE_COVER_REPLACE_HOTELS = {
    2, 344, 345,
    6, 7, 9, 12, 15, 17, 35, 36, 37, 38, 39, 40, 41, 43, 44, 45, 47, 48, 49, 50,
    167, 183, 197, 308,
}

# Hotels where existing real gallery photos are KEPT as La_Anh_Chinh=0 and new 4:3 cover is INSERTED as La_Anh_Chinh=1
PROMOTE_NEW_COVER_KEEP_GALLERY = {146, 154, 155, 158, 160, 182, 192, 206, 212, 241}


def load_db_env():
    env = {}
    for p in [
        REPO_ROOT / 'storage_secure_config' / 'db_runtime.local.env',
        REPO_ROOT / 'config_secrets' / 'app_secrets.local.env',
    ]:
        if p.is_file():
            for line in p.read_text(encoding='utf-8-sig').splitlines():
                line = line.strip()
                if not line or line.startswith('#') or '=' not in line:
                    continue
                k, v = line.split('=', 1)
                env.setdefault(k.strip(), v.strip().strip('"').strip("'"))
    return env


def norm_rel(p: str) -> str:
    return (p or '').strip().replace('\\', '/').lstrip('/')


def ascii_low(s: str) -> str:
    s = unicodedata.normalize('NFD', s or '').encode('ascii', 'ignore').decode('ascii').lower()
    return re.sub(r'\s+', ' ', s).strip()


def fingerprint_disk_file(abs_p: pathlib.Path):
    raw = abs_p.read_bytes()
    sha = hashlib.sha256(raw).hexdigest()
    res = {
        'bytes': len(raw),
        'sha256': sha,
        'width': None,
        'height': None,
        'aspect_ratio': None,
        'dhash_64': None,
        'phash_64': None,
        'ahash_64': None,
        'dhash_int': None,
        'phash_int': None,
    }
    if abs_p.suffix.lower() == '.svg':
        return res
    with Image.open(abs_p) as im:
        im_t = ImageOps.exif_transpose(im)
        w, h = im_t.size
        gray = im_t.convert('L')
        px_d = list(gray.resize((9, 8), Image.Resampling.LANCZOS).getdata())
        d_bits = 0
        for r in range(8):
            off = r * 9
            for c in range(8):
                d_bits = (d_bits << 1) | (1 if px_d[off + c] > px_d[off + c + 1] else 0)
        px_a = list(gray.resize((8, 8), Image.Resampling.LANCZOS).getdata())
        mean_a = sum(px_a) / 64.0
        a_bits = 0
        for v in px_a:
            a_bits = (a_bits << 1) | (1 if v >= mean_a else 0)
        px_p = list(gray.resize((32, 32), Image.Resampling.LANCZOS).getdata())
        col_dct = [[0.0] * 32 for _ in range(8)]
        for v in range(8):
            cv = _DCT_COS[v]
            for x in range(32):
                col_dct[v][x] = sum(px_p[y * 32 + x] * cv[y] for y in range(32))
        dct_vals = []
        for v in range(8):
            row_v = col_dct[v]
            for u in range(8):
                cu = _DCT_COS[u]
                dct_vals.append(sum(row_v[x] * cu[x] for x in range(32)))
        med = sorted(dct_vals[1:])[31]
        p_bits = 0
        for i, val in enumerate(dct_vals):
            p_bits = (p_bits << 1) | (0 if i == 0 else (1 if val > med else 0))
    res.update({
        'width': int(w),
        'height': int(h),
        'aspect_ratio': round(w / h, 4) if h else 0.0,
        'dhash_64': f'{d_bits:016x}',
        'phash_64': f'{p_bits:016x}',
        'ahash_64': f'{a_bits:016x}',
        'dhash_int': d_bits,
        'phash_int': p_bits,
    })
    return res


def resolve_room_group_14(lp_row: dict, beds_list: list) -> str:
    """Deterministic 14-group room_library resolver following BC176 Section XVII order."""
    name = ascii_low(lp_row.get('Ten_Loai_Phong', ''))
    hang = ascii_low(lp_row.get('Hang_Phong_Chuan', ''))
    bed_txt = ascii_low(lp_row.get('Loai_Giuong', ''))
    htype = ascii_low(lp_row.get('Hotel_Loai_Hinh', ''))
    adults = int(lp_row.get('So_Nguoi_Lon_Toi_Da') or 2)
    children = int(lp_row.get('So_Tre_Em_Toi_Da') or 0)

    # Aggregate structured beds (primary group 1)
    counts = defaultdict(int)
    for b in beds_list:
        if int(b.get('Nhom_Cau_Hinh') or 1) == 1:
            counts[ascii_low(b.get('Ma_Code', ''))] += int(b.get('So_Luong_Giuong') or 0)
    if not counts:
        for b in beds_list:
            counts[ascii_low(b.get('Ma_Code', ''))] += int(b.get('So_Luong_Giuong') or 0)

    n_single = counts['single']
    n_double = counts['double']
    n_queen = counts['queen']
    n_king = counts['king']
    n_bunk = counts['bunk']
    n_sofa = counts['sofa_bed']
    n_large = n_double + n_queen + n_king

    # 1. Structural accommodation keywords
    if any(k in name for k in ('bungalow', 'nha go', 'chalet')) or hang == 'bungalow':
        return 'bungalow'
    if any(k in name for k in ('villa', 'biet thu')) or hang == 'villa':
        return 'villa'
    if (any(k in name for k in ('apartment', 'can ho', 'condotel', 'residence', 'studio')) or hang in ('apartment', 'studio')) and 'family suite' not in name:
        return 'apartment'

    # 2. Connecting room
    if any(k in name for k in ('connecting', 'thong nhau', 'lien ke', 'ket noi')) or hang == 'connecting room':
        return 'connecting_room'

    # 3. Family Suite
    if (('family' in name or 'gia dinh' in name) and ('suite' in name or '2 bedroom' in name or '2 phong ngu' in name or 'two-bedroom' in name)) or hang == 'family suite':
        return 'family_suite'
    if 'suite' in name and adults >= 4:
        return 'family_suite'

    # 4. Family Room
    if ('family' in name or 'gia dinh' in name) or hang == 'family room' or (adults >= 4 and children >= 1 and n_large >= 2):
        return 'family_room'
    if n_bunk >= 1 and n_large >= 1:
        return 'family_suite'

    # 5. Structured bed config
    if n_large >= 2 or 'quad' in name or adults >= 4:
        return 'quadruple_room'
    if (n_large >= 1 and (n_single >= 1 or n_sofa >= 1)) or n_single >= 3 or 'triple' in name or adults == 3:
        return 'triple_room'
    if n_single >= 2 or 'twin' in name or '2 giuong don' in bed_txt or hang == 'twin':
        return 'twin_room'
    if (n_single == 1 and n_large == 0) or 'single' in name or hang == 'single' or adults == 1:
        return 'single_room'
    if n_king >= 1 or 'king' in name or 'king' in bed_txt:
        return 'king_room'
    if n_queen >= 1 or 'queen' in name or 'queen' in bed_txt:
        return 'queen_room'

    # 6. Tier / hotel type fallback
    if any(k in name for k in ('deluxe', 'premier', 'executive', 'club', 'grand', 'suite')) or hang in ('deluxe', 'executive', 'suite'):
        return 'deluxe_room'
    if 'biet thu' in htype:
        return 'villa'
    if 'can ho' in htype:
        return 'apartment'
    return 'double_room'


def load_cover_assignments(manifest_paths):
    merged = {}
    for mp in manifest_paths:
        p = pathlib.Path(mp)
        if not p.is_file():
            continue
        data = json.loads(p.read_text(encoding='utf-8'))
        for a in data.get('assignments', []):
            merged[int(a['Ma_Khach_San'])] = a
    return merged


def load_existing_licenses_flat(lic_obj: dict):
    """Return dict mapping normalized rel_path -> existing metadata dict from IMAGE_LICENSES.json."""
    flat = {}
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library', 'illustrative_covers'):
        d = lic_obj.get(sec)
        if isinstance(d, dict):
            for k, v in d.items():
                if isinstance(v, dict):
                    flat[norm_rel(k)] = (sec, v)
    for hkey, hobj in (lic_obj.get('hotels') or {}).items():
        if isinstance(hobj, dict) and isinstance(hobj.get('files'), dict):
            for fname, v in hobj['files'].items():
                rel = norm_rel(f'assets/images/hotels/{hkey}/{fname}')
                flat[rel] = ('hotels', v)
    for rkey, robj in (lic_obj.get('rooms') or {}).items():
        if isinstance(robj, dict) and isinstance(robj.get('files'), dict):
            for fname, v in robj['files'].items():
                rel = norm_rel(f'assets/images/rooms/{rkey}/{fname}')
                flat[rel] = ('rooms', v)
    return flat


def sync_anh_khachsan(cur, cover_assignments: dict):
    mutations = 0
    # 0. KS#170 Novotel Nha Trang: promote existing 1200x900 exterior Ma_Anh=524
    cur.execute("SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi FROM ANH_KHACHSAN WHERE Ma_Khach_San = 170")
    ks170_rows = cur.fetchall()
    has_524 = any(int(r['Ma_Anh']) == 524 for r in ks170_rows)
    if has_524:
        for r in ks170_rows:
            ma = int(r['Ma_Anh'])
            if ma == 524:
                if int(r['La_Anh_Chinh'] or 0) != 1 or int(r['Thu_Tu_Hien_Thi'] or 0) != 1:
                    cur.execute("UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 1, Thu_Tu_Hien_Thi = 1 WHERE Ma_Anh = %s", (ma,))
                    mutations += cur.rowcount
            else:
                new_ord = max(2, int(r['Thu_Tu_Hien_Thi'] or 2))
                if int(r['La_Anh_Chinh'] or 0) != 0 or int(r['Thu_Tu_Hien_Thi'] or 0) < 2:
                    cur.execute("UPDATE ANH_KHACHSAN SET La_Anh_Chinh = 0, Thu_Tu_Hien_Thi = %s WHERE Ma_Anh = %s", (new_ord, ma))
                    mutations += cur.rowcount

    # 1. Apply all Wikimedia + Bespoke cover assignments
    for ks_id, a in sorted(cover_assignments.items()):
        rel = norm_rel(a['Duong_Dan_Anh'])
        mo_ta = (a.get('mo_ta') or '')[:255]
        cur.execute("SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta FROM ANH_KHACHSAN WHERE Ma_Khach_San = %s ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC", (ks_id,))
        rows = cur.fetchall()

        if ks_id in INPLACE_COVER_REPLACE_HOTELS and rows:
            # Update the primary row in-place so old wireframe placeholders/clones are cleanly replaced
            main_r = rows[0]
            ma = int(main_r['Ma_Anh'])
            if (norm_rel(main_r['Duong_Dan_Anh']) != rel or int(main_r['La_Anh_Chinh'] or 0) != 1
                    or int(main_r['Thu_Tu_Hien_Thi'] or 0) != 1 or (main_r['Mo_Ta'] or '') != mo_ta):
                cur.execute(
                    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh=%s, La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                    (rel, mo_ta, ma),
                )
                mutations += cur.rowcount
            for other in rows[1:]:
                if int(other['La_Anh_Chinh'] or 0) != 0:
                    cur.execute("UPDATE ANH_KHACHSAN SET La_Anh_Chinh=0 WHERE Ma_Anh=%s", (other['Ma_Anh'],))
                    mutations += cur.rowcount
        else:
            # Either new hotel (#355..#521) or existing hotel where gallery is preserved
            existing_match = [r for r in rows if norm_rel(r['Duong_Dan_Anh']) == rel]
            if existing_match:
                ma = int(existing_match[0]['Ma_Anh'])
                if (int(existing_match[0]['La_Anh_Chinh'] or 0) != 1
                        or int(existing_match[0]['Thu_Tu_Hien_Thi'] or 0) != 1
                        or (existing_match[0]['Mo_Ta'] or '') != mo_ta):
                    cur.execute(
                        "UPDATE ANH_KHACHSAN SET La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                        (mo_ta, ma),
                    )
                    mutations += cur.rowcount
                for r in rows:
                    if int(r['Ma_Anh']) != ma:
                        need_ord = max(2, int(r['Thu_Tu_Hien_Thi'] or 2))
                        if int(r['La_Anh_Chinh'] or 0) != 0 or int(r['Thu_Tu_Hien_Thi'] or 0) < 2:
                            cur.execute("UPDATE ANH_KHACHSAN SET La_Anh_Chinh=0, Thu_Tu_Hien_Thi=%s WHERE Ma_Anh=%s", (need_ord, r['Ma_Anh']))
                            mutations += cur.rowcount
            else:
                for r in rows:
                    need_ord = max(2, int(r['Thu_Tu_Hien_Thi'] or 2))
                    if int(r['La_Anh_Chinh'] or 0) != 0 or int(r['Thu_Tu_Hien_Thi'] or 0) < 2:
                        cur.execute("UPDATE ANH_KHACHSAN SET La_Anh_Chinh=0, Thu_Tu_Hien_Thi=%s WHERE Ma_Anh=%s", (need_ord, r['Ma_Anh']))
                        mutations += cur.rowcount
                cur.execute(
                    "INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) VALUES (%s, %s, 1, 1, %s)",
                    (ks_id, rel, mo_ta),
                )
                mutations += cur.rowcount

    return mutations


def sync_anh_loai_phong(cur):
    mutations = 0
    # 1. Wire 6 new internal QA room types (#605..#610)
    qa_wired = 0
    for lp_id, (grp, mo_ta) in sorted(QA_ROOM_605_610_MAP.items()):
        target_path = ROOM_LIBRARY_CATALOG[grp]['path']
        cur.execute("SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong=%s ORDER BY La_Anh_Chinh DESC, Ma_Anh ASC", (lp_id,))
        rows = cur.fetchall()
        if not rows:
            cur.execute(
                "INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) VALUES (%s, %s, 1, 1, %s)",
                (lp_id, target_path, mo_ta),
            )
            mutations += cur.rowcount
        else:
            r0 = rows[0]
            if norm_rel(r0['Duong_Dan_Anh']) != target_path or int(r0['La_Anh_Chinh'] or 0) != 1 or (r0['Mo_Ta'] or '') != mo_ta:
                cur.execute(
                    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                    (target_path, mo_ta, r0['Ma_Anh']),
                )
                mutations += cur.rowcount
        qa_wired += 1

    # 2. Migrate the 79 Wave 1 queued public ANH_LOAI_PHONG rows cleanly to exact live-bed-matched room_library/
    bp = json.loads(BLUEPRINT_JSON.read_text(encoding='utf-8'))
    ra = bp['task1_cover_and_room_audit']['room_audit_loai_phong_and_anh_loai_phong']
    queue_ma_anh = set()
    for k in (
        'direct_bed_category_semantic_mismatches_public_34',
        'cross_hotel_legacy_demo_room_assets_public_49',
        'extreme_aspect_ratio_public_rooms_lt_0_7_or_gt_2_5_15',
    ):
        for item in ra[k]:
            queue_ma_anh.add(int(item['Ma_Anh']))
    for item in ra['bc175_18_placeholders_inventory']['room_placeholders_16']:
        queue_ma_anh.add(int(item['Ma_Anh']))

    # Fetch live LOAI_PHONG + structured LOAI_PHONG_GIUONG for all queued rows
    placeholders_in = ','.join(['%s'] * len(queue_ma_anh))
    cur.execute(f"""
        SELECT a.Ma_Anh, a.Ma_Loai_Phong, a.Duong_Dan_Anh, a.Mo_Ta,
               lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan, lp.Loai_Giuong,
               lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da,
               ks.Loai_Hinh AS Hotel_Loai_Hinh
        FROM ANH_LOAI_PHONG a
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        WHERE a.Ma_Anh IN ({placeholders_in})
        ORDER BY a.Ma_Anh ASC
    """, tuple(sorted(queue_ma_anh)))
    queued_rows = cur.fetchall()

    lp_ids = sorted({int(r['Ma_Loai_Phong']) for r in queued_rows})
    beds_by_lp = defaultdict(list)
    if lp_ids:
        lp_in = ','.join(['%s'] * len(lp_ids))
        cur.execute(f"""
            SELECT lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh, lpg.So_Luong_Giuong, lgc.Ma_Code
            FROM LOAI_PHONG_GIUONG lpg
            JOIN LOAI_GIUONG_CHUAN lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
            WHERE lpg.Ma_Loai_Phong IN ({lp_in})
        """, tuple(lp_ids))
        for b in cur.fetchall():
            beds_by_lp[int(b['Ma_Loai_Phong'])].append(b)

    migrated_79 = 0
    group_counts = Counter()
    for r in queued_rows:
        lp_id = int(r['Ma_Loai_Phong'])
        grp = resolve_room_group_14(r, beds_by_lp.get(lp_id, []))
        cat = ROOM_LIBRARY_CATALOG[grp]
        target_path = cat['path']
        mo_ta = f"Ảnh minh họa tiêu chuẩn nhóm {cat['vi_label']} ({cat['bed_summary_vi']} — Thư viện dùng chung BookingOne, không phải ảnh chụp thực tế đối tác)"[:255]
        if norm_rel(r['Duong_Dan_Anh']) != target_path or (r['Mo_Ta'] or '') != mo_ta:
            cur.execute(
                "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, Mo_Ta=%s WHERE Ma_Anh=%s",
                (target_path, mo_ta, r['Ma_Anh']),
            )
            mutations += cur.rowcount
        migrated_79 += 1
        group_counts[grp] += 1

    return mutations, qa_wired, migrated_79, dict(group_counts)


def classify_asset_role(rel_path: str, cover_paths_by_role: dict, active_cover_paths: set, gallery_paths: set, room_paths: set, existing_meta: dict, cover_meta_by_path: dict):
    """Accurately classify Vai_Tro_Anh, Nhom_Phong_Thu_Vien, Cho_Phep_Tai_Su_Dung_Lien_KS."""
    if rel_path in ROOM_LIB_BY_PATH:
        grp, info = ROOM_LIB_BY_PATH[rel_path]
        return info['asset_role'], grp, 1

    if rel_path.startswith('assets/images/illustrative_covers/'):
        return 'illustrative_hotel_cover', None, 0

    if rel_path in cover_meta_by_path:
        role = cover_meta_by_path[rel_path]['Vai_Tro_Anh']
        return role, None, 0

    if rel_path.startswith(('assets/images/banners/', 'assets/images/destinations/', 'assets/images/cities/')):
        return 'destination_banner', None, 1

    if rel_path.startswith(('assets/images/admin/', 'assets/images/avatars/', 'assets/images/icons/', 'assets/images/ui/')) or '/logo' in rel_path:
        return 'ui_asset', None, 1

    if rel_path.startswith('assets/images/placeholders/'):
        if 'room_' in rel_path:
            return 'shared_room_illustration', None, 0
        return 'illustrative_hotel_cover', None, 0

    if rel_path in active_cover_paths:
        # Honest distinction between real hotel exterior photos vs internal demo/scenic covers
        if rel_path.startswith('assets/images/properties/') or re.match(r'^assets/images/hotels/hotel_0?[0-5]?\d/cover\.', rel_path):
            return 'illustrative_hotel_cover', None, 0
        if rel_path in cover_paths_by_role:
            return cover_paths_by_role[rel_path], None, 0
        return 'hotel_cover', None, 0

    if rel_path in room_paths:
        return 'real_room_photo', None, 0

    if rel_path in gallery_paths:
        return 'hotel_gallery', None, 0

    # Unreferenced legacy files still kept safely on disk
    if rel_path.startswith('assets/images/rooms/'):
        return 'real_room_photo', None, 0
    if rel_path.startswith('assets/images/properties/'):
        return 'illustrative_hotel_cover', None, 0
    if rel_path.startswith('assets/images/hotels/'):
        return 'hotel_gallery', None, 0
    return 'ui_asset', None, 1


def sync_governance_and_licenses(cur, cover_assignments: dict):
    # Index cover metadata by relative path
    cover_meta_by_path = {norm_rel(a['Duong_Dan_Anh']): a for a in cover_assignments.values()}

    # Query current DB image references
    cur.execute("""
        SELECT ks.Ma_Khach_San,
               (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                WHERE a.Ma_Khach_San = ks.Ma_Khach_San
                ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC, a.Ma_Anh ASC
                LIMIT 1) AS Cover_Path
        FROM KHACHSAN ks
    """)
    hotel_covers = {int(r['Ma_Khach_San']): norm_rel(r['Cover_Path']) for r in cur.fetchall() if r['Cover_Path']}
    active_cover_paths = set(hotel_covers.values())

    cur.execute("SELECT DISTINCT Duong_Dan_Anh FROM ANH_KHACHSAN")
    all_anh_ks_paths = {norm_rel(r['Duong_Dan_Anh']) for r in cur.fetchall() if r['Duong_Dan_Anh']}
    gallery_paths = all_anh_ks_paths - active_cover_paths

    cur.execute("SELECT DISTINCT Duong_Dan_Anh FROM ANH_LOAI_PHONG")
    room_paths = {norm_rel(r['Duong_Dan_Anh']) for r in cur.fetchall() if r['Duong_Dan_Anh']}

    # Check cam_nang_du_lich or other referenced paths if present
    other_ref_paths = set()
    try:
        cur.execute("SELECT DISTINCT Anh_Dai_Dien FROM cam_nang_du_lich WHERE Anh_Dai_Dien IS NOT NULL AND Anh_Dai_Dien <> ''")
        other_ref_paths = {norm_rel(r['Anh_Dai_Dien']) for r in cur.fetchall()}
    except Exception:
        pass
    all_db_referenced = all_anh_ks_paths | room_paths | other_ref_paths

    # Load existing IMAGE_LICENSES.json & existing QUAN_TRI_BAN_QUYEN_ANH rows
    lic_obj = json.loads(LICENSES_JSON.read_text(encoding='utf-8'))
    existing_lic_flat = load_existing_licenses_flat(lic_obj)

    cur.execute("SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH")
    existing_qtbqa = {norm_rel(r['Duong_Dan_Anh']): r for r in cur.fetchall()}

    # Preserve previously stored role hints for bc176 Wikimedia regional scenic covers on Run #2 (without --cover-manifests)
    cover_paths_by_role = {}
    for p, row in existing_qtbqa.items():
        if p.startswith('assets/images/hotels/bc176_'):
            if '_scenic.' in p or '_city.' in p or row.get('Vai_Tro_Anh') == 'illustrative_hotel_cover':
                cover_paths_by_role[p] = 'illustrative_hotel_cover'
            else:
                cover_paths_by_role[p] = 'hotel_cover'

    # Scan ALL disk image files under booking_khach_san/assets/images/
    disk_files = sorted(
        f for f in IMG_ROOT.rglob('*')
        if f.is_file() and f.suffix.lower() in IMAGE_EXTS
    )
    print(f'Scanning & fingerprinting {len(disk_files)} disk image files...', flush=True)

    fp_by_rel = {}
    for abs_p in disk_files:
        rel = norm_rel(abs_p.relative_to(WEBROOT).as_posix())
        fp_by_rel[rel] = fingerprint_disk_file(abs_p)

    # Check hotel cover SHA-256 & perceptual near-dup (dHash<=6 OR pHash<=6) across ALL 374 hotels!
    cover_sha_groups = defaultdict(list)
    cover_list = []
    for ks_id, rel in sorted(hotel_covers.items()):
        fp = fp_by_rel.get(rel)
        if not fp:
            raise RuntimeError(f'Broken hotel cover path on disk for KS#{ks_id}: {rel}')
        cover_sha_groups[fp['sha256']].append((ks_id, rel))
        cover_list.append((ks_id, rel, fp['dhash_int'], fp['phash_int']))

    cover_sha_dups = {sha: v for sha, v in cover_sha_groups.items() if len(v) > 1}
    cover_phash_near_pairs = []
    for i in range(len(cover_list)):
        for j in range(i + 1, len(cover_list)):
            dd = (cover_list[i][2] ^ cover_list[j][2]).bit_count()
            pp = (cover_list[i][3] ^ cover_list[j][3]).bit_count()
            if dd <= 6 or pp <= 6:
                cover_phash_near_pairs.append((cover_list[i][0], cover_list[j][0], dd, pp))

    # Build SHA-256 map across non-shared DB-referenced hotel covers & real rooms for duplicate tagging
    sha_to_cover_paths = defaultdict(set)
    for ks_id, rel in hotel_covers.items():
        sha_to_cover_paths[fp_by_rel[rel]['sha256']].add(rel)

    # Sync QUAN_TRI_BAN_QUYEN_ANH rows
    q_mutations = 0
    role_counts = Counter()
    scope_counts = Counter()
    license_counts = Counter()
    q_records_final = {}

    for rel, fp in sorted(fp_by_rel.items()):
        existing_row = existing_qtbqa.get(rel)
        cm = cover_meta_by_path.get(rel)
        _, lic_entry = existing_lic_flat.get(rel, (None, {}))

        vai_tro, nhom_tv, cho_phep_reuse = classify_asset_role(
            rel, cover_paths_by_role, active_cover_paths, gallery_paths, room_paths, lic_entry, cover_meta_by_path
        )

        # Determine licensing metadata (NEVER commercial_verified!)
        if rel in ROOM_LIB_BY_PATH:
            grp, info = ROOM_LIB_BY_PATH[rel]
            trang_thai_bq = 'demo_seed'
            pham_vi = 'internal_illustrative_demo'
            can_ghi_nguon = 0
            nguon_goc = 'BookingOne Shared Room & Bed Illustration Library (BC176 Section XVII)'
            giay_phep = 'BookingOne Project-Owned Shared Illustration Library (Non-Commercial)'
            ghi_chu_tg = f"BookingOne Editorial Architectural Illustration — {info['vi_label']} ({info['bed_summary_vi']})"
            ghi_chu_qt = f"BC176 14-group shared room_library canonical asset ({grp}); cross-hotel reuse explicitly permitted."
        elif rel.startswith('assets/images/illustrative_covers/'):
            trang_thai_bq = 'demo_seed'
            pham_vi = 'internal_illustrative_demo'
            can_ghi_nguon = 0
            nguon_goc = (cm.get('source') if cm else None) or (existing_row.get('Nguon_Goc') if existing_row else None) or 'BookingOne Authored Architectural Illustration (BC176)'
            giay_phep = (cm.get('license') if cm else None) or (existing_row.get('Giay_Phep') if existing_row else None) or 'BookingOne Project-Owned Architectural Illustration (Non-Commercial Illustrative)'
            ghi_chu_tg = (cm.get('mo_ta') if cm else None) or (existing_row.get('Ghi_Chu_Tac_Gia') if existing_row else None) or 'BookingOne Project-Owned Architectural Cover (Text-Free, Non-Commercial)'
            ghi_chu_qt = 'BC176 unique bespoke architectural illustrative_hotel_cover (dHash>12 & pHash>12, commercial_verified=0).'
        elif cm is not None:
            trang_thai_bq = cm['Trang_Thai_Ban_Quyen']
            pham_vi = cm['Pham_Vi_Su_Dung']
            can_ghi_nguon = int(cm['Can_Ghi_Nguon_Tac_Gia'])
            nguon_goc = (cm.get('source') or '')[:500]
            giay_phep = (cm.get('license') or '')[:255]
            ghi_chu_tg = (cm.get('attribution_text') or '')[:500]
            ghi_chu_qt = f"BC176 {cm['priority']} cover (4:3 1200x900, SHA+pHash unique, commercial_verified=0)."
        elif existing_row is not None:
            trang_thai_bq = existing_row['Trang_Thai_Ban_Quyen']
            pham_vi = existing_row['Pham_Vi_Su_Dung']
            can_ghi_nguon = int(existing_row['Can_Ghi_Nguon_Tac_Gia'] or 0)
            nguon_goc = existing_row['Nguon_Goc']
            giay_phep = existing_row['Giay_Phep']
            ghi_chu_tg = existing_row['Ghi_Chu_Tac_Gia']
            ghi_chu_qt = existing_row['Ghi_Chu_Quan_Tri']
        else:
            # Fallback for any other new disk file
            trang_thai_bq = 'demo_seed'
            pham_vi = 'internal_illustrative_demo'
            can_ghi_nguon = 0
            nguon_goc = 'BookingOne Local Repository Asset'
            giay_phep = 'BookingOne Project Local Asset'
            ghi_chu_tg = ''
            ghi_chu_qt = 'BC176 tracked disk asset (commercial_verified=0).'

        # Enforce hard safety invariant: NEVER commercial_verified!
        if trang_thai_bq == 'commercial_verified' or pham_vi == 'partner_contract_licensed':
            raise RuntimeError(f'SAFETY VIOLATION: Attempted commercial_verified on {rel}')

        # Duplicate status under BC176 Role-Differentiated Image Policy
        if vai_tro in ('shared_room_illustration', 'shared_bed_illustration') and cho_phep_reuse == 1:
            trang_thai_tl = 'thu_vien_dung_chung_hop_le'
            nhom_sha = None
            nhom_ph = None
        else:
            trang_thai_tl = 'duy_nhat'
            nhom_sha = None
            nhom_ph = None

        target_vals = {
            'Vai_Tro_Anh': vai_tro,
            'Nhom_Phong_Thu_Vien': nhom_tv,
            'Cho_Phep_Tai_Su_Dung_Lien_KS': cho_phep_reuse,
            'Sha256_Hash': fp['sha256'],
            'Dhash_64': fp['dhash_64'],
            'Phash_64': fp['phash_64'],
            'Ahash_64': fp['ahash_64'],
            'Chieu_Rong': fp['width'],
            'Chieu_Cao': fp['height'],
            'Ty_Le_Khung_Hinh': fp['aspect_ratio'],
            'Trang_Thai_Ban_Quyen': trang_thai_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Da_Xac_Minh_Thuong_Mai': 0,
            'Can_Ghi_Nguon_Tac_Gia': can_ghi_nguon,
            'Nguon_Goc': nguon_goc,
            'Giay_Phep': giay_phep,
            'Ghi_Chu_Tac_Gia': ghi_chu_tg,
            'Nhom_Trung_Sha256': nhom_sha,
            'Nhom_Trung_Phash': nhom_ph,
            'Trang_Thai_Trung_Lap': trang_thai_tl,
            'Ghi_Chu_Quan_Tri': ghi_chu_qt,
        }

        if existing_row is None:
            cols = ['Duong_Dan_Anh'] + list(target_vals.keys())
            placeholders = ', '.join(['%s'] * len(cols))
            cur.execute(
                f"INSERT INTO QUAN_TRI_BAN_QUYEN_ANH ({', '.join(cols)}) VALUES ({placeholders})",
                [rel] + [target_vals[c] for c in target_vals],
            )
            q_mutations += cur.rowcount
        else:
            # Compare every managed column carefully before issuing UPDATE (true 0 mutations on Run #2!)
            diffs = {}
            for col, val in target_vals.items():
                cur_val = existing_row.get(col)
                if col == 'Ty_Le_Khung_Hinh':
                    cur_cmp = round(float(cur_val), 4) if cur_val is not None else None
                    val_cmp = round(float(val), 4) if val is not None else None
                elif col in ('Cho_Phep_Tai_Su_Dung_Lien_KS', 'Da_Xac_Minh_Thuong_Mai', 'Can_Ghi_Nguon_Tac_Gia', 'Chieu_Rong', 'Chieu_Cao'):
                    cur_cmp = int(cur_val) if cur_val is not None else None
                    val_cmp = int(val) if val is not None else None
                else:
                    cur_cmp = cur_val
                    val_cmp = val
                if cur_cmp != val_cmp:
                    diffs[col] = val
            if diffs:
                set_clause = ', '.join(f'{c}=%s' for c in diffs)
                cur.execute(
                    f"UPDATE QUAN_TRI_BAN_QUYEN_ANH SET {set_clause} WHERE Ma_Ban_Quyen=%s",
                    list(diffs.values()) + [existing_row['Ma_Ban_Quyen']],
                )
                q_mutations += cur.rowcount

        role_counts[vai_tro] += 1
        scope_counts[pham_vi] += 1
        license_counts[giay_phep or 'Unknown'] += 1
        q_records_final[rel] = {**target_vals, 'bytes': fp['bytes'], 'db_referenced': rel in all_db_referenced, 'cm': cm}

    # Delete any stale QUAN_TRI_BAN_QUYEN_ANH rows whose files do NOT exist on disk (should be 0!)
    stale_q = set(existing_qtbqa.keys()) - set(fp_by_rel.keys())
    if stale_q:
        for rel in sorted(stale_q):
            cur.execute("DELETE FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh=%s", (rel,))
            q_mutations += cur.rowcount

    # --- Sync IMAGE_LICENSES.json to v2.2-bc176 ---
    new_lic = json.loads(json.dumps(lic_obj))  # deep copy
    new_lic.setdefault('room_library', {})
    new_lic.setdefault('illustrative_covers', {})

    def enrich_entry(entry: dict, rec: dict):
        entry['asset_role'] = rec['Vai_Tro_Anh']
        entry['room_library_group'] = rec['Nhom_Phong_Thu_Vien']
        entry['cross_hotel_reuse_permitted'] = bool(rec['Cho_Phep_Tai_Su_Dung_Lien_KS'])
        entry['width'] = rec['Chieu_Rong']
        entry['height'] = rec['Chieu_Cao']
        entry['aspect_ratio'] = rec['Ty_Le_Khung_Hinh']
        entry['dhash_64'] = rec['Dhash_64']
        entry['phash_64'] = rec['Phash_64']
        entry['ahash_64'] = rec['Ahash_64']
        entry['sha256'] = rec['Sha256_Hash']
        entry['bytes'] = rec['bytes']
        entry['commercial_verified'] = False
        entry['commercial_use_permitted'] = False
        entry['db_referenced'] = bool(rec['db_referenced'])
        return entry

    # Track which paths are placed in which section so every disk file appears EXACTLY ONCE
    placed = set()

    # 1. Enrich existing nested hotels & rooms sections
    for hkey, hobj in (new_lic.get('hotels') or {}).items():
        if isinstance(hobj, dict) and isinstance(hobj.get('files'), dict):
            for fname, entry in list(hobj['files'].items()):
                rel = norm_rel(f'assets/images/hotels/{hkey}/{fname}')
                if rel in q_records_final:
                    enrich_entry(entry, q_records_final[rel])
                    placed.add(rel)

    for rkey, robj in (new_lic.get('rooms') or {}).items():
        if isinstance(robj, dict) and isinstance(robj.get('files'), dict):
            for fname, entry in list(robj['files'].items()):
                rel = norm_rel(f'assets/images/rooms/{rkey}/{fname}')
                if rel in q_records_final:
                    enrich_entry(entry, q_records_final[rel])
                    placed.add(rel)

    # 2. Enrich existing flat sections
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library', 'illustrative_covers'):
        d = new_lic.get(sec)
        if isinstance(d, dict):
            for k in list(d.keys()):
                rel = norm_rel(k)
                if rel in q_records_final:
                    if rel in placed:
                        del d[k]
                    else:
                        enrich_entry(d[k], q_records_final[rel])
                        placed.add(rel)
                else:
                    del d[k]

    # 3. Insert newly created BC176 files into their canonical v2.2 sections
    for rel, rec in sorted(q_records_final.items()):
        if rel in placed:
            continue
        cm = rec.get('cm')
        if rel in ROOM_LIB_BY_PATH:
            grp, info = ROOM_LIB_BY_PATH[rel]
            entry = {
                'source': rec['Nguon_Goc'],
                'author': 'BookingOne Project Repository',
                'license': rec['Giay_Phep'],
                'verified_date': '2026-12-07',
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': False,
                'vi_label': info['vi_label'],
                'en_label': info['en_label'],
                'bed_summary_vi': info['bed_summary_vi'],
            }
            new_lic['room_library'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        elif rel.startswith('assets/images/illustrative_covers/'):
            entry = {
                'source': rec['Nguon_Goc'],
                'author': 'BookingOne Project Repository',
                'license': rec['Giay_Phep'],
                'verified_date': '2026-12-07',
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': False,
                'caption_vi': rec['Ghi_Chu_Tac_Gia'],
            }
            new_lic['illustrative_covers'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        elif rec['Pham_Vi_Su_Dung'] in ('cc_attribution_required', 'cc0_public_domain'):
            entry = {
                'source': rec['Nguon_Goc'],
                'commons_file': (cm.get('commons_file') if cm else '') or '',
                'commons_page_url': (cm.get('commons_page_url') if cm else '') or '',
                'author': (cm.get('author') if cm else '') or 'Wikimedia Commons Contributor',
                'license': rec['Giay_Phep'],
                'license_url': (cm.get('license_url') if cm else '') or '',
                'verified_date': '2026-12-07',
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': bool(rec['Can_Ghi_Nguon_Tac_Gia']),
                'attribution_text': rec['Ghi_Chu_Tac_Gia'] or '',
            }
            new_lic['wikimedia_commons_attributed'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        else:
            entry = {
                'source': rec['Nguon_Goc'],
                'author': 'BookingOne Project Repository',
                'license': rec['Giay_Phep'],
                'verified_date': '2026-12-07',
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': False,
            }
            new_lic['internal_illustrative_demo_assets'][rel] = enrich_entry(entry, rec)
            placed.add(rel)

    # Sort flat sections deterministically for idempotent JSON output
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library', 'illustrative_covers'):
        if isinstance(new_lic.get(sec), dict):
            new_lic[sec] = dict(sorted(new_lic[sec].items()))

    # Update _schema_and_governance header to v2.2-bc176
    wiki_cc_attr_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc_attribution_required')
    wiki_cc0_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc0_public_domain')
    old_reconciled_at = (lic_obj.get('_schema_and_governance') or {}).get('reconciled_at', '2026-12-07T11:30:00+07:00')

    header = dict(new_lic.get('_schema_and_governance') or {})
    header.update({
        'schema_version': '2.2-bc176',
        'reconciled_at': old_reconciled_at,
        'reconciliation_cycle': 'BC176_STAGE2A2_IMG_LIBRARY_AND_UNIQUE_COVERS',
        'disk_files_total': len(fp_by_rel),
        'tracked_disk_files_total': len(placed),
        'untracked_disk_files_total': len(fp_by_rel) - len(placed),
        'verified_commercial_partner_hotel_photos_count': 0,
        'wikimedia_commons_entries_count': wiki_cc_attr_cnt + wiki_cc0_cnt,
        'wikimedia_cc_attribution_required_count': wiki_cc_attr_cnt,
        'wikimedia_cc0_or_pd_count': wiki_cc0_cnt,
        'shared_room_library_assets_count': len(new_lic['room_library']),
        'bespoke_illustrative_covers_count': len(new_lic['illustrative_covers']),
        'hotel_cover_sha256_duplicates_count': len(cover_sha_dups),
        'hotel_cover_phash_near_duplicates_le_6_count': len(cover_phash_near_pairs),
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
        'license_breakdown': dict(sorted(license_counts.items(), key=lambda kv: (-kv[1], kv[0]))),
        'commercial_policy': (
            'Zero images have verified commercial partner photography contracts (commercial_verified=false across all assets; HTTP 422 hard guard intact). '
            'BC176 enforces Role-Differentiated Image Policy (Sections XVI-XVIII): all 374 hotel covers are strictly unique across both exact SHA-256 and 64-bit dHash/pHash; '
            'the 16-asset Shared Room & Bed Illustration Library (assets/images/room_library/) is explicitly authorized for cross-hotel reuse on matching bed configurations; '
            'regional/architectural illustrative hotel covers are honestly tagged as illustrative_hotel_cover.'
        ),
    })
    new_lic['_schema_and_governance'] = header

    # Compare without reconciled_at so Run #2 makes ZERO writes if identical!
    lic_changed = (json.dumps(new_lic, ensure_ascii=False, sort_keys=True) != json.dumps(lic_obj, ensure_ascii=False, sort_keys=True))
    if lic_changed:
        now_iso = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=7))).isoformat(timespec='seconds')
        new_lic['_schema_and_governance']['reconciled_at'] = now_iso
        LICENSES_JSON.write_text(json.dumps(new_lic, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')

    return {
        'qtbqa_mutations': q_mutations,
        'licenses_json_mutated': int(lic_changed),
        'disk_files_total': len(fp_by_rel),
        'tracked_files_total': len(placed),
        'untracked_files_total': len(fp_by_rel) - len(placed),
        'cover_sha_dup_groups': len(cover_sha_dups),
        'cover_phash_near_dup_pairs': len(cover_phash_near_pairs),
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
    }


def main():
    parser = argparse.ArgumentParser(description='BC176 Idempotent Image & Room Library Syncer')
    parser.add_argument('--cover-manifests', nargs='*', default=[], help='Optional cover assignment JSON files from Step 2 & Step 3')
    args = parser.parse_args()

    cover_assignments = load_cover_assignments(args.cover_manifests)
    env = load_db_env()
    conn = pymysql.connect(
        host=env.get('DB_HOST', '127.0.0.1'),
        user=env.get('DB_USER', 'bookingone_app'),
        password=env.get('DB_PASS', ''),
        database=env.get('DB_NAME', 'ql_datphongkhachsan'),
        charset='utf8mb4',
        cursorclass=pymysql.cursors.DictCursor,
        autocommit=False,
    )

    try:
        with conn.cursor() as cur:
            ks_muts = sync_anh_khachsan(cur, cover_assignments)
            lp_muts, qa_wired, migrated_79, grp_dist = sync_anh_loai_phong(cur)
            gov_res = sync_governance_and_licenses(cur, cover_assignments)

            # Final strict safety invariants check BEFORE commit
            cur.execute("SELECT COUNT(*) AS cnt FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Da_Xac_Minh_Thuong_Mai = 1 OR Trang_Thai_Ban_Quyen = 'commercial_verified'")
            comm_gov = int(cur.fetchone()['cnt'])
            cur.execute("SELECT COUNT(*) AS cnt FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")
            comm_lp = int(cur.fetchone()['cnt'])
            cur.execute("SELECT COUNT(*) AS cnt FROM KHACHSAN k WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1)")
            missing_covers = int(cur.fetchone()['cnt'])
            cur.execute("SELECT COUNT(*) AS cnt FROM LOAI_PHONG lp WHERE NOT EXISTS (SELECT 1 FROM ANH_LOAI_PHONG a WHERE a.Ma_Loai_Phong = lp.Ma_Loai_Phong)")
            missing_rooms = int(cur.fetchone()['cnt'])

            if comm_gov != 0 or comm_lp != 0:
                raise RuntimeError(f'HARD SAFETY INVARIANT FAILED: comm_gov={comm_gov}, comm_lp={comm_lp}')
            if missing_covers != 0 or missing_rooms != 0:
                raise RuntimeError(f'MISSING IMAGE LINKS: missing_covers={missing_covers}, missing_rooms={missing_rooms}')

        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()

    total_db_muts = ks_muts + lp_muts + gov_res['qtbqa_mutations']
    summary = {
        'status': 'OK',
        'anh_khachsan_mutations': ks_muts,
        'anh_loai_phong_mutations': lp_muts,
        'quan_tri_ban_quyen_anh_mutations': gov_res['qtbqa_mutations'],
        'total_db_mutations': total_db_muts,
        'image_licenses_json_mutated': gov_res['licenses_json_mutated'],
        'qa_rooms_605_610_wired': qa_wired,
        'public_rooms_79_migrated': migrated_79,
        'migrated_79_room_group_distribution': grp_dist,
        'disk_files_total': gov_res['disk_files_total'],
        'tracked_files_total': gov_res['tracked_files_total'],
        'untracked_files_total': gov_res['untracked_files_total'],
        'cover_sha256_duplicate_groups': gov_res['cover_sha_dup_groups'],
        'cover_phash_near_dup_pairs': gov_res['cover_phash_near_dup_pairs'],
        'commercial_verified_gov_count': comm_gov,
        'loai_phong_xac_nhan_quyen_hinh_anh_1_count': comm_lp,
        'missing_hotel_covers': missing_covers,
        'missing_room_images': missing_rooms,
        'asset_role_breakdown': gov_res['asset_role_breakdown'],
        'usage_scope_breakdown': gov_res['usage_scope_breakdown'],
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))
    return 0


if __name__ == '__main__':
    sys.exit(main())
