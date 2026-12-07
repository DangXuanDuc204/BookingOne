import json, os, re
from collections import Counter

BASE_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
CACHE_DIR = os.path.join(BASE_DIR, "_html_cache")
DIGEST_DIR = os.path.join(CACHE_DIR, "digests")
os.makedirs(DIGEST_DIR, exist_ok=True)

with open(os.path.join(BASE_DIR, "nc_88_hotels_base.json"), encoding="utf-8") as f:
    hotels = json.load(f)

def dedupe_bundle(text):
    parts = re.split(r"\n(--- PAGE: [^\n]+ ---)\n", text)
    if len(parts) < 3:
        return text[:15000]
    header = parts[0]
    pages = []
    for i in range(1, len(parts), 2):
        phead = parts[i]
        pbody = parts[i+1] if i+1 < len(parts) else ""
        lines = [l.strip() for l in pbody.splitlines() if l.strip()]
        pages.append((phead, lines))

    # Count line frequency across pages (boiler-plate nav/footer repeats on >=3 pages)
    if len(pages) >= 3:
        line_doc_freq = Counter()
        for _, lines in pages:
            for l in set(lines):
                line_doc_freq[l] += 1
        thresh = max(3, int(len(pages) * 0.6))
    else:
        line_doc_freq = Counter()
        thresh = 999

    out = [header]
    for phead, lines in pages:
        kept = []
        for l in lines:
            # Always keep lines with room spec signals even if repeated
            if line_doc_freq[l] >= thresh and not re.search(r"(\d+\s*(m2|m²|sqm|sq\.?\s*m)|king|queen|twin|double|single|bunk|sofa|giường|adult|guest|người|suite|deluxe|superior|villa|studio|apartment|bungalow|family|vnd|₫)", l, re.I):
                continue
            kept.append(l)
        # collapse consecutive duplicate lines
        deduped = []
        for l in kept:
            if not deduped or deduped[-1] != l:
                deduped.append(l)
        out.append(phead)
        out.append("\n".join(deduped[:260]))
    return "\n".join(out)

for region, slug in [("Hà Nội", "hanoi"), ("Đà Lạt", "dalat"), ("Đà Nẵng", "danang")]:
    reg_hotels = [h for h in hotels if h["region_group"] == region]
    summary_lines = []
    for h in reg_hotels:
        ks_id = h["Ma_Khach_San"]
        targ = os.path.join(CACHE_DIR, f"{ks_id}_targeted.txt")
        bund = os.path.join(CACHE_DIR, f"{ks_id}_rooms_bundle.txt")
        src = targ if os.path.exists(targ) else (bund if os.path.exists(bund) else None)
        if not src:
            summary_lines.append(f"{ks_id} | {h['Ten_Khach_San']} | NO_BUNDLE")
            continue
        raw = open(src, encoding="utf-8", errors="ignore").read()
        dig = dedupe_bundle(raw)
        outp = os.path.join(DIGEST_DIR, f"{ks_id}.txt")
        with open(outp, "w", encoding="utf-8") as f:
            f.write(dig)
        summary_lines.append(f"{ks_id} | {h['Ten_Khach_San']} | src={os.path.basename(src)} | digest_chars={len(dig)}")
    print(f"\n=== {region} ===")
    for s in summary_lines:
        print(" ", s)
