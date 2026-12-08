import json
import math
import re
import sys
from pathlib import Path

import pandas as pd
import pymysql

sys.dont_write_bytecode = True
BO = Path(r"D:\Do_An_Tot_Nghiep\BookingOne")
AI = BO / "BookingOne_AI"
OUT = BO / r"evidence\bc180\02_wp1_wp8_thesis_price_geo"


def parse_env(p: Path):
    res = {}
    for line in p.read_text(encoding="utf-8-sig").splitlines():
        line = line.strip()
        if line and not line.startswith("#") and "=" in line:
            k, v = line.split("=", 1)
            res[k.strip()] = v.strip().strip('"').strip("'")
    return res


def haversine_km(lat1, lon1, lat2, lon2):
    R = 6371.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    a = (
        math.sin(math.radians(lat2 - lat1) / 2) ** 2
        + math.cos(p1) * math.cos(p2) * math.sin(math.radians(lon2 - lon1) / 2) ** 2
    )
    return 2 * R * math.atan2(math.sqrt(a), math.sqrt(1 - a))


env = parse_env(BO / "storage_secure_config" / "db_runtime.local.env")
conn = pymysql.connect(
    host=env.get("AI_DB_HOST", "127.0.0.1"),
    user=env.get("AI_DB_USER", "bookingone_ai_ro"),
    password=env.get("AI_DB_PASS", ""),
    database=env.get("AI_DB_NAME", "ql_datphongkhachsan"),
    charset="utf8mb4",
    cursorclass=pymysql.cursors.DictCursor,
)

rep = {}
with conn:
    with conn.cursor() as cur:
        cur.execute("SET SESSION TRANSACTION READ ONLY")
        cur.execute("SELECT @@session.tx_read_only AS tx_ro, CURRENT_USER() AS cur_user, DATABASE() AS db_name")
        rep["session_check"] = cur.fetchone()

        cur.execute("DESCRIBE GIA_PHONG")
        gp_cols = [r["Field"] for r in cur.fetchall()]
        rep["gia_phong_cols"] = gp_cols
        gp_price_col = "Gia_Moi_Dem" if "Gia_Moi_Dem" in gp_cols else next((c for c in gp_cols if "gia" in c.lower() and not c.lower().startswith("ma_")), gp_cols[3])
        print("GIA_PHONG cols:", gp_cols, "-> price_col:", gp_price_col)

        cur.execute("DESCRIBE KHACHSAN")
        ks_cols = [r["Field"] for r in cur.fetchall()]
        cur.execute("DESCRIBE TINH_THANH")
        tt_cols = [r["Field"] for r in cur.fetchall()]
        tinh_fk = "Ma_Tinh_Thanh" if "Ma_Tinh_Thanh" in ks_cols else "Ma_Tinh"
        tinh_pk = "Ma_Tinh_Thanh" if "Ma_Tinh_Thanh" in tt_cols else "Ma_Tinh"
        tinh_name = "Ten_Tinh_Thanh" if "Ten_Tinh_Thanh" in tt_cols else "Ten_Tinh"
        tinh_lat_sql = (
            "t.Vi_Do AS Tinh_Vi_Do, t.Kinh_Do AS Tinh_Kinh_Do,"
            if ("Vi_Do" in tt_cols and "Kinh_Do" in tt_cols)
            else "NULL AS Tinh_Vi_Do, NULL AS Tinh_Kinh_Do,"
        )

        cur.execute(
            """
            SELECT COUNT(*) AS total_hotels,
                   SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference') THEN 1 ELSE 0 END) AS public_296_total,
                   SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai='active' THEN 1 ELSE 0 END) AS public_active,
                   SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai='reference' THEN 1 ELSE 0 END) AS public_reference,
                   SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference') AND COALESCE(Toa_Do_Uoc_Luong,0)=0 AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL THEN 1 ELSE 0 END) AS public_296_exact,
                   SUM(CASE WHEN COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference') AND COALESCE(Toa_Do_Uoc_Luong,0)=1 THEN 1 ELSE 0 END) AS public_296_estimated,
                   SUM(CASE WHEN COALESCE(Toa_Do_Uoc_Luong,0)=1 THEN 1 ELSE 0 END) AS all_estimated
            FROM KHACHSAN
            """
        )
        rep["hotel_coord_summary"] = {k: int(v or 0) for k, v in cur.fetchone().items()}
        print("Summary:", rep["hotel_coord_summary"])

        extra = [
            c
            for c in [
                "Muc_Do_Chinh_Xac_Toa_Do",
                "Nguon_Toa_Do",
                "Wikidata_Qid",
                "An_Danh_Muc_Chinh",
                "Trang_Thai",
                "So_Sao",
                "Loai_Hinh",
                "Quan_Huyen",
                "Phuong_Xa",
            ]
            if c in ks_cols
        ]
        extra_sql = (", " + ", ".join("k." + c for c in extra)) if extra else ""
        cur.execute(
            f"""
            SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, k.{tinh_fk} AS Ma_Tinh_Thanh,
                   t.{tinh_name} AS Ten_Tinh_Thanh, {tinh_lat_sql}
                   k.Vi_Do, k.Kinh_Do, k.Toa_Do_Uoc_Luong {extra_sql}
            FROM KHACHSAN k LEFT JOIN TINH_THANH t ON t.{tinh_pk} = k.{tinh_fk}
            WHERE COALESCE(k.Toa_Do_Uoc_Luong, 0) = 1
            ORDER BY k.Ma_Khach_San ASC
            """
        )
        est = cur.fetchall()

        cur.execute("SHOW TABLES")
        tables = [list(r.values())[0] for r in cur.fetchall()]
        rep["all_tables"] = tables
        lm_table = next((t for t in tables if "dia_danh" in t.lower() or "dia_diem" in t.lower()), None)
        print("Landmark table detected:", lm_table)
        lms_by_t = {}
        all_lms = []
        if lm_table:
            cur.execute(f"SELECT * FROM `{lm_table}`")
            for r in cur.fetchall():
                all_lms.append(r)
                lms_by_t.setdefault(r.get("Ma_Tinh_Thanh") or r.get("Ma_Tinh"), []).append(r)
        rep["landmark_table"] = lm_table
        rep["landmark_total_count"] = len(all_lms)

        cur.execute(
            f"""
            SELECT {tinh_fk} AS Ma_Tinh_Thanh, AVG(Vi_Do) AS avg_lat, AVG(Kinh_Do) AS avg_lng, COUNT(*) AS cnt
            FROM KHACHSAN
            WHERE COALESCE(Toa_Do_Uoc_Luong,0)=0 AND Vi_Do IS NOT NULL AND Kinh_Do IS NOT NULL AND COALESCE(An_Danh_Muc_Chinh,0)=0 AND Trang_Thai IN ('active','reference')
            GROUP BY {tinh_fk}
            """
        )
        prov_avg = {r["Ma_Tinh_Thanh"]: r for r in cur.fetchall()}

        est_ids = [int(h["Ma_Khach_San"]) for h in est]
        id_str = ",".join(str(x) for x in est_ids)
        cur.execute(
            f"""
            SELECT lp.Ma_Khach_San, COUNT(*) AS total_rooms,
                   SUM(CASE WHEN lp.Trang_Thai='active' THEN 1 ELSE 0 END) AS active_rooms,
                   SUM(CASE WHEN gp.min_p IS NOT NULL THEN 1 ELSE 0 END) AS gp_priced_rooms,
                   SUM(CASE WHEN lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0 THEN 1 ELSE 0 END) AS ref_priced_rooms
            FROM LOAI_PHONG lp
            LEFT JOIN (SELECT Ma_Loai_Phong, MIN(`{gp_price_col}`) AS min_p FROM GIA_PHONG WHERE `{gp_price_col}` > 0 GROUP BY Ma_Loai_Phong) gp
              ON gp.Ma_Loai_Phong = lp.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San IN ({id_str})
            GROUP BY lp.Ma_Khach_San
            """
        )
        rm_map = {r["Ma_Khach_San"]: {k: int(v or 0) for k, v in r.items()} for r in cur.fetchall()}

        out_est = []
        for h in est:
            lat, lng = float(h["Vi_Do"]), float(h["Kinh_Do"])
            tlat = float(h["Tinh_Vi_Do"]) if h.get("Tinh_Vi_Do") is not None else None
            tlng = float(h["Tinh_Kinh_Do"]) if h.get("Tinh_Kinh_Do") is not None else None
            center_src = "TINH_THANH"
            if (tlat is None or tlng is None) and h["Ma_Tinh_Thanh"] in prov_avg:
                tlat = float(prov_avg[h["Ma_Tinh_Thanh"]]["avg_lat"])
                tlng = float(prov_avg[h["Ma_Tinh_Thanh"]]["avg_lng"])
                center_src = "verified_province_hotels_centroid"
            dist_c = round(haversine_km(lat, lng, tlat, tlng), 3) if (tlat and tlng) else None

            prov_lms = []
            for lm in lms_by_t.get(h["Ma_Tinh_Thanh"], []):
                if lm.get("Vi_Do") is not None and lm.get("Kinh_Do") is not None:
                    d = round(haversine_km(lat, lng, float(lm["Vi_Do"]), float(lm["Kinh_Do"])), 3)
                    prov_lms.append(
                        {
                            "ma_dia_danh": lm.get("Ma_Dia_Danh"),
                            "name": lm.get("Ten_Dia_Danh") or lm.get("Ten_Dia_Diem") or lm.get("Ten"),
                            "lat": float(lm["Vi_Do"]),
                            "lng": float(lm["Kinh_Do"]),
                            "default_radius_km": float(lm.get("Ban_Kinh_Mac_Dinh_Km") or 0),
                            "haversine_km": d,
                        }
                    )
            prov_lms.sort(key=lambda x: x["haversine_km"])

            any_lms = []
            for lm in all_lms:
                if lm.get("Vi_Do") is not None and lm.get("Kinh_Do") is not None:
                    d = round(haversine_km(lat, lng, float(lm["Vi_Do"]), float(lm["Kinh_Do"])), 3)
                    any_lms.append(
                        {
                            "ma_dia_danh": lm.get("Ma_Dia_Danh"),
                            "name": lm.get("Ten_Dia_Danh") or lm.get("Ten_Dia_Diem") or lm.get("Ten"),
                            "haversine_km": d,
                            "default_radius_km": float(lm.get("Ban_Kinh_Mac_Dinh_Km") or 0),
                        }
                    )
            any_lms.sort(key=lambda x: x["haversine_km"])

            rec = {k: (float(v) if hasattr(v, "quantize") else v) for k, v in h.items()}
            rec["dist_to_province_center_km"] = dist_c
            rec["province_center_source"] = center_src
            rec["nearest_province_landmarks"] = prov_lms[:3]
            rec["nearest_landmark_nationwide"] = any_lms[:2]
            rec["room_summary"] = rm_map.get(
                h["Ma_Khach_San"], {"total_rooms": 0, "active_rooms": 0, "gp_priced_rooms": 0, "ref_priced_rooms": 0}
            )
            out_est.append(rec)
            lm_s = (
                f"{prov_lms[0]['name']}={prov_lms[0]['haversine_km']}km"
                if prov_lms
                else (f"nationwide:{any_lms[0]['name']}={any_lms[0]['haversine_km']}km" if any_lms else "no_landmarks")
            )
            print(
                f"  KS#{rec['Ma_Khach_San']:3d} | {rec['Ten_Khach_San']} | {rec['Ten_Tinh_Thanh']} | "
                f"({lat:.6f},{lng:.6f}) | lvl={rec.get('Muc_Do_Chinh_Xac_Toa_Do')} | dist_c={dist_c}km | "
                f"{lm_s} | rooms={rec['room_summary']['total_rooms']}"
            )

        rep["estimated_13_hotels"] = out_est

        # Live VNĐ room counts
        cur.execute(
            f"""
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS gp_rooms, COUNT(DISTINCT lp.Ma_Khach_San) AS gp_hotels
            FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San
            JOIN GIA_PHONG gp ON gp.Ma_Loai_Phong=lp.Ma_Loai_Phong AND gp.`{gp_price_col}` > 0
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai IN ('active','reference') AND lp.Trang_Thai='active'
            """
        )
        gp_l = {k: int(v or 0) for k, v in cur.fetchone().items()}
        cur.execute(
            """
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS ref_rooms, COUNT(DISTINCT lp.Ma_Khach_San) AS ref_hotels
            FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai IN ('active','reference') AND lp.Trang_Thai='active'
              AND lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0
            """
        )
        ref_l = {k: int(v or 0) for k, v in cur.fetchone().items()}
        cur.execute(
            f"""
            SELECT COUNT(DISTINCT lp.Ma_Loai_Phong) AS union_rooms, COUNT(DISTINCT lp.Ma_Khach_San) AS union_hotels
            FROM LOAI_PHONG lp JOIN KHACHSAN k ON k.Ma_Khach_San=lp.Ma_Khach_San
            LEFT JOIN (SELECT DISTINCT Ma_Loai_Phong FROM GIA_PHONG WHERE `{gp_price_col}` > 0) gp ON gp.Ma_Loai_Phong=lp.Ma_Loai_Phong
            WHERE COALESCE(k.An_Danh_Muc_Chinh,0)=0 AND k.Trang_Thai IN ('active','reference') AND lp.Trang_Thai='active'
              AND (gp.Ma_Loai_Phong IS NOT NULL OR (lp.Gia_Tham_Khao_VND IS NOT NULL AND lp.Gia_Tham_Khao_VND > 0))
            """
        )
        uni_l = {k: int(v or 0) for k, v in cur.fetchone().items()}
        rep["vnd_live_counts"] = {"gia_phong": gp_l, "gia_tham_khao": ref_l, "union": uni_l}
        print("Live VNĐ counts:", rep["vnd_live_counts"])

# Scan ALL PHP callers of attachAndSortHotelsByDistance & filterHotelsByRadius
callers = []
for fp in sorted((BO / "booking_khach_san").rglob("*.php")):
    txt = fp.read_text(encoding="utf-8", errors="replace").splitlines()
    rel = str(fp.relative_to(BO))
    for i, ln in enumerate(txt, 1):
        if re.search(r"attachAndSortHotelsByDistance|filterHotelsByRadius|calculateGoogleRoutesDistances", ln):
            callers.append({"file": rel, "line": i, "code": ln.strip()[:160]})
rep["php_distance_helper_callers"] = callers
print("PHP distance callers:", len(callers))
for c in callers:
    print(" ", c["file"], c["line"], c["code"])

# Compute exact train_df (N=51,372) feature defaults & allowed category sets
sys.path.insert(0, str(AI))
from src.bc178b.train_price_models_bc178b import prepare_eur_features

pt = pd.read_csv(AI / "data" / "processed" / "bc178b" / "portugal_bookings_clean_bc178b.csv")
X_all, num_c, cat_c = prepare_eur_features(pt)
X_tr = X_all.loc[pt["split"] == "train"]
defaults = {"numeric_medians_train_51372": {}, "categorical_modes_train_51372": {}, "categorical_values_train_51372": {}}
for col in num_c:
    defaults["numeric_medians_train_51372"][col] = round(float(X_tr[col].median()), 4)
for col in cat_c:
    vc = X_tr[col].astype(str).value_counts()
    defaults["categorical_modes_train_51372"][col] = str(vc.index[0])
    defaults["categorical_values_train_51372"][col] = {str(k): int(v) for k, v in vc.head(15).items()}
rep["portugal_train_defaults"] = defaults

(OUT / "_tmp_db_and_callers.json").write_text(json.dumps(rep, ensure_ascii=False, indent=2, default=str), encoding="utf-8")
print("Saved _tmp_db_and_callers.json")
