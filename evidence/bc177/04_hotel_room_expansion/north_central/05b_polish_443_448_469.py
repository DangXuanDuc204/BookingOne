import os, re, time, requests
from bs4 import BeautifulSoup
from urllib.parse import urljoin

BASE_DIR = r"D:\Do_An_Tot_Nghiep\BookingOne\evidence\bc177\04_hotel_room_expansion\north_central"
CACHE_DIR = os.path.join(BASE_DIR, "_html_cache")
HEADERS = {"User-Agent": "BookingOne-Academic-OTA-Research/1.0 (+academic-thesis-room-catalog)"}

def fetch_text(url):
    try:
        r = requests.get(url, headers=HEADERS, timeout=18, allow_redirects=True)
        if r.status_code != 200 or "text/html" not in r.headers.get("Content-Type", ""):
            return r.status_code, r.url, "", []
        soup = BeautifulSoup(r.text, "lxml")
        links = [urljoin(r.url, a["href"]).split("#")[0] for a in soup.find_all("a", href=True)]
        for t in soup(["script", "style", "noscript", "svg", "iframe"]):
            t.decompose()
        title = soup.title.get_text(" ", strip=True) if soup.title else ""
        tx = "\n".join(l.strip() for l in soup.get_text("\n").splitlines() if l.strip())
        return 200, r.url, f"TITLE: {title}\n{tx}", links
    except Exception as e:
        return None, url, str(e), []

# 1. Silk Path Hotel Hanoi actual accommodation page
st, fu, tx, links = fetch_text("https://silkpathhotel.com/hanoi/")
accom_links = [u for u in set(links) if "silkpathhotel.com" in u and re.search(r"hanoi.*(accomm|room|suite)", u, re.I) and not re.search(r"(\.jpg|\.png|boutique|hue|sapa)", u, re.I)]
print("443 Hanoi accom links:", accom_links)
pages_443 = {}
for u in (accom_links + ["https://silkpathhotel.com/hanoi/accommodation/", "https://silkpathhotel.com/vi/hanoi/accommodation/"]):
    st2, fu2, tx2, l2 = fetch_text(u)
    if st2 == 200 and len(tx2) > 500:
        pages_443[fu2] = tx2
        print("  443 OK:", fu2, len(tx2))
        for su in set(l2):
            if "silkpathhotel.com" in su and re.search(r"(deluxe|premium|executive|suite|classic|family)", su, re.I) and "hanoi" in su.lower() and not re.search(r"(\.jpg|\.png|boutique|hue|sapa)", su, re.I):
                st3, fu3, tx3, _ = fetch_text(su)
                if st3 == 200 and len(tx3) > 300:
                    pages_443[fu3] = tx3
                    print("    443 sub OK:", fu3, len(tx3))
if pages_443:
    with open(os.path.join(CACHE_DIR, "443_targeted.txt"), "w", encoding="utf-8") as f:
        for u, t in pages_443.items():
            f.write(f"\n--- PAGE: {u} ---\n{t[:18000]}\n")

# 2. Pan Pacific Hanoi room detail pages
st, fu, tx, links = fetch_text("https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms.html")
pp_links = [u for u in set(links) if "/en/hotels-and-resorts/pp-hanoi/rooms/" in u.lower() and u.endswith(".html")]
print("448 PP Hanoi detail links:", len(pp_links), pp_links[:8])
pages_448 = {fu: tx}
for u in sorted(pp_links)[:8]:
    st2, fu2, tx2, _ = fetch_text(u)
    if st2 == 200 and len(tx2) > 400:
        pages_448[fu2] = tx2
        print("  448 sub OK:", fu2, len(tx2))
    time.sleep(0.15)
with open(os.path.join(CACHE_DIR, "448_targeted.txt"), "w", encoding="utf-8") as f:
    for u, t in pages_448.items():
        f.write(f"\n--- PAGE: {u} ---\n{t[:18000]}\n")

# 3. Clean 469_targeted.txt by stripping non-html png garbage
p469 = os.path.join(CACHE_DIR, "469_targeted.txt")
if os.path.exists(p469):
    raw = open(p469, encoding="utf-8", errors="ignore").read()
    parts = re.split(r"\n(--- PAGE: [^\n]+ ---)\n", raw)
    cleaned = [parts[0]]
    for i in range(1, len(parts), 2):
        if not re.search(r"\.(png|jpg|jpeg)\s*---$", parts[i], re.I):
            cleaned.append(parts[i])
            cleaned.append(parts[i+1] if i+1 < len(parts) else "")
    with open(p469, "w", encoding="utf-8") as f:
        f.write("\n".join(cleaned))
    print("469 cleaned!")
