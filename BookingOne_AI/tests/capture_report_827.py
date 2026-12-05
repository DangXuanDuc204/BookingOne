import base64, json, shutil, socket, subprocess, tempfile, time, urllib.request
from pathlib import Path
import websocket

CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
BASE = "http://127.0.0.1/BookingOne"
OUT = Path(__file__).resolve().parents[1] / "outputs" / "report_82_7" / "screenshots"
OUT.mkdir(parents=True, exist_ok=True)

def main():
    sock=socket.socket(); sock.bind(("127.0.0.1",0)); port=sock.getsockname()[1]; sock.close()
    profile=tempfile.mkdtemp(prefix="bookingone827_")
    proc=subprocess.Popen([CHROME,"--headless=new","--disable-gpu","--no-sandbox",f"--remote-debugging-port={port}",f"--user-data-dir={profile}","about:blank"],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        ws_url=None
        for _ in range(30):
            try:
                targets=json.loads(urllib.request.urlopen(f"http://127.0.0.1:{port}/json",timeout=2).read())
                ws_url=next(t["webSocketDebuggerUrl"] for t in targets if t.get("type")=="page"); break
            except Exception: time.sleep(.2)
        if not ws_url: raise RuntimeError("Chrome CDP unavailable")
        ws=websocket.create_connection(ws_url,timeout=20); cid=0
        def call(method,params=None):
            nonlocal cid; cid+=1; mid=cid; ws.send(json.dumps({"id":mid,"method":method,"params":params or {}}))
            while True:
                msg=json.loads(ws.recv())
                if msg.get("id")==mid:
                    if "error" in msg: raise RuntimeError(msg["error"])
                    return msg.get("result",{})
        def js(expr): return call("Runtime.evaluate",{"expression":expr,"returnByValue":True}).get("result",{}).get("value")
        def shot(name,w,h,url,script=None):
            call("Emulation.setDeviceMetricsOverride",{"width":w,"height":h,"deviceScaleFactor":1,"mobile":w<=768})
            call("Page.navigate",{"url":url})
            for _ in range(60):
                if js("document.readyState")=="complete": break
                time.sleep(.1)
            time.sleep(.7)
            if script: js(script); time.sleep(.5)
            errors=js("window.__bookingoneErrors||[]") or []
            data=call("Page.captureScreenshot",{"format":"png","captureBeyondViewport":False})["data"]
            (OUT/name).write_bytes(base64.b64decode(data))
            return {"file":name,"viewport":[w,h],"url":url,"console_errors":errors,"overflow":bool(js("document.documentElement.scrollWidth>document.documentElement.clientWidth"))}
        call("Page.enable"); call("Runtime.enable")
        js("window.__bookingoneErrors=[];window.addEventListener('error',e=>window.__bookingoneErrors.push(e.message))")
        trip="?trip_description=Gia%20%C4%91%C3%ACnh%204%20ng%C6%B0%E1%BB%9Di%20%C4%91i%20%C4%90%C3%A0%20N%E1%BA%B5ng%203%20%C4%91%C3%AAm%2C%20th%C3%ADch%20g%E1%BA%A7n%20bi%E1%BB%83n%20v%C3%A0%20c%C3%B3%20h%E1%BB%93%20b%C6%A1i&top_n=3"
        results=[]
        results.append(shot("home_desktop_1440.png",1440,900,BASE+"/","document.querySelector('#keyword').focus();document.querySelector('#keyword').value='Da Nang';document.querySelector('#keyword').dispatchEvent(new Event('input',{bubbles:true}))"))
        results.append(shot("advisor_desktop_1440.png",1440,900,BASE+"/goi-y-khach-san.php"+trip))
        results.append(shot("advisor_tablet_768.png",768,1024,BASE+"/goi-y-khach-san.php"+trip))
        results.append(shot("advisor_mobile_390.png",390,844,BASE+"/goi-y-khach-san.php"+trip))
        (OUT/"browser_results.json").write_text(json.dumps(results,ensure_ascii=False,indent=2),encoding="utf-8")
        print(json.dumps(results,ensure_ascii=False,indent=2)); ws.close()
    finally:
        proc.terminate(); proc.wait(timeout=10); shutil.rmtree(profile,ignore_errors=True)

if __name__=="__main__": main()
