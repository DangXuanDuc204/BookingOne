import base64, hashlib, json, os, re, shutil, socket, subprocess, tempfile, time, urllib.request
from pathlib import Path

import websocket

CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
BASE = "http://127.0.0.1/BookingOne"
ROOT = Path(__file__).resolve().parents[1] / "outputs" / "report_832"
OUT = ROOT / "screenshots"
OUT.mkdir(parents=True, exist_ok=True)


def browser_session(email, role, width=1440, height=1100):
    sock = socket.socket()
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
    sock.close()
    profile = tempfile.mkdtemp(prefix="bookingone832_")
    proc = subprocess.Popen(
        [
            CHROME,
            "--headless=new",
            "--disable-gpu",
            "--no-sandbox",
            f"--remote-debugging-port={port}",
            f"--user-data-dir={profile}",
            f"--window-size={width},{height}",
            "about:blank",
        ],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    ws = None
    try:
        for _ in range(60):
            try:
                tabs = json.loads(urllib.request.urlopen(f"http://127.0.0.1:{port}/json").read())
                ws = websocket.create_connection(
                    next(x["webSocketDebuggerUrl"] for x in tabs if x.get("type") == "page"), timeout=30
                )
                break
            except Exception:
                time.sleep(0.2)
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
                        raise RuntimeError(message["error"])
                    return message.get("result", {})

        def evaluate(expression):
            result = call(
                "Runtime.evaluate",
                {"expression": expression, "returnByValue": True, "awaitPromise": True},
            )
            return result.get("result", {}).get("value")

        def navigate(url):
            call("Page.navigate", {"url": url})
            for _ in range(100):
                if evaluate("document.readyState") == "complete":
                    break
                time.sleep(0.1)
            time.sleep(1.0)

        def screenshot(filename, selector=None):
            clip = None
            if selector:
                evaluate(
                    f"document.querySelector({json.dumps(selector)})?.scrollIntoView({{block:'center'}})"
                )
                time.sleep(0.5)
                clip = evaluate(
                    "(()=>{const e=document.querySelector(" + json.dumps(selector) + ");"
                    "if(!e)return null;const r=e.getBoundingClientRect();"
                    "return {x:Math.max(0,scrollX+r.x-10),y:Math.max(0,scrollY+r.y-10),"
                    "width:Math.max(1,r.width+20),height:Math.max(1,r.height+20)}})()"
                )
            params = {"format": "png", "captureBeyondViewport": True}
            if clip:
                params["clip"] = {**clip, "scale": 1}
            raw = base64.b64decode(call("Page.captureScreenshot", params)["data"])
            target = OUT / filename
            target.write_bytes(raw)
            return target

        call("Page.enable")
        call("Runtime.enable")
        call("Emulation.setDeviceMetricsOverride", {
            "width": width, "height": height, "deviceScaleFactor": 1, "mobile": width <= 390
        })
        navigate(BASE + "/dang-nhap.php")
        _pw = os.environ.get("BOOKINGONE_AUDIT_PASS", "")
        evaluate(
            f"document.querySelector('#email').value={json.dumps(email)};"
            f"document.querySelector('#password').value={json.dumps(_pw)};"
            "document.querySelector('form.auth-form').submit()"
        )
        time.sleep(1.5)

        if role != "admin":
            navigate(BASE + "/admin/dashboard/")
            return {
                "role": role,
                "url": evaluate("location.href"),
                "status_text": evaluate("document.body.innerText.slice(0,1200)"),
            }

        observations = []
        for mode in ("historical", "actual", "test"):
            navigate(BASE + f"/admin/dashboard/?mode={mode}&grain=month")
            text = evaluate("document.body.innerText") or ""
            observations.append({
                "mode": mode,
                "url": evaluate("location.href"),
                "title": evaluate("document.title"),
                "has_warning": bool(re.search(r"Warning|Undefined|Fatal error", text, re.I)),
                "text": text[:5000],
            })
            screenshot(f"dashboard_{mode}_{width}.png", "main")

        navigate(BASE + "/admin/dashboard/?mode=historical&grain=month")
        screenshot(f"dashboard_historical_top_hotels_{width}.png", ".dash-table-card")
        navigate(BASE + "/admin/dashboard/export-pdf.php?mode=historical&grain=month")
        export_pdf = {
            "url": evaluate("location.href"),
            "has_report_title": "Báo cáo doanh thu" in (evaluate("document.body.innerText") or ""),
            "text": (evaluate("document.body.innerText") or "")[:2500],
        }
        screenshot(f"dashboard_export_pdf_{width}.png", "body")
        return {"role": role, "observations": observations, "export_pdf": export_pdf}
    finally:
        if ws:
            ws.close()
        proc.terminate()
        try:
            proc.wait(timeout=10)
        except subprocess.TimeoutExpired:
            proc.kill()
        shutil.rmtree(profile, ignore_errors=True)


result = {
    "admin_desktop": browser_session("r782_adm@test.local", "admin", 1440, 1100),
    "admin_mobile": browser_session("r782_adm@test.local", "admin", 390, 844),
    "customer_rbac": browser_session("r782_cust@test.local", "customer", 1440, 900),
}
result["screenshots"] = {
    path.name: {
        "sha256": hashlib.sha256(path.read_bytes()).hexdigest(),
        "bytes": path.stat().st_size,
    }
    for path in sorted(OUT.glob("*.png"))
}
(ROOT / "chrome_e2e.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
print(json.dumps(result, ensure_ascii=False, indent=2))
