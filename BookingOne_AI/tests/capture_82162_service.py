import base64,json,socket,subprocess,tempfile,time,urllib.request,shutil
from pathlib import Path
import websocket
CHROME=r'C:\Program Files\Google\Chrome\Application\chrome.exe';BASE='http://127.0.0.1/BookingOne';OUT=Path(__file__).resolve().parents[1]/'outputs'/'report_8216_2'/'screenshots';OUT.mkdir(parents=True,exist_ok=True)
def main():
 s=socket.socket();s.bind(('127.0.0.1',0));port=s.getsockname()[1];s.close();prof=tempfile.mkdtemp(prefix='b82152_');p=subprocess.Popen([CHROME,'--headless=new','--disable-gpu','--no-sandbox',f'--remote-debugging-port={port}',f'--user-data-dir={prof}','about:blank'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 try:
  for _ in range(40):
   try:t=json.loads(urllib.request.urlopen(f'http://127.0.0.1:{port}/json').read());ws=websocket.create_connection(next(x['webSocketDebuggerUrl'] for x in t if x.get('type')=='page'),timeout=30);break
   except:time.sleep(.2)
  n=0
  def call(m,pa={}):
   nonlocal n;n+=1;ws.send(json.dumps({'id':n,'method':m,'params':pa}));
   while 1:
    z=json.loads(ws.recv())
    if z.get('id')==n:return z.get('result',{})
  def ev(x):return call('Runtime.evaluate',{'expression':x,'returnByValue':True}).get('result',{}).get('value')
  call('Page.enable');call('Runtime.enable');rows=[]
  def shot(name,w,h,url,idx=0):
   call('Emulation.setDeviceMetricsOverride',{'width':w,'height':h,'deviceScaleFactor':1,'mobile':w<=768});call('Page.navigate',{'url':url})
   for _ in range(80):
    if ev('document.readyState')=='complete':break
    time.sleep(.1)
   time.sleep(1); info=ev(f"(()=>{{let r=document.querySelectorAll('.tvlk-room-card')[{idx}]||document.querySelector('.room-card');if(!r)return null;r.scrollIntoView({{block:'center'}});let b=r.getBoundingClientRect();return {{count:document.querySelectorAll('.tvlk-room-card').length,rect:{{x:b.x,y:b.y,w:b.width,h:b.height}},text:r.innerText,html:r.outerHTML.slice(0,5000)}}}})()")
   time.sleep(.4); rect=info['rect'] if info else None;data=call('Page.captureScreenshot',{'format':'png','captureBeyondViewport':True,'clip':{'x':max(0,rect['x']-8),'y':max(0,rect['y']-8),'width':min(rect['w']+16,w),'height':min(rect['h']+16,h),'scale':1}})['data'] if rect else call('Page.captureScreenshot',{'format':'png'})['data'];(OUT/name).write_bytes(base64.b64decode(data));rows.append({'file':name,'url':url,'viewport':[w,h],'room_dom':info})
  for hid in (239,262,271):shot(f'hotel_{hid}_room_desktop.png',1440,900,f'{BASE}/chi-tiet-khach-san.php?id={hid}&adults=2&children=0&rooms=1&checkin=2026-11-22&checkout=2026-11-23')
  shot('hotel_239_4adults_room.png',1440,900,f'{BASE}/yeu-cau-dat-phong.php?room=308&adults=4&children=0&rooms=2&checkin=2026-11-22&checkout=2026-11-23')
  shot('hotel_262_room_mobile.png',390,844,f'{BASE}/yeu-cau-dat-phong.php?room=399&adults=2&children=2&rooms=1&checkin=2026-11-22&checkout=2026-11-23')
  (OUT/'dom_results.json').write_text(json.dumps(rows,ensure_ascii=False,indent=2),encoding='utf-8');print(json.dumps(rows,ensure_ascii=False))
 finally:p.terminate();p.wait(timeout=10);shutil.rmtree(prof,ignore_errors=True)
if __name__=='__main__':main()

