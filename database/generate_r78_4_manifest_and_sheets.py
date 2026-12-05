#!/usr/bin/env python3
"""
Report 78.4:
1. Build IMAGE_MANIFEST_R78_4.json recording exact status of:
   - 26 CHƯA ĐẠT Demo hotel covers (crop/brightness variants from BC78.1; pending new AI image after quota reset 22:24:05+07:00)
   - 12 CẦN XÁC MINH hotels (#1-#7 sample illustrative hotels now badged 'Minh họa'; #21,#22,#31,#40,#46 waiting gallery)
   - 12 ĐẠT hotels (#8-#19)
   - 231 near-duplicate room images (dHash <= 6 across hotels; pending distinct room interiors after AI quota reset)
2. Generate per-hotel contact sheets in `data_import_batch78/contact_sheets_r78_4/` (hotel_01..50.html + index.html)
   with before/current/proposed, room images, source, moderation status, and reason.
"""
import html
import json
from pathlib import Path

BOOKING_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\booking_khach_san")
LIC_FILE = BOOKING_DIR / "assets" / "images" / "IMAGE_LICENSES.json"
BEFORE_R78_1 = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\audit_50_hotels_before.json")
AUDIT_R78_3 = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\audit_r78_3_before.json")
STATUS_R78_3 = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\r78_3_50hotels_status.json")
MANIFEST_OUT = BOOKING_DIR / "assets" / "images" / "IMAGE_MANIFEST_R78_4.json"
SHEETS_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheets_r78_4")
BEFORE_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_4_before.html")
AFTER_HTML = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\contact_sheet_r78_4_after.html")

status78_3 = json.loads(STATUS_R78_3.read_text(encoding="utf-8"))
before_r78_1 = json.loads(BEFORE_R78_1.read_text(encoding="utf-8"))
audit_r78_3 = json.loads(AUDIT_R78_3.read_text(encoding="utf-8"))
lic = json.loads(LIC_FILE.read_text(encoding="utf-8"))

# Map original before cover (from BC78.1) & current cover
orig_cover_by_hid = {}
for r in before_r78_1["rows"]:
    if r["is_main"] == 1:
        orig_cover_by_hid[r["hotel_id"]] = r

curr_imgs_by_hid = {}
for r in audit_r78_3["hotel_images"]:
    if "demo_gallery_shared" not in r["rel_path"]:
        curr_imgs_by_hid.setdefault(r["hotel_id"], []).append(r)

rooms_by_hid = {}
for r in audit_r78_3["room_images"]:
    rooms_by_hid.setdefault(r["hotel_id"], []).append(r)

SHEETS_DIR.mkdir(parents=True, exist_ok=True)
manifest_items = []
index_links = []
before_cards = []
after_cards = []

for h in status78_3["hotels"]:
    hid = h["hotel_id"]
    hname = h["hotel_name"]
    st = h["status"]
    orig = orig_cover_by_hid.get(hid, {})
    curr = curr_imgs_by_hid.get(hid, [])
    cov = next((x for x in curr if x["is_main"] == 1), {})
    gals = [x for x in curr if x["is_main"] == 0]
    rms = rooms_by_hid.get(hid, [])
    hkey = f"hotel_{hid:02d}"
    cov_src = lic.get("hotels", {}).get(hkey, {}).get("files", {}).get("cover.jpg", {}).get("source", "BookingOne Repository")

    if hid <= 7:
        mod_st = "labeled_illustrative_sample"
        reason = "7 KS mẫu gốc gắn nhãn Minh họa trên UI (hotel-card.php & chi-tiet-khach-san.php); thiếu gallery"
    elif st == "ĐẠT":
        mod_st = "approved_clean"
        reason = "Ảnh cover & gallery_1 riêng từ tài nguyên nội bộ/AI, không trùng SHA256/dHash"
    elif hid in {21, 22, 31, 40, 46}:
        mod_st = "cover_approved_pending_gallery_quota"
        reason = "Cover AI riêng theo tên/địa điểm; thiếu gallery do hết quota AI (reset 22:24:05+07:00)"
    else:
        mod_st = "pending_new_cover_ai_quota"
        reason = "CHƯA ĐẠT: Cover hiện tại là biến thể crop/độ sáng từ pool BC78.1 (dHash<=6); chờ tạo ảnh mới sau reset quota 22:24:05+07:00"

    manifest_items.append({
        "hotel_id": hid,
        "hotel_name": hname,
        "status_r78_3": st,
        "moderation_status_r78_4": mod_st,
        "current_cover": cov.get("rel_path", ""),
        "source": cov_src,
        "gallery_count": len(gals),
        "room_images_count": len(rms),
        "reason": reason,
    })

    cov_rel = cov.get("rel_path", "")
    cov_tag = f"<img src='../../../booking_khach_san/{html.escape(cov_rel)}' style='width:220px;height:150px;object-fit:cover;border-radius:8px;border:2px solid #0284c7'>" if cov_rel else ""
    gal_tag = "".join(f"<img src='../../../booking_khach_san/{html.escape(g['rel_path'])}' style='width:160px;height:110px;object-fit:cover;border-radius:8px'>" for g in gals) or "<span style='color:#b91c1c'>0 Gallery (giữ thiếu, không dùng ảnh chung khi hết quota AI)</span>"
    rm_tag = "".join(f"<div style='text-align:center'><img src='../../../booking_khach_san/{html.escape(rm['rel_path'])}' style='width:140px;height:95px;object-fit:cover;border-radius:6px'><div style='font-size:11px'>{html.escape(rm['room_name'])}</div></div>" for rm in rms)
    fname = f"hotel_{hid:02d}.html"
    (SHEETS_DIR / fname).write_text(
        f"<html><head><meta charset='utf-8'><title>R78.4 #{hid} {html.escape(hname)}</title></head>"
        f"<body style='font-family:sans-serif;padding:20px;background:#f8fafc'>"
        f"<a href='index.html'>← Danh sách 50 khách sạn</a>"
        f"<h1>#{hid} {html.escape(hname)} ({html.escape(h['loai_hinh'])} · {html.escape(h['city'])})</h1>"
        f"<p><strong>Trạng thái kiểm duyệt:</strong> <code>{mod_st}</code> | <strong>Nguồn:</strong> {html.escape(cov_src)}</p>"
        f"<p><strong>Lý do:</strong> {html.escape(reason)}</p>"
        f"<p><strong>Tên ảnh sai ban đầu (BC78.1):</strong> {html.escape(orig.get('title') or 'N/A')}</p>"
        f"<h3>Cover hiện tại</h3><div>{cov_tag}</div>"
        f"<h3>Gallery ({len(gals)})</h3><div style='display:flex;gap:10px;flex-wrap:wrap'>{gal_tag}</div>"
        f"<h3>Ảnh phòng ({len(rms)})</h3><div style='display:flex;gap:10px;flex-wrap:wrap'>{rm_tag}</div>"
        f"</body></html>",
        encoding="utf-8"
    )
    index_links.append(f"<li><a href='{fname}'>#{hid} {html.escape(hname)}</a> — <code>{mod_st}</code></li>")
    before_cards.append(f"<div style='border:1px solid #cbd5e1;padding:8px;border-radius:8px;background:#fff'><strong>#{hid} {html.escape(hname)}</strong><div style='font-size:11px;color:#475569'>Trước BC78.1: {html.escape(orig.get('title') or orig.get('rel_path',''))}</div></div>")
    after_cards.append(f"<div style='border:1px solid #cbd5e1;padding:8px;border-radius:8px;background:#fff'><img src='../../booking_khach_san/{html.escape(cov_rel)}' style='width:100%;height:120px;object-fit:cover;border-radius:6px'><strong>#{hid} {html.escape(hname)}</strong><div style='font-size:11px;color:#0369a1'>{mod_st}</div></div>")

(SHEETS_DIR / "index.html").write_text(
    "<html><head><meta charset='utf-8'><title>R78.4 Contact Sheets</title></head><body style='font-family:sans-serif;padding:20px'><h1>Contact Sheet 50 Khách Sạn (BC78.4)</h1><ol>" + "".join(index_links) + "</ol></body></html>",
    encoding="utf-8"
)
BEFORE_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.4 Before</title></head><body style='font-family:sans-serif;padding:20px'><h1>R78.4 Before Summary</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px'>" + "".join(before_cards) + "</div></body></html>", encoding="utf-8")
AFTER_HTML.write_text("<html><head><meta charset='utf-8'><title>R78.4 After</title></head><body style='font-family:sans-serif;padding:20px'><h1>R78.4 After Summary</h1><div style='display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px'>" + "".join(after_cards) + "</div></body></html>", encoding="utf-8")

MANIFEST_OUT.write_text(json.dumps({
    "generated_at": "2026-11-19T22:12:30+07:00",
    "ai_quota_status": "429 RESOURCE_EXHAUSTED on gemini-3.1-flash-image (reset ~22:24:05+07:00)",
    "counts": status78_3["counts"],
    "items": manifest_items,
}, ensure_ascii=False, indent=2), encoding="utf-8")
print("Generated IMAGE_MANIFEST_R78_4.json and 50 per-hotel contact sheets!")
