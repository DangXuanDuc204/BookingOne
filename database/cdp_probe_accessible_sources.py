#!/usr/bin/env python3
"""
Report 78.1: Use headless Chrome CDP (real browser JS rendering) to inspect
accessible sources from the 8-source audit (BestPrice, iVIVU, Chudu24, Trip.com)
politely — NO CAPTCHA/WAF/403 bypass.
"""
import json
import socket
import subprocess
import tempfile
import time
import urllib.request
import websocket

CHROME_EXE = r"C:\Program Files\Google\Chrome\Application\chrome.exe"

def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]

class CDP:
    def __init__(self, ws_url):
        self.ws = websocket.create_connection(ws_url, timeout=25)
        self.seq = 0

    def call(self, method, params=None):
        self.seq += 1
        cid = self.seq
        self.ws.send(json.dumps({"id": cid, "method": method, "params": params or {}}))
        while True:
            msg = json.loads(self.ws.recv())
            if msg.get("id") == cid:
                return msg.get("result", {})

    def close(self):
        self.ws.close()

TARGETS = [
    ("BestPrice", "https://www.bestprice.vn/khach-san/da-nang.html"),
    ("iVIVU", "https://www.ivivu.com/khach-san-da-nang"),
    ("Chudu24", "https://www.chudu24.com/"),
    ("Trip.com", "https://vn.trip.com/hotels/da-nang-hotels-list-1356/"),
]

port = free_port()
tmpdir = tempfile.mkdtemp(prefix="r78_1_cdp_")
proc = subprocess.Popen(
    [CHROME_EXE, "--headless=new", "--disable-gpu", "--no-sandbox", f"--remote-debugging-port={port}", f"--user-data-dir={tmpdir}", "about:blank"],
    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
)
time.sleep(2.5)

try:
    targets = json.loads(urllib.request.urlopen(f"http://127.0.0.1:{port}/json", timeout=10).read().decode())
    page_ws = next(t["webSocketDebuggerUrl"] for t in targets if t.get("type") == "page")
    cdp = CDP(page_ws)
    cdp.call("Page.enable")
    cdp.call("Runtime.enable")

    results = {}
    for name, url in TARGETS:
        cdp.call("Page.navigate", {"url": url})
        time.sleep(5.0)
        ev = cdp.call("Runtime.evaluate", {
            "expression": """(() => {
                const title = document.title || '';
                const textLen = (document.body?.innerText || '').trim().length;
                const imgs = Array.from(document.querySelectorAll('img')).map(i => ({
                    src: i.currentSrc || i.src || '',
                    alt: (i.alt || '').trim()
                })).filter(i => i.src && !i.src.startsWith('data:'));
                const hotelLinks = Array.from(document.querySelectorAll('a[href]')).map(a => ({
                    text: (a.innerText || '').trim().replace(/\\s+/g, ' '),
                    href: a.href
                })).filter(a => a.text.length > 6 && /khach-san|hotel|resort/i.test(a.href)).slice(0, 12);
                const blocked = /captcha|robot|access denied|cloudflare|verify you are human/i.test(document.body?.innerText || '');
                return {title, textLen, imgCount: imgs.length, sampleAlts: imgs.slice(0, 6).map(x => x.alt), hotelLinksCount: hotelLinks.length, sampleLinks: hotelLinks.slice(0, 5), blocked};
            })()""",
            "returnByValue": True
        })
        val = ev.get("result", {}).get("value", {})
        results[name] = val
        print(f"{name:10s} | blocked={val.get('blocked')} | textLen={val.get('textLen')} | imgs={val.get('imgCount')} | links={val.get('hotelLinksCount')} | title={str(val.get('title',''))[:50]}")
        time.sleep(1.5)

    cdp.close()
    with open(r"D:\Do_An_Tot_Nghiep\BookingOne\data_import_batch78\cdp_accessible_sources_r78_1.json", "w", encoding="utf-8") as f:
        json.dump(results, f, ensure_ascii=False, indent=2)
finally:
    proc.terminate()
