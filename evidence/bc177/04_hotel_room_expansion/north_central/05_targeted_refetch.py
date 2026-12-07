import json, os, re, time
from urllib.parse import urljoin, urlparse
import requests
from bs4 import BeautifulSoup
import urllib3

urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)

BASE_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
CACHE_DIR = os.path.join(BASE_DIR, "_html_cache")

HEADERS = {
    "User-Agent": "BookingOne-Academic-OTA-Research/1.0 (+academic-thesis-room-catalog)",
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9,vi;q=0.8",
}

TARGETS = {
    442: ("Khách Sạn La Siesta Trendy", [
        "https://lasiestahotels.com/trendy/",
        "https://lasiestahotels.com/trendy/rooms/",
        "https://lasiestahotels.com/trendy/rooms-suites/",
        "https://lasiestahotels.com/trendy/accommodation/",
    ]),
    443: ("Silk Path Hotel Hanoi", [
        "https://silkpathhotel.com/hanoi/",
        "https://silkpathhotel.com/hanoi/rooms-suites/",
        "https://silkpathhotel.com/en/hanoi/rooms-suites/",
        "https://silkpathhotel.com/rooms-suites/",
    ]),
    448: ("Pan Pacific Hanoi", [
        "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms.html",
        "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi.html",
    ]),
    450: ("Oakwood Residence Hanoi", [
        "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi/apartments",
        "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
    ]),
    456: ("Dolce by Wyndham Hanoi Golden Lake", [
        "https://dolcehanoigoldenlake.com/",
        "https://dolcehanoigoldenlake.com/rooms-suites/",
        "https://dolcehanoigoldenlake.com/accommodation/",
        "https://www.wyndhamhotels.com/dolce/hanoi-vietnam/dolce-by-wyndham-hanoi-golden-lake/rooms-rates",
        "https://www.wyndhamhotels.com/dolce/hanoi-vietnam/dolce-by-wyndham-hanoi-golden-lake/overview",
    ]),
    469: ("TTC Hotel - Ngọc Lan", [
        "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
        "https://ttchospitality.vn/khach-san/ttc-hotel-ngoc-lan",
        "https://ttchospitality.vn/en/ttc-hotel/ttc-hotel-ngoc-lan",
        "https://ngoclanhotel.vn/",
    ]),
    471: ("Golf Valley Hotel (Nesta Valley Dalat)", [
        "https://nestahotel.com.vn/nesta-valley-dalat/",
        "https://nestahotel.com.vn/en/nesta-valley-dalat/",
        "https://nestahotel.com.vn/khach-san/nesta-valley-dalat/",
        "https://nestahotel.com.vn/",
    ]),
    495: ("Belle Maison Parosand Hotel (Parosand Danang)", [
        "https://parosanddanang.com/",
        "https://parosanddanang.com/rooms/",
        "https://parosanddanang.com/en/rooms/",
        "https://parosanddanang.com/accommodation/",
    ]),
    508: ("Crowne Plaza Danang", [
        "https://www.ihg.com/crowneplaza/hotels/us/en/danang/dadch/hoteldetail/rooms",
    ]),
    514: ("Son Tra Resort & Spa", [
        "https://www.sontraliving.com/en/villas",
        "https://www.sontraliving.com/en/rooms",
        "https://www.sontraliving.com/villas",
        "https://www.sontraliving.com/en",
    ]),
    515: ("Crowne Plaza Danang City Centre by IHG", [
        "https://www.ihg.com/crowneplaza/hotels/us/en/da-nang/dadcc/hoteldetail/rooms",
    ]),
    521: ("Wink Danang Riverside", [
        "https://www.wink-hotels.com/hotels/wink-hotel-danang-riverside",
        "https://www.wink-hotels.com/wink-hotel-danang-riverside",
        "https://www.wink-hotels.com/hotels/wink-icon-danang-riverside",
        "https://www.wink-hotels.com/",
    ]),
}

def get_clean(url, timeout=22):
    try:
        r = requests.get(url, headers=HEADERS, timeout=timeout, allow_redirects=True)
    except requests.exceptions.SSLError:
        try:
            r = requests.get(url, headers=HEADERS, timeout=timeout, allow_redirects=True, verify=False)
        except Exception as e:
            return None, url, "", [], str(e)[:120]
    except Exception as e:
        return None, url, "", [], str(e)[:120]
    if r.status_code != 200:
        return r.status_code, r.url, "", [], f"http_{r.status_code}"
    soup = BeautifulSoup(r.text, "lxml")
    links = []
    base_host = urlparse(r.url).netloc.lower().replace("www.", "")
    for a in soup.find_all("a", href=True):
        full = urljoin(r.url, a["href"]).split("#")[0]
        p = urlparse(full)
        if p.scheme in ("http", "https") and base_host in p.netloc.lower():
            t = " ".join(a.get_text(" ", strip=True).split())
            links.append((full, t[:80]))
    for tag in soup(["script", "style", "noscript", "svg", "iframe"]):
        tag.decompose()
    title = soup.title.get_text(" ", strip=True) if soup.title else ""
    text = "\n".join(l.strip() for l in soup.get_text("\n").splitlines() if l.strip())
    return 200, r.url, f"TITLE: {title}\n{text}", links, None

for ks_id, (name, urls) in TARGETS.items():
    print(f"\n=== {ks_id}: {name} ===")
    pages = {}
    all_links = []
    for u in urls:
        st, fu, tx, lks, er = get_clean(u)
        print(f"  {u} -> {st} ({len(tx)} chars) {er or ''} [final={fu}]")
        if st == 200 and len(tx) > 200:
            pages[fu] = tx
            all_links.extend(lks)
        time.sleep(0.2)
    # Follow relevant property-specific room sublinks
    if ks_id == 495:
        extra = [u for u, t in all_links if re.search(r"(room|suite|phong|deluxe|family|residence)", u+t, re.I) and "parosand" in u]
    elif ks_id == 456:
        extra = [u for u, t in all_links if re.search(r"(room|suite|golden|premier|deluxe|penthouse|accommodation)", u+t, re.I) and "dolcehanoigoldenlake" in u]
    elif ks_id == 471:
        extra = [u for u, t in all_links if re.search(r"(valley|dalat|da-lat)", u+t, re.I) and "nestahotel" in u]
    elif ks_id == 469:
        extra = [u for u, t in all_links if re.search(r"(ngoc-lan|ngọc lan)", u+t, re.I) and "ttchospitality" in u]
    elif ks_id == 521:
        extra = [u for u, t in all_links if re.search(r"(riverside|danang|da-nang|room|suite)", u+t, re.I) and "wink-hotels" in u]
    elif ks_id == 448:
        extra = [u for u, t in all_links if "pp-hanoi/rooms" in u.lower()]
    elif ks_id == 442:
        extra = [u for u, t in all_links if "trendy" in u.lower() and re.search(r"(room|suite|deluxe|balcony|connect|family)", u+t, re.I)]
    elif ks_id == 443:
        extra = [u for u, t in all_links if "silkpathhotel.com" in u.lower() and re.search(r"(room|suite|deluxe|executive|premium|classic)", u+t, re.I) and not re.search(r"(boutique|hue|sapa)", u.lower())]
    else:
        extra = []
    seen = set(pages.keys())
    for eu in extra[:10]:
        if eu not in seen:
            seen.add(eu)
            st, fu, tx, _, er = get_clean(eu)
            if st == 200 and len(tx) > 200:
                print(f"    +sub {fu} ({len(tx)} chars)")
                pages[fu] = tx
            time.sleep(0.2)
    if pages:
        outp = os.path.join(CACHE_DIR, f"{ks_id}_targeted.txt")
        with open(outp, "w", encoding="utf-8") as f:
            f.write(f"=== TARGETED {ks_id}: {name} ===\n")
            for fu, tx in pages.items():
                f.write(f"\n--- PAGE: {fu} ---\n{tx[:18000]}\n")
        print(f"  Saved {len(pages)} pages -> {os.path.basename(outp)}")
