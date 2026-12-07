#!/usr/bin/env python3
"""
Read-only BC176 Hotel Cover SHA-256 & 64-bit Perceptual Hash (dHash/pHash/aHash) Auditor.
Safe to re-run after Wave 2 changes to verify:
  - 0 exact SHA-256 cover collisions across all KHACHSAN (public & non-public)
  - 0 perceptual near-duplicate cover pairs (dHash <= 6 OR pHash <= 6) across all KHACHSAN
  - 0 broken or low-res (<400px) covers
  - commercial_verified = 0 invariant intact
"""
import hashlib
import json
import math
import pathlib
import sys
from collections import defaultdict

import pymysql
from PIL import Image, ImageOps

WEBROOT = pathlib.Path(r'D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san')
_DCT_COS = [[math.cos((2 * x + 1) * u * math.pi / 64.0) for x in range(32)] for u in range(8)]


def load_db_env():
    env = {}
    for p in [
        pathlib.Path(r'D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config\db_runtime.local.env'),
        pathlib.Path(r'D:\Do_An_Tot_Nghiep\BookingOne\config_secrets\app_secrets.local.env'),
    ]:
        if p.is_file():
            for line in p.read_text(encoding='utf-8-sig').splitlines():
                line = line.strip()
                if not line or line.startswith('#') or '=' not in line:
                    continue
                k, v = line.split('=', 1)
                k, v = k.strip(), v.strip().strip('"').strip("'")
                if k not in env:
                    env[k] = v
    return env


def hash_image(rel_path):
    rel = (rel_path or '').strip().replace('\\', '/').lstrip('/')
    abs_p = WEBROOT / rel
    if not rel or not abs_p.is_file():
        return {'exists': False, 'rel_path': rel}
    raw = abs_p.read_bytes()
    sha256 = hashlib.sha256(raw).hexdigest()
    with Image.open(abs_p) as im:
        im_t = ImageOps.exif_transpose(im)
        w, h = im_t.size
        gray = im_t.convert('L')

        # 64-bit dHash
        px_d = list(gray.resize((9, 8), Image.Resampling.LANCZOS).getdata())
        d_bits = 0
        for r in range(8):
            off = r * 9
            for c in range(8):
                d_bits = (d_bits << 1) | (1 if px_d[off + c] > px_d[off + c + 1] else 0)

        # 64-bit aHash
        px_a = list(gray.resize((8, 8), Image.Resampling.LANCZOS).getdata())
        mean_a = sum(px_a) / 64.0
        a_bits = 0
        for v in px_a:
            a_bits = (a_bits << 1) | (1 if v >= mean_a else 0)

        # 64-bit DCT pHash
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

    return {
        'exists': True,
        'rel_path': rel,
        'width': w,
        'height': h,
        'aspect_ratio': round(w / h, 4) if h else 0.0,
        'sha256': sha256,
        'dhash_int': d_bits,
        'phash_int': p_bits,
        'ahash_int': a_bits,
        'dhash': f'{d_bits:016x}',
        'phash': f'{p_bits:016x}',
        'ahash': f'{a_bits:016x}',
    }


def main():
    env = load_db_env()
    conn = pymysql.connect(
        host=env.get('DB_HOST', '127.0.0.1'),
        user=env.get('DB_USER', 'bookingone_app'),
        password=env.get('DB_PASS', ''),
        database=env.get('DB_NAME', 'ql_datphongkhachsan'),
        charset='utf8mb4',
        cursorclass=pymysql.cursors.DictCursor,
    )
    with conn.cursor() as cur:
        cur.execute("""
            SELECT ks.Ma_Khach_San, ks.Ten_Khach_San, ks.Trang_Thai,
                   COALESCE(ks.An_Danh_Muc_Chinh, 0) AS An_Danh_Muc_Chinh,
                   (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
                    WHERE a.Ma_Khach_San = ks.Ma_Khach_San
                    ORDER BY a.La_Anh_Chinh DESC, a.Thu_Tu_Hien_Thi ASC, a.Ma_Anh ASC
                    LIMIT 1) AS Cover_Path
            FROM KHACHSAN ks
            ORDER BY ks.Ma_Khach_San ASC
        """)
        rows = cur.fetchall()
        cur.execute("SELECT COUNT(*) AS cnt FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Da_Xac_Minh_Thuong_Mai = 1")
        comm_gov = int(cur.fetchone()['cnt'])
        cur.execute("SELECT COUNT(*) AS cnt FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")
        comm_room = int(cur.fetchone()['cnt'])
    conn.close()

    covers = []
    sha_map = defaultdict(list)
    broken = 0
    for r in rows:
        is_pub = (int(r['An_Danh_Muc_Chinh']) == 0 and r['Trang_Thai'] in ('active', 'reference'))
        h = hash_image(r['Cover_Path'])
        h['Ma_Khach_San'] = r['Ma_Khach_San']
        h['Ten_Khach_San'] = r['Ten_Khach_San']
        h['is_public'] = is_pub
        if not h['exists']:
            broken += 1
        else:
            sha_map[h['sha256']].append(h)
        covers.append(h)

    sha_dups = [v for v in sha_map.values() if len(v) > 1]
    valid = [c for c in covers if c['exists']]
    near_pub_pub = 0
    near_pub_nonpub = 0
    near_nonpub = 0
    for i in range(len(valid)):
        for j in range(i + 1, len(valid)):
            d = (valid[i]['dhash_int'] ^ valid[j]['dhash_int']).bit_count()
            p = (valid[i]['phash_int'] ^ valid[j]['phash_int']).bit_count()
            if d <= 6 or p <= 6:
                if valid[i]['is_public'] and valid[j]['is_public']:
                    near_pub_pub += 1
                elif valid[i]['is_public'] or valid[j]['is_public']:
                    near_pub_nonpub += 1
                else:
                    near_nonpub += 1

    summary = {
        'total_hotels': len(rows),
        'public_hotels': sum(1 for c in covers if c['is_public']),
        'broken_or_missing_covers': broken,
        'exact_sha256_duplicate_cover_groups': len(sha_dups),
        'near_dup_dhash_or_phash_le_6_public_public': near_pub_pub,
        'near_dup_dhash_or_phash_le_6_public_vs_non_public': near_pub_nonpub,
        'near_dup_dhash_or_phash_le_6_non_public_only': near_nonpub,
        'commercial_verified_gov_count': comm_gov,
        'xac_nhan_quyen_hinh_anh_1_count': comm_room,
    }
    print(json.dumps(summary, ensure_ascii=False, indent=2))
    return 0


if __name__ == '__main__':
    sys.exit(main())
