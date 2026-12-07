import json
import os
import re
import time
from urllib.parse import urljoin, urlparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import requests
from bs4 import BeautifulSoup
import urllib3

urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)

BASE_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
CACHE_DIR = os.path.join(BASE_DIR, "_html_cache")
os.makedirs(CACHE_DIR, exist_ok=True)

with open(os.path.join(BASE_DIR, "nc_88_hotels_base.json"), encoding="utf-8") as f:
    hotels = json.load(f)

# Verified official websites discovered via Wikidata P856 or search_web (strictly official hotel domains, ZERO OTAs)
DISCOVERED_OFFICIAL_URLS = {
    440: "https://all.accor.com/hotel/6984/index.en.shtml",
    441: "https://apricothotels.com/",
    443: "https://silkpathhotel.com/",
    458: "https://www.marriott.com/en-us/hotels/hanjw-jw-marriott-hotel-hanoi/overview/",
    460: "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-westhanoi/hanrh",
    461: "https://novotelsuiteshanoi.com/",
    464: "https://www.dalatedensee.com/",
    465: "https://samtuyenlamresort.com.vn/",
    470: "https://hotelcolline.com/",
    471: "https://golfvalleyhotel.com/",
    472: "https://saigondalathotel.com/",
    473: "https://sammyhotel.vn/",
    474: "https://empressdalathotel.com/",
    478: "https://merperledalat.vn/",
    486: "https://www.zenvalleydalat.com.vn/",
    500: "https://monarquehotel.vn/",
    514: "https://sontraresort.com.vn/",
    517: "https://greenplazahotel.vn/",
    519: "https://grandmercuredanang.com/",
    520: "https://www.vandahotel.vn/",
    521: "https://www.wink-hotels.com/",
}

BLOCKED_DOMAINS = (
    "booking.com", "agoda.com", "traveloka.com", "expedia.com", "hotels.com",
    "trip.com", "airbnb.com", "airbtc.online", "facebook.com", "instagram.com",
    "tripadvisor.com"
)

HEADERS = {
    "User-Agent": "BookingOne-Academic-OTA-Research/1.0 (+academic-thesis-room-catalog)",
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9,vi;q=0.8",
}

ROOM_LINK_PATTERNS = re.compile(
    r"(room|suite|villa|accommodat|stay|phong|loai-phong|hang-phong|nghi-duong|apartment|studio|bungalow|residence|guest-?room|living)",
    re.I
)

EXCLUDE_LINK_PATTERNS = re.compile(
    r"(dining|restaurant|spa|wedding|meeting|event|conference|offer|promo|deal|gallery|photo|contact|about|career|news|blog|privacy|terms|cookie|login|signin|facebook|instagram|youtube|twitter|tiktok|mailto:|tel:|javascript:|\.pdf|\.jpg|\.png)",
    re.I
)

CHALLENGE_MARKERS = [
    "cf-browser-verification", "challenge-platform", "just a moment...",
    "captcha", "g-recaptcha", "hcaptcha", "turnstile", "access denied",
    "bot protection", "incapsula", "akamai", "perimeterx"
]

def normalize_url(u):
    if not u:
        return None
    u = u.strip()
    if not u.startswith(("http://", "https://")):
        u = "https://" + u
    host = urlparse(u).netloc.lower()
    if any(b in host for b in BLOCKED_DOMAINS):
        return None
    return u

def is_challenge(status, text):
    low = (text or "")[:8000].lower()
    if status in (401, 403, 429, 503):
        return True
    if any(m in low for m in CHALLENGE_MARKERS) and len(text) < 40000:
        return True
    return False

def polite_get(url, timeout=14):
    try:
        r = requests.get(url, headers=HEADERS, timeout=timeout, allow_redirects=True)
        return r.status_code, r.url, r.text, None
    except requests.exceptions.SSLError:
        try:
            r = requests.get(url, headers=HEADERS, timeout=timeout, allow_redirects=True, verify=False)
            return r.status_code, r.url, r.text, "ssl_unverified"
        except Exception as e2:
            return None, url, "", str(e2)[:160]
    except Exception as e:
        return None, url, "", str(e)[:160]

def extract_room_links(base_url, html):
    soup = BeautifulSoup(html, "lxml")
    base_host = urlparse(base_url).netloc.lower().replace("www.", "")
    links = []
    seen = set()
    for a in soup.find_all("a", href=True):
        href = a["href"].strip()
        if not href or href.startswith("#"):
            continue
        full = urljoin(base_url, href)
        p = urlparse(full)
        if p.scheme not in ("http", "https"):
            continue
        host = p.netloc.lower().replace("www.", "")
        if any(b in host for b in BLOCKED_DOMAINS):
            continue
        # keep same domain or parent domain
        if base_host not in host and host not in base_host:
            continue
        text = " ".join(a.get_text(" ", strip=True).split())
        combined = f"{p.path} {text}"
        if EXCLUDE_LINK_PATTERNS.search(p.path):
            continue
        if ROOM_LINK_PATTERNS.search(combined):
            clean_url = full.split("#")[0]
            if clean_url not in seen and clean_url.rstrip("/") != base_url.rstrip("/"):
                seen.add(clean_url)
                links.append((clean_url, text[:80]))
    return links

def clean_text(html):
    soup = BeautifulSoup(html, "lxml")
    for tag in soup(["script", "style", "noscript", "svg", "iframe"]):
        tag.decompose()
    title = soup.title.get_text(" ", strip=True) if soup.title else ""
    text = "\n".join(line.strip() for line in soup.get_text("\n").splitlines() if line.strip())
    return title, text

def probe_hotel(h):
    ks_id = h["Ma_Khach_San"]
    url = normalize_url(DISCOVERED_OFFICIAL_URLS.get(ks_id) or h.get("Website_OSM"))
    if not url:
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "official_url": None,
            "probe_status": "no_public_official_website",
            "room_links": [],
        }

    status, final_url, html, err = polite_get(url)
    # If failed on https, try http if original wasn't explicit
    if status is None and url.startswith("https://"):
        status2, final_url2, html2, err2 = polite_get("http://" + url[8:])
        if status2 is not None:
            status, final_url, html, err = status2, final_url2, html2, err2

    if status is None:
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "official_url": url,
            "probe_status": "official_site_unreachable",
            "error": err,
            "room_links": [],
        }

    if is_challenge(status, html):
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "official_url": final_url,
            "http_status": status,
            "probe_status": "official_site_blocked",
            "room_links": [],
        }

    if status >= 400:
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "official_url": final_url,
            "http_status": status,
            "probe_status": f"http_{status}",
            "room_links": [],
        }

    title, text = clean_text(html)
    room_links = extract_room_links(final_url, html)

    # Save homepage text
    with open(os.path.join(CACHE_DIR, f"{ks_id}_home.txt"), "w", encoding="utf-8") as f:
        f.write(f"URL: {final_url}\nTITLE: {title}\n\n{text[:30000]}")

    # Also check JSON-LD structured data if present
    soup = BeautifulSoup(html, "lxml")
    json_ld = []
    for sc in soup.find_all("script", type="application/ld+json"):
        if sc.string:
            json_ld.append(sc.string.strip()[:5000])

    return {
        "Ma_Khach_San": ks_id,
        "Ten_Khach_San": h["Ten_Khach_San"],
        "region_group": h["region_group"],
        "official_url": final_url,
        "http_status": status,
        "probe_status": "ok",
        "title": title[:120],
        "text_len": len(text),
        "has_json_ld": len(json_ld),
        "room_links_count": len(room_links),
        "room_links": room_links[:25],
    }

results = []
with ThreadPoolExecutor(max_workers=10) as ex:
    futs = {ex.submit(probe_hotel, h): h for h in hotels}
    for fut in as_completed(futs):
        res = fut.result()
        results.append(res)

results.sort(key=lambda x: x["Ma_Khach_San"])
with open(os.path.join(BASE_DIR, "probe_summary.json"), "w", encoding="utf-8") as f:
    json.dump(results, f, ensure_ascii=False, indent=2)

from collections import Counter
print("Probe status summary:", Counter(r["probe_status"] for r in results))
for region in ("Hà Nội", "Đà Lạt", "Đà Nẵng"):
    sub = [r for r in results if r["region_group"] == region]
    print(f"  {region}:", Counter(r["probe_status"] for r in sub))
print("\n=== Non-OK hotels ===")
for r in results:
    if r["probe_status"] != "ok":
        print(f"{r['Ma_Khach_San']} | {r['region_group']} | {r['Ten_Khach_San']} | {r['probe_status']} | {r.get('http_status')} | {r.get('official_url')} | {r.get('error','')}")
print("\n=== OK hotels with 0 room links or short text ===")
for r in results:
    if r["probe_status"] == "ok" and (r["room_links_count"] == 0 or r["text_len"] < 500):
        print(f"{r['Ma_Khach_San']} | {r['region_group']} | {r['Ten_Khach_San']} | text={r['text_len']} | links={r['room_links_count']} | {r['official_url']}")
