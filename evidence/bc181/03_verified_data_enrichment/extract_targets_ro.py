import json
from pathlib import Path
import pymysql

ENV_PATH = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\storage_secure_config\db_runtime.local.env")
OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc181\03_verified_data_enrichment")
OUT_DIR.mkdir(parents=True, exist_ok=True)


def load_env(path: Path) -> dict:
    env = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        env[k.strip()] = v.strip().strip('"').strip("'")
    return env


def default_ser(o):
    try:
        return float(o)
    except Exception:
        return str(o)


def main():
    env = load_env(ENV_PATH)
    conn = pymysql.connect(
        host=env.get("AI_DB_HOST", "127.0.0.1"),
        user=env.get("AI_DB_USER", "bookingone_ai_ro"),
        password=env.get("AI_DB_PASS", ""),
        database=env.get("AI_DB_NAME", "ql_datphongkhachsan"),
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
        autocommit=False,
    )
    try:
        with conn.cursor() as cur:
            cur.execute("SET SESSION TRANSACTION READ ONLY")

            cur.execute("SELECT * FROM loai_giuong_chuan ORDER BY 1")
            bed_types = cur.fetchall()

            cur.execute("SELECT * FROM tiennghi ORDER BY 1")
            tiennghi = cur.fetchall()

            cur.execute("SELECT Trang_Thai, An_Danh_Muc_Chinh, COUNT(*) AS cnt FROM khachsan GROUP BY Trang_Thai, An_Danh_Muc_Chinh")
            ks_status = cur.fetchall()

            cur.execute("SELECT Trang_Thai, Trang_Thai_Mo_Ban, COUNT(*) AS cnt FROM loai_phong GROUP BY Trang_Thai, Trang_Thai_Mo_Ban")
            lp_status = cur.fetchall()

            # Public hotels = Trang_Thai = 'hoat_dong' AND An_Danh_Muc_Chinh = 0 (let's verify counts!)
            cur.execute("""
                SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Slug, k.Dia_Chi,
                       k.Ma_Tinh_Thanh, t.Ten_Tinh_Thanh, k.Khu_Vuc_Du_Lich,
                       k.Loai_Hinh, k.So_Sao,
                       k.Vi_Do, k.Kinh_Do, k.Toa_Do_Uoc_Luong,
                       k.Muc_Do_Chinh_Xac_Toa_Do, k.Nguon_Toa_Do,
                       k.Osm_Id, k.Wikidata_Qid, k.Website_Nguon,
                       k.So_Dien_Thoai_Cong_Khai, k.Nguon_Du_Lieu,
                       k.Trang_Thai, k.An_Danh_Muc_Chinh,
                       (SELECT COUNT(*) FROM loai_phong lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San) AS total_lp,
                       (SELECT COUNT(*) FROM loai_phong lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active') AS active_lp,
                       (SELECT COUNT(*) FROM anh_khachsan ak WHERE ak.Ma_Khach_San = k.Ma_Khach_San) AS total_photos
                FROM khachsan k
                LEFT JOIN tinh_thanh t ON k.Ma_Tinh_Thanh = t.Ma_Tinh_Thanh
                ORDER BY k.Ma_Khach_San
            """)
            all_hotels = cur.fetchall()

            public_hotels = [h for h in all_hotels if h["Trang_Thai"] in ("active", "reference") and h["An_Danh_Muc_Chinh"] == 0]
            est_coords_public = [h for h in public_hotels if h["Toa_Do_Uoc_Luong"] == 1]
            roomless_public = [h for h in public_hotels if h["active_lp"] == 0]

            print("KS_STATUS:", ks_status)
            print("LP_STATUS:", lp_status)
            print(f"Public hotels: {len(public_hotels)}")
            print(f"Public Toa_Do_Uoc_Luong=1: {len(est_coords_public)}")
            print(f"Public active_lp=0: {len(roomless_public)}")

            print("\n=== 13 ESTIMATED-COORDINATE PUBLIC HOTELS ===")
            for h in est_coords_public:
                print(f"#{h['Ma_Khach_San']} | {h['Ten_Khach_San']} | {h['Ten_Tinh_Thanh']} | {h['Dia_Chi']} | ({h['Vi_Do']}, {h['Kinh_Do']}) | web={h['Website_Nguon']}")

            print("\n=== 45 ROOMLESS PUBLIC HOTELS ===")
            for h in roomless_public:
                print(f"#{h['Ma_Khach_San']} | {h['Ten_Khach_San']} | {h['Ten_Tinh_Thanh']} | {h['So_Sao']}* {h['Loai_Hinh']} | photos={h['total_photos']} | {h['Dia_Chi']} | web={h['Website_Nguon']}")

            (OUT_DIR / "targets_extracted.json").write_text(
                json.dumps(
                    {
                        "ks_status": ks_status,
                        "lp_status": lp_status,
                        "bed_types": bed_types,
                        "tiennghi": tiennghi,
                        "est_coords_public_count": len(est_coords_public),
                        "est_coords_public": est_coords_public,
                        "roomless_public_count": len(roomless_public),
                        "roomless_public": roomless_public,
                    },
                    ensure_ascii=False,
                    indent=2,
                    default=default_ser,
                ),
                encoding="utf-8",
            )
    finally:
        conn.close()


if __name__ == "__main__":
    main()
