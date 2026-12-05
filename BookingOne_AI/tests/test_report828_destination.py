"""82.8 regression: destination extraction and hard filtering."""
import json, urllib.request
from pathlib import Path

URL='http://127.0.0.1:5000/api/recommendations'
BASE={'checkin':'2026-12-20','checkout':'2026-12-23','adults':2,'children':0,'rooms':1,'top_n':5,'mode':'auto'}
CASES=[
 ('family_danang',{'city':'Đà Nẵng','total_guests':4,'guest_structure_known':False,'preferred_amenities':['Gần biển']}),
 ('couple_dalat',{'city':'Đà Lạt','adults':2}),('business_hcm',{'city':'TP. Hồ Chí Minh','preferred_amenities':['Wifi miễn phí']}),
 ('resort_phuquoc',{'city':'Phú Quốc','required_amenities':['Hồ bơi']}),('ascii_danang',{'city':'Da Nang'}),('ascii_hanoi',{'city':'Ha Noi'}),
 ('unknown_city',{'city':'Atlantis'}),('capacity',{'city':'Đà Nẵng','adults':6}),('required_missing',{'city':'Đà Nẵng','required_amenities':['Không tồn tại']}),
 ('family_known',{'city':'Đà Nẵng','adults':2,'children':2,'total_guests':4,'guest_structure_known':True}),('total_only',{'city':'Đà Nẵng','total_guests':4,'guest_structure_known':False}),
 ('valid_no_distance',{'city':'Đà Nẵng'}),
]
def call(payload):
    req=urllib.request.Request(URL,data=json.dumps(payload,ensure_ascii=False).encode(),headers={'Content-Type':'application/json'},method='POST')
    try:
        with urllib.request.urlopen(req,timeout=20) as r:return r.status,json.loads(r.read().decode())
    except urllib.error.HTTPError as e:return e.code,json.loads(e.read().decode())
def main():
    out=[]; violations=[]
    for name,extra in CASES:
        status,body=call({**BASE,**extra}); recs=body.get('recommendations',[])
        city=extra.get('city');
        if city and city.lower() in ('đà nẵng','da nang','hà nội','ha noi','đà lạt','phú quốc','tp. hồ chí minh'):
            canonical={'da nang':'Đà Nẵng','đà nẵng':'Đà Nẵng','ha noi':'Hà Nội','hà nội':'Hà Nội','đà lạt':'Đà Lạt','phú quốc':'Phú Quốc','tp. hồ chí minh':'TP. Hồ Chí Minh'}[city.lower()]
            bad=[x for x in recs if x.get('city')!=canonical]
            if bad: violations.append((name,[x.get('city') for x in bad]))
        out.append({'case':name,'http':status,'criteria':extra,'hotel_ids':sorted({x.get('hotel_id') for x in recs}), 'room_type_ids':[x.get('room_type_id') for x in recs], 'top_scores':[x.get('hybrid_score') for x in recs], 'cities':sorted({x.get('city') for x in recs}), 'status':body.get('status_code'), 'message':body.get('message')})
    danang=next(x for x in out if x['case']=='family_danang')
    assert 'Ninh Bình' not in danang['cities'], danang
    assert not violations, violations
    path=Path(__file__).resolve().parents[1]/'outputs'/'report_82_8_cases.json'; path.write_text(json.dumps(out,ensure_ascii=False,indent=2),encoding='utf-8')
    print(json.dumps({'cases':len(out),'violations':violations,'danang_cities':danang['cities'],'output':str(path)},ensure_ascii=False,indent=2))
if __name__=='__main__':main()
