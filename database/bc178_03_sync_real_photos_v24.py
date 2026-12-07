#!/usr/bin/env python3
"""
BC178 Wave 2A-2 — Real Photography Semantic Sync, 18-Group/74-Photo Room Library,
6 Exact-Property Hotel Covers, 15 TINH_THANH Real Destination Photos & Governance v2.4 Syncer.

STRICT DB TABLE OWNERSHIP (ONLY):
  - ANH_KHACHSAN
  - ANH_LOAI_PHONG
  - TINH_THANH (Hinh_Anh column ONLY)
  - QUAN_TRI_BAN_QUYEN_ANH
NEVER modifies KHACHSAN, LOAI_PHONG, LOAI_PHONG_GIUONG, PHONG_TON, GIA_PHONG, or any other table.
NEVER promotes any image to commercial_verified / Da_Xac_Minh_Thuong_Mai = 1.
NEVER sets LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh = 1.

STRICT DISK OWNERSHIP (ONLY):
  - booking_khach_san/assets/images/room_library/            (18 canonical groups / 74 real camera photos)
  - booking_khach_san/assets/images/hotels/bc178_ks*.jpg     (6 new exact REAL_PROPERTY_PHOTO covers; retires 6 replaced generic bc177_ks* ONLY after 0 DB refs verified)
  - booking_khach_san/assets/images/destinations/bc178_*.jpg (15 new real Wikimedia Vietnam DESTINATION_PHOTO province covers)
  - booking_khach_san/assets/images/IMAGE_LICENSES.json      (upgraded to schema_version 2.4-bc178)

IDEMPOTENCY GUARANTEE:
  - Run #1 syncs all 37 staged real photos, applies 173 semantic room remappings + 137 new room assignments
    + 32 enriched-room checks + 6 exact hotel covers + 15 TINH_THANH destination photos + 23 legacy Wikimedia URL backfills,
    retires the 6 replaced generic bc177_ks* covers, and upgrades IMAGE_LICENSES.json to v2.4-bc178.
  - Run #2 proves 0 disk ops, 0 DB mutations, and 0 IMAGE_LICENSES.json mutations.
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
DEST_DIR = IMG_ROOT / 'destinations'
LICENSES_JSON = IMG_ROOT / 'IMAGE_LICENSES.json'

EVIDENCE_IMG_DIR = REPO_ROOT / 'evidence' / 'bc178' / '03_image_audit'
STAGED_MANIFEST_PATH = EVIDENCE_IMG_DIR / 'STAGED_REAL_PHOTOS_BC178.json'
SEMANTIC_MATCH_PATH = EVIDENCE_IMG_DIR / 'IMAGE_ROOM_SEMANTIC_MATCH_BC178.json'
LEDGER_RECON_PATH = EVIDENCE_IMG_DIR / 'IMAGE_LEDGER_RECONCILIATION_BC178.json'
MIGRATION_PROOF_PATH = REPO_ROOT / 'evidence' / 'bc178' / '02_room_completion' / 'MIGRATION_EXECUTION_PROOF_BC178.json'

_DCT_COS = [[math.cos((2 * x + 1) * u * math.pi / 64.0) for x in range(32)] for u in range(8)]
IMAGE_EXTS = {'.jpg', '.jpeg', '.png', '.webp', '.gif', '.svg'}

# Canonical 18 shared real room & bed photo library groups (74 real camera photos total)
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
        'en_label': 'Triple Room (1 Double + 1 Single / 3 Single Beds)',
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
        'vi_label': 'Family Suite (Suite Gia Đình Nhiều Giường / Đa Khu)',
        'en_label': 'Family Suite (Multi-Bed / Multi-Zone Suite)',
        'bed_summary_vi': '2 giường lớn hoặc suite đa khu phòng ngủ & phòng khách',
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
    'bunk_bed': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Giường Tầng (Bunk Bed)',
        'en_label': 'Hotel Bunk Bed Room',
        'bed_summary_vi': 'Giường tầng khách sạn 2 tầng có thang chuyên biệt',
    },
    'sofa_bed': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Có Sofa Giường (Sofa Bed)',
        'en_label': 'Hotel Sofa-Bed Suite',
        'bed_summary_vi': 'Giường chính kết hợp sofa giường ngủ (sleeper sofa)',
    },
    'extra_bed': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Kê Thêm Giường Phụ (Extra Bed)',
        'en_label': 'Hotel Extra / Folding Rollaway Bed',
        'bed_summary_vi': 'Giường phụ / giường gấp bổ sung (tách biệt giường tầng)',
    },
    'bathroom_standard': {
        'asset_role': 'shared_bed_illustration',
        'vi_label': 'Phòng Tắm Riêng Tiêu Chuẩn',
        'en_label': 'En-suite Modern Hotel Bathroom',
        'bed_summary_vi': 'Phòng tắm hiện đại vách kính đứng',
    },
}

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

# Verified via Wikimedia Commons API (23/23 legacy Wikimedia rows previously missing Url_Trang_Nguon)
LEGACY_WIKIMEDIA_BACKFILL_23 = {
    'assets/images/hotels/bc176_ks443_silk_path_hotel_hanoi.jpg': {
        'commons_file': 'File:Silk Path, 195-199 Hàng Bông, Hà Nội 001.JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Silk_Path,_195-199_H%C3%A0ng_B%C3%B4ng,_H%C3%A0_N%E1%BB%99i_001.JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/9/90/Silk_Path%2C_195-199_H%C3%A0ng_B%C3%B4ng%2C_H%C3%A0_N%E1%BB%99i_001.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Phan Minh Tuấn',
    },
    'assets/images/hotels/bc176_ks446_sheraton_hanoi_hotel.jpg': {
        'commons_file': 'File:Sheraton Hanoi Hotel.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Sheraton_Hanoi_Hotel.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/b/b0/Sheraton_Hanoi_Hotel.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Quacam555',
    },
    'assets/images/hotels/bc176_ks448_pan_pacific_hanoi.jpg': {
        'commons_file': 'File:Pan Pacific Hanoi.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Pan_Pacific_Hanoi.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/7/7f/Pan_Pacific_Hanoi.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Amenoc',
    },
    'assets/images/hotels/bc176_ks452_lotte_hotel_hanoi.jpg': {
        'commons_file': 'File:Lotte Tower Hanoi - NKS (9 to 16).jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Lotte_Tower_Hanoi_-_NKS_(9_to_16).jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/d/d1/Lotte_Tower_Hanoi_-_NKS_%289_to_16%29.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'NKSTTSSHNVN',
    },
    'assets/images/hotels/bc176_ks454_khach_san_ha_noi_daewoo.jpg': {
        'commons_file': 'File:Hanoi Daewoo Hotel.JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Hanoi_Daewoo_Hotel.JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/a/a8/Hanoi_Daewoo_Hotel.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Daaé',
    },
    'assets/images/hotels/bc176_ks457_fortuna_hotel_hanoi.jpg': {
        'commons_file': 'File:Fortuna Hotel Hanoi (IMG 0038).JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Fortuna_Hotel_Hanoi_(IMG_0038).JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/c/cc/Fortuna_Hotel_Hanoi_%28IMG_0038%29.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Quenhitran',
    },
    'assets/images/hotels/bc176_ks459_intercontinental_hanoi_landm.jpg': {
        'commons_file': 'File:Tòa nhà Keangnam Hanoi Landmark Tower, Cầu Giấy, Hà Nội 001.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:T%C3%B2a_nh%C3%A0_Keangnam_Hanoi_Landmark_Tower,_C%E1%BA%A7u_Gi%E1%BA%A5y,_H%C3%A0_N%E1%BB%99i_001.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/0/00/T%C3%B2a_nh%C3%A0_Keangnam_Hanoi_Landmark_Tower%2C_C%E1%BA%A7u_Gi%E1%BA%A5y%2C_H%C3%A0_N%E1%BB%99i_001.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Phan Minh Tuấn',
    },
    'assets/images/hotels/bc176_ks460_hyatt_regency_west_hanoi.jpg': {
        'commons_file': 'File:Hyatt Regency West Hanoi, Nam Từ Liêm, Hà Nội 002.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Hyatt_Regency_West_Hanoi,_Nam_T%E1%BB%AB_Li%C3%AAm,_H%C3%A0_N%E1%BB%99i_002.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/9/9a/Hyatt_Regency_West_Hanoi%2C_Nam_T%E1%BB%AB_Li%C3%AAm%2C_H%C3%A0_N%E1%BB%99i_002.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Phan Minh Tuấn',
    },
    'assets/images/hotels/bc176_ks463_khach_san_grand_plaza_hanoi.jpg': {
        'commons_file': 'File:Charm Vit Tower - Grand Plaza Hanoi Hotel (IMG 0164).JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Charm_Vit_Tower_-_Grand_Plaza_Hanoi_Hotel_(IMG_0164).JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/c/c7/Charm_Vit_Tower_-_Grand_Plaza_Hanoi_Hotel_%28IMG_0164%29.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Quenhitran',
    },
    'assets/images/hotels/bc176_ks472_saigon_dalat_hotel.jpg': {
        'commons_file': 'File:Saigon Dalat Hotel 01.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Saigon_Dalat_Hotel_01.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/a/a8/Saigon_Dalat_Hotel_01.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Diane Selwyn (talk)',
    },
    'assets/images/hotels/bc176_ks479_mercure_dalat_resort.jpg': {
        'commons_file': 'File:Hoang Anh Dalat Resort 02.JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Hoang_Anh_Dalat_Resort_02.JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/9/9d/Hoang_Anh_Dalat_Resort_02.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Diane Selwyn (talk)',
    },
    'assets/images/hotels/bc176_ks492_wyndham_soleil_danang.jpg': {
        'commons_file': 'File:Wyndham Soleil Đà Nẵng, Tháp D.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Wyndham_Soleil_%C4%90%C3%A0_N%E1%BA%B5ng,_Th%C3%A1p_D.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/8/87/Wyndham_Soleil_%C4%90%C3%A0_N%E1%BA%B5ng%2C_Th%C3%A1p_D.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/hotels/bc176_ks493_four_points_by_sheraton_dana.jpg': {
        'commons_file': 'File:Four Points by Sheraton Đà Nẵng.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Four_Points_by_Sheraton_%C4%90%C3%A0_N%E1%BA%B5ng.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/0/0a/Four_Points_by_Sheraton_%C4%90%C3%A0_N%E1%BA%B5ng.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/hotels/bc176_ks498_a_la_carte_danang_beach.jpg': {
        'commons_file': 'File:A La Carte Danang Beach.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:A_La_Carte_Danang_Beach.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/f/fd/A_La_Carte_Danang_Beach.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/hotels/bc176_ks499_grand_tourane_hotel.jpg': {
        'commons_file': 'File:Grand Tourane Hotel.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Grand_Tourane_Hotel.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/e/e2/Grand_Tourane_Hotel.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/hotels/bc176_ks505_hyatt_regency_danang_resort_.jpg': {
        'commons_file': 'File:Hyatt Regency Danang, Beach View, March 2014.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Hyatt_Regency_Danang,_Beach_View,_March_2014.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/6/64/Hyatt_Regency_Danang%2C_Beach_View%2C_March_2014.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Tungnguyen47',
    },
    'assets/images/hotels/bc176_ks512_wyndham_danang_golden_bay_ho.jpg': {
        'commons_file': 'File:Danang Golden Bay Hotel.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Danang_Golden_Bay_Hotel.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/4/44/Danang_Golden_Bay_Hotel.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/hotels/bc176_ks518_melia_vinpearl_danang_riverf.jpg': {
        'commons_file': 'File:Vinpearl Condotel Riverfront Đà Nẵng.jpeg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Vinpearl_Condotel_Riverfront_%C4%90%C3%A0_N%E1%BA%B5ng.jpeg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/4/4e/Vinpearl_Condotel_Riverfront_%C4%90%C3%A0_N%E1%BA%B5ng.jpeg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Linhcandng (thảo luận)',
    },
    'assets/images/rooms/room_012/r78_7_family.jpg': {
        'commons_file': 'File:Hotel room Hotel Burgenland in Eisenstadt.JPG',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Hotel_room_Hotel_Burgenland_in_Eisenstadt.JPG',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/a/aa/Hotel_room_Hotel_Burgenland_in_Eisenstadt.JPG?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Usien',
    },
    'assets/images/rooms/room_015/r78_7_family.jpg': {
        'commons_file': 'File:Forest Of Hope Guest House.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Forest_Of_Hope_Guest_House.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/e/e3/Forest_Of_Hope_Guest_House.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Rasse2',
    },
    'assets/images/rooms/room_046/r78_7_chalet.jpg': {
        'commons_file': 'File:Cozy wooden cabin interior with seating area and bedroom space.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Cozy_wooden_cabin_interior_with_seating_area_and_bedroom_space.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/f/fe/Cozy_wooden_cabin_interior_with_seating_area_and_bedroom_space.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Shixart1985',
    },
    'assets/images/rooms/room_047/r78_7_chalet.jpg': {
        'commons_file': 'File:Rustic wood cabin interior with dining table kitchenette and bedroom area.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Rustic_wood_cabin_interior_with_dining_table_kitchenette_and_bedroom_area.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/8/8e/Rustic_wood_cabin_interior_with_dining_table_kitchenette_and_bedroom_area.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Shixart1985',
    },
    'assets/images/rooms/room_050/r78_8_deluxe.jpg': {
        'commons_file': 'File:Modern bedroom design in a stylish hotel room featuring geometric patterns and soft linens.jpg',
        'source_page_url': 'https://commons.wikimedia.org/wiki/File:Modern_bedroom_design_in_a_stylish_hotel_room_featuring_geometric_patterns_and_soft_linens.jpg',
        'direct_file_url': 'https://upload.wikimedia.org/wikipedia/commons/e/e3/Modern_bedroom_design_in_a_stylish_hotel_room_featuring_geometric_patterns_and_soft_linens.jpg?utm_source=commons.wikimedia.org&utm_campaign=imageinfo&utm_content=original',
        'author': 'Shixart1985',
    },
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


def copy_if_changed(src: pathlib.Path, dst: pathlib.Path) -> str:
    """Return 'unchanged', 'overwritten', or 'created'."""
    dst.parent.mkdir(parents=True, exist_ok=True)
    if dst.is_file():
        if sha256_file(src) == sha256_file(dst):
            return 'unchanged'
        shutil.copy2(src, dst)
        return 'overwritten'
    shutil.copy2(src, dst)
    return 'created'


def room_group_from_rel(rel: str) -> str:
    fn = norm_rel(rel).split('/')[-1].rsplit('.', 1)[0]
    return re.sub(r'_\d\d$', '', fn)


def license_to_gov_fields(lic_str: str):
    lic = (lic_str or '').strip()
    low = lic.lower()
    if low in ('cc0', 'public domain', 'pd', 'cc0 1.0'):
        return 'cc0_public_domain', 'cc0_public_domain', 0
    return 'cc_attribution_required', 'cc_attribution_required', 1


def build_room_caption(grp: str) -> str:
    gmeta = ROOM_GROUP_META[grp]
    return (
        f"Ảnh chụp thực tế minh họa nhóm {gmeta['vi_label']} "
        f"({gmeta['bed_summary_vi']} — Thư viện ảnh thật dùng chung BookingOne, "
        f"không phải ảnh chụp trực tiếp phòng đối tác)"
    )[:255]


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


def load_bc178_inputs():
    """Load STAGED_REAL_PHOTOS_BC178.json, IMAGE_ROOM_SEMANTIC_MATCH_BC178.json, and MIGRATION_EXECUTION_PROOF_BC178.json."""
    staged_raw = json.loads(STAGED_MANIFEST_PATH.read_text(encoding='utf-8'))
    sem_raw = json.loads(SEMANTIC_MATCH_PATH.read_text(encoding='utf-8'))
    mig_raw = json.loads(MIGRATION_PROOF_PATH.read_text(encoding='utf-8'))

    # 1. 16 Staged room_library upgrades (4 family_suite + 4 bunk_bed + 4 sofa_bed + 4 extra_bed)
    staged_rooms_by_rel = {}
    for item in staged_raw['staged_room_library_upgrades_16']:
        rel = norm_rel(item['target_live_rel_path'])
        src_abs = REPO_ROOT / item['staged_rel_path']
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged room photo: {src_abs}')
        if sha256_file(src_abs) != item['sha256']:
            raise RuntimeError(f'SHA-256 mismatch on staged room photo: {src_abs}')
        grp = item['group']
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        staged_rooms_by_rel[rel] = {
            'rel_path': rel,
            'target_filename': item['target_library_filename'],
            'src_abs': src_abs,
            'group': grp,
            'is_primary': bool(item.get('is_primary')),
            'origin': item.get('origin', 'new_wikimedia_commons'),
            'reused_from_live_rel_path': item.get('reused_from_live_rel_path'),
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
            'camera_exif': (item.get('camera_exif_or_photo_proof') or '')[:255],
            'visual_qa_note': item.get('visual_qa_note', ''),
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
    if len(staged_rooms_by_rel) != 16:
        raise RuntimeError(f'Expected 16 staged room upgrades; got {len(staged_rooms_by_rel)}')

    # 2. 6 Staged exact-property hotel covers (KS#357, #387, #419, #439, #458, #462)
    staged_covers_by_ks = {}
    staged_covers_by_rel = {}
    retire_bc177_paths = []
    for item in staged_raw['staged_exact_property_hotel_covers_6']:
        ks_id = int(item['Ma_Khach_San'])
        rel = norm_rel(item['target_live_rel_path'])
        src_abs = REPO_ROOT / item['staged_rel_path']
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged hotel cover: {src_abs}')
        if sha256_file(src_abs) != item['sha256']:
            raise RuntimeError(f'SHA-256 mismatch on staged hotel cover: {src_abs}')
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        old_rel = norm_rel(item['replaces_current_cover_path'])
        retire_bc177_paths.append(old_rel)
        rec = {
            'Ma_Khach_San': ks_id,
            'Ten_Khach_San': item['Ten_Khach_San'],
            'Ten_Tinh_Thanh': item.get('Ten_Tinh_Thanh', ''),
            'replaces_cover_path': old_rel,
            'rel_path': rel,
            'src_abs': src_abs,
            'phan_loai_phap_y': 'REAL_PROPERTY_PHOTO',
            'vai_tro_anh': 'hotel_cover',
            'source_platform': item.get('source_platform', 'wikimedia_commons'),
            'commons_file_title': item.get('commons_file_title', ''),
            'source_page_url': item.get('source_page_url', ''),
            'direct_file_url': item.get('direct_file_url', ''),
            'author': item.get('author', 'Wikimedia Commons Contributor'),
            'license': lic,
            'license_url': item.get('license_url') or LICENSE_URL_MAP.get(lic, ''),
            'collected_date': item.get('collected_date', '2026-12-07'),
            'identity_proof': item.get('identity_proof', ''),
            'camera_exif': (item.get('camera_exif_or_photo_proof') or '')[:255],
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
        staged_covers_by_ks[ks_id] = rec
        staged_covers_by_rel[rel] = rec
    if len(staged_covers_by_ks) != 6:
        raise RuntimeError(f'Expected 6 staged exact hotel covers; got {len(staged_covers_by_ks)}')

    # 3. 15 Staged TINH_THANH real Wikimedia Vietnam destination photos (TT#7..#10, #12..#22)
    staged_dest_by_tt = {}
    staged_dest_by_rel = {}
    for item in staged_raw['staged_tinh_thanh_destinations_15']:
        tt_id = int(item['Ma_Tinh_Thanh'])
        rel = norm_rel(item['target_live_rel_path'])
        src_abs = REPO_ROOT / item['staged_rel_path']
        if not src_abs.is_file():
            raise FileNotFoundError(f'Missing staged destination photo: {src_abs}')
        if sha256_file(src_abs) != item['sha256']:
            raise RuntimeError(f'SHA-256 mismatch on staged destination photo: {src_abs}')
        lic = item['license']
        t_bq, pham_vi, can_attr = license_to_gov_fields(lic)
        rec = {
            'Ma_Tinh_Thanh': tt_id,
            'Ten_Tinh_Thanh': item['Ten_Tinh_Thanh'],
            'rel_path': rel,
            'src_abs': src_abs,
            'phan_loai_phap_y': 'DESTINATION_PHOTO',
            'vai_tro_anh': 'destination_banner',
            'source_platform': item.get('source_platform', 'wikimedia_commons'),
            'commons_file_title': item.get('commons_file_title', ''),
            'source_page_url': item.get('source_page_url', ''),
            'direct_file_url': item.get('direct_file_url', ''),
            'author': item.get('author', 'Wikimedia Commons Contributor'),
            'license': lic,
            'license_url': item.get('license_url') or LICENSE_URL_MAP.get(lic, ''),
            'collected_date': item.get('collected_date', '2026-12-07'),
            'subject_description': item.get('subject_description', ''),
            'camera_exif': (item.get('camera_exif_or_photo_proof') or '')[:255],
            'Trang_Thai_Ban_Quyen': t_bq,
            'Pham_Vi_Su_Dung': pham_vi,
            'Can_Ghi_Nguon_Tac_Gia': can_attr,
        }
        staged_dest_by_tt[tt_id] = rec
        staged_dest_by_rel[rel] = rec
    if len(staged_dest_by_tt) != 15:
        raise RuntimeError(f'Expected 15 staged destination photos; got {len(staged_dest_by_tt)}')

    # 4. 173 Exact semantic remappings
    remapping_plan_173 = sem_raw['wave2_exact_remapping_plan']
    if len(remapping_plan_173) != 173:
        raise RuntimeError(f'Expected 173 remappings; got {len(remapping_plan_173)}')

    # 5. New 137 rooms (LP#1178..#1314) & 32 enriched bed rooms
    handoff = mig_raw['stage_2a2_handoff']
    new_room_ids_137 = []
    for h in handoff['assigned_new_rooms_by_hotel_21']:
        for lpid in h['ma_loai_phong_ids']:
            new_room_ids_137.append(int(lpid))
    new_room_ids_137 = sorted(new_room_ids_137)
    if len(new_room_ids_137) != 137:
        raise RuntimeError(f'Expected 137 new room IDs; got {len(new_room_ids_137)}')
    enriched_bed_ids_32 = sorted(int(x) for x in handoff['enriched_bed_rooms_32_ids'])
    if len(enriched_bed_ids_32) != 32:
        raise RuntimeError(f'Expected 32 enriched bed room IDs; got {len(enriched_bed_ids_32)}')

    return (
        staged_rooms_by_rel,
        staged_covers_by_ks,
        staged_covers_by_rel,
        retire_bc177_paths,
        staged_dest_by_tt,
        staged_dest_by_rel,
        remapping_plan_173,
        new_room_ids_137,
        enriched_bed_ids_32,
    )


def install_staged_photos_on_disk(staged_rooms_by_rel, staged_covers_by_ks, staged_dest_by_tt):
    """Idempotently copy all 37 visually-verified staged real photos onto webroot disk."""
    ops = {
        'rooms_overwritten': 0,
        'rooms_created': 0,
        'rooms_unchanged': 0,
        'covers_created': 0,
        'covers_overwritten': 0,
        'covers_unchanged': 0,
        'destinations_created': 0,
        'destinations_overwritten': 0,
        'destinations_unchanged': 0,
        'total_disk_writes': 0,
    }

    for rel, rec in sorted(staged_rooms_by_rel.items()):
        st = copy_if_changed(rec['src_abs'], WEBROOT / rel)
        ops[f'rooms_{st}'] += 1
        if st != 'unchanged':
            ops['total_disk_writes'] += 1

    for ks_id, rec in sorted(staged_covers_by_ks.items()):
        st = copy_if_changed(rec['src_abs'], WEBROOT / rec['rel_path'])
        ops[f'covers_{st}'] += 1
        if st != 'unchanged':
            ops['total_disk_writes'] += 1

    for tt_id, rec in sorted(staged_dest_by_tt.items()):
        st = copy_if_changed(rec['src_abs'], WEBROOT / rec['rel_path'])
        ops[f'destinations_{st}'] += 1
        if st != 'unchanged':
            ops['total_disk_writes'] += 1

    # Verify exact 18 groups / 74 unique SHA-256 real camera photos in room_library/
    room_files = sorted(f for f in ROOM_LIB_DIR.iterdir() if f.is_file() and f.suffix.lower() in IMAGE_EXTS)
    room_groups = defaultdict(list)
    room_shas = set()
    for f in room_files:
        rel = norm_rel(f.relative_to(WEBROOT).as_posix())
        grp = room_group_from_rel(rel)
        if grp not in ROOM_GROUP_META:
            raise RuntimeError(f'Unexpected room_library group: {grp} ({f.name})')
        room_groups[grp].append(rel)
        room_shas.add(sha256_file(f))

    if len(room_files) != 74 or len(room_groups) != 18:
        raise RuntimeError(f'Expected 74 files across 18 groups in room_library/; got {len(room_files)} across {len(room_groups)}')
    if len(room_shas) != 74:
        raise RuntimeError(f'Expected 74 distinct SHA-256 hashes in room_library/; got {len(room_shas)}')

    # Sort each group with primary file first, then _02, _03, ...
    for grp in room_groups:
        room_groups[grp].sort(key=lambda r: (0 if r.endswith(f'/{grp}.jpg') else 1, r))

    return ops, dict(room_groups)


def resolve_room_group_and_variants_v24(lp_row: dict, groups_map: dict, room_variants_by_group: dict):
    """
    Deterministic BC178 18-group semantic room photo resolver (fixes BC177 triple-by-capacity bug
    and cleanly separates bunk_bed / sofa_bed / extra_bed / triple 3-single vs double+single).
    Returns (group_name, candidate_rel_paths_list).
    """
    name = ascii_low(lp_row.get('Ten_Loai_Phong', ''))
    hang = ascii_low(lp_row.get('Hang_Phong_Chuan', ''))
    bed_txt = ascii_low(lp_row.get('Loai_Giuong', ''))
    htype = ascii_low(lp_row.get('Hotel_Loai_Hinh', ''))

    g1 = groups_map.get(1, {})
    all_codes = set()
    for gm in groups_map.values():
        all_codes.update(gm.keys())

    n_single = g1.get('single', 0)
    n_double = g1.get('double', 0)
    n_queen = g1.get('queen', 0)
    n_king = g1.get('king', 0)
    n_large = n_double + n_queen + n_king

    # 1. Explicit bunk bed OR hostel dorm -> dedicated bunk_bed group
    if ('bunk' in all_codes or 'bunk' in name or 'giuong tang' in name
            or 'giuong tang' in bed_txt or 'dorm' in name):
        return 'bunk_bed', room_variants_by_group['bunk_bed']

    # 2. Explicit sofa_bed (when not a structural villa/bungalow or multi-large-bed family suite)
    if 'sofa_bed' in all_codes and hang not in ('villa', 'bungalow', 'family suite') and n_large < 2:
        return 'sofa_bed', room_variants_by_group['sofa_bed']

    # 3. Explicit extra_bed-only structured config -> dedicated extra_bed group
    if 'extra_bed' in all_codes and n_large == 0 and n_single == 0:
        return 'extra_bed', room_variants_by_group['extra_bed']

    # 4. Structural accommodation types (Bungalow / Villa / Apartment / Condo / Studio / Residence)
    if any(k in name for k in ('bungalow', 'nha go', 'chalet')) or hang == 'bungalow':
        return 'bungalow', room_variants_by_group['bungalow']
    if any(k in name for k in ('villa', 'biet thu')) or hang == 'villa':
        return 'villa', room_variants_by_group['villa']
    if (any(k in name for k in ('apartment', 'can ho', 'condotel', 'condo', 'residence', 'studio', 'penthouse'))
            or hang in ('apartment', 'studio')) and 'family suite' not in name:
        return 'apartment', room_variants_by_group['apartment']

    # 5. Connecting room
    if any(k in name for k in ('connecting', 'thong nhau', 'lien ke', 'ket noi')) or hang == 'connecting room':
        return 'connecting_room', room_variants_by_group['connecting_room']

    # 6. Family Suite / Multi-bed Suite
    is_family_kw = ('family' in name or 'gia dinh' in name)
    is_multi_br_kw = any(k in name for k in ('2 bedroom', '2-bedroom', 'two bedroom', 'two-bedroom', '3 bedroom', '3-bedroom', '2 phong ngu'))
    if hang == 'family suite' or (is_family_kw and ('suite' in name or is_multi_br_kw)):
        return 'family_suite', room_variants_by_group['family_suite']
    if ('suite' in name or hang == 'suite') and (n_large >= 2 or (n_large >= 1 and n_single >= 2) or is_multi_br_kw):
        return 'family_suite', room_variants_by_group['family_suite']

    # 7. Family Room (only if not strictly 1-bed-only)
    total_beds_g1 = sum(g1.values())
    if (is_family_kw or hang == 'family room') and not (total_beds_g1 == 1 and n_large == 1 and len(groups_map) == 1):
        return 'family_room', room_variants_by_group['family_room']

    # 8. Exact structured bed config (NEVER infer triple solely from Tong_Suc_Chua == 3!)
    if n_large >= 2 or 'quad' in name or hang == 'quadruple':
        return 'quadruple_room', room_variants_by_group['quadruple_room']

    if n_single >= 3 and n_large == 0:
        # Pure 3-single triple -> strictly triple_room_02.jpg (3 separate single beds!)
        return 'triple_room', ['assets/images/room_library/triple_room_02.jpg']
    if n_large >= 1 and n_single >= 1:
        # 1 double/queen/king + 1 single -> strictly double+single triple photos (NEVER triple_room_02.jpg!)
        return 'triple_room', [
            'assets/images/room_library/triple_room.jpg',
            'assets/images/room_library/triple_room_03.jpg',
            'assets/images/room_library/triple_room_04.jpg',
        ]
    if (not g1) and ('triple' in name or 'tripple' in name or hang == 'triple'):
        return 'triple_room', [
            'assets/images/room_library/triple_room.jpg',
            'assets/images/room_library/triple_room_03.jpg',
            'assets/images/room_library/triple_room_04.jpg',
        ]

    if n_single >= 2 and n_large == 0:
        return 'twin_room', room_variants_by_group['twin_room']
    if (not g1) and ('twin' in name or '2 giuong don' in bed_txt or hang == 'twin'):
        return 'twin_room', room_variants_by_group['twin_room']

    if (n_single == 1 and n_large == 0) or ((not g1) and ('single' in name or hang == 'single')):
        return 'single_room', room_variants_by_group['single_room']

    if n_king >= 1 and n_queen == 0:
        return 'king_room', room_variants_by_group['king_room']
    if n_queen >= 1 and n_king == 0:
        return 'queen_room', room_variants_by_group['queen_room']
    if n_double >= 1:
        if hang in ('deluxe', 'executive', 'suite') or any(k in name for k in ('deluxe', 'premier', 'executive', 'club', 'grand', 'luxury', 'suite')):
            return 'deluxe_room', room_variants_by_group['deluxe_room']
        return 'double_room', room_variants_by_group['double_room']

    # 9. Fallback when structured beds are honestly NULL/updating
    if hang in ('deluxe', 'executive', 'suite') or any(k in name for k in ('deluxe', 'premier', 'executive', 'club', 'grand', 'luxury', 'presidential', 'royal', 'suite', 'upper house')):
        return 'deluxe_room', room_variants_by_group['deluxe_room']
    if 'biet thu' in htype:
        return 'villa', room_variants_by_group['villa']
    if 'can ho' in htype:
        return 'apartment', room_variants_by_group['apartment']
    return 'double_room', room_variants_by_group['double_room']


def sync_anh_khachsan_6_exact(cur, staged_covers_by_ks: dict):
    """Upgrade the 6 exact-property hotel covers in ANH_KHACHSAN (KS#357, #387, #419, #439, #458, #462)."""
    mutations = 0
    log = []
    for ks_id, rec in sorted(staged_covers_by_ks.items()):
        target_rel = rec['rel_path']
        mo_ta = (
            f"Ảnh chụp thực tế ngoại thất {rec['Ten_Khach_San']} "
            f"({rec['license']}; nguồn Wikimedia Commons — {rec['author']})"
        )[:255]
        cur.execute(
            "SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta "
            "FROM ANH_KHACHSAN WHERE Ma_Khach_San=%s "
            "ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC",
            (ks_id,),
        )
        rows = cur.fetchall()
        if not rows:
            raise RuntimeError(f'KS#{ks_id} has no ANH_KHACHSAN row!')
        main_r = rows[0]
        old_p = norm_rel(main_r['Duong_Dan_Anh'])
        changed = (
            old_p != target_rel
            or int(main_r['La_Anh_Chinh'] or 0) != 1
            or int(main_r['Thu_Tu_Hien_Thi'] or 0) != 1
            or (main_r['Mo_Ta'] or '') != mo_ta
        )
        if changed:
            cur.execute(
                "UPDATE ANH_KHACHSAN SET Duong_Dan_Anh=%s, La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                (target_rel, mo_ta, main_r['Ma_Anh']),
            )
            mutations += cur.rowcount
        log.append({
            'Ma_Khach_San': ks_id,
            'Ten_Khach_San': rec['Ten_Khach_San'],
            'Ma_Anh': int(main_r['Ma_Anh']),
            'old_path': old_p,
            'new_path': target_rel,
            'action': 'updated_in_place' if changed else 'verified_unchanged',
        })
    return mutations, log


def sync_tinh_thanh_15_dest(cur, staged_dest_by_tt: dict):
    """Replace ALL 15 legacy AI-generated TINH_THANH.Hinh_Anh pointers with real Wikimedia destination photos."""
    mutations = 0
    log = []
    for tt_id, rec in sorted(staged_dest_by_tt.items()):
        target_rel = rec['rel_path']
        cur.execute("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh, Hinh_Anh FROM TINH_THANH WHERE Ma_Tinh_Thanh=%s", (tt_id,))
        row = cur.fetchone()
        if not row:
            raise RuntimeError(f'TINH_THANH #{tt_id} not found!')
        old_rel = norm_rel(row['Hinh_Anh'])
        if old_rel != target_rel:
            cur.execute("UPDATE TINH_THANH SET Hinh_Anh=%s WHERE Ma_Tinh_Thanh=%s", (target_rel, tt_id))
            mutations += cur.rowcount
            action = 'updated_in_place'
        else:
            action = 'verified_unchanged'
        log.append({
            'Ma_Tinh_Thanh': tt_id,
            'Ten_Tinh_Thanh': row['Ten_Tinh_Thanh'],
            'old_path': old_rel,
            'new_path': target_rel,
            'action': action,
        })
    return mutations, log


def sync_anh_loai_phong_v24(
    cur,
    remapping_plan_173: list,
    new_room_ids_137: list,
    enriched_bed_ids_32: list,
    room_variants_by_group: dict,
):
    """
    1. Apply ALL 173 exact semantic remappings (updating Duong_Dan_Anh & 18-group Mo_Ta idempotently).
    2. Sync Mo_Ta on the 2 remaining family_suite rows (LP#633, LP#1074) so all 122 family_suite rows use upgraded caption.
    3. Assign exact bed-matching real photos to ALL +137 newly inserted rooms (LP#1178..#1314).
    4. Re-check all 32 bed-enriched rooms AND validate 0 semantic bed mismatches across ALL 1,263 rooms!
    """
    mutations = 0
    remap_updated = 0
    remap_unchanged = 0
    new_inserted = 0
    new_unchanged = 0
    remap_log = []
    new_rooms_log = []

    valid_room_paths = {p for lst in room_variants_by_group.values() for p in lst}

    # --- 1. Apply ALL 173 exact semantic remappings ---
    remapped_ma_ids = set()
    for item in remapping_plan_173:
        ma_anh = int(item['Ma_Anh'])
        lp_id = int(item['Ma_Loai_Phong'])
        target_path = norm_rel(item['recommended_wave2_path'])
        target_grp = item['recommended_wave2_group']
        if target_path not in valid_room_paths:
            raise RuntimeError(f'Remapping target path not in 74-photo room_library: {target_path}')
        if room_group_from_rel(target_path) != target_grp:
            raise RuntimeError(f'Group mismatch on remapping Ma_Anh={ma_anh}: {target_path} vs {target_grp}')

        cur.execute("SELECT Ma_Anh, Ma_Loai_Phong, Duong_Dan_Anh, Mo_Ta FROM ANH_LOAI_PHONG WHERE Ma_Anh=%s", (ma_anh,))
        row = cur.fetchone()
        if not row:
            raise RuntimeError(f'ANH_LOAI_PHONG Ma_Anh={ma_anh} (LP#{lp_id}) not found!')
        if int(row['Ma_Loai_Phong']) != lp_id:
            raise RuntimeError(f'Ma_Anh={ma_anh} belongs to LP#{row["Ma_Loai_Phong"]}, expected LP#{lp_id}')

        old_p = norm_rel(row['Duong_Dan_Anh'])
        target_mo_ta = build_room_caption(target_grp)
        if old_p != target_path or (row['Mo_Ta'] or '') != target_mo_ta:
            cur.execute(
                "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, Mo_Ta=%s WHERE Ma_Anh=%s",
                (target_path, target_mo_ta, ma_anh),
            )
            mutations += cur.rowcount
            remap_updated += 1
            action = 'updated'
        else:
            remap_unchanged += 1
            action = 'verified_unchanged'

        remapped_ma_ids.add(ma_anh)
        remap_log.append({
            'Ma_Anh': ma_anh,
            'Ma_Loai_Phong': lp_id,
            'category': item['mismatch_category'],
            'old_path': old_p,
            'new_path': target_path,
            'new_group': target_grp,
            'action': action,
        })

    # --- 2. Align upgraded family_suite caption on the remaining 2 family_suite rows (LP#633, LP#1074) ---
    fs_caption = build_room_caption('family_suite')
    cur.execute("SELECT Ma_Anh, Duong_Dan_Anh, Mo_Ta FROM ANH_LOAI_PHONG WHERE Duong_Dan_Anh LIKE 'assets/images/room_library/family_suite%'")
    fs_caption_synced = 0
    for r in cur.fetchall():
        if int(r['Ma_Anh']) in remapped_ma_ids:
            continue
        if (r['Mo_Ta'] or '') != fs_caption:
            cur.execute("UPDATE ANH_LOAI_PHONG SET Mo_Ta=%s WHERE Ma_Anh=%s", (fs_caption, r['Ma_Anh']))
            mutations += cur.rowcount
            fs_caption_synced += 1

    # --- 3. Load structured beds for ALL LOAI_PHONG ---
    cur.execute("""
        SELECT lpg.Ma_Loai_Phong, lpg.Nhom_Cau_Hinh, lpg.So_Luong_Giuong, lgc.Ma_Code
        FROM LOAI_PHONG_GIUONG lpg
        JOIN LOAI_GIUONG_CHUAN lgc ON lgc.Ma_Loai_Giuong = lpg.Ma_Loai_Giuong
    """)
    beds_by_lp = defaultdict(lambda: defaultdict(lambda: defaultdict(int)))
    for b in cur.fetchall():
        beds_by_lp[int(b['Ma_Loai_Phong'])][int(b['Nhom_Cau_Hinh'] or 1)][ascii_low(b['Ma_Code'])] += int(b['So_Luong_Giuong'] or 0)

    # --- 4. Assign exact bed-matching real photos to ALL +137 newly inserted rooms (LP#1178..#1314) ---
    phs = ','.join(['%s'] * len(new_room_ids_137))
    cur.execute(f"""
        SELECT lp.Ma_Loai_Phong, lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan,
               lp.Loai_Giuong, lp.So_Nguoi_Lon_Toi_Da, lp.So_Tre_Em_Toi_Da, lp.Tong_Suc_Chua_Toi_Da,
               lp.Cho_Phep_Giuong_Phu, ks.Ten_Khach_San, ks.Loai_Hinh AS Hotel_Loai_Hinh
        FROM LOAI_PHONG lp
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        WHERE lp.Ma_Loai_Phong IN ({phs})
        ORDER BY lp.Ma_Khach_San ASC, lp.Ma_Loai_Phong ASC
    """, new_room_ids_137)
    new_lps = cur.fetchall()
    if len(new_lps) != 137:
        raise RuntimeError(f'Expected 137 new LOAI_PHONG rows in DB; got {len(new_lps)}')

    hotel_group_counter = Counter()
    new_group_dist = Counter()
    for lp in new_lps:
        lp_id = int(lp['Ma_Loai_Phong'])
        ks_id = int(lp['Ma_Khach_San'])
        grp, variants = resolve_room_group_and_variants_v24(lp, beds_by_lp.get(lp_id, {}), room_variants_by_group)
        v_idx = hotel_group_counter[(ks_id, grp)] % len(variants)
        hotel_group_counter[(ks_id, grp)] += 1
        target_path = variants[v_idx]
        target_mo_ta = build_room_caption(grp)
        new_group_dist[grp] += 1

        cur.execute(
            "SELECT Ma_Anh, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta "
            "FROM ANH_LOAI_PHONG WHERE Ma_Loai_Phong=%s ORDER BY La_Anh_Chinh DESC, Thu_Tu_Hien_Thi ASC, Ma_Anh ASC",
            (lp_id,),
        )
        ex_rows = cur.fetchall()
        if not ex_rows:
            cur.execute(
                "INSERT INTO ANH_LOAI_PHONG (Ma_Loai_Phong, Duong_Dan_Anh, La_Anh_Chinh, Thu_Tu_Hien_Thi, Mo_Ta) "
                "VALUES (%s, %s, 1, 1, %s)",
                (lp_id, target_path, target_mo_ta),
            )
            mutations += cur.rowcount
            new_inserted += 1
            action = 'inserted'
        else:
            r0 = ex_rows[0]
            old_p = norm_rel(r0['Duong_Dan_Anh'])
            if (old_p != target_path or int(r0['La_Anh_Chinh'] or 0) != 1
                    or int(r0['Thu_Tu_Hien_Thi'] or 0) != 1 or (r0['Mo_Ta'] or '') != target_mo_ta):
                cur.execute(
                    "UPDATE ANH_LOAI_PHONG SET Duong_Dan_Anh=%s, La_Anh_Chinh=1, Thu_Tu_Hien_Thi=1, Mo_Ta=%s WHERE Ma_Anh=%s",
                    (target_path, target_mo_ta, r0['Ma_Anh']),
                )
                mutations += cur.rowcount
                action = 'updated'
            else:
                new_unchanged += 1
                action = 'verified_unchanged'

        new_rooms_log.append({
            'Ma_Loai_Phong': lp_id,
            'Ma_Khach_San': ks_id,
            'Ten_Loai_Phong': lp['Ten_Loai_Phong'],
            'Loai_Giuong': lp['Loai_Giuong'],
            'group': grp,
            'assigned_path': target_path,
            'action': action,
        })

    # --- 5. Full-catalog semantic validator across ALL 1,263 LOAI_PHONG (including 32 enriched + 137 new!) ---
    semantic_report = validate_all_1263_rooms_semantic(cur, beds_by_lp, enriched_bed_ids_32)
    if semantic_report['total_semantic_mismatches'] != 0:
        raise RuntimeError(
            f"SEMANTIC VALIDATOR FAILED ({semantic_report['total_semantic_mismatches']} mismatches): "
            f"{semantic_report['mismatches'][:10]}"
        )

    stats = {
        'remapping_plan_total': len(remapping_plan_173),
        'remapping_updated': remap_updated,
        'remapping_verified_unchanged': remap_unchanged,
        'family_suite_remaining_captions_synced': fs_caption_synced,
        'new_137_inserted': new_inserted,
        'new_137_verified_unchanged': new_unchanged,
        'new_137_group_distribution': dict(sorted(new_group_dist.items())),
        'semantic_validation': semantic_report,
    }
    return mutations, stats, remap_log, new_rooms_log


def validate_all_1263_rooms_semantic(cur, beds_by_lp: dict, enriched_bed_ids_32: list):
    """Verify 1,263/1,263 LOAI_PHONG have valid real photos AND 0 semantic bed mismatches across the entire catalog."""
    cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG")
    total_lp = int(cur.fetchone()['c'])

    cur.execute("""
        SELECT lp.Ma_Loai_Phong
        FROM LOAI_PHONG lp
        WHERE NOT EXISTS (SELECT 1 FROM ANH_LOAI_PHONG a WHERE a.Ma_Loai_Phong = lp.Ma_Loai_Phong)
    """)
    missing_lp = [int(r['Ma_Loai_Phong']) for r in cur.fetchall()]

    cur.execute("""
        SELECT a.Ma_Anh, a.Ma_Loai_Phong, a.Duong_Dan_Anh, a.La_Anh_Chinh,
               lp.Ma_Khach_San, lp.Ten_Loai_Phong, lp.Hang_Phong_Chuan, lp.Loai_Giuong,
               lp.Cho_Phep_Giuong_Phu, ks.An_Danh_Muc_Chinh
        FROM ANH_LOAI_PHONG a
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        ORDER BY a.Ma_Loai_Phong, a.La_Anh_Chinh DESC, a.Ma_Anh
    """)
    all_rows = cur.fetchall()

    mismatches = []
    lib_group_usage = Counter()
    enriched_checked = {}

    for r in all_rows:
        p = norm_rel(r['Duong_Dan_Anh'])
        if not p.startswith('assets/images/room_library/'):
            continue
        ma = int(r['Ma_Anh'])
        lpid = int(r['Ma_Loai_Phong'])
        grp = room_group_from_rel(p)
        fn = p.split('/')[-1]
        lib_group_usage[grp] += 1

        groups_map = beds_by_lp.get(lpid, {})
        all_codes = set()
        for gm in groups_map.values():
            all_codes.update(gm.keys())

        has_bunk = 'bunk' in all_codes
        has_sofa = 'sofa_bed' in all_codes
        has_extra = 'extra_bed' in all_codes
        name_low = ascii_low(r['Ten_Loai_Phong'])
        hang_low = ascii_low(r['Hang_Phong_Chuan'])

        # Helper: check if ANY structured bed group matches a predicate
        def any_group(pred):
            return any(pred(gm) for gm in groups_map.values())

        g1 = groups_map.get(1, {})
        n_king_g1 = g1.get('king', 0)
        n_queen_g1 = g1.get('queen', 0)
        n_large_g1 = g1.get('double', 0) + n_queen_g1 + n_king_g1
        total_beds_g1 = sum(g1.values())

        row_issues = []
        if grp == 'bunk_bed' and not has_bunk and 'dorm' not in name_low:
            row_issues.append('BUNK_PHOTO_ON_NON_BUNK_ROOM')
        if has_bunk and int(r['La_Anh_Chinh'] or 0) == 1 and grp != 'bunk_bed':
            row_issues.append('BUNK_ROOM_PRIMARY_NOT_BUNK_PHOTO')
        if grp == 'sofa_bed' and not has_sofa:
            row_issues.append('SOFA_BED_PHOTO_ON_NON_SOFA_ROOM')
        if grp == 'extra_bed' and not has_extra and int(r['Cho_Phep_Giuong_Phu'] or 0) != 1:
            row_issues.append('EXTRA_BED_PHOTO_ON_NON_EXTRA_ROOM')
        if grp == 'king_room' and groups_map and not any_group(lambda gm: gm.get('king', 0) >= 1 or (gm.get('double', 0) >= 1 and 'king' in name_low and gm.get('queen', 0) == 0)):
            row_issues.append('KING_PHOTO_ON_NON_KING_ROOM')
        if grp == 'queen_room' and groups_map and not any_group(lambda gm: gm.get('queen', 0) >= 1 or (gm.get('double', 0) >= 1 and 'queen' in name_low and gm.get('king', 0) == 0)):
            row_issues.append('QUEEN_PHOTO_ON_NON_QUEEN_ROOM')
        if grp == 'triple_room':
            is_3single_any = any_group(lambda gm: gm.get('single', 0) == 3 and (gm.get('double', 0) + gm.get('queen', 0) + gm.get('king', 0)) == 0)
            is_dbl_sgl_any = any_group(lambda gm: (gm.get('double', 0) + gm.get('queen', 0) + gm.get('king', 0)) >= 1 and gm.get('single', 0) >= 1)
            if groups_map and not (is_3single_any or is_dbl_sgl_any):
                row_issues.append('NON_TRIPLE_BED_ROOM_ON_TRIPLE_PHOTO')
            if fn == 'triple_room_02.jpg' and is_dbl_sgl_any and not is_3single_any:
                row_issues.append('TRIPLE_3SINGLE_PHOTO_ON_DOUBLE_PLUS_SINGLE_ROOM')
            if fn != 'triple_room_02.jpg' and is_3single_any and not is_dbl_sgl_any:
                row_issues.append('TRIPLE_DOUBLE_PLUS_SINGLE_PHOTO_ON_3SINGLE_ROOM')
        if grp == 'twin_room' and groups_map and not any_group(lambda gm: gm.get('single', 0) >= 2):
            row_issues.append('TWIN_PHOTO_ON_NON_TWIN_ROOM')
        if grp == 'single_room' and groups_map and not any_group(lambda gm: gm.get('single', 0) == 1 and (gm.get('double', 0) + gm.get('queen', 0) + gm.get('king', 0)) == 0):
            row_issues.append('SINGLE_PHOTO_ON_NON_SINGLE_ROOM')
        if grp == 'family_room' and groups_map and len(groups_map) == 1 and total_beds_g1 == 1 and n_large_g1 == 1:
            row_issues.append('TWO_BED_FAMILY_PHOTO_ON_1BED_ROOM')
        if grp == 'connecting_room':
            if not any(k in name_low for k in ('connect', 'thong nhau', 'lien ke', 'ket noi')) and hang_low != 'connecting room':
                row_issues.append('CONNECTING_PHOTO_ON_NON_CONNECTING_ROOM')

        for iss in row_issues:
            mismatches.append({
                'Ma_Anh': ma,
                'Ma_Loai_Phong': lpid,
                'Ten_Loai_Phong': r['Ten_Loai_Phong'],
                'Loai_Giuong': r['Loai_Giuong'],
                'path': p,
                'issue': iss,
            })

        if lpid in enriched_bed_ids_32:
            enriched_checked[lpid] = {
                'Ma_Loai_Phong': lpid,
                'Ten_Loai_Phong': r['Ten_Loai_Phong'],
                'Loai_Giuong': r['Loai_Giuong'],
                'path': p,
                'group': grp,
                'semantic_pass': len(row_issues) == 0,
            }

    return {
        'total_loai_phong': total_lp,
        'loai_phong_with_photos': total_lp - len(missing_lp),
        'missing_loai_phong_ids': missing_lp,
        'total_anh_loai_phong_rows': len(all_rows),
        'room_library_rows_total': sum(lib_group_usage.values()),
        'room_library_group_usage': dict(sorted(lib_group_usage.items())),
        'enriched_32_checked_count': len(enriched_checked),
        'enriched_32_all_pass': len(enriched_checked) == 32 and all(v['semantic_pass'] for v in enriched_checked.values()),
        'total_semantic_mismatches': len(mismatches),
        'mismatches': mismatches,
    }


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
        cur.execute(f"SELECT DISTINCT `{col}` AS p FROM `{tbl}` WHERE `{col}` IS NOT NULL AND `{col}` LIKE '%assets/images/%'")
        for r in cur.fetchall():
            refs[norm_rel(r['p'])].add(f'{tbl}.{col}')
    return refs


def retire_replaced_bc177_covers(cur, retire_bc177_paths: list):
    """Retire ONLY the 6 replaced generic bc177_ks* files AFTER verifying 0 DB references remain across ALL tables."""
    all_refs = get_all_db_referenced_paths(cur)
    retired = []
    already_absent = []
    for rel in sorted(retire_bc177_paths):
        if rel in all_refs:
            raise RuntimeError(f'SAFETY ABORT: {rel} still referenced in DB tables {sorted(all_refs[rel])}!')
        abs_p = WEBROOT / rel
        if abs_p.is_file():
            abs_p.unlink()
            retired.append(rel)
        else:
            already_absent.append(rel)
    return {
        'retired_count': len(retired),
        'retired_paths': retired,
        'already_absent_count': len(already_absent),
    }


def load_existing_licenses_flat(lic_obj: dict):
    flat = {}
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library'):
        d = lic_obj.get(sec)
        if isinstance(d, dict):
            for k, v in d.items():
                if isinstance(v, dict):
                    flat[norm_rel(k)] = (sec, v)
    for hkey, hobj in (lic_obj.get('hotels') or {}).items():
        if isinstance(hobj, dict) and isinstance(hobj.get('files'), dict):
            for fname, v in hobj['files'].items():
                flat[norm_rel(f'assets/images/hotels/{hkey}/{fname}')] = ('hotels', v)
    for rkey, robj in (lic_obj.get('rooms') or {}).items():
        if isinstance(robj, dict) and isinstance(robj.get('files'), dict):
            for fname, v in robj['files'].items():
                flat[norm_rel(f'assets/images/rooms/{rkey}/{fname}')] = ('rooms', v)
    return flat


def sync_governance_v24_and_licenses(
    cur,
    staged_rooms_by_rel: dict,
    staged_covers_by_rel: dict,
    staged_dest_by_rel: dict,
):
    """Sync QUAN_TRI_BAN_QUYEN_ANH (all columns + 23 legacy URL backfills) & IMAGE_LICENSES.json v2.4-bc178."""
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
    if len(hotel_covers) != 374:
        raise RuntimeError(f'Expected 374 hotel covers; got {len(hotel_covers)}')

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
    q_inserts = 0
    q_updates = 0
    q_deletes = 0
    backfilled_23_muts = 0
    role_counts = Counter()
    forensic_counts = Counter()
    scope_counts = Counter()
    license_counts = Counter()
    q_records_final = {}

    for rel, fp in sorted(fp_by_rel.items()):
        existing_row = existing_qtbqa.get(rel)

        if rel in staged_rooms_by_rel:
            rm = staged_rooms_by_rel[rel]
            gmeta = ROOM_GROUP_META[rm['group']]
            vai_tro = rm['asset_role']
            phan_loai = 'REAL_GENERIC_ROOM_PHOTO'
            nhom_tv = rm['group']
            cho_phep_reuse = 1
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
            ghi_chu_qt = f"BC178 real camera room_library photo ({rm['group']}); visually QA verified; cross-hotel reuse permitted; commercial_verified=0."[:500]
            trang_thai_tl = 'thu_vien_dung_chung_hop_le'
        elif rel in staged_covers_by_rel:
            cm = staged_covers_by_rel[rel]
            vai_tro = 'hotel_cover'
            phan_loai = 'REAL_PROPERTY_PHOTO'
            nhom_tv = None
            cho_phep_reuse = 0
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
            ghi_chu_qt = f"BC178 REAL_PROPERTY_PHOTO exact upgrade for KS#{cm['Ma_Khach_San']} (1200x900 4:3, SHA+pHash unique, visually verified, commercial_verified=0)."[:500]
            trang_thai_tl = 'duy_nhat'
        elif rel in staged_dest_by_rel:
            dm = staged_dest_by_rel[rel]
            vai_tro = 'destination_banner'
            phan_loai = 'DESTINATION_PHOTO'
            nhom_tv = None
            cho_phep_reuse = 1
            trang_thai_bq = dm['Trang_Thai_Ban_Quyen']
            pham_vi = dm['Pham_Vi_Su_Dung']
            can_ghi_nguon = dm['Can_Ghi_Nguon_Tac_Gia']
            nguon_goc = f"Wikimedia Commons | {dm['source_page_url']}"[:500]
            giay_phep = dm['license'][:255]
            tac_gia = dm['author'][:255]
            url_trang = dm['source_page_url'][:500]
            url_tep = dm['direct_file_url'][:500]
            camera_exif = dm['camera_exif'][:255]
            ghi_chu_tg = f"{dm['author']} ({dm['license']}) — {dm['commons_file_title']} [TINH_THANH #{dm['Ma_Tinh_Thanh']} {dm['Ten_Tinh_Thanh']}]"[:500]
            ghi_chu_qt = f"BC178 real Vietnam DESTINATION_PHOTO replacing legacy AI cover for TINH_THANH #{dm['Ma_Tinh_Thanh']} ({dm['Ten_Tinh_Thanh']}; 1200x900 4:3, commercial_verified=0)."[:500]
            trang_thai_tl = 'duy_nhat'
        elif existing_row is not None:
            vai_tro = existing_row['Vai_Tro_Anh']
            phan_loai = existing_row['Phan_Loai_Phap_Y']
            nhom_tv = existing_row['Nhom_Phong_Thu_Vien']
            cho_phep_reuse = int(existing_row['Cho_Phep_Tai_Su_Dung_Lien_KS'] or 0)
            trang_thai_bq = existing_row['Trang_Thai_Ban_Quyen']
            pham_vi = existing_row['Pham_Vi_Su_Dung']
            can_ghi_nguon = int(existing_row['Can_Ghi_Nguon_Tac_Gia'] or 0)
            nguon_goc = existing_row['Nguon_Goc']
            giay_phep = existing_row['Giay_Phep']
            tac_gia = existing_row['Tac_Gia_Anh']
            url_trang = existing_row['Url_Trang_Nguon']
            url_tep = existing_row['Url_Tep_Goc']
            camera_exif = existing_row['Bang_Chung_Camera_Exif']
            ghi_chu_tg = existing_row['Ghi_Chu_Tac_Gia']
            ghi_chu_qt = existing_row['Ghi_Chu_Quan_Tri']
            trang_thai_tl = existing_row['Trang_Thai_Trung_Lap']

            # Backfill exact Wikimedia Commons Url_Trang_Nguon / Url_Tep_Goc / Author on the 23 legacy rows!
            if rel in LEGACY_WIKIMEDIA_BACKFILL_23:
                bf = LEGACY_WIKIMEDIA_BACKFILL_23[rel]
                url_trang = bf['source_page_url'][:500]
                url_tep = bf['direct_file_url'][:500]
                tac_gia = bf['author'][:255]
                if rel.startswith('assets/images/hotels/bc176_'):
                    nguon_goc = f"Wikimedia Commons (BC176 Exact Hotel) | {bf['source_page_url']}"[:500]
                    ghi_chu_tg = f"{bf['author']} ({giay_phep}) — {bf['commons_file']}"[:500]
                else:
                    nguon_goc = f"Wikimedia Commons (Verified R78) | {bf['source_page_url']}"[:500]
                    ghi_chu_tg = f"{bf['author']} ({giay_phep}) — {bf['commons_file']}"[:500]
        else:
            raise RuntimeError(f'Unexpected untracked disk file without governance record: {rel}')

        # Hard safety check: NEVER commercial_verified!
        if trang_thai_bq == 'commercial_verified' or pham_vi == 'partner_contract_licensed':
            raise RuntimeError(f'SAFETY VIOLATION: Attempted commercial_verified on {rel}')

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
            q_inserts += cur.rowcount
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
                q_updates += cur.rowcount
                if rel in LEGACY_WIKIMEDIA_BACKFILL_23:
                    backfilled_23_muts += 1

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

    # Delete obsolete QUAN_TRI_BAN_QUYEN_ANH rows for retired disk files (the 6 replaced bc177_ks* files)
    stale_q = sorted(set(existing_qtbqa.keys()) - set(fp_by_rel.keys()))
    for rel in stale_q:
        cur.execute("DELETE FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Duong_Dan_Anh=%s", (rel,))
        q_deletes += cur.rowcount

    # --- Sync IMAGE_LICENSES.json to v2.4-bc178 ---
    new_lic = json.loads(json.dumps(lic_obj))

    def enrich_entry(entry: dict, rec: dict, rel: str):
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
            if rel in LEGACY_WIKIMEDIA_BACKFILL_23:
                bf = LEGACY_WIKIMEDIA_BACKFILL_23[rel]
                entry['commons_file'] = bf['commons_file']
                entry['commons_page_url'] = bf['source_page_url']
                entry['source'] = rec['Nguon_Goc']
                entry['attribution_text'] = rec['Ghi_Chu_Tac_Gia'] or ''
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
                    enrich_entry(hobj['files'][fname], q_records_final[rel], rel)
                    placed.add(rel)
                else:
                    del hobj['files'][fname]

    for rkey in list((new_lic.get('rooms') or {}).keys()):
        robj = new_lic['rooms'][rkey]
        if isinstance(robj, dict) and isinstance(robj.get('files'), dict):
            for fname in list(robj['files'].keys()):
                rel = norm_rel(f'assets/images/rooms/{rkey}/{fname}')
                if rel in q_records_final:
                    enrich_entry(robj['files'][fname], q_records_final[rel], rel)
                    placed.add(rel)
                else:
                    del robj['files'][fname]

    # 2. Enrich/prune room_library (keep 58 untouched BC177 entries; re-author the 16 BC178 upgraded/new entries)
    old_room_lib = new_lic.get('room_library') or {}
    new_room_lib = {}
    for k, v in sorted(old_room_lib.items()):
        rel = norm_rel(k)
        if rel in staged_rooms_by_rel:
            continue
        if rel in q_records_final:
            new_room_lib[rel] = enrich_entry(v, q_records_final[rel], rel)
            placed.add(rel)
    new_lic['room_library'] = new_room_lib

    # 3. Enrich/prune flat sections (removing retired files & re-authoring BC178 new files cleanly)
    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets'):
        d = new_lic.get(sec)
        if isinstance(d, dict):
            for k in list(d.keys()):
                rel = norm_rel(k)
                if rel in staged_rooms_by_rel or rel in staged_covers_by_rel or rel in staged_dest_by_rel:
                    del d[k]
                elif rel in q_records_final:
                    if rel in placed:
                        del d[k]
                    else:
                        enrich_entry(d[k], q_records_final[rel], rel)
                        placed.add(rel)
                else:
                    del d[k]

    # 4. Insert all 16 BC178 room_library upgrades + 6 BC178 exact hotel covers + 15 BC178 destination photos
    for rel, rec in sorted(q_records_final.items()):
        if rel in placed:
            continue
        if rel in staged_rooms_by_rel:
            rm = staged_rooms_by_rel[rel]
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
            new_lic['room_library'][rel] = enrich_entry(entry, rec, rel)
            placed.add(rel)
        elif rel in staged_covers_by_rel:
            cm = staged_covers_by_rel[rel]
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
                'Ten_Tinh_Thanh': cm['Ten_Tinh_Thanh'],
                'identity_proof': cm['identity_proof'],
                'visual_qa_verified': True,
            }
            new_lic['wikimedia_commons_attributed'][rel] = enrich_entry(entry, rec, rel)
            placed.add(rel)
        elif rel in staged_dest_by_rel:
            dm = staged_dest_by_rel[rel]
            entry = {
                'source': f"Wikimedia Commons ({dm['commons_file_title']})",
                'commons_file': dm['commons_file_title'],
                'commons_page_url': dm['source_page_url'],
                'author': dm['author'],
                'license': dm['license'],
                'license_url': dm['license_url'],
                'verified_date': dm['collected_date'],
                'usage_scope': rec['Pham_Vi_Su_Dung'],
                'attribution_required': bool(rec['Can_Ghi_Nguon_Tac_Gia']),
                'attribution_text': rec['Ghi_Chu_Tac_Gia'] or '',
                'Ma_Tinh_Thanh': dm['Ma_Tinh_Thanh'],
                'Ten_Tinh_Thanh': dm['Ten_Tinh_Thanh'],
                'subject_description': dm['subject_description'],
                'visual_qa_verified': True,
            }
            new_lic['wikimedia_commons_attributed'][rel] = enrich_entry(entry, rec, rel)
            placed.add(rel)
        else:
            raise RuntimeError(f'Unplaced disk file during IMAGE_LICENSES v2.4 build: {rel}')

    for sec in ('wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets', 'room_library'):
        if isinstance(new_lic.get(sec), dict):
            new_lic[sec] = dict(sorted(new_lic[sec].items()))

    wiki_cc_attr_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc_attribution_required')
    wiki_cc0_cnt = sum(1 for r in q_records_final.values() if r['Pham_Vi_Su_Dung'] == 'cc0_public_domain')
    old_reconciled_at = (lic_obj.get('_schema_and_governance') or {}).get('reconciled_at', '2026-12-07T19:45:00+07:00')

    header = dict(new_lic.get('_schema_and_governance') or {})
    header.update({
        'schema_version': '2.4-bc178',
        'reconciled_at': old_reconciled_at,
        'reconciliation_cycle': 'BC178_WAVE2A2_REAL_PHOTO_SEMANTIC_SYNC_18GROUPS_74PHOTOS_AND_GOV_V24',
        'disk_files_total': len(fp_by_rel),
        'tracked_disk_files_total': len(placed),
        'untracked_disk_files_total': len(fp_by_rel) - len(placed),
        'verified_commercial_partner_hotel_photos_count': 0,
        'wikimedia_commons_entries_count': wiki_cc_attr_cnt + wiki_cc0_cnt,
        'wikimedia_cc_attribution_required_count': wiki_cc_attr_cnt,
        'wikimedia_cc0_or_pd_count': wiki_cc0_cnt,
        'shared_room_library_assets_count': len(new_lic['room_library']),
        'shared_room_library_groups_count': 18,
        'bespoke_illustrative_covers_count': 0,
        'bc175_authored_4x3_placeholders_count': 0,
        'bc178_real_room_library_total': len(new_lic['room_library']),
        'bc178_exact_hotel_cover_upgrades_count': len(staged_covers_by_rel),
        'bc178_tinh_thanh_destination_real_photos_count': len(staged_dest_by_rel),
        'bc178_legacy_wikimedia_urls_backfilled_count': len(LEGACY_WIKIMEDIA_BACKFILL_23),
        'hotel_cover_sha256_duplicates_count': len(cover_sha_dups),
        'hotel_cover_phash_near_duplicates_le_6_count': len(cover_phash_near_pairs),
        'hotel_cover_min_dhash_hamming': min_dhash_dist,
        'hotel_cover_min_phash_hamming': min_phash_dist,
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'forensic_class_breakdown': dict(sorted(forensic_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
        'license_breakdown': dict(sorted(license_counts.items(), key=lambda kv: (-kv[1], kv[0]))),
        'commercial_policy': (
            'Zero images have verified commercial partner photography contracts (commercial_verified=false across ALL 1,865 assets; '
            'LOAI_PHONG.Xac_Nhan_Quyen_Hinh_Anh=0 across ALL 1,263 room types; HTTP 422 Guard 1E 100% locked). '
            'BC178 Governance v2.4 enforces 100% Genuine Real Camera Photography across ALL 374 hotel covers '
            '(171/296 = 57.77% public REAL_PROPERTY_PHOTO, 0 SHA-256 / dHash<=6 / pHash<=6 collisions), '
            'ALL 1,263 room types (0 semantic bed mismatches; 18 canonical room_library groups / 74 real camera photos cleanly separating '
            'family_suite, bunk_bed, sofa_bed, and extra_bed), ALL 4 CAM_NANG_DU_LICH guides, and ALL 23 non-NULL TINH_THANH destination covers '
            '(0 AI-generated images active across hotel, room, guide, and destination tables).'
        ),
    })
    new_lic['_schema_and_governance'] = header

    lic_changed = (json.dumps(new_lic, ensure_ascii=False, sort_keys=True) != json.dumps(lic_obj, ensure_ascii=False, sort_keys=True))
    if lic_changed:
        now_iso = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=7))).isoformat(timespec='seconds')
        new_lic['_schema_and_governance']['reconciled_at'] = now_iso
        LICENSES_JSON.write_text(json.dumps(new_lic, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')

    return {
        'qtbqa_inserts': q_inserts,
        'qtbqa_updates': q_updates,
        'qtbqa_deletes': q_deletes,
        'qtbqa_mutations': q_inserts + q_updates + q_deletes,
        'stale_qtbqa_deleted': len(stale_q),
        'legacy_wikimedia_23_mutated': backfilled_23_muts,
        'licenses_json_mutated': int(lic_changed),
        'disk_files_total': len(fp_by_rel),
        'tracked_files_total': len(placed),
        'untracked_files_total': len(fp_by_rel) - len(placed),
        'active_db_referenced_unique_files': len(all_db_referenced),
        'cover_sha_dup_groups': len(cover_sha_dups),
        'cover_phash_near_dup_pairs': len(cover_phash_near_pairs),
        'min_dhash_dist': min_dhash_dist,
        'min_phash_dist': min_phash_dist,
        'asset_role_breakdown': dict(sorted(role_counts.items())),
        'forensic_class_breakdown': dict(sorted(forensic_counts.items())),
        'usage_scope_breakdown': dict(sorted(scope_counts.items())),
        'license_breakdown': dict(sorted(license_counts.items(), key=lambda kv: (-kv[1], kv[0]))),
    }


def run_strict_post_checks(cur):
    """Run strict SQL invariants BEFORE committing transaction."""
    checks = {}

    cur.execute("SELECT COUNT(*) AS c FROM QUAN_TRI_BAN_QUYEN_ANH")
    checks['quan_tri_ban_quyen_anh_rows'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Da_Xac_Minh_Thuong_Mai=1 OR Trang_Thai_Ban_Quyen='commercial_verified'")
    checks['commercial_verified_gov_count'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh=1")
    checks['loai_phong_xac_nhan_quyen_hinh_anh_1_count'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM KHACHSAN k WHERE NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San=k.Ma_Khach_San AND a.La_Anh_Chinh=1)")
    checks['missing_hotel_covers'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM LOAI_PHONG lp WHERE NOT EXISTS (SELECT 1 FROM ANH_LOAI_PHONG a WHERE a.Ma_Loai_Phong=lp.Ma_Loai_Phong)")
    checks['missing_room_images'] = int(cur.fetchone()['c'])

    cur.execute("SELECT COUNT(*) AS c FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Phan_Loai_Phap_Y IS NULL OR Phan_Loai_Phap_Y=''")
    checks['null_phan_loai_phap_y'] = int(cur.fetchone()['c'])

    cur.execute("""
        SELECT COUNT(*) AS c
        FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Pham_Vi_Su_Dung IN ('cc_attribution_required', 'cc0_public_domain')
          AND (Url_Trang_Nguon IS NULL OR Url_Trang_Nguon = '')
    """)
    checks['open_licensed_missing_url_trang_nguon'] = int(cur.fetchone()['c'])

    # ANH_KHACHSAN forensic breakdown (exact public predicate: An_Danh_Muc_Chinh=0 AND Trang_Thai IN ('active','reference'))
    cur.execute("""
        SELECT CASE WHEN COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0 AND ks.Trang_Thai IN ('active', 'reference') THEN 1 ELSE 0 END AS is_pub,
               a.La_Anh_Chinh,
               COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls,
               COUNT(*) AS c
        FROM ANH_KHACHSAN a
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = a.Ma_Khach_San
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        GROUP BY is_pub, a.La_Anh_Chinh, cls
    """)
    ak_breakdown = {}
    bad_ak = 0
    pub_exact_covers = 0
    pub_generic_covers = 0
    for r in cur.fetchall():
        is_pub = (int(r['is_pub'] or 0) == 1)
        is_cov = (int(r['La_Anh_Chinh'] or 0) == 1)
        cls = r['cls']
        cnt = int(r['c'])
        key = f"{'public' if is_pub else 'hidden'}::{'cover' if is_cov else 'gallery'}::{cls}"
        ak_breakdown[key] = cnt
        if is_pub and is_cov:
            if cls == 'REAL_PROPERTY_PHOTO':
                pub_exact_covers += cnt
            elif cls == 'REAL_GENERIC_HOTEL_PHOTO':
                pub_generic_covers += cnt
        if cls in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_ak += cnt
    checks['anh_khachsan_forensic_breakdown'] = dict(sorted(ak_breakdown.items()))
    checks['anh_khachsan_non_real_count'] = bad_ak
    checks['public_exact_property_covers'] = pub_exact_covers
    checks['public_generic_hotel_covers'] = pub_generic_covers
    checks['public_exact_property_covers_pct'] = round(pub_exact_covers * 100.0 / (pub_exact_covers + pub_generic_covers), 2) if (pub_exact_covers + pub_generic_covers) else 0.0

    # ANH_LOAI_PHONG forensic breakdown
    cur.execute("""
        SELECT CASE WHEN COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0 AND ks.Trang_Thai IN ('active', 'reference') THEN 1 ELSE 0 END AS is_pub,
               COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls,
               COUNT(*) AS c
        FROM ANH_LOAI_PHONG a
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
        GROUP BY is_pub, cls
    """)
    alp_breakdown = {}
    bad_alp = 0
    for r in cur.fetchall():
        cls = r['cls']
        cnt = int(r['c'])
        key = f"{'public' if int(r['is_pub'] or 0) == 1 else 'hidden'}::{cls}"
        alp_breakdown[key] = cnt
        if cls in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'DESTINATION_PHOTO', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_alp += cnt
    checks['anh_loai_phong_forensic_breakdown'] = dict(sorted(alp_breakdown.items()))
    checks['anh_loai_phong_non_real_count'] = bad_alp

    # CAM_NANG_DU_LICH forensic breakdown
    cur.execute("""
        SELECT COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls, COUNT(*) AS c
        FROM CAM_NANG_DU_LICH c
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(c.Anh_Dai_Dien, '\\\\', '/'))
        GROUP BY cls
    """)
    cn_breakdown = {}
    bad_cn = 0
    for r in cur.fetchall():
        cls = r['cls']
        cnt = int(r['c'])
        cn_breakdown[cls] = cnt
        if cls in ('GENERATED_GRAPHIC', 'AI_GENERATED_IMAGE', 'CGI_RENDER', 'WIREFRAME', 'WRONG_PROPERTY', 'BRAND_MISMATCH', 'MISSING', 'SOURCE_UNKNOWN'):
            bad_cn += cnt
    checks['cam_nang_du_lich_forensic_breakdown'] = dict(sorted(cn_breakdown.items()))
    checks['cam_nang_du_lich_non_real_count'] = bad_cn

    # TINH_THANH forensic breakdown (23/23 non-NULL rows MUST be DESTINATION_PHOTO; 0 AI_GENERATED_IMAGE!)
    cur.execute("""
        SELECT COALESCE(q.Phan_Loai_Phap_Y, 'MISSING') AS cls, COUNT(*) AS c
        FROM TINH_THANH t
        LEFT JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(t.Hinh_Anh, '\\\\', '/'))
        WHERE t.Hinh_Anh IS NOT NULL AND t.Hinh_Anh <> ''
        GROUP BY cls
    """)
    tt_breakdown = {}
    bad_tt = 0
    tt_non_null = 0
    for r in cur.fetchall():
        cls = r['cls']
        cnt = int(r['c'])
        tt_breakdown[cls] = cnt
        tt_non_null += cnt
        if cls != 'DESTINATION_PHOTO':
            bad_tt += cnt
    checks['tinh_thanh_non_null_count'] = tt_non_null
    checks['tinh_thanh_forensic_breakdown'] = dict(sorted(tt_breakdown.items()))
    checks['tinh_thanh_non_real_count'] = bad_tt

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
    if checks['null_phan_loai_phap_y'] != 0:
        raise RuntimeError(f"NULL Phan_Loai_Phap_Y REMAINS: {checks['null_phan_loai_phap_y']}")
    if checks['open_licensed_missing_url_trang_nguon'] != 0:
        raise RuntimeError(f"OPEN-LICENSED MISSING Url_Trang_Nguon: {checks['open_licensed_missing_url_trang_nguon']}")
    if (checks['anh_khachsan_non_real_count'] != 0 or checks['anh_loai_phong_non_real_count'] != 0
            or checks['cam_nang_du_lich_non_real_count'] != 0 or checks['tinh_thanh_non_real_count'] != 0):
        raise RuntimeError(f"NON-REAL IMAGES STILL ACTIVE IN DB: {checks}")
    if checks['public_exact_property_covers'] != 171 or checks['public_generic_hotel_covers'] != 125:
        raise RuntimeError(f"UNEXPECTED PUBLIC COVER SPLIT: {checks['public_exact_property_covers']}/{checks['public_generic_hotel_covers']}")
    if checks['tinh_thanh_non_null_count'] != 23:
        raise RuntimeError(f"UNEXPECTED TINH_THANH NON-NULL COUNT: {checks['tinh_thanh_non_null_count']}")
    if checks['public_cross_hotel_room_dup_groups'] != 0:
        raise RuntimeError(f"PUBLIC CROSS-HOTEL ROOM DUP GROUPS > 0: {checks['public_cross_hotel_room_dup_groups']}")

    return checks


def main():
    parser = argparse.ArgumentParser(description='BC178 Wave 2A-2 Real Photography Semantic Sync & Governance v2.4 Idempotent Syncer')
    parser.add_argument('--dump-log', default='', help='Optional JSON file path to save detailed run log')
    args = parser.parse_args()

    (
        staged_rooms_by_rel,
        staged_covers_by_ks,
        staged_covers_by_rel,
        retire_bc177_paths,
        staged_dest_by_tt,
        staged_dest_by_rel,
        remapping_plan_173,
        new_room_ids_137,
        enriched_bed_ids_32,
    ) = load_bc178_inputs()

    disk_install, room_variants_by_group = install_staged_photos_on_disk(
        staged_rooms_by_rel, staged_covers_by_ks, staged_dest_by_tt
    )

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
            ks_muts, cover_log = sync_anh_khachsan_6_exact(cur, staged_covers_by_ks)
            tt_muts, dest_log = sync_tinh_thanh_15_dest(cur, staged_dest_by_tt)
            lp_muts, room_stats, remap_log, new_rooms_log = sync_anh_loai_phong_v24(
                cur, remapping_plan_173, new_room_ids_137, enriched_bed_ids_32, room_variants_by_group
            )
            retired = retire_replaced_bc177_covers(cur, retire_bc177_paths)
            gov_res = sync_governance_v24_and_licenses(
                cur, staged_rooms_by_rel, staged_covers_by_rel, staged_dest_by_rel
            )
            checks = run_strict_post_checks(cur)
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()

    total_disk_ops = disk_install['total_disk_writes'] + retired['retired_count']
    total_db_muts = ks_muts + tt_muts + lp_muts + gov_res['qtbqa_mutations']

    summary = {
        'status': 'OK',
        'schema_version': '2.4-bc178',
        'total_disk_ops': total_disk_ops,
        'disk_install': disk_install,
        'retired_bc177_covers': retired,
        'anh_khachsan_mutations': ks_muts,
        'tinh_thanh_mutations': tt_muts,
        'anh_loai_phong_mutations': lp_muts,
        'quan_tri_ban_quyen_anh_mutations': gov_res['qtbqa_mutations'],
        'quan_tri_ban_quyen_anh_breakdown': {
            'inserts': gov_res['qtbqa_inserts'],
            'updates': gov_res['qtbqa_updates'],
            'deletes': gov_res['qtbqa_deletes'],
            'legacy_wikimedia_23_mutated': gov_res['legacy_wikimedia_23_mutated'],
        },
        'total_db_mutations': total_db_muts,
        'image_licenses_json_mutated': gov_res['licenses_json_mutated'],
        'room_sync_stats': room_stats,
        'three_way_parity': {
            'disk_files_total': gov_res['disk_files_total'],
            'quan_tri_ban_quyen_anh_rows': checks['quan_tri_ban_quyen_anh_rows'],
            'image_licenses_tracked_total': gov_res['tracked_files_total'],
            'image_licenses_untracked_total': gov_res['untracked_files_total'],
            'exact_three_way_parity': (
                gov_res['disk_files_total'] == checks['quan_tri_ban_quyen_anh_rows'] == gov_res['tracked_files_total']
                and gov_res['untracked_files_total'] == 0
            ),
            'active_db_referenced_unique_files': gov_res['active_db_referenced_unique_files'],
        },
        'hotel_cover_uniqueness': {
            'sha256_duplicate_groups': gov_res['cover_sha_dup_groups'],
            'phash_dhash_near_dup_pairs_le_6': gov_res['cover_phash_near_dup_pairs'],
            'min_dhash_hamming': gov_res['min_dhash_dist'],
            'min_phash_hamming': gov_res['min_phash_dist'],
        },
        'post_checks': checks,
        'asset_role_breakdown': gov_res['asset_role_breakdown'],
        'forensic_class_breakdown': gov_res['forensic_class_breakdown'],
        'usage_scope_breakdown': gov_res['usage_scope_breakdown'],
        'license_breakdown': gov_res['license_breakdown'],
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))

    if args.dump_log:
        pathlib.Path(args.dump_log).write_text(json.dumps({
            'summary': summary,
            'cover_upgrades_6': cover_log,
            'tinh_thanh_upgrades_15': dest_log,
            'room_remappings_173': remap_log,
            'new_rooms_137': new_rooms_log,
        }, ensure_ascii=False, indent=2), encoding='utf-8')

    return 0


if __name__ == '__main__':
    sys.exit(main())
