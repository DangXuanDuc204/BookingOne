import base64,json,os,socket,subprocess,tempfile,time,urllib.request,shutil,re,hashlib
from pathlib import Path
import websocket
CHROME=r'C:\Program Files\Google\Chrome\Application\chrome.exe';BASE='http://127.0.0.1/BookingOne';ROOT=Path(__file__).resolve().parents[1]/'outputs'/'report_8216_3';OUT=ROOT/'screenshots';OUT.mkdir(parents=True,exist_ok=True)
def run(email,name):
 s=socket.socket();s.bind(('127.0.0.1',0));port=s.getsockname()[1];s.close();prof=tempfile.mkdtemp(prefix='e82163_');p=subprocess.Popen([CHROME,'--headless=new','--disable-gpu','--no-sandbox',f'--remote-debugging-port={port}',f'--user-data-dir={prof}','about:blank'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 trace=[]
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
  def ev(x):return call('Runtime.evaluate',{'expression':x,'returnByValue':True,'awaitPromise':True}).get('result',{}).get('value')
  def nav(url):
   call('Page.navigate',{'url':url})
   for _ in range(80):
    if ev('document.readyState')=='complete':break
    time.sleep(.1)
   time.sleep(.8)
  def shot(fn,sel=None):
   if sel:
    ev(f"document.querySelector({json.dumps(sel)})?.scrollIntoView({{block:'center'}})");time.sleep(.4)
    box=ev(f"(()=>{{const e=document.querySelector({json.dumps(sel)});if(!e)return null;const r=e.getBoundingClientRect();return {{x:Math.max(0,scrollX+r.x-8),y:Math.max(0,scrollY+r.y-8),width:Math.max(1,r.width+16),height:Math.max(1,r.height+16)}}}})()")
   else: box=None
   pa={'format':'png','captureBeyondViewport':True}
   if box: pa['clip']={**box,'scale':1}
   d=call('Page.captureScreenshot',pa)['data'];(OUT/f'{name}_{fn}.png').write_bytes(base64.b64decode(d))
  call('Page.enable');call('Runtime.enable');nav(BASE+'/dang-nhap.php');_pw=os.environ.get('BOOKINGONE_AUDIT_PASS','');ev(f"document.querySelector('#email').value={json.dumps(email)};document.querySelector('#password').value={json.dumps(_pw)};document.querySelector('form.auth-form').submit()");time.sleep(1.5)
  if name=='customer':
   nav(BASE+'/yeu-cau-dat-phong.php?room=308&checkin=2026-12-01&checkout=2026-12-02&adults=2&rooms=1');trace.append({'stage':'checkout','url':ev('location.href'),'form':ev("!!document.querySelector('#bookingRequestForm')"),'service63':ev("!!document.querySelector('input[name=\"services[]\"][value=\"63\"]')"),'text':ev('document.body.innerText.slice(0,1200)')});shot('service_form','#bookingRequestForm');ev("document.querySelector('input[name=\"services[]\"][value=\"63\"]')?.click();document.querySelector('#brAdults').value='2';document.querySelector('input[name=phone]').value='0900000000'");shot('service_selected','#bookingRequestForm');ev("document.querySelector('#bookingRequestForm').requestSubmit()");time.sleep(2);trace.append({'stage':'submitted','url':ev('location.href'),'text':ev('document.body.innerText.slice(0,1500)')});shot('success','.br-card');nav(BASE+'/yeu-cau-cua-toi.php');shot('my_requests','.booking-request-card')
  else:
   nav(BASE+'/admin/yeu-cau-dat-phong/');shot('admin_request','.admin-br-card');ev("let f=document.querySelector('form input[name=service_action][value=update]')?.form;if(f){f.querySelector('select[name=service_status]').value='tu_choi';f.requestSubmit()}");time.sleep(1.5);shot('admin_processed','.admin-br-card');
  return {'body':ev('document.body.innerText'),'trace':trace}
 finally:p.terminate();p.wait(timeout=10);shutil.rmtree(prof,ignore_errors=True)
result={'customer':run('r782_cust@test.local','customer'),'admin':run('r782_adm@test.local','admin')}
result['request_code']=(re.search(r'\b(YC[A-Z0-9]{8})\b',result['customer']['body']) or [None,None])[1]
result['screenshots']={p.name:{'sha256':hashlib.sha256(p.read_bytes()).hexdigest(),'bytes':p.stat().st_size} for p in sorted(OUT.glob('*.png'))}
(ROOT/'run_result.json').write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding='utf-8')
print(json.dumps({'request_code':result['request_code'],'screenshots':result['screenshots']},ensure_ascii=False,indent=2))
