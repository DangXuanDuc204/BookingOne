import base64
import hashlib
import json
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.request
from pathlib import Path

import websocket

CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
BASE = "http://127.0.0.1/BookingOne"
OUT = Path(__file__).resolve().parents[1] / "outputs" / "report_86"
SHOTS = OUT / "screenshots"
SHOTS.mkdir(parents=True, exist_ok=True)

CASES = [
    ("home", "/", "main", ".hero"),
    ("listing", "/khach-san.php?keyword=Da%20Nang", ".hotel-list-section", ".hotel-list-layout"),
    ("detail", "/chi-tiet-khach-san.php?id=239", ".hotel-detail-page", "#rooms"),
]


def run(width, height):
    sock = socket.socket()
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
    sock.close()
    profile = tempfile.mkdtemp(prefix="bookingone86_")
    proc = subprocess.Popen([
        CHROME, "--headless=new", "--disable-gpu", "--no-sandbox",
        f"--remote-debugging-port={port}", f"--user-data-dir={profile}",
        f"--window-size={width},{height}", "about:blank"
    ], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    ws = None
    try:
        for _ in range(60):
            try:
                data = json.loads(urllib.request.urlopen(f"http://127.0.0.1:{port}/json").read())
                page = next(item for item in data if item.get("type") == "page")
                ws = websocket.create_connection(page["webSocketDebuggerUrl"], timeout=30)
                break
            except Exception:
                time.sleep(.2)
        if ws is None:
            raise RuntimeError("Chrome CDP unavailable")
        seq = 0

        def call(method, params=None):
            nonlocal seq
            seq += 1
            ws.send(json.dumps({"id": seq, "method": method, "params": params or {}}))
            while True:
                message = json.loads(ws.recv())
                if message.get("id") == seq:
                    if "error" in message:
                        raise RuntimeError(str(message["error"]))
                    return message.get("result", {})

        def evaluate(expression):
            result = call("Runtime.evaluate", {"expression": expression, "returnByValue": True, "awaitPromise": True})
            return result.get("result", {}).get("value")

        call("Page.enable")
        call("Runtime.enable")
        call("Log.enable")
        call("Page.addScriptToEvaluateOnNewDocument", {"source": "window.__bookingoneE2eErrors=[];window.addEventListener('error',function(e){window.__bookingoneE2eErrors.push(String(e.message||e.error||'error'));});window.addEventListener('unhandledrejection',function(e){window.__bookingoneE2eErrors.push(String(e.reason||'unhandled rejection'));});"})
        call("Emulation.setDeviceMetricsOverride", {"width": width, "height": height, "deviceScaleFactor": 1, "mobile": width <= 390})
        observations = []
        for name, path, selector, focus_selector in CASES:
            call("Page.navigate", {"url": BASE + path})
            for _ in range(100):
                if evaluate("document.readyState") == "complete":
                    break
                time.sleep(.1)
            time.sleep(1.2)
            page_text = evaluate("document.body.innerText") or ""
            status = evaluate("({scrollWidth:document.documentElement.scrollWidth, clientWidth:document.documentElement.clientWidth, title:document.title})") or {}
            js_errors = evaluate("window.__bookingoneE2eErrors || []") or []
            warning = any(token in page_text for token in ["Warning:", "Fatal error", "Undefined array key"])
            overflow = int(status.get("scrollWidth", 0)) > int(status.get("clientWidth", 0)) + 1
            if selector:
                evaluate(f"document.querySelector({json.dumps(selector)})?.scrollIntoView({{block:'start'}})")
                time.sleep(.4)
            raw = base64.b64decode(call("Page.captureScreenshot", {"format":"png", "captureBeyondViewport":True})["data"])
            target = SHOTS / f"after_{name}_{width}.png"
            target.write_bytes(raw)
            evaluate(f"document.querySelector({json.dumps(focus_selector)})?.scrollIntoView({{block:'start'}})")
            time.sleep(.35)
            focus_target = SHOTS / f"focus_{name}_{width}.png"
            focused = base64.b64decode(call("Page.captureScreenshot", {"format":"png"})["data"])
            focus_target.write_bytes(focused)
            observations.append({
                "name": name, "url": BASE + path, "title": status.get("title"),
                "warning": warning, "horizontal_overflow": overflow,
                "js_errors": js_errors,
                "scrollWidth": status.get("scrollWidth"), "clientWidth": status.get("clientWidth"),
                "image": target.name, "image_sha256": hashlib.sha256(raw).hexdigest(),
                "body_excerpt": page_text[:1800], "focus_image": focus_target.name if focus_target.is_file() else None
            })
        return observations
    finally:
        if ws:
            ws.close()
        proc.terminate()
        try:
            proc.wait(timeout=10)
        except subprocess.TimeoutExpired:
            proc.kill()
        shutil.rmtree(profile, ignore_errors=True)


result = {"generated_at": time.strftime("%Y-%m-%dT%H:%M:%S"), "desktop": run(1440, 900), "tablet": run(768, 1024), "mobile": run(390, 844)}
result["pass"] = all(not item["warning"] and not item["horizontal_overflow"] and not item["js_errors"] for group in (result["desktop"], result["tablet"], result["mobile"]) for item in group)
(OUT / "headless_e2e.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
print(json.dumps({"pass":result["pass"], "desktop":result["desktop"], "mobile":result["mobile"]}, ensure_ascii=False, indent=2))
