import base64,json,socket,subprocess,tempfile,time,urllib.request,shutil
from pathlib import Path
import websocket
CHROME=r'C:\Program Files\Google\Chrome\Application\chrome.exe'; BASE='http://127.0.0.1/BookingOne'; OUT=Path(__file__).resolve().parents[1]/'outputs'/'report_8215_1'/'screenshots'; OUT.mkdir(parents=True,exist_ok=True)
def main():
 s=socket.socket();s.bind(('127.0.0.1',0));port=s.getsockname()[1];s.close(); prof=tempfile.mkdtemp(prefix='bookingone8211_'); p=subprocess.Popen([CHROME,'--headless=new','--disable-gpu','--no-sandbox',f'--remote-debugging-port={port}',f'--user-data-dir={prof}','about:blank'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 try:
  for _ in range(30):
   try: t=json.loads(urllib.request.urlopen(f'http://127.0.0.1:{port}/json',timeout=2).read()); ws=websocket.create_connection(next(x['webSocketDebuggerUrl'] for x in t if x.get('type')=='page'),timeout=30);break
   except Exception: time.sleep(.2)
  n=0
  def call(m,pa={}):
   nonlocal n;n+=1;ws.send(json.dumps({'id':n,'method':m,'params':pa}));
   while 1:
    x=json.loads(ws.recv())
    if x.get('id')==n:return x.get('result',{})
  def ev(x):return call('Runtime.evaluate',{'expression':x,'returnByValue':True}).get('result',{}).get('value')
  call('Page.enable');call('Runtime.enable'); rows=[]
  def shot(name,w,h,url):
   call('Emulation.setDeviceMetricsOverride',{'width':w,'height':h,'deviceScaleFactor':1,'mobile':w<=768});call('Page.navigate',{'url':url})
   for _ in range(80):
    if ev('document.readyState')=='complete':break
    time.sleep(.1)
   time.sleep(1)
   if 'detail_' in name: ev("document.querySelector('#rooms')?.scrollIntoView({block:'start'}); window.scrollBy(0,-70)"); time.sleep(.5)
   ov=ev("Array.from(document.querySelectorAll('*')).filter(e=>e.scrollWidth>e.clientWidth+1).slice(0,8).map(e=>({tag:e.tagName,cls:e.className,id:e.id,w:e.scrollWidth,c:e.clientWidth}))"); dat=call('Page.captureScreenshot',{'format':'png','captureBeyondViewport':False})['data'];(OUT/name).write_bytes(base64.b64decode(dat));rows.append({'file':name,'viewport':[w,h],'url':url,'console_errors':ev('window.__bookingoneErrors||[]') or [],'overflow':bool(ev('document.documentElement.scrollWidth>document.documentElement.clientWidth')),'overflow_elements':ov})
  for w,h in [(1440,900),(768,1024),(390,844),(320,780)]:shot(f'home_{w}.png',w,h,BASE+'/')
  shot('listing_1440.png',1440,900,BASE+'/khach-san.php?keyword=Da%20Nang&adults=2&children=0&rooms=1&sort=de_xuat')
  shot('detail_239_rooms_1440.png',1440,900,BASE+'/chi-tiet-khach-san.php?id=239&adults=2&children=0&rooms=1&checkin=2026-11-22&checkout=2026-11-23')
  shot('detail_271_rooms_1440.png',1440,900,BASE+'/chi-tiet-khach-san.php?id=271&adults=4&children=0&rooms=2&checkin=2026-11-22&checkout=2026-11-23')
  shot('detail_262_rooms_390.png',390,844,BASE+'/chi-tiet-khach-san.php?id=262&adults=2&children=2&rooms=1&checkin=2026-11-22&checkout=2026-11-23')
  (OUT/'browser_results.json').write_text(json.dumps(rows,ensure_ascii=False,indent=2),encoding='utf-8');print(json.dumps(rows,ensure_ascii=False))
 finally:p.terminate();p.wait(timeout=10);shutil.rmtree(prof,ignore_errors=True)
if __name__=='__main__':main()
