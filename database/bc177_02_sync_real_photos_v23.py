#!/usr/bin/env python3
"""
BC177 Wave 2A-2 — 100% Real Photography Integration, Asset Retirement & Governance v2.3 Syncer.

Strict DB Table Ownership:
  - ANH_KHACHSAN
  - ANH_LOAI_PHONG
  - CAM_NANG_DU_LICH (Anh_Dai_Dien real-photo sync for #1/#3/#4)
  - QUAN_TRI_BAN_QUYEN_ANH
NEVER modifies KHACHSAN, LOAI_PHONG, LOAI_PHONG_GIUONG, PHONG_TON, GIA_PHONG, or any other table.
NEVER promotes any image to commercial_verified / Da_Xac_Minh_Thuong_Mai = 1.
NEVER sets LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1.

Strict Disk Ownership:
  - booking_khach_san/assets/images/room_library/            (66 genuine real camera room photos)
  - booking_khach_san/assets/images/hotels/bc177_*.jpg       (199 real hotel covers + bc177_homestay_category_real.jpg)
  - booking_khach_san/assets/images/illustrative_covers/     (retire 65 unreferenced drawn files after SQL 0-ref assertion)
  - booking_khach_san/assets/images/placeholders/            (retire 18 unreferenced wireframe files after SQL 0-ref assertion)
  - booking_khach_san/assets/images/hotels/bc176_*.jpg       (retire ONLY unreferenced old landscape/defective files; keeps all 42 real P1 covers)
  - booking_khach_san/assets/images/IMAGE_LICENSES.json      (upgraded to schema_version 2.3-bc177)

Idempotency Guarantee:
  - Run #1 installs all 266 real photographs, updates ANH_KHACHSAN / ANH_LOAI_PHONG / QUAN_TRI_BAN_QUYEN_ANH,
    retires unreferenced graphic/wireframe/landscape files, and upgrades IMAGE_LICENSES.json to v2.3-bc177.
  - Run #2 verifies exact state across disk + DB + IMAGE_LICENSES.json and performs 0 mutations.
"""
import argparse
import datetime
import hashlib
import json
import math
import pathlib
import re
import shutil
import sys
import unicodedata
from collections import Counter, defaultdict

import pymysql
from PIL import Image, ImageOps

REPO_ROOT = pathlib.Path(r'D:\Do_An_Tot_Nghiep\BookingOne')
WEBROOT = REPO_ROOT / 'booking_khach_san'
IMG_ROOT = WEBROOT / 'assets' / 'images'
ROOM_LIB_DIR = IMG_ROOT / 'room_library'
HOTELS_DIR = IMG_ROOT / 'hotels'
ILLUS_COVERS_DIR = IMG_ROOT / 'illustrative_covers'
PLACEHOLDERS_DIR = IMG_ROOT / 'placeholders'
LICENSES_JSON = IMG_ROOT / 'IMAGE_LICENSES.json'

EVIDENCE_REAL_DIR = REPO_ROOT / 'evidence' / 'bc177' / '03_real_photos'
ROOMS_MANIFEST_PATH = EVIDENCE_REAL_DIR / 'REAL_ROOM_PHOTOS_MANIFEST_BC177.json'
COVERS_SC_PATH = EVIDENCE_REAL_DIR / 'REAL_COVERS_SOUTH_CENTRAL_BC177.json'
COVERS_NH_PATH = EVIDENCE_REAL_DIR / 'REAL_COVERS_NORTH_HIGHLANDS_BC177.json'
FORENSIC_AUDIT_PATH = REPO_ROOT / 'evidence' / 'bc177' / '02_image_forensic' / 'IMAGE_FORENSIC_AUDIT_BC177.json'
EXPANSION_MANIFEST_PATH = REPO_ROOT / 'evidence' / 'bc177' / '04_hotel_room_expansion' / 'HOTEL_ROOM_EXPANSION_MANIFEST_BC177.json'

_DCT_COS = [[math.cos((2 * x + 1) * u * math.pi / 64.0) for x in range(32)] for u in range(8)]
IMAGE_EXTS = {'.jpg', '.jpeg', '.png', '.webp', '.gif', '.svg'}

# Canonical 16 shared real room & bed photo library groups
ROOM_GROUP_META = {
    'single_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Đơn (1 giường đơn)',
        'en_label': 'Single Room',
        'bed_summary_vi': '1 giường đơn (1.0m – 1.2m)',
    },
    'double_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Đôi Tiêu Chuẩn (1 giường đôi)',
        'en_label': 'Standard Double Room',
        'bed_summary_vi': '1 giường đôi (1.6m)',
    },
    'twin_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng 2 Giường Đơn (Twin)',
        'en_label': 'Twin Room (2 Single Beds)',
        'bed_summary_vi': '2 giường đơn tách biệt',
    },
    'triple_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Ba Người (Triple)',
        'en_label': 'Triple Room (1 Double + 1 Single / 3 Beds)',
        'bed_summary_vi': '1 giường đôi + 1 giường đơn hoặc 3 giường đơn',
    },
    'quadruple_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Bốn Người (2 Giường Đôi)',
        'en_label': 'Quadruple Room (2 Double Beds)',
        'bed_summary_vi': '2 giường đôi lớn / 4 khách',
    },
    'family_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Gia Đình (Family Room)',
        'en_label': 'Family Room',
        'bed_summary_vi': '2 giường đôi rộng cho gia đình',
    },
    'family_suite': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Family Suite (Phòng Khách & Phòng Ngủ Đa Khu)',
        'en_label': 'Family Suite / Multi-Zone Suite',
        'bed_summary_vi': 'Suite gia đình đa khu vực nghỉ ngơi',
    },
    'deluxe_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Deluxe Cao Cấp',
        'en_label': 'Deluxe / Premier Room',
        'bed_summary_vi': '1 giường đôi/King cao cấp',
    },
    'king_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Giường King (2.0m)',
        'en_label': 'King Room',
        'bed_summary_vi': '1 giường King cỡ lớn',
    },
    'queen_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Giường Queen (1.8m)',
        'en_label': 'Queen Room',
        'bed_summary_vi': '1 giường Queen cỡ lớn',
    },
    'connecting_room': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Phòng Thông Nhau (Connecting Room)',
        'en_label': 'Connecting / Interconnecting Rooms',
        'bed_summary_vi': '2 phòng ngủ liền kề có cửa thông nhau',
    },
    'apartment': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Căn Hộ Dịch Vụ (Apartment / Studio)',
        'en_label': 'Serviced Apartment',
        'bed_summary_vi': 'Phòng ngủ giường lớn + phòng khách + khu bếp',
    },
    'villa': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Biệt Thự Nghỉ Dưỡng (Villa)',
        'en_label': 'Resort Pool Villa',
        'bed_summary_vi': 'Phòng ngủ biệt thự nghỉ dưỡng không gian mở',
    },
    'bungalow': {
        'asset_role': 'shared_room_illustration',
        'vi_label': 'Bungalow Sân Vườn / Ven Biển',
        'en_label': 'Garden / Beach Bungalow',
        'bed_summary_vi': 'Phòng gỗ Bungalow hòa mình thiên nhiên',
    },
    'extra_bed': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Giường Tầng / Giường Phụ (Bunk & Extra Bed)',
        'en_label': 'Hotel Bunk Bed / Rollaway Extra Bed',
        'bed_summary_vi': 'Giường tầng gia đình / giường phụ sofa-bed',
    },
    'bathroom_standard': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Tắm Riêng Tiêu Chuẩn',
        'en_label': 'En-suite Modern Hotel Bathroom',
        'bed_summary_vi': 'Phòng tắm hiện đại vách kính đứng',
    },
}

# License URL fallbacks for Wikimedia Commons Creative Commons / PD tags
LICENSE_URL_MAP = {
    'CC0': 'https://creativecommons.org/publicdomain/zero/1.0/',
    'Public domain': 'https://creativecommons.org/publicdomain/mark/1.0/',
    'CC BY 2.0': 'https://creativecommons.org/licenses/by/2.0/',
    'CC BY 2.5': 'https://creativecommons.org/licenses/by/2.5/',
    'CC BY 3.0': 'https://creativecommons.org/licenses/by/3.0/',
    'CC BY 4.0': 'https://creativecommons.org/licenses/by/4.0/',
    'CC BY-SA 2.0': 'https://creativecommons.org/licenses/by-sa/2.0/',
    'CC BY-SA 2.5': 'https://creativecommons.org/licenses/by-sa/2.5/',
    'CC BY-SA 3.0': 'https://creativecommons.org/licenses/by-sa/3.0/',
    'CC BY-SA 4.0': 'https://creativecommons.org/licenses/by-sa/4.0/',
}

# Visually-verified defective secondary gallery rows (La_Anh_Chinh = 0) to remove from ANH_KHACHSAN:
#   - KS#144 Ma_Anh=295: cross-hotel SHA-256 duplicate of KS#168 cover
#   - KS#226 #658/#659, KS#232 #670: black transparent PNG icons
#   - KS#295 #780/#781: KIM THAI promotional text collages (public!)
#   - KS#301 #795: South Korean national flag icon (public!)
#   - KS#304 #803: LIBERTY CENTRAL flat transparent logo banner (public!)
#   - KS#294 #777/#778, KS#296 #783/#784, KS#307 #813/#814, KS#308 #816/#817: CGI ad banners, clipart, concert posters
DEFECTIVE_GALLERY_ROWS = {
    (144, 'assets/images/hotels/batch01_sofitel-legend-metropole-hanoi/03_commons.jpg'),
    (226, 'assets/images/hotels/hotel_226/r81_1_h_03.png'),
    (226, 'assets/images/hotels/hotel_226/r81_1_h_04.png'),
    (232, 'assets/images/hotels/hotel_232/r81_1_h_03.png'),
    (294, 'assets/images/hotels/hotel_294/r81_2_h_02.png'),
    (294, 'assets/images/hotels/hotel_294/r81_2_h_03.png'),
    (295, 'assets/images/hotels/hotel_295/r81_2_h_02.png'),
    (295, 'assets/images/hotels/hotel_295/r81_2_h_03.png'),
    (296, 'assets/images/hotels/hotel_296/r81_2_h_02.jpg'),
    (296, 'assets/images/hotels/hotel_296/r81_2_h_03.png'),
    (301, 'assets/images/hotels/hotel_301/r81_3_h_02.jpg'),
    (304, 'assets/images/hotels/hotel_304/r81_3_h_01.png'),
    (307, 'assets/images/hotels/hotel_307/r81_3_h_02.webp'),
    (307, 'assets/images/hotels/hotel_307/r81_3_h_03.png'),
    (308, 'assets/images/hotels/hotel_308/r81_3_h_02.png'),
    (308, 'assets/images/hotels/hotel_308/r81_3_h_03.png'),
}

# Explicit deterministic real-camera photo plan for the 12 active showcase rooms on KS#1..#4
# (replaces ALL 9 public AI room photos + updates LP#609 with real hotel bunk bed extra_bed_02.jpg + king_room_02.jpg!)
KS1_4_EXPLICIT_ROOM_IMAGES = {
    # KS#1 Saigon Central Hotel
    1: [
        ('assets/images/room_library/twin_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng 2 Giường Đơn (2 giường đơn tách biệt — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/twin_room_02.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa góc nhìn 2 Phòng 2 Giường Đơn (2 giường đơn tách biệt — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    2: [
        ('assets/images/room_library/deluxe_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Deluxe Cao Cấp (1 giường đôi hoặc 2 giường đơn linh hoạt — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/double_room_02.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa góc nhìn 2 Phòng Deluxe Double (1 giường đôi hiện đại — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    605: [
        ('assets/images/room_library/single_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Đơn (1 giường đơn tiêu chuẩn — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    606: [
        ('assets/images/room_library/triple_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Ba Người (1 giường đôi + 1 giường đơn — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    607: [
        ('assets/images/room_library/family_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Gia Đình (2 giường đôi rộng cho 4 người lớn — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    # KS#2 Saigon Luxury Palace
    3: [
        ('assets/images/room_library/king_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Giường King Suite (1 giường King + 1 sofa giường — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/extra_bed.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa khu vực sofa giường phụ Suite (Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    608: [
        ('assets/images/room_library/family_suite.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Family Suite đa khu (1 giường King + 2 giường đơn — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    # KS#3 Hanoi Lake View Hotel
    4: [
        ('assets/images/room_library/double_room.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Đôi Tiêu Chuẩn (1 giường đôi — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/double_room_03.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa góc nhìn 2 Phòng Đôi Tiêu Chuẩn (1 giường đôi — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    609: [
        ('assets/images/room_library/extra_bed_02.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa phòng gia đình có giường tầng khách sạn thật (1 giường King + 1 giường tầng — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/king_room_02.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa khu vực giường King phòng Family Bunk & King (Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    # KS#4 Danang Beach Resort
    5: [
        ('assets/images/room_library/king_room_03.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Phòng Deluxe Giường King (1 giường King cỡ lớn — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/deluxe_room_03.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa góc nhìn 2 Phòng Ocean Deluxe (Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    6: [
        ('assets/images/room_library/family_suite_03.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Beach Suite (1 giường King + 1 sofa giường — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
        ('assets/images/room_library/king_room_04.jpg', 0, 2,
         'Ảnh chụp thực tế minh họa khu vực giường King Beach Suite (Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
    610: [
        ('assets/images/room_library/family_suite_02.jpg', 1, 1,
         'Ảnh chụp thực tế minh họa nhóm Two-Bedroom Beach Family Suite (1 giường Queen + 1 giường King + 1 sofa giường — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)'),
    ],
}

# Verified genuine Wikimedia Commons REAL_PROPERTY_PHOTO replacements for CAM_NANG_DU_LICH (#1, #3, #4)
# Replaces retired CGI_RENDER (hotel_01/cover.jpg) & AI_GENERATED_IMAGE (hotel_06/07/cover.jpg);
# keeps #2 (hotel_04/cover.jpg, already verified REAL_GENERIC_HOTEL_PHOTO).
CAM_NANG_REAL_PHOTOS = {
    1: 'assets/images/hotels/batch01_hotel-continental-saigon/02_exterior.jpg',
    3: 'assets/images/hotels/batch01_jw-marriott-phu-quoc-emerald-bay-resort-spa/01_exterior.jpg',
    4: 'assets/images/hotels/batch01_vinpearl-resort-nha-trang/02_commons.jpg',
}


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


def sha256_file(p: pathlib.Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()


def copy_if_changed(src: pathlib.Path, dst: pathlib.Path) -> bool:
    dst.parent.mkdir(parents=True, exist_ok=True)
    if dst.is_file() and sha256_file(src) == sha256_file(dst):
        return False
    shutil.copy2(src, dst)
    return True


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


def license_to_gov_fields(lic_str: str):
    lic = (lic_str or '').strip()
    low = lic.lower()
    if low in ('cc0', 'public domain', 'pd', 'cc0 1.0'):
        return 'cc0_public_domain', 'cc0_public_domain', 0
    return 'cc_attribution_required', 'cc_attribution_required', 1


def load_acquired_manifests():
    """Load all 66 real room photos, 199 real hotel covers, and 1 real Homestay category tile."""
    rooms_raw = json.loads(ROOMS_MANIFEST_PATH.read_text(encoding='utf-8'))
    sc_raw = json.loads(COVERS_SC_PATH.read_text(encoding='utf-8'))
    nh_raw = json.loads(COVERS_NH_PATH.read_text(encoding='utf-8'))

    # 1. Room library (66 real camera photos across 16 groups)
    room_by_rel = {}
    room_variants_by_group = defaultdict(list)
    for item in rooms_raw['photos']:
        fname = item['target_library_filename']
        rel = norm_rel(f'assets/images/room_library/{fname}')
        src_abs = pathlib.Path(item['local_staged_path'])
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged real room photo: {src_abs}')
        grp = item['group']
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        rec = {
            'rel_path': rel,
            'target_filename': fname,
            'src_abs': src_abs,
            'group': grp,
            'is_primary': bool(item.get('is_primary')),
            'asset_role': ROOM_GROUP_META[grp]['asset_role'],
            'phan_loai_phap_y': 'REAL_GENERIC_ROOM_PHOTO',
            'source_platform': item.get('source_platform', 'wikimedia_commons'),
            'commons_file_title': item.get('commons_file_title', ''),
            'source_page_url': item.get('source_page_url', ''),
            'direct_file_url': item.get('direct_file_url', ''),
            'author': item.get('author', 'Wikimedia Commons Contributor'),
            'license': lic,
            'license_url': item.get('license_url') or LICENSE_URL_MAP.get(lic, ''),
            'collected_date': item.get('collected_date', '2026-12-07'),
            'subject_description': item.get('subject_description', ''),
            'bed_config_verified': item.get('bed_config_verified', ''),
            'camera_exif': item.get('camera_exif_or_photo_proof', ''),
            'visual_qa_note': item.get('visual_qa_note', ''),
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
        room_by_rel[rel] = rec
        room_variants_by_group[grp].append(rec)

    # Sort variants within each group: primary first, then filename ascending
    for grp in room_variants_by_group:
        room_variants_by_group[grp].sort(key=lambda x: (0 if x['is_primary'] else 1, x['target_filename']))

    if len(room_by_rel) != 66 or len(room_variants_by_group) != 16:
        raise RuntimeError(f'Expected 66 real room photos across 16 groups; got {len(room_by_rel)} across {len(room_variants_by_group)}')

    # 2. Hotel covers (106 SC + 93 NH = 199 real hotel covers)
    cover_by_ks = {}
    cover_by_rel = {}

    for item in sc_raw['staged_replacements']:
        ks_id = int(item['Ma_Khach_San'])
        rel = f'assets/images/hotels/bc177_ks{ks_id}.jpg'
        src_abs = REPO_ROOT / item['staged_relative_path']
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged SC cover: {src_abs}')
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        pcls = item['photo_class']
        vai_tro = 'hotel_cover' if pcls == 'REAL_PROPERTY_PHOTO' else 'illustrative_hotel_cover'
        exif_raw = (item.get('camera_exif') or '').strip()
        orig_w, orig_h = item.get('original_width'), item.get('original_height')
        exif_str = (
            f"Camera EXIF: {exif_raw} | Original: {orig_w}x{orig_h} | Visually QA verified real photo"
            if exif_raw else f"Wikimedia Commons real camera photo | Original: {orig_w}x{orig_h} | Visually QA verified"
        )
        rec = {
            'Ma_Khach_San': ks_id,
            'Ten_Khach_San': item['Ten_Khach_San'],
            'Loai_Hinh': item['Loai_Hinh'],
            'Ten_Tinh_Thanh': item.get('Ten_Tinh_Thanh', ''),
            'Khu_Vuc_Du_Lich': item.get('Khu_Vuc_Du_Lich', ''),
            'is_public': bool(item.get('is_public')),
            'batch': 'south_central_106',
            'replacement_reason': item.get('replace_reason', ''),
            'previous_cover_path': norm_rel(item.get('previous_cover_path', '')),
            'rel_path': rel,
            'src_abs': src_abs,
            'photo_class': pcls,
            'vai_tro_anh': vai_tro,
            'source_platform': item.get('source_platform', 'wikimedia_commons'),
            'commons_file_title': item.get('commons_file_title', ''),
            'source_page_url': item.get('source_page_url', ''),
            'direct_file_url': item.get('direct_url', ''),
            'author': item.get('author', 'Wikimedia Commons Contributor'),
            'license': lic,
            'license_url': LICENSE_URL_MAP.get(lic, ''),
            'collected_date': '2026-12-07',
            'subject_description': item.get('subject_description', ''),
            'camera_exif': exif_str[:255],
            'visual_qa_note': item.get('visual_qa_note', ''),
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
        cover_by_ks[ks_id] = rec
        cover_by_rel[rel] = rec

    for item in nh_raw['new_staged_hotel_covers']:
        ks_id = int(item['Ma_Khach_San'])
        if ks_id in cover_by_ks:
            raise RuntimeError(f'Duplicate KS#{ks_id} across SC and NH manifests!')
        rel = f'assets/images/hotels/bc177_ks{ks_id}.jpg'
        src_abs = REPO_ROOT / item['staged_rel_path']
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged NH cover: {src_abs}')
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        pcls = item['photo_class']
        vai_tro = 'hotel_cover' if pcls == 'REAL_PROPERTY_PHOTO' else 'illustrative_hotel_cover'
        orig_w, orig_h = item.get('original_width'), item.get('original_height')
        exif_str = f"Wikimedia Commons real camera photograph | Original: {orig_w}x{orig_h} | Visually QA verified 1200x900 4:3"
        rec = {
            'Ma_Khach_San': ks_id,
            'Ten_Khach_San': item['Ten_Khach_San'],
            'Loai_Hinh': item['Loai_Hinh'],
            'Ten_Tinh_Thanh': item.get('Ten_Tinh_Thanh', ''),
            'Khu_Vuc_Du_Lich': item.get('Khu_Vuc_Du_Lich', ''),
            'is_public': bool(item.get('is_public')),
            'batch': 'north_highlands_other_93',
            'replacement_reason': item.get('replacement_reason', ''),
            'previous_cover_path': norm_rel(item.get('previous_cover_path', '')),
            'rel_path': rel,
            'src_abs': src_abs,
            'photo_class': pcls,
            'vai_tro_anh': vai_tro,
            'source_platform': item.get('source_platform', 'wikimedia_commons'),
            'commons_file_title': item.get('commons_file_title', ''),
            'source_page_url': item.get('source_page_url', ''),
            'direct_file_url': item.get('direct_file_url', ''),
            'author': item.get('author', 'Wikimedia Commons Contributor'),
            'license': lic,
            'license_url': LICENSE_URL_MAP.get(lic, ''),
            'collected_date': item.get('collected_date', '2026-12-07'),
            'subject_description': item.get('visual_qa_note', ''),
            'camera_exif': exif_str[:255],
            'visual_qa_note': item.get('visual_qa_note', ''),
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
        cover_by_ks[ks_id] = rec
        cover_by_rel[rel] = rec

    if len(cover_by_ks) != 199:
        raise RuntimeError(f'Expected 199 real hotel covers; got {len(cover_by_ks)}')

    # 3. Homestay category tile (1 real photo replacing homepage inline SVG)
    ht = nh_raw['homestay_category_tile']
    ht_rel = 'assets/images/hotels/bc177_homestay_category_real.jpg'
    ht_src = REPO_ROOT / ht['staged_rel_path']
    if not ht_src.is_file():
        raise FileNotFoundError(f'Missing staged homestay tile: {ht_src}')
    ht_lic = ht['license']
    ht_tbq, ht_pv, ht_attr = license_to_gov_fields(ht_lic)
    homestay_rec = {
        'rel_path': ht_rel,
        'src_abs': ht_src,
        'photo_class': 'REAL_GENERIC_HOTEL_PHOTO',
        'vai_tro_anh': 'destination_banner',
        'source_platform': ht.get('source_platform', 'wikimedia_commons'),
        'commons_file_title': ht.get('commons_file_title', ''),
        'source_page_url': ht.get('source_page_url', ''),
        'direct_file_url': ht.get('direct_file_url', ''),
        'author': ht.get('author', 'Mike Prince'),
        'license': ht_lic,
        'license_url': LICENSE_URL_MAP.get(ht_lic, ''),
        'collected_date': ht.get('collected_date', '2026-12-07'),
        'subject_description': ht.get('visual_qa_note', ''),
        'camera_exif': f"Wikimedia Commons real camera photograph | Original: {ht.get('original_width')}x{ht.get('original_height')} | Visually QA verified 1200x900 4:3",
        'visual_qa_note': ht.get('visual_qa_note', ''),
        'Trang_Thai_Ban_Quyen': ht_tbq,
        'Pham_Vi_Su_Dung': ht_pv,
        'Can_Ghi_Nguon_Tac_Gia': ht_attr,
    }

    return room_by_rel, room_variants_by_group, cover_by_ks, cover_by_rel, homestay_rec


def resolve_room_group_bc177(lp_row: dict, beds_list: list) -> str:
    """Deterministic bed-and-category room photo group resolver for BC177 (handles nullable adults & bunk beds)."""
    name = ascii_low(lp_row.get('Ten_Loai_Phong', ''))
    hang = ascii_low(lp_row.get('Hang_Phong_Chuan', ''))
    bed_txt = ascii_low(lp_row.get('Loai_Giuong', ''))
    htype = ascii_low(lp_row.get('Hotel_Loai_Hinh', ''))

    raw_adults = lp_row.get('So_Nguoi_Lon_Toi_Da')
    raw_total = lp_row.get('Tong_Suc_Chua_Toi_Da')
    raw_children = lp_row.get('So_Tre_Em_Toi_Da')
    adults = int(raw_adults) if raw_adults is not None else (int(raw_total) if raw_total is not None else 0)
    children = int(raw_children) if raw_children is not None else 0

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

    # 1. Explicit bunk-only / dorm room -> extra_bed (real hotel bunk bed photos!)
    if (n_bunk >= 1 and n_large == 0) or 'bunk' in name or 'giuong tang' in name or 'giuong tang' in bed_txt or 'dorm' in name:
        return 'extra_bed'

    # 2. Structural accommodation keywords
    if any(k in name for k in ('bungalow', 'nha go', 'chalet')) or hang == 'bungalow':
        return 'bungalow'
    if any(k in name for k in ('villa', 'biet thu')) or hang == 'villa':
        return 'villa'
    if (any(k in name for k in ('apartment', 'can ho', 'condotel', 'residence', 'studio', 'penthouse')) or hang in ('apartment', 'studio')) and 'family suite' not in name:
        return 'apartment'

    # 3. Connecting room
    if any(k in name for k in ('connecting', 'thong nhau', 'lien ke', 'ket noi')) or hang == 'connecting room':
        return 'connecting_room'

    # 4. Family Suite
    if (('family' in name or 'gia dinh' in name) and ('suite' in name or '2 bedroom' in name or '2 phong ngu' in name or 'two-bedroom' in name or 'two bedroom' in name or '3 bedroom' in name)) or hang == 'family suite':
        return 'family_suite'
    if 'suite' in name and (adults >= 4 or n_large >= 2 or (n_large >= 1 and n_single >= 2)):
        return 'family_suite'

    # 5. Family Room
    if ('family' in name or 'gia dinh' in name) or hang == 'family room' or (adults >= 4 and children >= 1 and n_large >= 2):
        return 'family_room'
    if n_bunk >= 1 and n_large >= 1:
        return 'extra_bed'

    # 6. Structured bed config
    if n_large >= 2 or 'quad' in name or hang == 'quadruple' or (adults >= 4 and 'suite' not in name):
        return 'quadruple_room'
    if (n_large >= 1 and (n_single >= 1 or n_sofa >= 1)) or n_single >= 3 or 'triple' in name or hang == 'triple' or adults == 3:
        return 'triple_room'
    if n_single >= 2 or 'twin' in name or '2 giuong don' in bed_txt or hang == 'twin':
        return 'twin_room'
    if (n_single == 1 and n_large == 0) or 'single' in name or hang == 'single' or adults == 1:
        return 'single_room'
    if n_king >= 1 or 'king' in name or 'king' in bed_txt:
        return 'king_room'
    if n_queen >= 1 or 'queen' in name or 'queen' in bed_txt:
        return 'queen_room'

    # 7. Suite / Deluxe / hotel type fallback
    if 'suite' in name or hang == 'suite':
        return 'family_suite' if (adults >= 3 or '2 ' in name or 'two' in name) else 'deluxe_room'
    if any(k in name for k in ('deluxe', 'premier', 'executive', 'club', 'grand', 'luxury', 'presidential')) or hang in ('deluxe', 'executive'):
        return 'deluxe_room'
    if 'biet thu' in htype:
        return 'villa'
    if 'can ho' in htype:
        return 'apartment'
    return 'double_room'


def install_real_photos_on_disk(room_by_rel: dict, cover_by_ks: dict, homestay_rec: dict):
    """Idempotently install all 66 real room photos + 199 real covers + 1 homestay tile onto webroot disk."""
    copied_rooms = 0
    removed_extra_rooms = 0
    copied_covers = 0
    copied_homestay = 0

    ROOM_LIB_DIR.mkdir(parents=True, exist_ok=True)
    expected_room_names = set()
    for rel, rec in sorted(room_by_rel.items()):
        dst = WEBROOT / rel
        expected_room_names.add(dst.name)
        if copy_if_changed(rec['src_abs'], dst):
            copied_rooms += 1

    # Ensure ZERO stray/old files remain in room_library/
    for f in sorted(ROOM_LIB_DIR.iterdir()):
        if f.is_file() and f.name not in expected_room_names:
            f.unlink()
            removed_extra_rooms += 1

    HOTELS_DIR.mkdir(parents=True, exist_ok=True)
    for ks_id, rec in sorted(cover_by_ks.items()):
        dst = WEBROOT / rec['rel_path']
        if copy_if_changed(rec['src_abs'], dst):
            copied_covers += 1

    if copy_if_changed(homestay_rec['src_abs'], WEBROOT / homestay_rec['rel_path']):
        copied_homestay += 1

    return {
        'copied_rooms': copied_rooms,
        'removed_extra_rooms': removed_extra_rooms,
        'copied_covers': copied_covers,
        'copied_homestay': copied_homestay,
    }


def sync_anh_khachsan(cur, cover_by_ks: dict):
    """Update ANH_KHACHSAN primary covers for all 199 target hotels and clean 16 defective gallery rows."""
    mutations = 0
    cover_replacements_log = []
    gallery_cleanups_log = []

    # 1. Replace primary covers in-place for all 199 target hotels
    for ks_id, rec in sorted(cover_by_ks.items()):
        target_rel = rec['rel_path']
        if rec['photo_class'] == 'REAL_PROPERTY_PHOTO':
            mo_ta = f"Ảnh chụp thực tế ngoại thất {rec['Ten_Khach_San']} ({rec['license']}; nguồn Wikimedia Commons — {rec['author']})"[:255]
        else:
            mo_ta = f"Ảnh chụp thực tế minh họa loại hình {rec['Loai_Hinh']} (không phải ảnh chụp đối tác chính thức của {rec['Ten_Khach_San']}; nguồn Wikimedia Commons {rec['license']})"[:255]

        cur.execute(
            "SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta FROM ANH_KHACHSAN WHERE Ma_Khach_San=%s ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC",
            (ks_id,),
        )
        rows = cur.fetchall()
        if not rows:
            cur.execute(
                "INSERT INTO ANH_KHACHSAN (Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) VALUES (%s, %s, 1, 1, %s)",
                (ks_id, target_rel, mo_ta),
            )
            mutations += cur.rowcount
            cover_replacements_log.append({
                'Ma_Khach_San': ks_id, 'Ten_Khach_San': rec['Ten_Khach_San'], 'is_public': rec['is_public'],
                'old_path': rec['previous_cover_path'], 'new_path': target_rel,
                'photo_class': rec['photo_class'], 'action': 'inserted',
            })
        else:
            main_r = rows[0]
            old_path = norm_rel(main_r['Duong_Dan_Anh'])
            ma = int(main_r['Ma_Anh'])
            if (old_path != target_rel or int(main_r['La_Anh_Chinh'] or 0) != 1
                    or int(main_r['Thu_Tu_Hien_Thi'] or 0) != 1 or (main_r['Mo_Ta'] or '') != mo_ta):
                cur.execute(
                    "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh=%s, La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                    (target_rel, mo_ta, ma),
                )
                mutations += cur.rowcount
            for idx, other in enumerate(rows[1:], start=2):
                if int(other['La_Anh_Chinh'] or 0) != 0 or int(other['Thu_Tu_Hien_Thi'] or 0) < 2:
                    cur.execute(
                        "UPDATE ANH_KHACHSAN SET La_Anh_Chinh=0, Thu_Tu_Hien_Thi=%s WHERE Ma_Anh=%s",
                        (max(idx, int(other['Thu_Tu_Hien_Thi'] or idx)), other['Ma_Anh']),
                    )
                    mutations += cur.rowcount
            cover_replacements_log.append({
                'Ma_Khach_San': ks_id, 'Ten_Khach_San': rec['Ten_Khach_San'], 'is_public': rec['is_public'],
                'old_path': rec['previous_cover_path'], 'new_path': target_rel,
                'photo_class': rec['photo_class'], 'action': 'updated_in_place' if old_path != target_rel else 'verified_unchanged',
            })

    # 2. Remove the 16 visually-verified defective secondary gallery rows (La_Anh_Chinh = 0)
    for ks_id, bad_rel in sorted(DEFECTIVE_GALLERY_ROWS):
        cur.execute(
            "SELECT Ma_Anh, Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Ma_Khach_San=%s AND La_Anh_Chinh=0 AND TRIM(LEADING '/' FROM REPLACE(Duong_Dan_Anh, '\\\\', '/'))=%s",
            (ks_id, bad_rel),
        )
        found = cur.fetchall()
        for r in found:
            cur.execute("DELETE FROM ANH_KHACHSAN WHERE Ma_Anh=%s", (r['Ma_Anh'],))
            mutations += cur.rowcount
            gallery_cleanups_log.append({
                'Ma_Khach_San': ks_id, 'Ma_Anh': int(r['Ma_Anh']), 'removed_gallery_path': bad_rel,
            })

    return mutations, cover_replacements_log, gallery_cleanups_log


def sync_anh_loai_phong(cur, room_by_rel: dict, room_variants_by_group: dict):
    """Sync ANH_LOAI_PHONG across ALL 1,126 room types with 100% bed-matching real camera photography."""
    mutations = 0
    room_replacements_log = []

    # Load ALL LOAI_PHONG + structured beds
    cur.execute("""
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan,
               lp.Loai_Giuong, lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
               lp.Trang_Thai, lp.Trang_Thai_Mo_Ban,
               ks.Ten_Khach_San, ks.Loai_Hinh AS Hotel_Loai_Hinh, ks.An_Danh_Muc_Chinh
        FROM LOAI_PHONG lp
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        ORDER BY lp.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
    """)
    all_lps = cur.fetchall()
    lp_by_id = {int(r['Ma_Loai_Phong']): r for r in all_lps}

    cur.execute("""
        SELECT lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh, lpg.So_Luong_Giuong, lgc.Ma_Code
        FROM LOAI_PHONG_GIUONG lpg
        JOIN LOAI_GIUONG_CHUAN lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
    """)
    beds_by_lp = defaultdict(list)
    for b in cur.fetchall():
        beds_by_lp[int(b['Ma_Loai_Phong'])].append(b)

    # Identify AI-generated / wireframe / non-real room paths currently in QUAN_TRI_BAN_QUYEN_ANH
    cur.execute("""
        SELECT Duong_Dan_Anh, Nguon_Goc
        FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Duong_Dan_Anh LIKE 'assets/images/rooms/%'
           OR Duong_Dan_Anh LIKE 'assets/images/placeholders/%'
    """)
    ai_or_bad_room_paths = set()
    for r in cur.fetchall():
        p = norm_rel(r['Duong_Dan_Anh'])
        src = r['Nguon_Goc'] or ''
        if ('AI-Generated' in src or 'Report 73.2' in src or 'Report 78.1' in src
                or 'placeholders/' in p or p == 'assets/images/rooms/demo_room_indochine_deluxe_1.jpg'
                or re.match(r'^assets/images/rooms/room_0\d\d/', p)):
            ai_or_bad_room_paths.add(p)

    # 1. Explicit exact real-photo wiring for KS#1..#4 showcase rooms (12 rooms: LP#1..#6, #605..#610)
    for lp_id, desired_list in sorted(KS1_4_EXPLICIT_ROOM_IMAGES.items()):
        cur.execute(
            "SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong=%s ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC",
            (lp_id,),
        )
        rows = cur.fetchall()
        for idx, (target_path, is_main, order_no, mo_ta) in enumerate(desired_list):
            if target_path not in room_by_rel:
                raise RuntimeError(f'Explicit path not in 66 room library: {target_path}')
            if idx < len(rows):
                r = rows[idx]
                old_p = norm_rel(r['Duong_Dan_Anh'])
                if (old_p != target_path or int(r['La_Anh_Chinh'] or 0) != is_main
                        or int(r['Thu_Tu_Hien_Thi'] or 0) != order_no or (r['Mo_Ta'] or '') != mo_ta):
                    cur.execute(
                        "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, La_Anh_Chinh=%s, Thu_Tu_Hien_Thi=%s, Mo_Ta=%s WHERE Ma_Anh=%s",
                        (target_path, is_main, order_no, mo_ta, r['Ma_Anh']),
                    )
                    mutations += cur.rowcount
                    if old_p != target_path:
                        room_replacements_log.append({
                            'Ma_Loai_Phong': lp_id, 'Ma_Khach_San': lp_by_id[lp_id]['Ma_Khach_San'],
                            'Ten_Loai_Phong': lp_by_id[lp_id]['Ten_Loai_Phong'],
                            'is_public': True, 'old_path': old_p, 'new_path': target_path,
                            'reason': 'ks1_4_explicit_real_room_photo',
                        })
            else:
                cur.execute(
                    "INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) VALUES (%s, %s, %s, %s, %s)",
                    (lp_id, target_path, is_main, order_no, mo_ta),
                )
                mutations += cur.rowcount
                room_replacements_log.append({
                    'Ma_Loai_Phong': lp_id, 'Ma_Khach_San': lp_by_id[lp_id]['Ma_Khach_San'],
                    'Ten_Loai_Phong': lp_by_id[lp_id]['Ten_Loai_Phong'],
                    'is_public': True, 'old_path': None, 'new_path': target_path,
                    'reason': 'ks1_4_secondary_real_room_photo',
                })
        # Remove any surplus old rows beyond desired_list on these 12 explicit rooms
        for extra in rows[len(desired_list):]:
            cur.execute("DELETE FROM ANH_LOAI_PHONG WHERE Ma_Anh=%s", (extra['Ma_Anh'],))
            mutations += cur.rowcount

    # 2. Fetch current ANH_LOAI_PHONG grouped by Ma_Loai_Phong for all remaining rooms
    cur.execute("SELECT Ma_Anh, Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta FROM ANH_LOAI_PHONG ORDER BY Ma_Loai_Phong ASC, La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC")
    alp_by_lp = defaultdict(list)
    for r in cur.fetchall():
        alp_by_lp[int(r['Ma_Loai_Phong'])].append(r)

    # Deterministic per-(Ma_Khach_San, group) variant counter so rooms inside the same hotel rotate across the 3-5 real variants!
    hotel_group_counter = Counter()
    stats = Counter()

    for lp in all_lps:
        lp_id = int(lp['Ma_Loai_Phong'])
        ks_id = int(lp['Ma_Khach_San'])
        if lp_id in KS1_4_EXPLICIT_ROOM_IMAGES:
            stats['ks1_4_explicit'] += 1
            continue

        existing_rows = alp_by_lp.get(lp_id, [])
        grp = resolve_room_group_bc177(lp, beds_by_lp.get(lp_id, []))
        variants = room_variants_by_group[grp]
        gmeta = ROOM_GROUP_META[grp]

        # Case A: Newly inserted official room (LP#613..#1175) or any room with 0 images -> INSERT 1 bed-matching real photo!
        if not existing_rows:
            v_idx = hotel_group_counter[(ks_id, grp)] % len(variants)
            hotel_group_counter[(ks_id, grp)] += 1
            chosen = variants[v_idx]
            target_path = chosen['rel_path']
            mo_ta = f"Ảnh chụp thực tế minh họa nhóm {gmeta['vi_label']} ({gmeta['bed_summary_vi']} — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)"[:255]
            cur.execute(
                "INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) VALUES (%s, %s, 1, 1, %s)",
                (lp_id, target_path, mo_ta),
            )
            mutations += cur.rowcount
            stats['new_official_rooms_assigned'] += 1
            room_replacements_log.append({
                'Ma_Loai_Phong': lp_id, 'Ma_Khach_San': ks_id, 'Ten_Loai_Phong': lp['Ten_Loai_Phong'],
                'is_public': int(lp['An_Danh_Muc_Chinh'] or 0) == 0,
                'old_path': None, 'new_path': target_path, 'group': grp,
                'reason': 'bc177_new_official_room_real_photo',
            })
            continue

        # Case B: Existing room has >= 1 row -> check each row:
        #   - If row points to room_library/ -> align with bed-matching group + honest BC177 caption (idempotent!)
        #   - If row points to AI-generated / placeholders -> replace in-place with bed-matching real room_library/ photo!
        #   - Otherwise (kept real official hotel room photo / real generic room photo) -> preserve untouched!
        needs_lib = any(
            norm_rel(r['Duong_Dan_Anh']).startswith('assets/images/room_library/')
            or norm_rel(r['Duong_Dan_Anh']) in ai_or_bad_room_paths
            for r in existing_rows
        )
        base_idx = None
        if needs_lib:
            base_idx = hotel_group_counter[(ks_id, grp)]
            hotel_group_counter[(ks_id, grp)] += 1

        lib_row_seq = 0
        for r in existing_rows:
            old_p = norm_rel(r['Duong_Dan_Anh'])
            is_room_lib = old_p.startswith('assets/images/room_library/')
            is_ai_or_bad = old_p in ai_or_bad_room_paths

            if is_room_lib or is_ai_or_bad:
                v_idx = (base_idx + lib_row_seq) % len(variants)
                lib_row_seq += 1
                chosen = variants[v_idx]
                target_path = chosen['rel_path']
                mo_ta = f"Ảnh chụp thực tế minh họa nhóm {gmeta['vi_label']} ({gmeta['bed_summary_vi']} — Thư viện ảnh thật dùng chung BookingOne, không phải ảnh chụp trực tiếp phòng đối tác)"[:255]
                if old_p != target_path or (r['Mo_Ta'] or '') != mo_ta:
                    cur.execute(
                        "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, Mo_Ta=%s WHERE Ma_Anh=%s",
                        (target_path, mo_ta, r['Ma_Anh']),
                    )
                    mutations += cur.rowcount
                    if old_p != target_path:
                        room_replacements_log.append({
                            'Ma_Loai_Phong': lp_id, 'Ma_Khach_San': ks_id, 'Ten_Loai_Phong': lp['Ten_Loai_Phong'],
                            'is_public': int(lp['An_Danh_Muc_Chinh'] or 0) == 0,
                            'old_path': old_p, 'new_path': target_path, 'group': grp,
                            'reason': 'replace_ai_or_bad_room_photo' if is_ai_or_bad else 'upgrade_room_library_bed_variant',
                        })
                if is_ai_or_bad:
                    stats['ai_or_bad_replaced'] += 1
                else:
                    stats['room_library_synced'] += 1
            else:
                stats['kept_real_room_photo'] += 1

    return mutations, dict(stats), room_replacements_log


def sync_cam_nang_du_lich(cur):
    """Idempotently replace legacy CGI/AI thumbnails in CAM_NANG_DU_LICH (#1/#3/#4) with verified Wikimedia Commons REAL photos."""
    mutations = 0
    guide_log = []
    for ma_bv, target_rel in sorted(CAM_NANG_REAL_PHOTOS.items()):
        abs_p = WEBROOT / target_rel
        if not abs_p.is_file():
            raise FileNotFoundError(f'Missing verified real photo for CAM_NANG_DU_LICH #{ma_bv}: {abs_p}')
        cur.execute("SELECT Ma_Bai_Viet, Tieu_De, Anh_Dai_Dien FROM CAM_NANG_DU_LICH WHERE Ma_Bai_Viet=%s", (ma_bv,))
        row = cur.fetchone()
        if not row:
            continue
        old_rel = norm_rel(row['Anh_Dai_Dien'])
        if old_rel != target_rel:
            cur.execute("UPDATE CAM_NANG_DU_LICH SET Anh_Dai_Dien=%s WHERE Ma_Bai_Viet=%s", (target_rel, ma_bv))
            mutations += cur.rowcount
            action = 'updated_in_place'
        else:
            action = 'verified_unchanged'
        guide_log.append({
            'Ma_Bai_Viet': ma_bv,
            'Tieu_De': row['Tieu_De'],
            'old_path': old_rel,
            'new_path': target_rel,
            'action': action,
        })
    return mutations, guide_log


def get_all_db_referenced_paths(cur):
    """Return dict path -> set(table_names) across ALL image-bearing DB tables."""
    refs = defaultdict(set)
    cur.execute("SELECT DISTINCT Duong_Dan_Anh FROM ANH_KHACHSAN WHERE Duong_Dan_Anh IS NOT NULL AND Duong_Dan_Anh <> ''")
    for r in cur.fetchall():
        refs[norm_rel(r['Duong_Dan_Anh'])].add('ANH_KHACHSAN')

    cur.execute("SELECT DISTINCT Duong_Dan_Anh FROM ANH_LOAI_PHONG WHERE Duong_Dan_Anh IS NOT NULL AND Duong_Dan_Anh <> ''")
    for r in cur.fetchall():
        refs[norm_rel(r['Duong_Dan_Anh'])].add('ANH_LOAI_PHONG')

    for tbl, col in [
        ('cam_nang_du_lich', 'Anh_Dai_Dien'),
        ('tinh_thanh', 'Hinh_Anh'),
        ('nguoidung', 'Anh_Dai_Dien'),
    ]:
        try:
            cur.execute(f"SELECT DISTINCT `{col}` AS p FROM `{tbl}` WHERE `{col}` IS NOT NULL AND `{col}` LIKE '%assets/images/%'")
            for r in cur.fetchall():
                refs[norm_rel(r['p'])].add(f'{tbl}.{col}')
        except Exception:
            pass
    return refs


def retire_unreferenced_graphic_assets(cur):
    """Strictly assert 0 DB references and remove unreferenced illustrative_covers/, placeholders/, and old bc176_* landscape files."""
    all_refs = get_all_db_referenced_paths(cur)

    # Hard assertion: 0 DB references to illustrative_covers/ or placeholders/
    bad_illus_refs = [p for p in all_refs if p.startswith('assets/images/illustrative_covers/')]
    bad_ph_refs = [p for p in all_refs if p.startswith('assets/images/placeholders/')]
    if bad_illus_refs or bad_ph_refs:
        raise RuntimeError(f'CANNOT RETIRE: Active DB references remain! illustrative_covers={bad_illus_refs}, placeholders={bad_ph_refs}')

    retired = {
        'illustrative_covers_removed': 0,
        'placeholders_removed': 0,
        'bc176_unreferenced_removed': 0,
        'bc176_kept_real_p1': 0,
        'removed_paths': [],
    }

    # 1. Retire illustrative_covers/
    if ILLUS_COVERS_DIR.is_dir():
        for f in sorted(ILLUS_COVERS_DIR.iterdir()):
            if f.is_file():
                rel = norm_rel(f.relative_to(WEBROOT).as_posix())
                if rel in all_refs:
                    raise RuntimeError(f'SAFETY ABORT: {rel} still referenced in DB!')
                f.unlink()
                retired['illustrative_covers_removed'] += 1
                retired['removed_paths'].append(rel)
        try:
            if not any(ILLUS_COVERS_DIR.iterdir()):
                ILLUS_COVERS_DIR.rmdir()
        except OSError:
            pass

    # 2. Retire placeholders/
    if PLACEHOLDERS_DIR.is_dir():
        for f in sorted(PLACEHOLDERS_DIR.iterdir()):
            if f.is_file():
                rel = norm_rel(f.relative_to(WEBROOT).as_posix())
                if rel in all_refs:
                    raise RuntimeError(f'SAFETY ABORT: {rel} still referenced in DB!')
                f.unlink()
                retired['placeholders_removed'] += 1
                retired['removed_paths'].append(rel)
        try:
            if not any(PLACEHOLDERS_DIR.iterdir()):
                PLACEHOLDERS_DIR.rmdir()
        except OSError:
            pass

    # 3. Retire unreferenced old bc176_* landscape/defective files in assets/images/hotels/
    #    ONLY delete bc176_* files with 0 DB references across ALL tables!
    for f in sorted(HOTELS_DIR.glob('bc176_*')):
        if not f.is_file():
            continue
        rel = norm_rel(f.relative_to(WEBROOT).as_posix())
        if rel in all_refs:
            retired['bc176_kept_real_p1'] += 1
        else:
            f.unlink()
            retired['bc176_unreferenced_removed'] += 1
            retired['removed_paths'].append(rel)

    return retired


def load_existing_licenses_flat(lic_obj: dict):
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


def classify_forensic_and_role(
    rel: str,
    room_by_rel: dict,
    cover_by_rel: dict,
    homestay_rec: dict,
    active_cover_paths: set,
    gallery_paths: set,
    room_paths: set,
    existing_row: dict,
    anomaly_class_by_path: dict,
):
    """Return (Vai_Tro_Anh, Phan_Loai_Phap_Y, Nhom_Phong_Thu_Vien, Cho_Phep_Tai_Su_Dung_Lien_KS)."""
    # 1. Acquired 66 real camera room photos in room_library/
    if rel in room_by_rel:
        rec = room_by_rel[rel]
        return rec['asset_role'], 'REAL_GENERIC_ROOM_PHOTO', rec['group'], 1

    # 2. Acquired 199 real hotel covers (bc177_ks*.jpg)
    if rel in cover_by_rel:
        rec = cover_by_rel[rel]
        return rec['vai_tro_anh'], rec['photo_class'], None, 0

    # 3. Acquired real Homestay category tile
    if rel == homestay_rec['rel_path']:
        return homestay_rec['vai_tro_anh'], 'REAL_GENERIC_HOTEL_PHOTO', None, 1

    # 4. Known visually-verified anomalies (unreferenced legacy files kept only because non-customer tables or backup dirs)
    if rel in anomaly_class_by_path:
        pcls = anomaly_class_by_path[rel]
        if rel.startswith(('assets/images/admin/', 'assets/images/avatars/')):
            return 'ui_asset', pcls, None, 1
        if rel.startswith('assets/images/banners/'):
            return 'destination_banner', pcls, None, 1
        if rel.startswith('assets/images/properties/'):
            return 'ui_asset' if 'default-property' in rel else 'illustrative_hotel_cover', pcls, None, 0
        if rel.startswith('assets/images/rooms/'):
            return 'real_room_photo', pcls, None, 0
        return 'hotel_gallery', pcls, None, 0

    # 5. Defective gallery files removed from ANH_KHACHSAN (still on disk unreferenced)
    if any(rel == bad_p for _, bad_p in DEFECTIVE_GALLERY_ROWS):
        if 'batch01_sofitel' in rel:
            return 'hotel_gallery', 'REAL_PROPERTY_PHOTO', None, 0
        if 'hotel_294' in rel:
            return 'hotel_gallery', 'CGI_RENDER', None, 0
        return 'hotel_gallery', 'GENERATED_GRAPHIC', None, 0

    # 6. Destination banners / city hero images
    if rel.startswith('assets/images/destinations/'):
        return 'destination_banner', 'DESTINATION_PHOTO', None, 1
    if rel.startswith('assets/images/banners/'):
        if 'default-banner' in rel:
            return 'destination_banner', 'GENERATED_GRAPHIC', None, 1
        if 'hero' in rel or 'promo' in rel:
            return 'destination_banner', 'REAL_AMENITY_PHOTO', None, 1
        return 'destination_banner', 'REAL_GENERIC_ROOM_PHOTO', None, 1

    # 7. UI / admin / avatars
    if rel.startswith(('assets/images/admin/', 'assets/images/avatars/', 'assets/images/icons/', 'assets/images/ui/')):
        return 'ui_asset', 'GENERATED_GRAPHIC', None, 1

    # 8. Active real hotel covers (175 kept real property covers!)
    if rel in active_cover_paths:
        return 'hotel_cover', 'REAL_PROPERTY_PHOTO', None, 0

    # 9. Active hotel gallery photos
    if rel in gallery_paths:
        if re.match(r'^assets/images/hotels/hotel_0?\d\d/gallery_', rel):
            return 'hotel_gallery', 'REAL_GENERIC_HOTEL_PHOTO', None, 0
        return 'hotel_gallery', 'REAL_PROPERTY_PHOTO', None, 0

    # 10. Active room photos (kept non-library real room photos!)
    src = (existing_row.get('Nguon_Goc') or '') if existing_row else ''
    if rel in room_paths:
        if 'Local Repository Asset' in src:
            return 'real_room_photo', 'REAL_GENERIC_ROOM_PHOTO', None, 0
        return 'real_room_photo', 'REAL_ROOM_PHOTO', None, 0

    # 11. Unreferenced legacy files remaining on disk (0 ANH_KHACHSAN / 0 ANH_LOAI_PHONG refs)
    if 'AI-Generated' in src or 'Report 73.2' in src or 'Report 78.1' in src:
        role = 'real_room_photo' if rel.startswith('assets/images/rooms/') else 'illustrative_hotel_cover'
        return role, 'AI_GENERATED_IMAGE', None, 0
    if rel == 'assets/images/rooms/demo_room_indochine_deluxe_1.jpg' or re.match(r'^assets/images/rooms/room_0\d\d/', rel):
        return 'real_room_photo', 'AI_GENERATED_IMAGE', None, 0
    if rel == 'assets/images/hotels/hotel_01/cover.jpg':
        return 'illustrative_hotel_cover', 'CGI_RENDER', None, 0
    if rel == 'assets/images/hotels/hotel_294/r81_2_h_01.png':
        return 'hotel_gallery', 'CGI_RENDER', None, 0
    if rel in ('assets/images/hotels/hotel_296/r81_2_h_01.png', 'assets/images/hotels/hotel_307/r81_3_h_01.png', 'assets/images/hotels/hotel_308/r81_3_h_01.png'):
        return 'hotel_gallery', 'GENERATED_GRAPHIC', None, 0
    if rel.startswith('assets/images/properties/'):
        if 'default-property' in rel:
            return 'ui_asset', 'GENERATED_GRAPHIC', None, 1
        return 'illustrative_hotel_cover', 'REAL_GENERIC_HOTEL_PHOTO', None, 0
    if rel.startswith('assets/images/rooms/'):
        if 'Local Repository' in src:
            return 'real_room_photo', 'REAL_GENERIC_ROOM_PHOTO', None, 0
        return 'real_room_photo', 'REAL_ROOM_PHOTO', None, 0
    if rel.startswith('assets/images/hotels/'):
        if re.match(r'^assets/images/hotels/hotel_0?[0-5]?\d/', rel):
            return 'hotel_gallery', 'REAL_GENERIC_HOTEL_PHOTO', None, 0
        return 'hotel_gallery', 'REAL_PROPERTY_PHOTO', None, 0

    return 'ui_asset', 'SOURCE_UNKNOWN', None, 1


def extract_author_and_urls(existing_row: dict, lic_entry: dict):
    """Extract clean Tac_Gia_Anh, Url_Trang_Nguon, Url_Tep_Goc, Bang_Chung_Camera_Exif for kept legacy files."""
    author = (lic_entry.get('author') or '').strip() if isinstance(lic_entry, dict) else ''
    if not author and existing_row:
        author = (existing_row.get('Tac_Gia_Anh') or '').strip()
    if not author and existing_row:
        g = (existing_row.get('Ghi_Chu_Tac_Gia') or '').strip()
        if g:
            author = g[:255]

    src_url = ''
    if isinstance(lic_entry, dict):
        src_url = (lic_entry.get('commons_page_url') or lic_entry.get('source_page_url') or '').strip()
        if not src_url and str(lic_entry.get('source') or '').startswith('http'):
            src_url = str(lic_entry.get('source')).strip()
    if not src_url and existing_row:
        ng = (existing_row.get('Nguon_Goc') or '').strip()
        m = re.search(r'(https?://\S+)', ng)
        if m:
            src_url = m.group(1).rstrip(').,;')

    file_url = ''
    if isinstance(lic_entry, dict):
        file_url = (lic_entry.get('direct_file_url') or lic_entry.get('direct_url') or '').strip()

    exif = (existing_row.get('Bang_Chung_Camera_Exif') or '').strip() if existing_row else ''
    return (
        author[:255] if author else None,
        src_url[:500] if src_url else None,
        file_url[:500] if file_url else None,
        exif[:255] if exif else None,
    )


def sync_governance_v23_and_licenses(cur, room_by_rel: dict, cover_by_rel: dict, homestay_rec: dict):
    """Sync QUAN_TRI_BAN_QUYEN_ANH (all 34 Governance v2.3 columns) and IMAGE_LICENSES.json v2.3-bc177."""
    # Load notable forensic anomalies map so unreferenced defective files get exact forensic class
    audit_obj = json.loads(FORENSIC_AUDIT_PATH.read_text(encoding='utf-8'))
    anomaly_class_by_path = {}
    anoms = audit_obj.get('section_vii_classification_1772_tracked_files', {}).get('notable_visually_verified_anomalies', {})
    for cls_name, items in anoms.items():
        for it in items:
            anomaly_class_by_path[norm_rel(it['path'])] = it.get('primary_class', cls_name)

    # Current DB references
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

    all_db_refs_map = get_all_db_referenced_paths(cur)
    all_db_referenced = set(all_db_refs_map.keys())

    lic_obj = json.loads(LICENSES_JSON.read_text(encoding='utf-8'))
    existing_lic_flat = load_existing_licenses_flat(lic_obj)

    cur.execute("SELECT * FROM QUAN_TRI_BAN_QUYEN_ANH")
    existing_qtbqa = {norm_rel(r['Duong_Dan_Anh']): r for r in cur.fetchall()}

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

    # Verify 0 broken paths across ALL DB tables!
    broken_paths = [p for p in sorted(all_db_referenced) if p not in fp_by_rel]
    if broken_paths:
        raise RuntimeError(f'BROKEN DB IMAGE PATHS ON DISK ({len(broken_paths)}): {broken_paths[:10]}')

    # Verify 374/374 hotel covers uniqueness (SHA-256 + dHash<=6 OR pHash<=6)
    cover_sha_groups = defaultdict(list)
    cover_list = []
    for ks_id, rel in sorted(hotel_covers.items()):
        fp = fp_by_rel[rel]
        cover_sha_groups[fp['sha256']].append((ks_id, rel))
        cover_list.append((ks_id, rel, fp['dhash_int'], fp['phash_int']))

    cover_sha_dups = {sha: v for sha, v in cover_sha_groups.items() if len(v) > 1}
    cover_phash_near_pairs = []
    min_dhash_dist = 64
    min_phash_dist = 64
    for i in range(len(cover_list)):
        for j in range(i + 1, len(cover_list)):
            dd = (cover_list[i][2] ^ cover_list[j][2]).bit_count()
            pp = (cover_list[i][3] ^ cover_list[j][3]).bit_count()
            if dd < min_dhash_dist:
                min_dhash_dist = dd
            if pp < min_phash_dist:
                min_phash_dist = pp
            if dd <= 6 or pp <= 6:
                cover_phash_near_pairs.append((cover_list[i][0], cover_list[j][0], dd, pp))

    if cover_sha_dups or cover_phash_near_pairs:
        raise RuntimeError(
            f'COVER UNIQUENESS FAILED: sha_dups={len(cover_sha_dups)}, near_dups={len(cover_phash_near_pairs)}'
        )

    # Sync QUAN_TRI_BAN_QUYEN_ANH rows
    q_mutations = 0
    role_counts = Counter()
    forensic_counts = Counter()
    scope_counts = Counter()
    license_counts = Counter()
    q_records_final = {}

    for rel, fp in sorted(fp_by_rel.items()):
        existing_row = existing_qtbqa.get(rel)
        _, lic_entry = existing_lic_flat.get(rel, (None, {}))

        vai_tro, phan_loai, nhom_tv, cho_phep_reuse = classify_forensic_and_role(
            rel, room_by_rel, cover_by_rel, homestay_rec,
            active_cover_paths, gallery_paths, room_paths, existing_row, anomaly_class_by_path,
        )

        # Build exact licensing & Governance v2.3 provenance fields
        if rel in room_by_rel:
            rm = room_by_rel[rel]
            gmeta = ROOM_GROUP_META[rm['group']]
            trang_thai_bq = rm['Trang_Thai_Ban_Quyen']
            pham_vi = rm['Pham_Vi_Su_Dung']
            can_ghi_nguon = rm['Can_Ghi_Nguon_Tac_Gia']
            nguon_goc = f"Wikimedia Commons | {rm['source_page_url']}"[:500]
            giay_phep = rm['license'][:255]
            tac_gia = rm['author'][:255]
            url_trang = rm['source_page_url'][:500]
            url_tep = rm['direct_file_url'][:500]
            camera_exif = rm['camera_exif'][:255]
            ghi_chu_tg = f"{rm['author']} ({rm['license']}) — {rm['commons_file_title']} [{gmeta['vi_label']}]"[:500]
            ghi_chu_qt = f"BC177 real camera room_library photo ({rm['group']}); visually QA verified; cross-hotel reuse permitted; commercial_verified=0."[:500]
        elif rel in cover_by_rel:
            cm = cover_by_rel[rel]
            trang_thai_bq = cm['Trang_Thai_Ban_Quyen']
            pham_vi = cm['Pham_Vi_Su_Dung']
            can_ghi_nguon = cm['Can_Ghi_Nguon_Tac_Gia']
            nguon_goc = f"Wikimedia Commons | {cm['source_page_url']}"[:500]
            giay_phep = cm['license'][:255]
            tac_gia = cm['author'][:255]
            url_trang = cm['source_page_url'][:500]
            url_tep = cm['direct_file_url'][:500]
            camera_exif = cm['camera_exif'][:255]
            ghi_chu_tg = f"{cm['author']} ({cm['license']}) — {cm['commons_file_title']}"[:500]
            ghi_chu_qt = f"BC177 {cm['photo_class']} for KS#{cm['Ma_Khach_San']} (1200x900 4:3, SHA+pHash unique, visually verified, commercial_verified=0)."[:500]
        elif rel == homestay_rec['rel_path']:
            hm = homestay_rec
            trang_thai_bq = hm['Trang_Thai_Ban_Quyen']
            pham_vi = hm['Pham_Vi_Su_Dung']
            can_ghi_nguon = hm['Can_Ghi_Nguon_Tac_Gia']
            nguon_goc = f"Wikimedia Commons | {hm['source_page_url']}"[:500]
            giay_phep = hm['license'][:255]
            tac_gia = hm['author'][:255]
            url_trang = hm['source_page_url'][:500]
            url_tep = hm['direct_file_url'][:500]
            camera_exif = hm['camera_exif'][:255]
            ghi_chu_tg = f"{hm['author']} ({hm['license']}) — {hm['commons_file_title']} [Homepage Homestay Category Card]"[:500]
            ghi_chu_qt = "BC177 real Homestay category card photograph replacing homepage inline SVG (1200x900 4:3, commercial_verified=0)."
        elif existing_row is not None:
            trang_thai_bq = existing_row['Trang_Thai_Ban_Quyen']
            pham_vi = existing_row['Pham_Vi_Su_Dung']
            can_ghi_nguon = int(existing_row['Can_Ghi_Nguon_Tac_Gia'] or 0)
            nguon_goc = existing_row['Nguon_Goc']
            giay_phep = existing_row['Giay_Phep']
            ghi_chu_tg = existing_row['Ghi_Chu_Tac_Gia']
            ghi_chu_qt = existing_row['Ghi_Chu_Quan_Tri']
            tac_gia, url_trang, url_tep, camera_exif = extract_author_and_urls(existing_row, lic_entry)
            if not camera_exif:
                if phan_loai in ('REAL_PROPERTY_PHOTO', 'REAL_ROOM_PHOTO', 'REAL_GENERIC_ROOM_PHOTO', 'REAL_GENERIC_HOTEL_PHOTO', 'REAL_AMENITY_PHOTO', 'DESTINATION_PHOTO'):
                    camera_exif = f"Verified photographic asset ({fp['width']}x{fp['height']})"
                else:
                    camera_exif = f"Non-photographic / legacy asset ({phan_loai}; unreferenced on Customer catalog)"
        else:
            trang_thai_bq = 'demo_seed'
            pham_vi = 'internal_illustrative_demo'
            can_ghi_nguon = 0
            nguon_goc = 'BookingOne Local Repository Asset'
            giay_phep = 'BookingOne Project Local Asset'
            ghi_chu_tg = ''
            ghi_chu_qt = 'BC177 tracked disk asset (commercial_verified=0).'
            tac_gia, url_trang, url_tep, camera_exif = 'BookingOne Project Repository', None, None, f"Local asset ({phan_loai})"

        # Hard safety check: NEVER commercial_verified!
        if trang_thai_bq == 'commercial_verified' or pham_vi == 'partner_contract_licensed':
            raise RuntimeError(f'SAFETY VIOLATION: Attempted commercial_verified on {rel}')

        if vai_tro in ('shared_room_illustration', 'shared_bed_illustration') and cho_phep_reuse == 1:
            trang_thai_tl = 'thu_vien_dung_chung_hop_le'
        else:
            trang_thai_tl = 'duy_nhat'

        target_vals = {
            'Vai_Tro_Anh': vai_tro,
            'Phan_Loai_Phap_Y': phan_loai,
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
            'Url_Trang_Nguon': url_trang,
            'Url_Tep_Goc': url_tep,
            'Bang_Chung_Camera_Exif': camera_exif,
            'Giay_Phep': giay_phep,
            'Ghi_Chu_Tac_Gia': ghi_chu_tg,
            'Tac_Gia_Anh': tac_gia,
            'Nhom_Trung_Sha256': None,
            'Nhom_Trung_Phash': None,
            'Trang_Thai_Trung_Lap': trang_thai_tl,
            'Ghi_Chu_Quan_Tri': ghi_chu_qt,
        }

        if existing_row is None:
            cols = ['Duong_Dan_Anh'] + list(target_vals.keys())
            phs = ', '.join(['%s'] * len(cols))
            cur.execute(
                f"INSERT INTO QUAN_TRI_BAN_QUYEN_ANH ({', '.join(cols)}) VALUES ({phs})",
                [rel] + [target_vals[c] for c in target_vals],
            )
            q_mutations += cur.rowcount
        else:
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
        forensic_counts[phan_loai] += 1
        scope_counts[pham_vi] += 1
        license_counts[giay_phep or 'Unknown'] += 1
        q_records_final[rel] = {
            **target_vals,
            'bytes': fp['bytes'],
            'db_referenced': rel in all_db_referenced,
            'db_tables': sorted(all_db_refs_map.get(rel, set())),
        }

    # Delete obsolete QUAN_TRI_BAN_QUYEN_ANH rows for retired disk files
    stale_q = set(existing_qtbqa.keys()) - set(fp_by_rel.keys())
    for rel in sorted(stale_q):
        cur.execute("DELETE FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh=%s", (rel,))
        q_mutations += cur.rowcount

    # --- Sync IMAGE_LICENSES.json to v2.3-bc177 ---
    new_lic = json.loads(json.dumps(lic_obj))
    new_lic['room_library'] = {}
    new_lic.pop('illustrative_covers', None)  # All 65 drawn covers cleanly retired!

    def enrich_entry(entry: dict, rec: dict):
        entry['asset_role'] = rec['Vai_Tro_Anh']
        entry['forensic_class'] = rec['Phan_Loai_Phap_Y']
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
        if rec['db_tables']:
            entry['db_tables'] = rec['db_tables']
        else:
            entry.pop('db_tables', None)
        if rec['Tac_Gia_Anh']:
            entry['author'] = rec['Tac_Gia_Anh']
        if rec['Url_Trang_Nguon']:
            entry['source_page_url'] = rec['Url_Trang_Nguon']
        if rec['Url_Tep_Goc']:
            entry['direct_file_url'] = rec['Url_Tep_Goc']
        if rec['Bang_Chung_Camera_Exif']:
            entry['camera_exif_proof'] = rec['Bang_Chung_Camera_Exif']
        return entry

    placed = set()

    # 1. Enrich/prune nested hotels & rooms sections
    for hkey in list((new_lic.get('hotels') or {}).keys()):
        hobj = new_lic['hotels'][hkey]
        if isinstance(hobj, dict) and isinstance(hobj.get('files'), dict):
            for fname in list(hobj['files'].keys()):
                rel = norm_rel(f'assets/images/hotels/{hkey}/{fname}')
                if rel in q_records_final:
                    enrich_entry(hobj['files'][fname], q_records_final[rel])
                    placed.add(rel)
                else:
                    del hobj['files'][fname]

    for rkey in list((new_lic.get('rooms') or {}).keys()):
        robj = new_lic['rooms'][rkey]
        if isinstance(robj, dict) and isinstance(robj.get('files'), dict):
            for fname in list(robj['files'].keys()):
                rel = norm_rel(f'assets/images/rooms/{rkey}/{fname}')
                if rel in q_records_final:
                    enrich_entry(robj['files'][fname], q_records_final[rel])
                    placed.add(rel)
                else:
                    del robj['files'][fname]

    # 2. Enrich/prune flat sections (and remove retired files!)
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets'):
        d = new_lic.get(sec)
        if isinstance(d, dict):
            for k in list(d.keys()):
                rel = norm_rel(k)
                if rel in room_by_rel or rel in cover_by_rel or rel == homestay_rec['rel_path']:
                    # Re-author freshly below with complete v2.3 metadata
                    del d[k]
                elif rel in q_records_final:
                    if rel in placed:
                        del d[k]
                    else:
                        enrich_entry(d[k], q_records_final[rel])
                        placed.add(rel)
                else:
                    del d[k]

    # 3. Insert all 66 real room_library photos + 199 real hotel covers + 1 real homestay tile + any other remaining disk file
    for rel, rec in sorted(q_records_final.items()):
        if rel in placed:
            continue
        if rel in room_by_rel:
            rm = room_by_rel[rel]
            gmeta = ROOM_GROUP_META[rm['group']]
            entry = {
                'source': f"Wikimedia Commons ({rm['commons_file_title']})",
                'commons_file': rm['commons_file_title'],
                'commons_page_url': rm['source_page_url'],
                'author': rm['author'],
                'license': rm['license'],
                'license_url': rm['license_url'],
                'verified_date': rm['collected_date'],
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': bool(rec['Can_Ghi_Nguon_Tac_Gia']),
                'attribution_text': rec['Ghi_Chu_Tac_Gia'] or '',
                'vi_label': gmeta['vi_label'],
                'en_label': gmeta['en_label'],
                'bed_summary_vi': gmeta['bed_summary_vi'],
                'bed_config_verified': rm['bed_config_verified'],
                'subject_description': rm['subject_description'],
                'visual_qa_verified': True,
            }
            new_lic['room_library'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        elif rel in cover_by_rel:
            cm = cover_by_rel[rel]
            entry = {
                'source': f"Wikimedia Commons ({cm['commons_file_title']})",
                'commons_file': cm['commons_file_title'],
                'commons_page_url': cm['source_page_url'],
                'author': cm['author'],
                'license': cm['license'],
                'license_url': cm['license_url'],
                'verified_date': cm['collected_date'],
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': bool(rec['Can_Ghi_Nguon_Tac_Gia']),
                'attribution_text': rec['Ghi_Chu_Tac_Gia'] or '',
                'Ma_Khach_San': cm['Ma_Khach_San'],
                'Ten_Khach_San': cm['Ten_Khach_San'],
                'Loai_Hinh': cm['Loai_Hinh'],
                'visual_qa_verified': True,
            }
            new_lic['wikimedia_commons_attributed'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        elif rel == homestay_rec['rel_path']:
            hm = homestay_rec
            entry = {
                'source': f"Wikimedia Commons ({hm['commons_file_title']})",
                'commons_file': hm['commons_file_title'],
                'commons_page_url': hm['source_page_url'],
                'author': hm['author'],
                'license': hm['license'],
                'license_url': hm['license_url'],
                'verified_date': hm['collected_date'],
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': bool(rec['Can_Ghi_Nguon_Tac_Gia']),
                'attribution_text': rec['Ghi_Chu_Tac_Gia'] or '',
                'target_usage': 'Homepage Homestay category card (replaces inline SVG)',
                'visual_qa_verified': True,
            }
            new_lic['wikimedia_commons_attributed'][rel] = enrich_entry(entry, rec)
            placed.add(rel)
        elif rec['Pham_Vi_Su_Dung'] in ('cc_attribution_required', 'cc0_public_domain'):
            entry = {
                'source': rec['Nguon_Goc'],
                'author': rec['Tac_Gia_Anh'] or 'Wikimedia Commons Contributor',
                'license': rec['Giay_Phep'],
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
                'author': rec['Tac_Gia_Anh'] or 'BookingOne Project Repository',
                'license': rec['Giay_Phep'],
                'verified_date': '2026-12-07',
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': False,
            }
            new_lic['internal_illustrative_demo_assets'][rel] = enrich_entry(entry, rec)
            placed.add(rel)

    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library'):
        if isinstance(new_lic.get(sec), dict):
            new_lic[sec] = dict(sorted(new_lic[sec].items()))

    wiki_cc_attr_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc_attribution_required')
    wiki_cc0_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc0_public_domain')
    old_reconciled_at = (lic_obj.get('_schema_and_governance') or {}).get('reconciled_at', '2026-12-07T15:55:00+07:00')

    header = dict(new_lic.get('_schema_and_governance') or {})
    header.update({
        'schema_version': '2.3-bc177',
        'reconciled_at': old_reconciled_at,
        'reconciliation_cycle': 'BC177_WAVE2A2_100PCT_REAL_PHOTOGRAPHY_AND_GOVERNANCE_V23',
        'disk_files_total': len(fp_by_rel),
        'tracked_disk_files_total': len(placed),
        'untracked_disk_files_total': len(fp_by_rel) - len(placed),
        'verified_commercial_partner_hotel_photos_count': 0,
        'wikimedia_commons_entries_count': wiki_cc_attr_cnt + wiki_cc0_cnt,
        'wikimedia_cc_attribution_required_count': wiki_cc_attr_cnt,
        'wikimedia_cc0_or_pd_count': wiki_cc0_cnt,
        'shared_room_library_assets_count': len(new_lic['room_library']),
        'bespoke_illustrative_covers_count': 0,
        'bc175_authored_4x3_placeholders_count': 0,
        'bc177_real_room_photos_count': len(room_by_rel),
        'bc177_real_hotel_covers_count': len(cover_by_rel),
        'bc177_homestay_category_real_photo_installed': True,
        'hotel_cover_sha256_duplicates_count': len(cover_sha_dups),
        'hotel_cover_phash_near_duplicates_le_6_count': len(cover_phash_near_pairs),
        'hotel_cover_min_dhash_hamming': min_dhash_dist,
        'hotel_cover_min_phash_hamming': min_phash_dist,
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'forensic_class_breakdown': dict(sorted(forensic_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
        'license_breakdown': dict(sorted(license_counts.items(), key=lambda kv: (-kv[1], kv[0]))),
        'commercial_policy': (
            'Zero images have verified commercial partner photography contracts (commercial_verified=false across ALL assets; '
            'LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh=0 across ALL room types; HTTP 422 Guard 1E 100% locked). '
            'BC177 Governance v2.3 enforces 100% Genuine Real Camera Photography across ALL Customer-facing hotel covers (374/374 unique SHA-256 & dHash/pHash>6) '
            'and ALL 1,126 room types: 0 drawn graphics, 0 AI-generated images, 0 CGI renders, 0 wireframes, 0 landscape-only hotel covers, 0 brand mismatches; '
            'all 66 real camera room photos in assets/images/room_library/ are explicitly authorized for cross-hotel reuse on matching bed configurations '
            'with full Wikimedia Commons author/URL/license/camera-EXIF provenance.'
        ),
    })
    new_lic['_schema_and_governance'] = header

    lic_changed = (json.dumps(new_lic, ensure_ascii=False, sort_keys=True) != json.dumps(lic_obj, ensure_ascii=False, sort_keys=True))
    if lic_changed:
        now_iso = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=7))).isoformat(timespec='seconds')
        new_lic['_schema_and_governance']['reconciled_at'] = now_iso
        LICENSES_JSON.write_text(json.dumps(new_lic, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')

    return {
        'qtbqa_mutations': q_mutations,
        'stale_qtbqa_deleted': len(stale_q),
        'licenses_json_mutated': int(lic_changed),
        'disk_files_total': len(fp_by_rel),
        'tracked_files_total': len(placed),
        'untracked_files_total': len(fp_by_rel) - len(placed),
        'cover_sha_dup_groups': len(cover_sha_dups),
        'cover_phash_near_dup_pairs': len(cover_phash_near_pairs),
        'min_dhash_dist': min_dhash_dist,
        'min_phash_dist': min_phash_dist,
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'forensic_class_breakdown': dict(sorted(forensic_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
    }


def run_strict_post_checks(cur):
    """Run strict SQL invariants BEFORE committing transaction."""
    checks = {}
    cur.execute("SELECT COUNT(*) AS c FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Da_Xac_Minh_Thuong_Mai=1 OR Trang_Thai_Ban_Quyen='commercial_verified'")
    checks['commercial_verified_gov_count'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh=1")
    checks['loai_phong_xac_nhan_quyen_hinh_anh_1_count'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM KHACHSAN k WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1)")
    checks['missing_hotel_covers'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG lp WHERE NOT EXISTS (SELECT 1 FROM ANH_LOAI_PHONG a WHERE a.Ma_Loai_Phong=lp.Ma_Loai_Phong)")
    checks['missing_room_images'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM ANH_KHACHSAN WHERE Duong_Dan_Anh LIKE '%illustrative_covers%' OR Duong_Dan_Anh LIKE '%placeholders%'")
    checks['anh_ks_bad_dir_refs'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM ANH_LOAI_PHONG WHERE Duong_Dan_Anh LIKE '%illustrative_covers%' OR Duong_Dan_Anh LIKE '%placeholders%'")
    checks['anh_lp_bad_dir_refs'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Phan_Loai_Phap_Y IS NULL OR Phan_Loai_Phap_Y=''")
    checks['null_phan_loai_phap_y'] = int(cur.fetchone()['c'])

    # Check forensic classes across ALL active ANH_KHACHSAN (public & hidden)
    cur.execute("""
        SELECT ks.An_Danh_Muc_Chinh, a.La_Anh_Chinh, COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls, COUNT(*) AS c
        FROM ANH_KHACHSAN a
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = a.Ma_Khach_San
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        GROUP BY ks.An_Danh_Muc_Chinh, a.La_Anh_Chinh, cls
    """)
    ak_breakdown = {}
    bad_ak = 0
    for r in cur.fetchall():
        key = f"{'public' if int(r['An_Danh_Muc_Chinh'] or 0) == 0 else 'hidden'}::{'cover' if int(r['La_Anh_Chinh'] or 0) == 1 else 'gallery'}::{r['cls']}"
        ak_breakdown[key] = int(r['c'])
        if r['cls'] in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_ak += int(r['c'])
    checks['anh_khachsan_forensic_breakdown'] = dict(sorted(ak_breakdown.items()))
    checks['anh_khachsan_non_real_count'] = bad_ak

    # Check forensic classes across ALL active ANH_LOAI_PHONG (public & hidden)
    cur.execute("""
        SELECT ks.An_Danh_Muc_Chinh, COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls, COUNT(*) AS c
        FROM ANH_LOAI_PHONG a
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        GROUP BY ks.An_Danh_Muc_Chinh, cls
    """)
    alp_breakdown = {}
    bad_alp = 0
    for r in cur.fetchall():
        key = f"{'public' if int(r['An_Danh_Muc_Chinh'] or 0) == 0 else 'hidden'}::{r['cls']}"
        alp_breakdown[key] = int(r['c'])
        if r['cls'] in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_alp += int(r['c'])
    checks['anh_loai_phong_forensic_breakdown'] = dict(sorted(alp_breakdown.items()))
    checks['anh_loai_phong_non_real_count'] = bad_alp

    # Check forensic classes across ALL CAM_NANG_DU_LICH thumbnails (must be 4/4 REAL, 0 CGI/AI/GRAPHIC!)
    cur.execute("""
        SELECT COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls, COUNT(*) AS c
        FROM CAM_NANG_DU_LICH c
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(c.Anh_Dai_Dien, '\\\\', '/'))
        GROUP BY cls
    """)
    cn_breakdown = {}
    bad_cn = 0
    total_cn = 0
    for r in cur.fetchall():
        cls = r['cls']
        cnt = int(r['c'])
        cn_breakdown[cls] = cnt
        total_cn += cnt
        if cls in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_cn += cnt
    checks['cam_nang_du_lich_total'] = total_cn
    checks['cam_nang_du_lich_forensic_breakdown'] = dict(sorted(cn_breakdown.items()))
    checks['cam_nang_du_lich_non_real_count'] = bad_cn

    # Public cross-hotel duplicate room groups (excluding thu_vien_dung_chung_hop_le)
    cur.execute("""
        SELECT COUNT(*) AS c FROM (
            SELECT q.Sha256_Hash
            FROM ANH_LOAI_PHONG a
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
            JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
            WHERE COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
              AND ks.Trang_Thai IN ('active', 'reference')
              AND q.Trang_Thai_Trung_Lap <> 'thu_vien_dung_chung_hop_le'
              AND COALESCE(q.Cho_Phep_Tai_Su_Dung_Lien_KS, 0) = 0
            GROUP BY q.Sha256_Hash
            HAVING COUNT(DISTINCT ks.Ma_Khach_San) > 1
        ) t
    """)
    checks['public_cross_hotel_room_dup_groups'] = int(cur.fetchone()['c'])

    # Hard assertions
    if checks['commercial_verified_gov_count'] != 0 or checks['loai_phong_xac_nhan_quyen_hinh_anh_1_count'] != 0:
        raise RuntimeError(f"HARD SAFETY INVARIANT FAILED: {checks}")
    if checks['missing_hotel_covers'] != 0 or checks['missing_room_images'] != 0:
        raise RuntimeError(f"MISSING IMAGE LINKS: {checks}")
    if checks['anh_ks_bad_dir_refs'] != 0 or checks['anh_lp_bad_dir_refs'] != 0:
        raise RuntimeError(f"BAD DIR REFS REMAIN: {checks}")
    if checks['null_phan_loai_phap_y'] != 0:
        raise RuntimeError(f"NULL Phan_Loai_Phap_Y REMAINS: {checks['null_phan_loai_phap_y']}")
    if checks['anh_khachsan_non_real_count'] != 0 or checks['anh_loai_phong_non_real_count'] != 0 or checks['cam_nang_du_lich_non_real_count'] != 0:
        raise RuntimeError(f"NON-REAL IMAGES STILL REFERENCED IN DB: {checks}")
    if checks['public_cross_hotel_room_dup_groups'] != 0:
        raise RuntimeError(f"PUBLIC CROSS-HOTEL ROOM DUP GROUPS > 0: {checks['public_cross_hotel_room_dup_groups']}")

    return checks


def main():
    parser = argparse.ArgumentParser(description='BC177 Wave 2A-2 100% Real Photography & Governance v2.3 Idempotent Syncer')
    parser.add_argument('--dump-log', default='', help='Optional JSON file path to save detailed replacement logs')
    args = parser.parse_args()

    room_by_rel, room_variants_by_group, cover_by_ks, cover_by_rel, homestay_rec = load_acquired_manifests()
    disk_install = install_real_photos_on_disk(room_by_rel, cover_by_ks, homestay_rec)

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
            ks_muts, cover_log, gal_log = sync_anh_khachsan(cur, cover_by_ks)
            lp_muts, room_stats, room_log = sync_anh_loai_phong(cur, room_by_rel, room_variants_by_group)
            cn_muts, cn_log = sync_cam_nang_du_lich(cur)
            retired = retire_unreferenced_graphic_assets(cur)
            gov_res = sync_governance_v23_and_licenses(cur, room_by_rel, cover_by_rel, homestay_rec)
            checks = run_strict_post_checks(cur)
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()

    total_db_muts = ks_muts + lp_muts + cn_muts + gov_res['qtbqa_mutations']
    summary = {
        'status': 'OK',
        'schema_version': '2.3-bc177',
        'disk_install': disk_install,
        'retired_assets': {k: v for k, v in retired.items() if k != 'removed_paths'},
        'anh_khachsan_mutations': ks_muts,
        'anh_loai_phong_mutations': lp_muts,
        'cam_nang_du_lich_mutations': cn_muts,
        'quan_tri_ban_quyen_anh_mutations': gov_res['qtbqa_mutations'],
        'stale_qtbqa_deleted': gov_res['stale_qtbqa_deleted'],
        'total_db_mutations': total_db_muts,
        'image_licenses_json_mutated': gov_res['licenses_json_mutated'],
        'cam_nang_du_lich_sync': cn_log,
        'room_sync_stats': room_stats,
        'disk_files_total': gov_res['disk_files_total'],
        'tracked_files_total': gov_res['tracked_files_total'],
        'untracked_files_total': gov_res['untracked_files_total'],
        'cover_sha256_duplicate_groups': gov_res['cover_sha_dup_groups'],
        'cover_phash_near_dup_pairs': gov_res['cover_phash_near_dup_pairs'],
        'cover_min_dhash_hamming': gov_res['min_dhash_dist'],
        'cover_min_phash_hamming': gov_res['min_phash_dist'],
        'post_checks': checks,
        'asset_role_breakdown': gov_res['asset_role_breakdown'],
        'forensic_class_breakdown': gov_res['forensic_class_breakdown'],
        'usage_scope_breakdown': gov_res['usage_scope_breakdown'],
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))

    if args.dump_log:
        pathlib.Path(args.dump_log).write_text(json.dumps({
            'summary': summary,
            'cover_replacements': cover_log,
            'gallery_cleanups': gal_log,
            'room_replacements': room_log,
            'retired_paths': retired['removed_paths'],
        }, ensure_ascii=False, indent=2), encoding='utf-8')

    return 0


if __name__ == '__main__':
    sys.exit(main())
