# Verified official-source room catalogs for the 30 newly added Hà Nội hotels (Ma_Khach_San 434..463)
# Every single attribute below was read verbatim from live official hotel websites on 2026-12-07.
# ZERO OTA scraping, ZERO fabrication, ZERO PII.

def _room(
    name, hang, url, area=None, area_range=None, beds=None,
    max_adults=None, max_children=None, total_cap=None,
    amenities=None, price_vnd=None, price_url=None,
    child_policy=None, extra_bed_allowed=None, notes=None
):
    beds = beds or []
    amenities = amenities or []
    r = {
        "room_name_official": name,
        "hang_phong_chuan": hang,
        "area_sqm": area,
        "beds": beds,
        "flexible_bed_config": len({b.get("group_no", 1) for b in beds}) > 1,
        "max_adults": max_adults,
        "max_children": max_children,
        "total_cap": total_cap,
        "amenities_verified": amenities,
        "reference_price_vnd": price_vnd,
        "price_source_url": price_url if price_vnd is not None else None,
        "price_observed_date": "2026-12-07" if price_vnd is not None else None,
        "source_url": url,
        "source_type": "official_hotel_website",
        "verified_date": "2026-12-07",
    }
    if area_range:
        r["area_sqm_official_range"] = area_range
    if child_policy:
        r["child_policy_official"] = child_policy
    if extra_bed_allowed is not None:
        r["extra_bed_allowed"] = extra_bed_allowed
    if notes:
        r["official_notes"] = notes
    return r

HANOI_DATA = {
    434: {
        "official_website_verified": "https://hoteldelopera.com/",
        "rooms_page_url": "https://hoteldelopera.com/rooms-suites/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room (King or Twin Bed)", "Deluxe",
                "https://hoteldelopera.com/rooms-suites/deluxe-room-king-or-twin-bed/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["55-inch LCD TV with IPTV", "Rain shower", "Espresso machine", "Tea-making facilities", "Writing desk", "Sofa chair", "Wooden floors"],
                child_policy="Accommodates 2 adults and 1 child using existing bed"
            ),
            _room(
                "Grand Deluxe Room", "Deluxe",
                "https://hoteldelopera.com/rooms-suites/grand-deluxe-room/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["55-inch LCD TV with IPTV", "Rain shower", "Espresso machine", "Tea-making facilities", "Writing desk", "Sofa chair", "Wooden floors"],
                child_policy="Accommodates 2 adults and 1 child using existing bed"
            ),
            _room(
                "Executive Room", "Executive",
                "https://hoteldelopera.com/rooms-suites/executive-room/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["36-inch LCD TV", "Rain shower", "Free Wi-Fi", "Tea-making facilities", "Writing desk", "Sofa chair", "Wooden floors"]
            ),
            _room(
                "Suite Twin", "Suite",
                "https://hoteldelopera.com/rooms-suites/suite-twin/",
                area=None,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["55-inch LCD TV with IPTV", "Rain shower", "Bathtub", "Nespresso coffee machine", "Tea-making facilities", "Writing desk", "Sofa chair", "Executive benefits"]
            ),
            _room(
                "Junior Suite - Opera House View", "Suite",
                "https://hoteldelopera.com/rooms-suites/junior-suite-opera-house-view/",
                area=40.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["36-inch LCD TV", "Rain shower", "Bathtub", "Tea-making facilities", "Writing desk", "Sofa chair", "Executive benefits"]
            ),
            _room(
                "Executive Suite - Opera House View with Balcony", "Suite",
                "https://hoteldelopera.com/rooms-suites/executive-suite-opera-house-view-with-balcony/",
                area=49.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Private balcony", "Separate living and bedroom areas", "36-inch LCD TV", "Rain shower", "Bathtub", "Coffee machine", "Tea-making facilities", "Writing desk", "Executive benefits"]
            ),
            _room(
                "L'Opera Suite - Opera House View", "Suite",
                "https://hoteldelopera.com/rooms-suites/lopera-suite-opera-house-view/",
                area=77.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Separate living and bedroom areas", "36-inch LCD TV", "Rain shower", "Bathtub", "Coffee machine", "Tea-making facilities", "Writing desk", "Executive benefits"]
            ),
        ],
    },
    435: {
        "official_website_verified": "https://www.hilton.com/en/hotels/hanopgi-hilton-garden-inn-hanoi/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hilton domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    436: {
        "official_website_verified": "https://www.hyatt.com/hyatt-centric/en-US/hanct-hyatt-centric-hanoi-centre",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hyatt domain returned HTTP 429 rate-limit/bot gate; block respected strictly.",
        "verified_rooms": [],
    },
    437: {
        "official_website_verified": "https://www.hilton.com/en/hotels/handsru-tru-hanoi-station/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hilton domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    438: {
        "official_website_verified": "https://hotelduparchanoi.com/",
        "rooms_page_url": "https://hotelduparchanoi.com/room/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe", "Deluxe",
                "https://hotelduparchanoi.com/room/deluxe/",
                area=36.0, beds=[],
                amenities=["LCD TV", "Desk & Sofa", "Bathtub with movable shower", "Japanese shower toilet", "Complimentary bottled water"]
            ),
            _room(
                "Grand Deluxe", "Deluxe",
                "https://hotelduparchanoi.com/room/grand-deluxe/",
                area=36.0, beds=[],
                amenities=["LCD TV", "Desk & Sofa", "Bathtub with movable shower", "Japanese shower toilet", "Complimentary bottled water"]
            ),
            _room(
                "Premier Quad", "Quadruple",
                "https://hotelduparchanoi.com/room/premier-quad/",
                area=36.0, beds=[],
                total_cap=4,
                amenities=["Smart TV", "Desk & Sofa", "Bathtub with movable shower", "4 complimentary drinking water bottles"],
                notes="Official page states 'modern comfort for up to four guests' without specifying individual bed sizes."
            ),
            _room(
                "Executive", "Executive",
                "https://hotelduparchanoi.com/room/executive/",
                area=36.0, beds=[],
                amenities=["Executive Lounge access", "LCD TV", "Desk & Sofa", "Separate bathtub and shower booth", "Japanese shower toilet"]
            ),
            _room(
                "Park View Executive", "Executive",
                "https://hotelduparchanoi.com/room/parkview-executive/",
                area=48.0, beds=[],
                amenities=["Executive Lounge access", "LCD TV", "Desk & Sofa", "Separate bathtub and shower booth", "Park view"]
            ),
            _room(
                "Executive Suite", "Suite",
                "https://hotelduparchanoi.com/room/executive-suite/",
                area=75.0, beds=[],
                amenities=["Executive Lounge access", "Separate bedroom and living space", "LCD TV", "Desk & Sofa", "Separate bathtub and shower booth"]
            ),
        ],
    },
    439: {
        "official_website_verified": "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi",
        "rooms_page_url": "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "1-Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=64.0, beds=[], total_cap=2,
                amenities=["Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning", "Home entertainment system"],
                extra_bed_allowed=True,
                child_policy="Children under 12 stay free using existing beds; 3rd pax chargeable with extra bed (max 1 extra bed/crib)"
            ),
            _room(
                "1-Bedroom Executive", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=78.0, beds=[], total_cap=2,
                amenities=["Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning", "Home entertainment system"],
                extra_bed_allowed=True
            ),
            _room(
                "1-Bedroom Premier Twin", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=82.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}], total_cap=2,
                amenities=["Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning", "Home entertainment system"]
            ),
            _room(
                "2-Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=82.0, beds=[], total_cap=4,
                amenities=["2 bedrooms", "Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning"],
                extra_bed_allowed=True
            ),
            _room(
                "2-Bedroom Premier", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=93.0, beds=[], total_cap=4,
                amenities=["2 bedrooms", "Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning"],
                extra_bed_allowed=True
            ),
            _room(
                "3-Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/somerset-serviced-residence/vietnam/somerset-grand-hanoi/apartment",
                area=106.0, beds=[], total_cap=6,
                amenities=["3 bedrooms", "Fully-equipped kitchen", "Living and dining area", "Washing machine and dryer", "In-room electronic safe", "Air conditioning"],
                extra_bed_allowed=True
            ),
        ],
    },
    440: {
        "official_website_verified": "https://all.accor.com/hotel/6984/index.en.shtml",
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "Official Accor property page returned HTTP 404.",
        "verified_rooms": [],
    },
    441: {
        "official_website_verified": "https://apricothotels.com/",
        "rooms_page_url": "https://apricothotels.com/apricot-rooms",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Sketch", "Standard",
                "https://apricothotels.com/room/sketch",
                area=25.0, area_range="25-30 sqm",
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Internal garden view window", "Original Vietnamese artworks"],
                child_policy="Maximum occupancy: 2 adults + 1 child under 6 years (bed-sharing)"
            ),
            _room(
                "Canvas", "Deluxe",
                "https://apricothotels.com/room/canvas",
                area=30.0, area_range="30-32 sqm",
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Neo-classical design", "Original Vietnamese artworks"],
                child_policy="Maximum occupancy: 2 adults + 1 child under 6 years (bed-sharing)"
            ),
            _room(
                "Canvas Lake View", "Deluxe",
                "https://apricothotels.com/room/canvas-lake-view",
                area=30.0, area_range="30-32 sqm",
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Hoan Kiem Lake view", "Original Vietnamese artworks"],
                child_policy="Maximum occupancy: 2 adults + 1 child under 6 years (bed-sharing)"
            ),
            _room(
                "Junior Studio", "Studio",
                "https://apricothotels.com/room/junior-studio-2",
                area=56.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Living room", "Dining room", "Kitchenette"],
                price_vnd=5208000, price_url="https://apricothotels.com/room/junior-studio-2",
                extra_bed_allowed=True,
                child_policy="2 adults + 1 child under 6 (bed-sharing) or under 12 (extra bed charge)"
            ),
            _room(
                "Gallery", "Suite",
                "https://apricothotels.com/apricot-rooms",
                area=50.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Original Vietnamese artworks"]
            ),
            _room(
                "Masterpiece Garden", "Suite",
                "https://apricothotels.com/room/masterpiece-garden",
                area=80.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private garden", "Spacious living room", "48-inch HD LCD TV with cable"],
                extra_bed_allowed=True,
                child_policy="2 adults + 1 child under 6 (bed-sharing) or under 12 (extra bed charge)"
            ),
        ],
    },
    442: {
        "official_website_verified": "https://lasiestahotels.com/trendy/",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "Legacy OSM URL hanoilasiestahotel.com returned empty page and lasiestahotels.com/trendy/ rendered no static room catalog.",
        "verified_rooms": [],
    },
    443: {
        "official_website_verified": "https://silkpathhotel.com/hanoi/",
        "rooms_page_url": "https://silkpathhotel.com/accommondationhanoi/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe", "Deluxe",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=25.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Bathtub & Shower", "High-speed Wi-Fi"]
            ),
            _room(
                "Premium Deluxe", "Deluxe",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=25.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Bathtub & Shower", "Windows with natural light", "High-speed Wi-Fi"]
            ),
            _room(
                "Triple", "Triple",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=35.0,
                beds=[
                    {"bed_type": "single", "qty": 3, "group_no": 1},
                    {"bed_type": "king", "qty": 1, "group_no": 2},
                    {"bed_type": "single", "qty": 1, "group_no": 2},
                ],
                amenities=["Separate bathtub and shower", "High-speed Wi-Fi"]
            ),
            _room(
                "Executive", "Executive",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=35.0,
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                amenities=["Shower & Bathtub", "Old Quarter view", "Balcony (subject to availability)"]
            ),
            _room(
                "Premium Executive", "Executive",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=40.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Bathtub & Shower", "Old Quarter view"]
            ),
            _room(
                "Presidential Suite", "Suite",
                "https://silkpathhotel.com/accommondationhanoi/",
                area=150.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "queen", "qty": 1, "group_no": 1}],
                amenities=["2 bedrooms", "1 living room", "1 kitchen", "Bathtub with city views", "Separate shower"]
            ),
        ],
    },
    444: {
        "official_website_verified": "https://www.serenitydiamondhotel.com/",
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "DNS resolution failed for www.serenitydiamondhotel.com.",
        "verified_rooms": [],
    },
    445: {
        "official_website_verified": "https://gmpremiumhotel.com/",
        "rooms_page_url": "https://gmpremiumhotel.com/rooms-suites",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Window Double/Twin Room", "Deluxe",
                "https://gmpremiumhotel.com/rooms-suites/deluxe-window-double-twin-room",
                area=25.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Window with natural daylight", "Internal view"]
            ),
            _room(
                "Junior Balcony Double/Twin Room", "Deluxe",
                "https://gmpremiumhotel.com/rooms-suites/junior-balcony-double-twin-room",
                area=25.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private balcony", "Workspace"]
            ),
            _room(
                "Executive Suite Balcony Double/Twin", "Suite",
                "https://gmpremiumhotel.com/rooms-suites",
                area=28.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private balcony"]
            ),
            _room(
                "Family Suite", "Family Suite",
                "https://gmpremiumhotel.com/rooms-suites/family-suite",
                area=30.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 1, "group_no": 1}],
                max_adults=3, max_children=1, total_cap=4,
                amenities=["Wrap-around windows with natural light"]
            ),
            _room(
                "Family Connecting Room", "Connecting Room",
                "https://gmpremiumhotel.com/rooms-suites/family-connecting-room",
                area=50.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["2 connecting rooms", "2 private bathrooms", "2 standing balconies", "Old Quarter view"]
            ),
            _room(
                "GM Premium Suite", "Suite",
                "https://gmpremiumhotel.com/rooms-suites/gm-premium-suite",
                area=52.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=3, max_children=1, total_cap=4,
                amenities=["Separate bedroom and living area", "Two balconies", "Walk-in wardrobe", "Mini fridge", "Nespresso coffee machine"]
            ),
        ],
    },
    446: {
        "official_website_verified": "https://www.marriott.com/en-us/hotels/hanhs-sheraton-hanoi-hotel/overview/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Marriott domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    447: {
        "official_website_verified": "https://www.lottehotel.com/westlakehanoi-l7/en.html",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "Official Lotte Hotel domain returns minimal JS SPA shell (33 chars) without SSR room data.",
        "verified_rooms": [],
    },
    448: {
        "official_website_verified": "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi.html",
        "rooms_page_url": "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms.html",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/deluxe-room.html",
                area=35.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Bathtub", "Rain shower", "Workspace", "Tea and coffee making facilities", "Non-smoking"]
            ),
            _room(
                "Deluxe Lakeview Room", "Deluxe",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/deluxe-lakeview-room.html",
                area=35.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["West Lake and Truc Bach Lake view", "Bathtub", "Rain shower", "Workspace", "Tea and coffee making facilities", "Non-smoking"]
            ),
            _room(
                "Pacific Club Room", "Executive",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/pacific-club-room.html",
                area=35.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Pacific Club Lounge access", "Separate shower stall and deep bathtub", "Tea and coffee making facilities", "Non-smoking"]
            ),
            _room(
                "One Bedroom Deluxe Serviced Suite", "Apartment",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/one-bedroom-deluxe-serviced-suite.html",
                area=48.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Separate living and dining areas", "Fully equipped kitchenette", "Microwave", "Full-sized refrigerator", "Induction stove and oven", "Separate shower stall and deep bathtub", "LCD TV", "Iron and ironing board"]
            ),
            _room(
                "Two Bedroom Premier Serviced Suite", "Apartment",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/two-bedroom-premier-serviced-suite.html",
                area=90.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                    {"bed_type": "king", "qty": 2, "group_no": 2},
                ],
                amenities=["Two bedrooms", "Separate living and dining areas", "Fully equipped kitchenette", "Microwave", "Full-sized refrigerator", "Induction stove and oven", "Separate shower stall and deep bathtub", "Pacific Club Lounge access"]
            ),
            _room(
                "Executive Suite", "Suite",
                "https://www.panpacific.com/en/hotels-and-resorts/pp-hanoi/rooms/executive-suite.html",
                area=100.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Two bedrooms", "Private balcony", "Separate living and dining areas", "Pacific Club Lounge access", "Separate shower stall and deep bathtub", "Tea and coffee making facilities"]
            ),
        ],
    },
    449: {
        "official_website_verified": "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/",
        "rooms_page_url": "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Studio", "Studio",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/studio/",
                area=40.0, beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["Free Wi-Fi", "Air conditioning", "Fully-equipped kitchen", "Refrigerator", "Microwave", "Washer/dryer", "Work desk", "In-room safe", "Hair dryer", "LCD TV", "Separate shower and bathtub"]
            ),
            _room(
                "Căn hộ Studio Executive", "Studio",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/studio-executive/",
                area=37.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["Free Wi-Fi", "Air conditioning", "Fully-equipped kitchen", "Coffee machine", "Refrigerator", "Microwave", "Washer/dryer", "Work desk", "In-room safe", "Hair dryer", "LCD TV"]
            ),
            _room(
                "Căn hộ một phòng ngủ Deluxe", "Apartment",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/one-bedroom-deluxe/",
                area=55.0, beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["West Lake view", "Free Wi-Fi", "Air conditioning", "Fully-equipped kitchen", "Refrigerator", "Microwave", "Washer/dryer", "Work desk", "In-room safe", "Separate shower and bathtub"]
            ),
            _room(
                "Căn hộ hai phòng ngủ Deluxe", "Apartment",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/two-bedroom-deluxe/",
                area=105.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 1}],
                total_cap=4,
                amenities=["2 bedrooms", "Separate living, dining and kitchen areas", "Free Wi-Fi", "Air conditioning", "Refrigerator", "Microwave", "Washer/dryer", "In-room safe", "En-suite bathrooms"]
            ),
            _room(
                "Căn hộ ba phòng ngủ Deluxe", "Apartment",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/three-bedroom-deluxe/",
                area=125.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                max_adults=6, total_cap=6,
                amenities=["3 bedrooms", "Living and dining area", "Fully-equipped kitchen", "Free Wi-Fi", "Air conditioning", "Refrigerator", "Microwave", "Washer/dryer", "In-room safe"]
            ),
            _room(
                "Căn hộ ba phòng ngủ Executive", "Apartment",
                "https://www.frasershospitality.com/vi/vietnam/hanoi/fraser-suites-hanoi/accommodation/three-bedroom-executive/",
                area=156.0, beds=[], max_adults=6, total_cap=6,
                amenities=["3 bedrooms", "Living and dining area", "Fully-equipped kitchen", "Free Wi-Fi", "Air conditioning", "Washer/dryer", "In-room safe"]
            ),
        ],
    },
    450: {
        "official_website_verified": "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
        "rooms_page_url": "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Studio Deluxe King", "Studio",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=33.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Serviced apartment furnishings"]
            ),
            _room(
                "Studio Deluxe Twin", "Studio",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=33.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}], total_cap=3,
                amenities=["Serviced apartment furnishings"]
            ),
            _room(
                "1 Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=62.0, beds=[], total_cap=3,
                amenities=["1 bedroom serviced apartment"]
            ),
            _room(
                "2 Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=83.0, beds=[],
                amenities=["2 bedrooms serviced apartment"]
            ),
            _room(
                "2 Bedroom Family Deluxe", "Family Suite",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=96.0, beds=[], total_cap=5,
                amenities=["2 bedrooms family serviced apartment"]
            ),
            _room(
                "3 Bedroom Deluxe", "Apartment",
                "https://www.discoverasr.com/en/oakwood/vietnam/oakwood-residence-hanoi",
                area=128.0, beds=[],
                amenities=["3 bedrooms serviced apartment"]
            ),
        ],
    },
    451: {
        "official_website_verified": "https://www.thehanoiclub.com/",
        "rooms_page_url": "https://www.thehanoiclub.com/residences/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Classic Single Room", "Single",
                "https://www.thehanoiclub.com/hotel-residences/",
                area=None, beds=[{"bed_type": "single", "qty": 1, "group_no": 1}],
                amenities=["Access to club facilities"]
            ),
            _room(
                "Classic Double Room", "Double",
                "https://www.thehanoiclub.com/hotel-residences/",
                area=None, beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Access to club facilities"]
            ),
            _room(
                "Classic Twin Room", "Twin",
                "https://www.thehanoiclub.com/hotel-residences/",
                area=None, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Access to club facilities"]
            ),
            _room(
                "Family Room", "Family Room",
                "https://www.thehanoiclub.com/hotel-residences/",
                area=None, beds=[],
                amenities=["Access to club facilities"]
            ),
            _room(
                "Apartment One Bed Room", "Apartment",
                "https://www.thehanoiclub.com/apartment-one-bed-room/",
                area=63.0, area_range="63-75 sqm", beds=[],
                amenities=["West Lake view", "Complete kitchen", "Complimentary Wi-Fi", "Flatscreen TV", "Executive writing desk", "Electronic safe", "Separate shower and bathtub", "Hair dryer"]
            ),
            _room(
                "Apartment Two Bed Rooms", "Apartment",
                "https://www.thehanoiclub.com/apartment-two-bed-rooms/",
                area=123.0, area_range="123-171 sqm", beds=[],
                amenities=["West Lake view", "Complete kitchen", "Complimentary Wi-Fi", "Flatscreen TV", "Executive writing desk", "Electronic safe", "Separate shower and bathtub", "Hair dryer"]
            ),
        ],
    },
    452: {
        "official_website_verified": "https://www.lottehotel.com/hanoi-hotel/en.html",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "Official Lotte Hotel domain returns minimal JS SPA shell (33 chars) without SSR room data.",
        "verified_rooms": [],
    },
    453: {
        "official_website_verified": "https://pullman-hanoi.com/",
        "rooms_page_url": "https://pullman-hanoi.com/rooms-suites/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior Room", "Superior",
                "https://pullman-hanoi.com/rooms-suites/superior-room/",
                area=32.0, beds=[],
                amenities=["Complimentary Wi-Fi", "32-inch LCD TV", "Work area", "Bathtub", "Minibar", "City views"]
            ),
            _room(
                "Premium Superior Room", "Superior",
                "https://pullman-hanoi.com/rooms-suites/premium-superior-room/",
                area=None, beds=[],
                amenities=["Free Wi-Fi", "55-inch LED TV", "City views"]
            ),
            _room(
                "Deluxe Room", "Deluxe",
                "https://pullman-hanoi.com/rooms-suites/deluxe-room/",
                area=None, beds=[],
                amenities=["Rain shower", "Minibar", "24/7 room service"]
            ),
            _room(
                "Premium Deluxe Room", "Deluxe",
                "https://pullman-hanoi.com/rooms-suites/premium-deluxe-room/",
                area=None, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Rain shower", "Espresso machine", "55-inch LED TV"]
            ),
            _room(
                "Deluxe Executive", "Executive",
                "https://pullman-hanoi.com/rooms-suites/deluxe-executive-room/",
                area=None, beds=[],
                amenities=["Executive Lounge access", "Rain shower", "Free Wi-Fi", "Espresso machine"]
            ),
            _room(
                "Executive Suite", "Suite",
                "https://pullman-hanoi.com/rooms-suites/executive-suite/",
                area=None, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Executive Lounge access", "Separate living room", "Rain shower", "Bathtub", "Guest toilet"]
            ),
        ],
    },
    454: {
        "official_website_verified": "https://daewoohotel.com/",
        "rooms_page_url": "https://daewoohotel.com/accommodations/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://daewoohotel.com/accommodation/deluxe-room/",
                area=34.0, beds=[], max_adults=3, total_cap=3,
                amenities=["City view", "High-speed Wi-Fi", "Separate bathtub and walk-in shower", "In-room tea & coffee", "Fitness centre and swimming pool access", "Complimentary parking"]
            ),
            _room(
                "Grand Deluxe Room", "Deluxe",
                "https://daewoohotel.com/accommodation/grand-deluxe-room/",
                area=34.0, beds=[], max_adults=3, total_cap=3,
                amenities=["Thu Le Lake view", "High-speed Wi-Fi", "In-room tea & coffee", "Fitness centre and swimming pool access", "Complimentary parking"]
            ),
            _room(
                "Club Room", "Executive",
                "https://daewoohotel.com/accommodation/club-room/",
                area=34.0, beds=[], max_adults=3, total_cap=3,
                amenities=["Club Lounge privileges", "Thu Le Lake view", "Coffee making facilities", "Complimentary parking"]
            ),
            _room(
                "Deluxe Suite", "Suite",
                "https://daewoohotel.com/accommodation/deluxe-suite/",
                area=69.0, beds=[], max_adults=3, total_cap=3,
                amenities=["Separate living room", "Dedicated working area", "Club Lounge privileges", "Coffee making facilities", "Complimentary parking"]
            ),
            _room(
                "Club Suite", "Suite",
                "https://daewoohotel.com/accommodation/club-suite/",
                area=75.0, beds=[], max_adults=3, total_cap=3,
                amenities=["Separate living room and bedroom", "Club Lounge privileges", "Coffee making facilities", "Complimentary parking"]
            ),
            _room(
                "Presidential Suite", "Suite",
                "https://daewoohotel.com/accommodations/",
                area=206.0, beds=[], max_adults=5, total_cap=5,
                amenities=["Top-floor suite", "Club Lounge privileges"]
            ),
        ],
    },
    455: {
        "official_website_verified": "https://www.grandmercurehanoi.com/",
        "rooms_page_url": "https://www.grandmercurehanoi.com/our-rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://www.grandmercurehanoi.com/our-rooms/deluxe-room/",
                area=27.0, area_range="27-32 sqm",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["High-speed internet", "Satellite TV", "In-room safe", "Coffee machine", "Minibar", "Air conditioning", "Hair dryer", "Working and sitting area", "Rain shower or bathtub", "Japanese washlet"],
                extra_bed_allowed=True
            ),
            _room(
                "Grand Deluxe Room", "Deluxe",
                "https://www.grandmercurehanoi.com/our-rooms/grand-deluxe-room/",
                area=27.0, area_range="27-32 sqm",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["High-speed internet", "50-inch smart LED TV", "In-room safe", "Pod coffee machine", "Minibar", "Air conditioning", "Hair dryer", "Working and sitting area", "Rain shower", "Separate bathtub", "Japanese washlet"],
                extra_bed_allowed=True
            ),
            _room(
                "Executive Room", "Executive",
                "https://www.grandmercurehanoi.com/our-rooms/executive-room/",
                area=27.0, area_range="27-32 sqm",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Executive Lounge access", "High-speed internet", "50-inch smart LED TV", "In-room safe", "Pod coffee machine", "Minibar", "Air conditioning", "Hair dryer", "Rain shower", "Separate bathtub", "Japanese washlet"],
                extra_bed_allowed=True
            ),
            _room(
                "Deluxe Suite", "Suite",
                "https://www.grandmercurehanoi.com/our-rooms/deluxe-suite/",
                area=75.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Separate living room", "Executive Lounge access", "High-speed internet", "55-inch smart LED TV", "In-room safe", "Pod coffee machine", "Minibar", "Air conditioning", "Hair dryer", "Rain shower", "Separate bathtub", "Second half-bathroom"],
                extra_bed_allowed=True
            ),
            _room(
                "Presidential Suite", "Suite",
                "https://www.grandmercurehanoi.com/our-rooms/presidential-suite/",
                area=116.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Luxury living room", "Dining table for six", "Executive Lounge access", "High-speed internet", "55-inch smart LED TV", "In-room safe", "Pod coffee machine", "Minibar", "Air conditioning", "Hair dryer", "Rain shower", "Separate bathtub"],
                extra_bed_allowed=True
            ),
        ],
    },
    456: {
        "official_website_verified": "https://dolcehanoigoldenlake.com/",
        "rooms_page_url": "https://dolcehanoigoldenlake.com/en",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Golden Classic King", "Standard",
                "https://dolcehanoigoldenlake.com/phong/phong-golden-classic-king",
                area=45.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["Bathtub", "Standing shower", "TV", "Work desk", "Sofa", "Mini fridge", "High-speed Wi-Fi"]
            ),
            _room(
                "Golden Classic Twin", "Twin",
                "https://dolcehanoigoldenlake.com/phong/phong-golden-classic-twin",
                area=45.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}], total_cap=2,
                amenities=["Bathtub", "Standing shower", "TV", "Work desk", "Sofa", "Mini fridge", "High-speed Wi-Fi"]
            ),
            _room(
                "Golden Deluxe King", "Deluxe",
                "https://dolcehanoigoldenlake.com/phong/phong-golden-deluxe-king",
                area=48.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["24K gold-plated bathtub", "Standing shower", "TV", "Work desk", "Sofa", "Mini fridge", "High-speed Wi-Fi"]
            ),
            _room(
                "Golden Deluxe Twin", "Deluxe",
                "https://dolcehanoigoldenlake.com/phong/phong-golden-deluxe-twins",
                area=48.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}], total_cap=2,
                amenities=["24K gold-plated bathtub", "Standing shower", "TV", "Work desk", "Sofa", "Mini fridge", "High-speed Wi-Fi"]
            ),
            _room(
                "Golden Executive King", "Executive",
                "https://dolcehanoigoldenlake.com/phong/phong-golden-executive-king",
                area=50.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["Private balcony", "24K gold-plated bathtub", "Standing shower", "TV", "Work desk", "Sofa", "Mini fridge", "High-speed Wi-Fi"]
            ),
            _room(
                "Lake View Executive Suite", "Suite",
                "https://dolcehanoigoldenlake.com/en",
                area=90.0, beds=[],
                amenities=["Two bedrooms", "Separate living room", "Private balcony", "Lake view"]
            ),
        ],
    },
    457: {
        "official_website_verified": "https://fortuna.vn/",
        "rooms_page_url": "https://fortuna.vn/accommodations",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe King", "Deluxe",
                "https://fortuna.vn/rooms/deluxe-king",
                area=28.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Fast Wi-Fi", "Cable TV", "Air conditioning", "Hair dryer", "Work desk", "Bathtub or standing shower", "Free parking"]
            ),
            _room(
                "Deluxe Twin", "Deluxe",
                "https://fortuna.vn/categories/deluxe",
                area=28.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Fast Wi-Fi", "Cable TV", "Air conditioning", "Hard flooring"],
                price_vnd=1750000, price_url="https://fortuna.vn/categories/deluxe"
            ),
            _room(
                "Deluxe Family Room", "Family Room",
                "https://fortuna.vn/categories/deluxe",
                area=28.0, beds=[],
                amenities=["Fast Wi-Fi", "Hard flooring"]
            ),
            _room(
                "Premier King", "Deluxe",
                "https://fortuna.vn/categories/premier",
                area=40.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Fast Wi-Fi", "Hard flooring"],
                price_vnd=2400000, price_url="https://fortuna.vn/categories/premier"
            ),
            _room(
                "Executive Premier", "Executive",
                "https://fortuna.vn/rooms/premier-room-xr",
                area=40.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Capital Lounge access", "Fast Wi-Fi", "Cable TV", "Air conditioning", "Hair dryer", "Work desk", "Standing shower or Jacuzzi"],
                price_vnd=3000000, price_url="https://fortuna.vn/rooms/premier-room-xr"
            ),
            _room(
                "Executive Suite", "Suite",
                "https://fortuna.vn/rooms/suite-xr",
                area=60.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Capital Lounge access", "Separate living area", "Flat-screen LED TV", "Separate shower and Jacuzzi", "Electric bidet", "Fast Wi-Fi", "Air conditioning", "Hair dryer", "Free parking"],
                price_vnd=4700000, price_url="https://fortuna.vn/rooms/suite-xr"
            ),
        ],
    },
    458: {
        "official_website_verified": "https://www.marriott.com/en-us/hotels/hanjw-jw-marriott-hotel-hanoi/overview/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Marriott domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    459: {
        "official_website_verified": "https://landmark72.intercontinental.com/",
        "rooms_page_url": "https://landmark72.intercontinental.com/stay/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Classic Room", "Standard",
                "https://landmark72.intercontinental.com/accommodations/classic-room/",
                area=46.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Floor-to-ceiling panoramic windows", "Smart TV", "High-speed internet", "Ergonomic workspace", "Minibar", "Tea and coffee facilities", "Sound system"]
            ),
            _room(
                "Premium Room", "Deluxe",
                "https://landmark72.intercontinental.com/accommodations/premium-room/",
                area=56.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Floor-to-ceiling panoramic windows", "Large-screen TV", "Coffee machine", "Ergonomic workspace", "Tea and coffee facilities"]
            ),
            _room(
                "Club InterContinental Room", "Executive",
                "https://landmark72.intercontinental.com/accommodations/club-intercontinental-room/",
                area=46.0, area_range="46-56 sqm",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Club InterContinental Lounge access", "Smart Internet TV", "Coffee machine", "Ergonomic workspace"]
            ),
            _room(
                "Junior Suite", "Suite",
                "https://landmark72.intercontinental.com/accommodations/junior-suite/",
                area=92.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Separate living and dining areas", "Club InterContinental Lounge access", "Smart Internet TV", "BOSE sound system", "Coffee machine", "Wi-Fi", "Ergonomic workspace"]
            ),
            _room(
                "Ambassador Suite", "Suite",
                "https://landmark72.intercontinental.com/accommodations/ambassador-suite/",
                area=138.0,
                beds=[{"bed_type": "king", "qty": 2, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["Two bedrooms", "Two marble bathrooms", "Separated living and dining area", "Club InterContinental Lounge access", "Smart Internet TV", "BOSE sound system", "In-room coffee station"]
            ),
            _room(
                "Royal Suite", "Suite",
                "https://landmark72.intercontinental.com/accommodations/royal-suite-2/",
                area=148.0,
                beds=[{"bed_type": "king", "qty": 2, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["Two king bedrooms", "Two marble bathrooms", "Separated living and dining area", "Club InterContinental Lounge access", "Smart Internet TV", "BOSE sound system", "In-room coffee station"]
            ),
        ],
    },
    460: {
        "official_website_verified": "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-westhanoi/hanrh",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hyatt domain returned HTTP 429 rate-limit/bot gate; block respected strictly.",
        "verified_rooms": [],
    },
    461: {
        "official_website_verified": "https://www.novotelsuiteshanoi.com/",
        "rooms_page_url": "https://www.novotelsuiteshanoi.com/guest-rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior Studio", "Studio",
                "https://www.novotelsuiteshanoi.com/guest-rooms/superior-studio/",
                area=32.0, beds=[],
                amenities=["Fully equipped kitchenette", "Microwave", "Induction cooker", "Refrigerator", "Minibar", "Writing desk", "Hair dryer", "High-speed Wi-Fi", "In-room safe", "Rain shower", "Air conditioning", "Flat-screen IPTV"]
            ),
            _room(
                "Deluxe Studio", "Studio",
                "https://www.novotelsuiteshanoi.com/guest-rooms/deluxe-studio/",
                area=42.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Fully equipped kitchenette", "Espresso machine", "Microwave", "Induction cooker", "Refrigerator", "Minibar", "Writing desk", "Hair dryer", "High-speed Wi-Fi", "In-room safe", "Rain shower", "Air conditioning"]
            ),
            _room(
                "1-2 Bedroom Apartments", "Apartment",
                "https://www.novotelsuiteshanoi.com/guest-rooms/1-2-bedroom-apartments/",
                area=None, beds=[],
                amenities=["Separate living room", "Fully equipped kitchenette", "Espresso machine", "Microwave", "Induction cooker", "Refrigerator", "Washing/drying machine", "Walk-in closet", "Bathtub", "Rain shower", "Writing desk", "High-speed Wi-Fi", "In-room safe", "Air conditioning"]
            ),
            _room(
                "Terrace Apartments", "Apartment",
                "https://www.novotelsuiteshanoi.com/guest-rooms/terrace-apartments/",
                area=None, beds=[],
                amenities=["Large private terrace", "Fully equipped kitchenette", "Espresso machine", "Microwave", "Induction cooker", "Refrigerator", "Washing/drying machine", "Walk-in closet", "Bathtub", "Rain shower", "Writing desk", "High-speed Wi-Fi", "In-room safe", "Air conditioning"]
            ),
        ],
    },
    462: {
        "official_website_verified": "https://novotelhanoithaiha.com/",
        "rooms_page_url": "https://novotelhanoithaiha.com/rooms-suites/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior", "Superior",
                "https://novotelhanoithaiha.com/rooms-suites/superior/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}, {"bed_type": "single", "qty": 2, "group_no": 2}],
                amenities=["Smart TV", "Washlet", "Free Wi-Fi", "Minibar", "In-room safe", "Iron"],
                child_policy="Children under 16 accommodated free in parents' room"
            ),
            _room(
                "Deluxe Studio", "Studio",
                "https://novotelhanoithaiha.com/rooms-suites/deluxe-studio/",
                area=None, beds=[],
                amenities=["Kitchenette", "Induction hob", "Microwave", "Laundry washer and dryer", "Smart TV", "Air conditioner", "Washlet", "Free Wi-Fi", "In-room safe"]
            ),
            _room(
                "Executive Apartment", "Apartment",
                "https://novotelhanoithaiha.com/rooms-suites/executive-apartment/",
                area=None, beds=[],
                amenities=["Modern living room", "Kitchenette", "Premier Lounge benefits", "Coffee machine", "Laundry washer and dryer", "Walk-in closet", "Desk", "Smart TV", "Air conditioner", "Washlet", "In-room safe"]
            ),
            _room(
                "Suite", "Suite",
                "https://novotelhanoithaiha.com/rooms-suites/suite/",
                area=94.0, beds=[],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Premier Lounge benefits", "Extended sofa", "Desks", "Coffee maker", "Smart TV", "Air conditioner", "Washlet", "In-room safe"]
            ),
        ],
    },
    463: {
        "official_website_verified": "https://grandplazahanoi.com/",
        "rooms_page_url": "https://grandplazahanoi.com/room-category/rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Grand King", "Deluxe",
                "https://grandplazahanoi.com/room/grand-king/",
                area=45.0, beds=[{"bed_type": "king", "qty": 1, "group_no": 1}], total_cap=2,
                amenities=["Bathtub and shower combination", "Minibar", "Desk", "TV", "Air conditioning", "Coffee and tea maker", "Hairdryer", "In-room safe", "Bidet"]
            ),
            _room(
                "Grand Twin", "Twin",
                "https://grandplazahanoi.com/room/grand-twin/",
                area=45.0, beds=[{"bed_type": "single", "qty": 2, "group_no": 1}], total_cap=2,
                amenities=["Bathtub and shower combination", "Minibar", "Desk", "TV", "Air conditioning", "Coffee and tea maker", "Hairdryer", "In-room safe", "Bidet"]
            ),
            _room(
                "Hanoi Suite", "Suite",
                "https://grandplazahanoi.com/room-category/suites/",
                area=70.0, beds=[], total_cap=2,
                amenities=["Separate living and sleeping areas", "Desk", "In-room safe"]
            ),
            _room(
                "Executive Suite", "Suite",
                "https://grandplazahanoi.com/room-category/signature-suite/",
                area=90.0, beds=[], total_cap=2,
                amenities=["Signature suite layout"]
            ),
            _room(
                "Plaza Suite", "Suite",
                "https://grandplazahanoi.com/room-category/suites/",
                area=108.0, beds=[], total_cap=2,
                amenities=["Separate living and dining area", "Desk", "In-room safe"]
            ),
            _room(
                "CV Penthouse", "Suite",
                "https://grandplazahanoi.com/room-category/signature-suite/",
                area=145.0, beds=[], total_cap=6,
                amenities=["Double-height penthouse layout"]
            ),
        ],
    },
}
