import os
import re
import json
import math
import glob
import hashlib
from pathlib import Path

OUT_DIR = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc180\02_wp1_wp8_thesis_price_geo")
OUT_DIR.mkdir(parents=True, exist_ok=True)

# 1. Inspect thesis files: 4_DangXuanDuc.docx, 4_DangXuanDuc.pdf, 01_Chuc_Nang_He_Thong.docx
import docx
import fitz

def dump_docx(path):
    doc = docx.Document(path)
    out = {"paragraphs": [], "tables": []}
    for i, p in enumerate(doc.paragraphs):
        t = p.text.strip()
        if t:
            out["paragraphs"].append({"idx": i, "style": p.style.name if p.style else "", "text": t})
    for ti, tbl in enumerate(doc.tables):
        rows = []
        for row in tbl.rows:
            rows.append([c.text.strip() for c in row.cells])
        out["tables"].append({"table_idx": ti, "rows": rows})
    return out

def dump_pdf(path):
    doc = fitz.open(path)
    pages = []
    for i, page in enumerate(doc):
        pages.append({"page": i + 1, "text": page.get_text("text")})
    return {"page_count": len(doc), "pages": pages}

thesis_dump = {
    "4_DangXuanDuc.docx": dump_docx(r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.docx"),
    "4_DangXuanDuc.pdf": dump_pdf(r"D:\Do_An_Tot_Nghiep\4_DangXuanDuc.pdf"),
    "01_Chuc_Nang_He_Thong.docx": dump_docx(r"D:\Do_An_Tot_Nghiep\01_Chuc_Nang_He_Thong.docx"),
}
with open(OUT_DIR / "_tmp_thesis_dump.json", "w", encoding="utf-8") as f:
    json.dump(thesis_dump, f, ensure_ascii=False, indent=2)

print("=== THESIS STATS ===")
print("4_DangXuanDuc.docx paragraphs:", len(thesis_dump["4_DangXuanDuc.docx"]["paragraphs"]), "tables:", len(thesis_dump["4_DangXuanDuc.docx"]["tables"]))
print("4_DangXuanDuc.pdf pages:", thesis_dump["4_DangXuanDuc.pdf"]["page_count"])
print("01_Chuc_Nang_He_Thong.docx paragraphs:", len(thesis_dump["01_Chuc_Nang_He_Thong.docx"]["paragraphs"]), "tables:", len(thesis_dump["01_Chuc_Nang_He_Thong.docx"]["tables"]))

print("\n=== 4_DangXuanDuc.docx FULL PARAGRAPHS ===")
for p in thesis_dump["4_DangXuanDuc.docx"]["paragraphs"]:
    print(f"[P{p['idx']:03d}|{p['style']}] {p['text']}")
for tbl in thesis_dump["4_DangXuanDuc.docx"]["tables"]:
    print(f"[TABLE {tbl['table_idx']}] rows={len(tbl['rows'])}")
    for r in tbl["rows"][:15]:
        print("  |", " | ".join(x.replace("\n", " / ") for x in r))
