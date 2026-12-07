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

with open(os.path.join(BASE_DIR, "probe_summary.json"), encoding="utf-8") as f:
    probe_list = json.load(f)
probe_map = {r["Ma_Khach_San"]: r for r in probe_list}

# Corrected/additional official URLs (fixing exact-domain bug + verified official sites)
EXTRA_URLS = {
    440: "https://all.accor.com/hotel/6984/index.en.shtml",
    441: "https://apricothotels.com/",
    442: "https://lasiestahotels.com/trendy/",
    469: "https://ttchospitality.vn/",
    471: "https://nestahotel.com.vn/",
    486: "https://zenvalleydalat.vn/",
    492: "https://www.wyndhamhotels.com/wyndham/danang-vietnam/wyndham-soleil-danang/overview",
    514: "https://sontraliving.com/",
    521: "https://www.wink-hotels.com/",
}

BLOCKED_EXACT_DOMAINS = {
    "booking.com", "agoda.com", "traveloka.com", "expedia.com", "hotels.com",
    "trip.com", "airbnb.com", "airbtc.online", "facebook.com", "instagram.com",
    "tripadvisor.com"
}

def is_blocked_host(host):
    h = host.lower().split(":")[0]
    if h.startswith("www."):
        h = h[4:]
    for b in BLOCKED_EXACT_DOMAINS:
        if h == b or h.endswith("." + b):
            return True
    return False

HEADERS = {
    "User-Agent": "BookingOne-Academic-OTA-Research/1.0 (+academic-thesis-room-catalog)",
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.9,vi;q=0.8",
}

CHALLENGE_MARKERS = [
    "cf-browser-verification", "challenge-platform", "just a moment...",
    "g-recaptcha", "hcaptcha", "turnstile", "access denied",
    "bot protection", "incapsula", "perimeterx"
]

ROOM_LINK_PATTERNS = re.compile(
    r"(room|suite|villa|accommodat|stay|phong|loai-phong|hang-phong|nghi-duong|apartment|studio|bungalow|residence|guest-?room|living|ngoc-lan|dalat|riverside|danang)",
    re.I
)

EXCLUDE_LINK_PATTERNS = re.compile(
    r"(dining|restaurant|cuisine|culinary|bar|lounge|spa|wellness|wedding|meeting|event|conference|mice|offer|promo|deal|package|gallery|photo|contact|about|career|news|blog|press|privacy|terms|cookie|login|signin|account|book-now|reservation|booking\.|mailto:|tel:|javascript:|\.pdf|\.jpg|\.jpeg|\.png|\.webp|/vi/tin-tuc|/en/news)",
    re.I
)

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

def is_challenge(status, html):
    low = (html or "")[:8000].lower()
    if status in (401, 403, 429, 503):
        return True
    if any(m in low for m in CHALLENGE_MARKERS) and len(html) < 40000:
        return True
    return False

def clean_text(html):
    soup = BeautifulSoup(html, "lxml")
    for tag in soup(["script", "style", "noscript", "svg", "iframe", "header", "footer"]):
        pass
    # Keep header/footer out only if huge, actually let's remove script/style/noscript/svg/iframe
    for tag in soup(["script", "style", "noscript", "svg", "iframe"]):
        tag.decompose()
    title = soup.title.get_text(" ", strip=True) if soup.title else ""
    text = "\n".join(line.strip() for line in soup.get_text("\n").splitlines() if line.strip())
    return title, text

def extract_links(base_url, html):
    soup = BeautifulSoup(html, "lxml")
    base_host = urlparse(base_url).netloc.lower().replace("www.", "")
    links = []
    seen = set()
    for a in soup.find_all("a", href=True):
        href = a["href"].strip()
        if not href or href.startswith("#"):
            continue
        full = urljoin(base_url, href).split("#")[0]
        p = urlparse(full)
        if p.scheme not in ("http", "https"):
            continue
        if is_blocked_host(p.netloc):
            continue
        host = p.netloc.lower().replace("www.", "")
        if base_host not in host and host not in base_host:
            continue
        text = " ".join(a.get_text(" ", strip=True).split())
        if EXCLUDE_LINK_PATTERNS.search(p.path):
            continue
        # avoid foreign languages if English/Vietnamese available
        if re.search(r"/(ja|ko|zh|zh-cn|zh-tw|ru|fr|de|es|th|ar|id|kr|cn|jp)/", p.path.lower()):
            continue
        if ROOM_LINK_PATTERNS.search(p.path + " " + text):
            if full not in seen:
                seen.add(full)
                links.append((full, text[:90]))
    return links

def score_room_link(url, text):
    p = urlparse(url).path.lower()
    t = text.lower()
    s = 0
    if re.search(r"/(rooms?|accommodation|rooms-suites|rooms-and-suites|phong-nghi|hang-phong|loai-phong|suites|villas|stay)/?$", p):
        s += 100
    if re.search(r"(room|suite|villa|accommodat|phong|bungalow|apartment|studio|deluxe|superior|executive|family|premier|classic)", p):
        s += 40
    if re.search(r"(room|suite|villa|accommodat|phòng|deluxe|superior|executive|family|premier|studio|apartment|bungalow)", t):
        s += 30
    if "/en/" in p or p.startswith("/room") or p.startswith("/accomm"):
        s += 10
    # Penalize very deep or query-heavy URLs
    if "?" in url:
        s -= 25
    return s

def fetch_hotel_rooms(h):
    ks_id = h["Ma_Khach_San"]
    pr = probe_map.get(ks_id, {})
    url = EXTRA_URLS.get(ks_id) or pr.get("official_url")

    # Skip hotels with no official URL or already confirmed blocked/unreachable (except EXTRA_URLS)
    if not url or (ks_id not in EXTRA_URLS and pr.get("probe_status") != "ok"):
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "status": pr.get("probe_status", "no_public_official_website"),
            "official_url": url,
            "pages_fetched": [],
        }

    # Fetch homepage (or start URL)
    status, final_url, html, err = polite_get(url)
    if status is None or status >= 400 or is_challenge(status, html):
        return {
            "Ma_Khach_San": ks_id,
            "Ten_Khach_San": h["Ten_Khach_San"],
            "region_group": h["region_group"],
            "status": "official_site_blocked" if (status and is_challenge(status, html)) else ("official_site_unreachable" if status is None else f"http_{status}"),
            "official_url": final_url,
            "http_status": status,
            "error": err,
            "pages_fetched": [],
        }

    title, text = clean_text(html)
    links = extract_links(final_url, html)
    # Also try common direct room paths if few links found
    parsed = urlparse(final_url)
    root = f"{parsed.scheme}://{parsed.netloc}"
    links_sorted = sorted(links, key=lambda x: score_room_link(x[0], x[1]), reverse=True)

    # First fetch top 2 listing pages to discover individual room detail pages
    fetched = {}
    fetched[final_url] = {"title": title, "text": text[:20000]}

    candidate_urls = [u for u, t in links_sorted[:12] if u.rstrip("/") != final_url.rstrip("/")]
    # Add common listing URLs if none look like overview
    if not candidate_urls:
        for suffix in ["/rooms/", "/accommodation/", "/rooms-suites/", "/phong-nghi/"]:
            candidate_urls.append(root + suffix)

    detail_candidates = []
    pages_meta = [{"url": final_url, "title": title, "text_len": len(text), "sqm_hits": len(re.findall(r"\b\d{2,3}\s*(?:m2|m²|sqm|sq\.?\s*m|square\s*meter)", text, re.I))}]

    max_pages = 10
    idx = 0
    visited = {final_url.rstrip("/")}

    queue = list(candidate_urls)
    while queue and len(pages_meta) < max_pages:
        u = queue.pop(0)
        key = u.rstrip("/")
        if key in visited:
            continue
        visited.add(key)
        time.sleep(0.2)
        st, fu, htm, er = polite_get(u, timeout=12)
        if st == 200 and not is_challenge(st, htm):
            t2, tx2 = clean_text(htm)
            if len(tx2) > 150:
                fetched[fu] = {"title": t2, "text": tx2[:25000]}
                sqm_hits = len(re.findall(r"\b\d{2,3}\s*(?:m2|m²|sqm|sq\.?\s*m|square\s*meter)", tx2, re.I))
                bed_hits = len(re.findall(r"\b(king|queen|twin|double|single|bunk|sofa\s*bed|giường)\b", tx2, re.I))
                pages_meta.append({"url": fu, "title": t2[:100], "text_len": len(tx2), "sqm_hits": sqm_hits, "bed_hits": bed_hits})
                # Discover child room detail links from the first 2 listing pages
                if len(pages_meta) <= 4:
                    sublinks = extract_links(fu, htm)
                    sublinks_sorted = sorted(sublinks, key=lambda x: score_room_link(x[0], x[1]), reverse=True)
                    for su, stxt in sublinks_sorted[:12]:
                        if su.rstrip("/") not in visited and su not in queue:
                            queue.append(su)

    # Save bundle text
    bundle_path = os.path.join(CACHE_DIR, f"{ks_id}_rooms_bundle.txt")
    with open(bundle_path, "w", encoding="utf-8") as f:
        f.write(f"=== HOTEL {ks_id}: {h['Ten_Khach_San']} ({h['region_group']} / {h['Loai_Hinh']}) ===\n")
        for u, info in fetched.items():
            f.write(f"\n--- PAGE: {u} | TITLE: {info['title']} ---\n")
            f.write(info["text"][:16000])
            f.write("\n")

    total_sqm = sum(p.get("sqm_hits", 0) for p in pages_meta)
    total_bed = sum(p.get("bed_hits", 0) for p in pages_meta)
    return {
        "Ma_Khach_San": ks_id,
        "Ten_Khach_San": h["Ten_Khach_San"],
        "region_group": h["region_group"],
        "status": "fetched",
        "official_url": final_url,
        "pages_count": len(pages_meta),
        "total_sqm_hits": total_sqm,
        "total_bed_hits": total_bed,
        "pages_fetched": pages_meta,
    }

results = []
with ThreadPoolExecutor(max_workers=8) as ex:
    futs = {ex.submit(fetch_hotel_rooms, h): h for h in hotels}
    for fut in as_completed(futs):
        results.append(fut.result())

results.sort(key=lambda x: x["Ma_Khach_San"])
with open(os.path.join(BASE_DIR, "fetch_summary.json"), "w", encoding="utf-8") as f:
    json.dump(results, f, ensure_ascii=False, indent=2)

from collections import Counter
print("Fetch status:", Counter(r["status"] for r in results))
rich = [r for r in results if r["status"] == "fetched" and (r["total_sqm_hits"] > 0 or r["total_bed_hits"] > 2)]
thin = [r for r in results if r["status"] == "fetched" and not (r["total_sqm_hits"] > 0 or r["total_bed_hits"] > 2)]
print(f"Rich room-signal hotels: {len(rich)} | Thin/JS-heavy fetched hotels: {len(thin)}")
for region in ("Hà Nội", "Đà Lạt", "Đà Nẵng"):
    rr = [r for r in rich if r["region_group"] == region]
    tt = [r for r in thin if r["region_group"] == region]
    print(f"  {region}: rich={len(rr)}, thin={len(tt)}")

print("\n=== THIN / NEED MANUAL CHECK ===")
for r in thin:
    print(f"{r['Ma_Khach_San']} | {r['region_group']} | {r['Ten_Khach_San']} | pages={r['pages_count']} | {r['official_url']}")

print("\n=== RICH HOTELS ===")
for r in rich:
    print(f"{r['Ma_Khach_San']} | {r['region_group']} | {r['Ten_Khach_San']} | pages={r['pages_count']} | sqm={r['total_sqm_hits']} | bed={r['total_bed_hits']} | {r['official_url']}")
