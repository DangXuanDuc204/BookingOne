"""Chrome headless regression for Report 94 public catalogue safety."""
import base64
import hashlib
import json
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

import websocket

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")

CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
BASE = "http://127.0.0.1/BookingOne"
OUT = Path(__file__).resolve().parents[1] / "outputs" / "report_94"
SHOTS = OUT / "screenshots"
SHOTS.mkdir(parents=True, exist_ok=True)

CASES = [
    ("listing_danang", "/khach-san.php?keyword=Da%20Nang", ".hotel-list-section"),
    ("roomless_201", "/chi-tiet-khach-san.php?id=201&checkin=2026-12-15&checkout=2026-12-17&adults=4&children=2&rooms=1#rooms", "#rooms"),
    ("rooms_239", "/chi-tiet-khach-san.php?id=239&checkin=2026-12-15&checkout=2026-12-17&adults=2&children=0&rooms=1#rooms", "#rooms"),
]


def test_viewport(width, height):
    sock = socket.socket()
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
    sock.close()
    profile = tempfile.mkdtemp(prefix="bookingone94_")
    proc = subprocess.Popen([
        CHROME, "--headless=new", "--disable-gpu", "--no-sandbox",
        f"--remote-debugging-port={port}", f"--user-data-dir={profile}",
        f"--window-size={width},{height}", "about:blank",
    ], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    ws = None
    try:
        for _ in range(75):
            try:
                pages = json.loads(urllib.request.urlopen(f"http://127.0.0.1:{port}/json").read())
                page = next(item for item in pages if item.get("type") == "page")
                ws = websocket.create_connection(page["webSocketDebuggerUrl"], timeout=30)
                break
            except Exception:
                time.sleep(0.2)
        if ws is None:
            raise RuntimeError("Chrome DevTools Protocol unavailable")
        seq = 0

        def call(method, params=None):
            nonlocal seq
            seq += 1
            ws.send(json.dumps({"id": seq, "method": method, "params": params or {}}))
            while True:
                msg = json.loads(ws.recv())
                if msg.get("id") == seq:
                    if "error" in msg:
                        raise RuntimeError(str(msg["error"]))
                    return msg.get("result", {})

        def evaluate(expression):
            result = call("Runtime.evaluate", {"expression": expression, "returnByValue": True, "awaitPromise": True})
            return result.get("result", {}).get("value")

        call("Page.enable")
        call("Runtime.enable")
        call("Page.addScriptToEvaluateOnNewDocument", {"source": "window.__e=[];addEventListener('error',e=>__e.push(String(e.message||e.error)));addEventListener('unhandledrejection',e=>__e.push(String(e.reason||'rejection')));"})
        call("Emulation.setDeviceMetricsOverride", {"width": width, "height": height, "deviceScaleFactor": 1, "mobile": width <= 390})
        results = []
        for name, path, focus in CASES:
            call("Page.navigate", {"url": BASE + path})
            for _ in range(120):
                if evaluate("document.readyState") == "complete":
                    break
                time.sleep(0.1)
            time.sleep(1.2)
            evaluate(f"document.querySelector({json.dumps(focus)})?.scrollIntoView({{block:'start'}})")
            time.sleep(0.4)
            metrics = evaluate("({scrollWidth:document.documentElement.scrollWidth,clientWidth:document.documentElement.clientWidth,text:document.body.innerText,errors:window.__e||[]})") or {}
            raw = base64.b64decode(call("Page.captureScreenshot", {"format": "png"})["data"])
            image = SHOTS / f"{name}_{width}.png"
            image.write_bytes(raw)
            text = metrics.get("text", "")
            results.append({
                "name": name,
                "url": BASE + path,
                "warning": any(t in text for t in ["Warning:", "Fatal error", "Undefined array key"]),
                "overflow": int(metrics.get("scrollWidth", 0)) > int(metrics.get("clientWidth", 0)) + 1,
                "js_errors": metrics.get("errors", []),
                "room_notice": "sức chứa trẻ em cần xác nhận" in text.lower(),
                "image": str(image),
                "sha256": hashlib.sha256(raw).hexdigest(),
                "excerpt": text[text.find("Thông tin phòng"):text.find("Thông tin phòng") + 700] if "Thông tin phòng" in text else text[:700],
            })
        return results
    finally:
        if ws:
            ws.close()
        proc.terminate()
        try:
            proc.wait(timeout=10)
        except subprocess.TimeoutExpired:
            proc.kill()
        shutil.rmtree(profile, ignore_errors=True)


result = {"generated_at": time.strftime("%Y-%m-%dT%H:%M:%S"), "desktop": test_viewport(1440, 900), "mobile": test_viewport(390, 844)}
result["pass"] = all(not item["warning"] and not item["overflow"] and not item["js_errors"] for group in (result["desktop"], result["mobile"]) for item in group)
(OUT / "catalog_safety.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
print(json.dumps(result, ensure_ascii=False, indent=2))
