#!/usr/bin/env python3
"""Polite audit of the 8 websites in sources_audit.csv (no CAPTCHA/403/429 bypass)."""
import csv
import time
from pathlib import Path
import requests
from bs4 import BeautifulSoup

CSV_PATH = Path(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\bookingone_source_batch_78\sources_audit.csv")

s = requests.Session()
s.headers.update({"User-Agent": "BookingOneAcademicResearch/1.0 (authorized-source-audit)"})

with CSV_PATH.open(encoding="utf-8-sig") as f:
    for r in csv.DictReader(f):
        u = r["url"]
        try:
            resp = s.get(u, timeout=15, allow_redirects=True)
            txt = resp.text
            soup = BeautifulSoup(txt, "html.parser")
            imgs = len(soup.select("img"))
            ld = len(soup.select('script[type="application/ld+json"]'))
            title = (soup.title.string or "").strip()[:60] if soup.title else ""
            print(f"{r['source']:12s} | HTTP={resp.status_code} | len={len(txt):7d} | imgs={imgs:3d} | jsonld={ld} | title={title}")
        except Exception as e:
            print(f"{r['source']:12s} | ERROR: {str(e)[:90]}")
        time.sleep(1.5)
