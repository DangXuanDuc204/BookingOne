# Verified official-source room catalogs for the 30 newly added Đà Nẵng hotels (Ma_Khach_San 492..521)
# Every single attribute below was read verbatim from live official hotel websites on 2026-12-07.
# ZERO OTA scraping, ZERO fabrication, ZERO PII, ZERO cross-property contamination.

from data_hanoi import _room

DANANG_DATA = {
    492: {
        "official_website_verified": "https://www.wyndhamhotels.com/wyndham/danang-vietnam/wyndham-soleil-danang",
        "rooms_page_url": "https://www.wyndhamhotels.com/wyndham/danang-vietnam/wyndham-soleil-danang",
        "room_research_status": "verified_official_rooms",
        "status_note": "Official Wyndham property page explicitly names Deluxe Studios and Family Suites with room amenities; per-room m², bed types, and max occupancy are not published statically on the overview page.",
        "verified_rooms": [
            _room(
                "Deluxe Studio", "Studio",
                "https://www.wyndhamhotels.com/wyndham/danang-vietnam/wyndham-soleil-danang",
                area=None, beds=[],
                amenities=["Non-smoking", "Free high-speed Wi-Fi", "Flat-screen HDTV", "Large balcony with ocean or city views", "Bathtub and shower", "Bathrobes and slippers", "Hair dryer", "Sitting area with table and chairs", "Laptop-size safe", "Ironing amenities", "Air conditioning", "Bottled water", "Room service"]
            ),
            _room(
                "Family Suite", "Family Suite",
                "https://www.wyndhamhotels.com/wyndham/danang-vietnam/wyndham-soleil-danang",
                area=None, beds=[],
                amenities=["Non-smoking", "Free high-speed Wi-Fi", "Flat-screen HDTV", "Large balcony with ocean or city views", "Bathtub and shower", "Bathrobes and slippers", "Hair dryer", "Sitting area with table and chairs", "Laptop-size safe", "Ironing amenities", "Air conditioning", "Bottled water", "Room service"]
            ),
        ],
    },
    493: {
        "official_website_verified": "https://www.marriott.com/en-us/hotels/dadfp-four-points-by-sheraton-danang/overview/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Marriott domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    494: {
        "official_website_verified": "https://www.hilton.com/en/hotels/daddagi-hilton-garden-inn-da-nang/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hilton domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    495: {
        "official_website_verified": "https://parosanddanang.com/",
        "rooms_page_url": "https://parosanddanang.com/rooms-suites/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Belle Maison Parosand Hotel officially operates as Parosand Danang Hotel (parosanddanang.com) at the same 216 Võ Nguyên Giáp property.",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://parosanddanang.com/room/deluxe-room/",
                area=24.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Non-smoking", "Shower room", "In-room safe", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
            _room(
                "Senior Deluxe Room", "Deluxe",
                "https://parosanddanang.com/room/senior-deluxe-room/",
                area=22.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Sea view", "Non-smoking", "Shower room", "In-room safe", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
            _room(
                "Family Suite", "Family Suite",
                "https://parosanddanang.com/room/family-suite/",
                area=32.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                amenities=["Sea view", "Separate children's bunk bed area", "Non-smoking", "Shower room", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
            _room(
                "Executive Family Suite", "Family Suite",
                "https://parosanddanang.com/room/executive-family-suite/",
                area=32.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                amenities=["Beach view", "Separate children's bunk bed area", "Non-smoking", "Bathtub and separate shower room", "In-room safe", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
            _room(
                "Residence", "Apartment",
                "https://parosanddanang.com/room/residence/",
                area=35.0, area_range="35-56 m²",
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Sea or city view", "Separate living room, bedroom and kitchen", "Kitchen amenities on request", "Non-smoking", "Shower room", "In-room safe", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
            _room(
                "Executive Residence", "Apartment",
                "https://parosanddanang.com/room/executive-residence/",
                area=136.0,
                beds=[{"bed_type": "double", "qty": 3, "group_no": 1}],
                amenities=["Panoramic sea view", "3 separate bedrooms", "Separate living room and kitchen", "Bathtub and separate shower room", "Non-smoking", "In-room safe", "Minibar", "2 complimentary bottles of drinking water daily"]
            ),
        ],
    },
    496: {
        "official_website_verified": "https://balconahotel.com/",
        "rooms_page_url": "https://balconahotel.com/room/balcony-superior/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Official room pages publish rack rates in USD only; reference_price_vnd kept null rather than converting currencies.",
        "verified_rooms": [
            _room(
                "Balcony Superior", "Superior",
                "https://balconahotel.com/room/balcony-superior/",
                area=37.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                total_cap=2,
                amenities=["Private balcony", "City view", "Private bathroom", "Complimentary bottled water"]
            ),
            _room(
                "Balcony Deluxe", "Deluxe",
                "https://balconahotel.com/room/balcony-deluxe/",
                area=37.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                total_cap=2,
                amenities=["Private balcony", "City or partial sea view", "Private bathroom", "Complimentary bottled water"]
            ),
            _room(
                "Balcony Executive Premier", "Executive",
                "https://balconahotel.com/room/balcony-excutive-premier/",
                area=40.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Private balcony", "Sea view", "Private bathroom", "Complimentary bottled water"]
            ),
            _room(
                "Balcony Triple Sea Front", "Triple",
                "https://balconahotel.com/room/balcony-triple-sea-front/",
                area=40.0,
                beds=[],
                total_cap=3,
                amenities=["Private balcony", "Sea front view", "Air conditioning", "Flat-screen TV", "Bathtub", "Living room area", "Complimentary bottled water"],
                notes="Official page states 'triple' without specifying individual bed sizes so beds left empty."
            ),
            _room(
                "Studio Sea Side", "Studio",
                "https://balconahotel.com/room/studio-sea-side/",
                area=73.0,
                beds=[],
                total_cap=3,
                amenities=["Separate bedroom and living room", "Sea and city views", "Bathtub", "Shower", "Large TV", "Complimentary bottled water"],
                notes="Official page states 'triple' without specifying individual bed sizes so beds left empty."
            ),
            _room(
                "Studio Sea Front", "Studio",
                "https://balconahotel.com/room/studio-sea-front/",
                area=75.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                total_cap=3,
                amenities=["Sea front view", "Living room", "Kitchenette", "Refrigerator", "Bathtub", "High-speed internet", "Complimentary bottled water"]
            ),
        ],
    },
    497: {
        "official_website_verified": "https://haianbeachhotelspa.com/",
        "rooms_page_url": "https://haianbeachhotelspa.com/rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "City View Oasis", "Standard",
                "https://haianbeachhotelspa.com/rooms/",
                area=28.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["City view"]
            ),
            _room(
                "Superior Room", "Superior",
                "https://haianbeachhotelspa.com/accommodation/superior-room/",
                area=30.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Non-smoking", "Partial sea view"]
            ),
            _room(
                "Superior Triple Room", "Triple",
                "https://haianbeachhotelspa.com/accommodation/superior-triple-room/",
                area=32.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Non-smoking", "Partial sea view"]
            ),
            _room(
                "Beachfront 1 Bedroom Apartment", "Apartment",
                "https://haianbeachhotelspa.com/accommodation/beachfront-1-bedroom-apartment/",
                area=50.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Non-smoking", "Ocean view overlooking My Khe Beach"],
                notes="Official /rooms/ archive specifies 'King Bed' for this 1-bedroom apartment."
            ),
            _room(
                "Royal Penthouse 2 Bedrooms", "Suite",
                "https://haianbeachhotelspa.com/accommodation/royal-penthouse-2-bedrooms/",
                area=75.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["Non-smoking", "2 separate bedrooms", "Separate living area", "Ocean or city view"]
            ),
            _room(
                "Royal Penthouse 3 Bedrooms", "Suite",
                "https://haianbeachhotelspa.com/accommodation/royal-penthouse-3-bedrooms/",
                area=85.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["Non-smoking", "3 separate bedrooms", "Separate living area", "Ocean and city view overlooking My Khe Beach"]
            ),
        ],
    },
    498: {
        "official_website_verified": "https://alacartedanangbeach.com/",
        "rooms_page_url": "https://alacartedanangbeach.com/our-rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Light Studio", "Studio",
                "https://alacartedanangbeach.com/accommodation/light-studio/",
                area=45.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Open-plan layout", "Kitchenette with basic appliances", "Workspace", "Partial sea and city view"]
            ),
            _room(
                "Delight Ocean", "Apartment",
                "https://alacartedanangbeach.com/our-rooms/",
                area=69.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Direct ocean-view balcony", "Open-space bathtub", "My Khe Beach view"]
            ),
            _room(
                "Delight Plus Apartment", "Apartment",
                "https://alacartedanangbeach.com/accommodation/delight-plus/",
                area=69.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                total_cap=4,
                amenities=["2 bedrooms", "2 private bathrooms", "Kitchen", "Living room", "City-view balcony"],
                notes="Official page explicitly states ideal for a family of 4."
            ),
            _room(
                "Highlight Ocean View", "Apartment",
                "https://alacartedanangbeach.com/accommodation/highlight-ocean-view/",
                area=75.0,
                beds=[{"bed_type": "double", "qty": 2, "group_no": 1}],
                amenities=["2 ocean-view bedrooms", "2 private bathrooms", "Kitchen", "Living room", "Direct ocean-view balcony"]
            ),
            _room(
                "Highlight Plus Ocean View", "Apartment",
                "https://alacartedanangbeach.com/accommodation/highlight-plus-ocean-view/",
                area=115.0,
                beds=[{"bed_type": "double", "qty": 2, "group_no": 1}],
                amenities=["2 bedrooms", "Spacious living room", "Fully equipped self-contained kitchen", "Direct ocean-view balcony"]
            ),
            _room(
                "Ultralight Ocean View", "Apartment",
                "https://alacartedanangbeach.com/accommodation/ultralight/",
                area=180.0,
                beds=[
                    {"bed_type": "double", "qty": 2, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["3 spacious bedrooms", "Living room with panoramic floor-to-ceiling windows", "Direct ocean-view balcony"]
            ),
        ],
    },
    499: {
        "official_website_verified": "https://grandtouranehotel.com/",
        "rooms_page_url": "https://grandtouranehotel.com/phong-nghi/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "City Deluxe Queen", "Deluxe",
                "https://grandtouranehotel.com/phong-nghi/",
                area=32.0,
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Da Nang skyline city view"]
            ),
            _room(
                "City Deluxe Twin", "Twin",
                "https://grandtouranehotel.com/phong-nghi/",
                area=32.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                total_cap=2,
                amenities=["City view window"]
            ),
            _room(
                "City Senior Deluxe Twin", "Deluxe",
                "https://grandtouranehotel.com/phong-nghi/",
                area=40.0,
                beds=[{"bed_type": "queen", "qty": 2, "group_no": 1}],
                total_cap=2,
                amenities=["City view"]
            ),
            _room(
                "Premier Deluxe Ocean View", "Deluxe",
                "https://grandtouranehotel.com/phong-nghi/",
                area=52.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Private seating area", "Ocean view"]
            ),
            _room(
                "Grand Tourane Suite", "Suite",
                "https://grandtouranehotel.com/phong-nghi/",
                area=60.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Ocean view"]
            ),
            _room(
                "Presidential Suite", "Suite",
                "https://grandtouranehotel.com/phong-nghi/",
                area=145.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Exclusive suite amenities and services"]
            ),
        ],
    },
    500: {
        "official_website_verified": "https://monarquehotel.vn/",
        "rooms_page_url": "https://monarquehotel.vn/phong-nghi/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Double", "Deluxe",
                "https://monarquehotel.vn/room/deluxe-double/",
                area=28.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Large window (no view)", "Shower", "Bedside power outlets"]
            ),
            _room(
                "Deluxe Twin", "Twin",
                "https://monarquehotel.vn/room/deluxe-twin/",
                area=28.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Large window (no view)", "Shower", "Bedside power outlets"]
            ),
            _room(
                "Royal Family Sea View", "Family Room",
                "https://monarquehotel.vn/room/royal-family-sea-view/",
                area=38.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Direct My Khe Beach & Son Tra view", "Bathtub", "Coffee maker", "Iron", "Bedside power outlets"]
            ),
            _room(
                "King Sea View", "Deluxe",
                "https://monarquehotel.vn/phong-nghi/",
                area=46.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Panoramic My Khe Beach view"]
            ),
            _room(
                "Suite Double with Living Room", "Suite",
                "https://monarquehotel.vn/room/suite-double-with-living-room/",
                area=35.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Separate living room", "Bathtub", "Large window (no view)", "Bedside power outlets"]
            ),
            _room(
                "Suite Family with Two Bedrooms", "Family Suite",
                "https://monarquehotel.vn/room/suite-family-with-two-bedrooms/",
                area=70.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["2 separate bedrooms (Bedroom 1: 1 double bed; Bedroom 2: 2 single beds)", "Separate living room", "Bathtub", "Iron", "Bedside power outlets"]
            ),
        ],
    },
    501: {
        "official_website_verified": "https://olalani.net/",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM official domain olalani.net returned an empty document with zero room text.",
        "verified_rooms": [],
    },
    502: {
        "official_website_verified": "https://risemountresortdanang.com/",
        "rooms_page_url": "https://risemountresortdanang.com/accommodation/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Phòng Superior", "Superior",
                "https://risemountresortdanang.com/room/superior-room/",
                area=26.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Standing shower", "Relaxing sofa", "Hair dryer", "Complimentary toiletries"],
                child_policy="Maximum 2 adults + 1 child under 6 years old (available as Superior King or Superior Twin)"
            ),
            _room(
                "Phòng Deluxe", "Deluxe",
                "https://risemountresortdanang.com/room/deluxe-room/",
                area=27.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private balcony with pool or city view", "Standing shower", "Relaxing sofa"],
                child_policy="Maximum 2 adults + 1 child under 6 years old (available as Deluxe King or Deluxe Twin)"
            ),
            _room(
                "Phòng Elite Deluxe", "Deluxe",
                "https://risemountresortdanang.com/room/elite-deluxe-room/",
                area=35.0,
                beds=[
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                    {"bed_type": "double", "qty": 1, "group_no": 2},
                    {"bed_type": "single", "qty": 1, "group_no": 2},
                ],
                max_adults=3, max_children=1, total_cap=4,
                amenities=["Private balcony with pool or city view", "Standing shower", "Relaxing sofa", "Seating area with daybed"],
                child_policy="Elite Twin: 2A+1C (<6); Elite Deluxe Triple: 3A+1C (<6)"
            ),
            _room(
                "Phòng Junior Triple Suite", "Suite",
                "https://risemountresortdanang.com/room/junior-triple-suite-room/",
                area=40.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                max_adults=3, max_children=2, total_cap=5,
                amenities=["Balcony / terrace", "Bathtub", "Open living area", "Relaxing sofa"],
                child_policy="Maximum 3 adults + 2 children under 6 years old"
            ),
            _room(
                "Phòng Santorin Suite", "Suite",
                "https://risemountresortdanang.com/room/santorin-suite-room/",
                area=65.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["Private balcony / terrace", "Modern bathtub", "Soundproofing", "Dressing room", "Dining area", "Relaxing sofa"],
                child_policy="Maximum 4 adults + 2 children under 6 years old"
            ),
            _room(
                "Căn hộ 2 Phòng Ngủ thông tầng", "Apartment",
                "https://risemountresortdanang.com/room/duplex-residence-room/",
                area=120.0,
                beds=[],
                amenities=["2 bedrooms", "1 living room", "2 balconies", "Kitchen area", "Hot tub / modern bathtub", "Pool view", "Relaxing sofa"]
            ),
        ],
    },
    503: {
        "official_website_verified": "https://nghehomestaydanang.com/",
        "rooms_page_url": "https://nghehomestaydanang.com/nghe_home_homestay.html",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Phòng Studio", "Studio",
                "https://nghehomestaydanang.com/nghe_home_homestay_01.html",
                area=None,
                beds=[],
                amenities=["High-speed Wi-Fi", "Kitchen with basic cookware and tableware", "Refrigerator", "Microwave", "Electric kettle", "Dining table", "TV", "Washing machine", "Hot/cold water heater", "Air conditioning", "Storage wardrobe", "Free parking", "Elevator"],
                price_vnd=650000, price_url="https://nghehomestaydanang.com/nghe_home_homestay_01.html",
                notes="Published reference rate 650,000 VND/day (weekend surcharge +50,000 VND; holiday +10%). Card notes '1 Bed' without specifying bed size."
            ),
            _room(
                "Căn hộ 1 phòng ngủ", "Apartment",
                "https://nghehomestaydanang.com/nghe_home_homestay_02.html",
                area=None,
                beds=[],
                amenities=["Separate bedroom and living room", "High-speed Wi-Fi", "Kitchen with basic cookware and tableware", "Refrigerator", "Microwave", "Electric kettle", "Dining table", "TV", "Washing machine", "Hot/cold water heater", "Air conditioning", "Storage wardrobe", "Free parking", "Elevator"],
                price_vnd=850000, price_url="https://nghehomestaydanang.com/nghe_home_homestay_02.html",
                notes="Published reference rate 850,000 VND/day (weekend surcharge +50,000 VND; holiday +10%). Card notes '1 Bed' without specifying bed size."
            ),
        ],
    },
    504: {
        "official_website_verified": "http://www.tamhousevillahotel.com/",
        "rooms_page_url": "http://www.tamhousevillahotel.com/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Pool View", "Apartment",
                "http://www.tamhousevillahotel.com/en/room-view-12/pool-view/",
                area=40.0, area_range="40-60 m²",
                beds=[],
                amenities=["Direct swimming pool view", "In-room kitchen", "LCD TV", "Wardrobe", "Slippers", "Minibar", "Air conditioning", "Table and chairs", "Telephone", "Shower", "Free Wi-Fi", "Electric kettle", "Hairdryer"]
            ),
            _room(
                "Deluxe Room", "Deluxe",
                "http://www.tamhousevillahotel.com/en/room-view-13/deluxe-room/",
                area=40.0, area_range="40-60 m²",
                beds=[],
                amenities=["Self-contained apartment with private balcony", "Pool and vertical garden view", "In-room kitchen", "LCD TV", "Wardrobe", "Slippers", "Minibar", "Air conditioning", "Table and chairs", "Telephone", "Shower", "Free Wi-Fi", "Electric kettle", "Hairdryer"]
            ),
            _room(
                "Family Room", "Family Room",
                "http://www.tamhousevillahotel.com/en/room-view-14/family-room/",
                area=40.0, area_range="40-60 m²",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                ],
                total_cap=4,
                amenities=["Open-plan layout overlooking pool", "In-room kitchen", "LCD TV", "Wardrobe", "Slippers", "Minibar", "Air conditioning", "Table and chairs", "Telephone", "Shower", "Free Wi-Fi", "Electric kettle", "Hairdryer"],
                notes="Official page states '2 giường King và Queen' for families or groups of 3-4 guests."
            ),
        ],
    },
    505: {
        "official_website_verified": "https://www.hyatt.com/en-US/hotel/vietnam/hyatt-regency-danang-resort-and-spa/danhr",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Hyatt domain returned HTTP 429 rate-limit/bot gate; block respected strictly.",
        "verified_rooms": [],
    },
    506: {
        "official_website_verified": "https://www.marriott.com/en-us/hotels/dadsi-sheraton-grand-danang-resort/overview/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Marriott domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    507: {
        "official_website_verified": "https://www.marriott.com/en-us/hotels/dadmr-danang-marriott-resort-and-spa/overview/",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "Official Marriott domain returned HTTP 403 to polite automated request; block respected strictly.",
        "verified_rooms": [],
    },
    508: {
        "official_website_verified": "https://www.ihg.com/crowneplaza/hotels/us/en/danang/dadch/hoteldetail",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "IHG property page loads room inventory dynamically via client-side JavaScript without static HTML room catalog.",
        "verified_rooms": [],
    },
    509: {
        "official_website_verified": "https://namanretreat.com/",
        "rooms_page_url": "https://namanretreat.com/en/accommodation",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Babylon Serenity King", "Deluxe",
                "https://namanretreat.com/en/accommodation/babylon-room",
                area=45.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Balcony with pool view", "Cable TV", "Free Wi-Fi", "Air conditioning", "Ceiling fan", "Minibar", "Electric kettle", "Safe box"]
            ),
            _room(
                "Babylon Serenity Twin", "Twin",
                "https://namanretreat.com/en/accommodation/babylon-room",
                area=45.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Balcony with pool view", "Cable TV", "Free Wi-Fi", "Air conditioning", "Ceiling fan", "Minibar", "Electric kettle", "Safe box"]
            ),
            _room(
                "One Bedroom Rustic Pool Villa", "Villa",
                "https://namanretreat.com/en/accommodation/pool-villa",
                area=100.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Private swimming pool and courtyard", "Bathtub", "Cable TV", "Free Wi-Fi", "Air conditioning", "Ceiling fan", "Minibar", "Welcome drink", "Safe box"]
            ),
            _room(
                "Two Bedroom Hamlet Pool Villa", "Villa",
                "https://namanretreat.com/en/accommodation/pool-villa",
                area=150.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["Private swimming pool", "2 bathrooms", "Cable TV", "Free Wi-Fi", "Air conditioning", "Ceiling fan", "Minibar", "Welcome drink", "Safe box"]
            ),
            _room(
                "Two Bedroom Bliss Sunlit Suites", "Suite",
                "https://namanretreat.com/en/accommodation/sunlit",
                area=66.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["Ocean view", "Balcony", "Living room and dining area", "Shower and bathtub", "Cable TV", "Free Wi-Fi", "Air conditioning", "Minibar", "Safe box"]
            ),
            _room(
                "Three Bedroom Lush Garden Pool Villa", "Villa",
                "https://namanretreat.com/en/accommodation/garden-pool-villa",
                area=670.0,
                beds=[
                    {"bed_type": "king", "qty": 2, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["3 bedrooms", "3 bathrooms", "Private swimming pool and lush garden", "Separate living room", "Separate dining area", "Refrigerator", "Minibar", "Cable TV", "Free Wi-Fi", "Air conditioning", "Safe box"]
            ),
        ],
    },
    510: {
        "official_website_verified": "https://tiawellnessresort.com/",
        "rooms_page_url": "https://tiawellnessresort.com/pool-villas/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "One Bedroom Private Pool Villa (Garden View)", "Villa",
                "https://tiawellnessresort.com/pool-villas/one-bedroom-private-pool-villa/",
                area=96.0, area_range="96-106 m² (indoor 50-60 m², outdoor 33 m², pool 13 m²)",
                beds=[],
                amenities=["Private pool and garden courtyard", "Balcony / terrace", "Double vanity with sunken extra-large bathtub", "Rain shower", "Swivel flat-screen HD TV", "Air conditioning", "Free high-speed Wi-Fi", "Daily wellness minibar", "Tea & coffee facilities", "In-room safe", "Turndown service", "Cribs available", "Non-smoking"]
            ),
            _room(
                "Two Bedroom Private Pool Villa (Garden View)", "Villa",
                "https://tiawellnessresort.com/pool-villas/two-bedroom-private-pool-villa/",
                area=212.0, area_range="212 m² total (indoor 110 m², outdoor 89 m², pool 13 m²)",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["2 bedrooms (1 king, 1 twin)", "Open-plan living room and bar", "Private pool and garden courtyard", "Balcony / terrace", "Extra-large sunken bathtub", "Double vanity with rain shower", "Swivel flat-screen HD TV", "Air conditioning", "Free high-speed Wi-Fi", "Daily wellness minibar", "Tea & coffee facilities", "In-room safe", "Turndown service", "Non-smoking"]
            ),
            _room(
                "Two Bedroom Private Pool Villa (Ocean Front)", "Villa",
                "https://tiawellnessresort.com/pool-villas/two-bedroom-private-pool-villa-ocean-front/",
                area=None,
                beds=[],
                amenities=["2 master bedrooms", "Ocean front view", "Private garden with large swimming pool", "Open-plan living room and bar", "Sunken bathtubs and rain showers", "Flat-screen HD TV", "Air conditioning", "Free high-speed Wi-Fi", "Daily wellness minibar", "Tea & coffee facilities", "In-room safe", "Turndown service", "Non-smoking"],
                notes="Area set to null because official detail page erroneously repeats the 1-bedroom 96-106 sqm CMS snippet."
            ),
            _room(
                "Three Bedroom Private Pool Villa (Ocean Front)", "Villa",
                "https://tiawellnessresort.com/pool-villas/three-bedroom-private-pool-villa-ocean-front/",
                area=None,
                beds=[],
                amenities=["3 bedrooms with ensuite bathrooms (2 ocean-facing)", "Private garden with large swimming pool", "Sunken extra-large bathtub", "Rain shower", "Flat-screen HD TV", "Air conditioning", "Free high-speed Wi-Fi", "Daily wellness minibar", "Tea & coffee facilities", "In-room safe", "Turndown service", "Non-smoking"],
                notes="Area set to null because official detail page erroneously repeats the 1-bedroom 96-106 sqm CMS snippet."
            ),
        ],
    },
    511: {
        "official_website_verified": "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort",
        "rooms_page_url": "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms",
                area=38.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["In-room coffee and tea service", "High-speed Wi-Fi"]
            ),
            _room(
                "Deluxe Room with Ocean Views", "Deluxe",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms",
                area=38.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Ocean views", "In-room coffee and tea service", "High-speed Wi-Fi"]
            ),
            _room(
                "Family Room", "Family Room",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms",
                area=40.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Bathtub and rain shower", "Minibar", "TV", "In-room coffee and tea service", "High-speed Wi-Fi"]
            ),
            _room(
                "Premium with Partial Sea View", "Deluxe",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms/premium-with-partial-sea-view",
                area=42.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Balcony", "Large bathtub and outdoor shower", "Sofa", "Air conditioning", "Wi-Fi", "Large TV", "Hair dryer", "Iron and ironing board", "Blackout curtains", "Non-smoking"]
            ),
            _room(
                "The Level Family Two Bedroom", "Connecting Room",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms/the-level-family-two-bedroom",
                area=90.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["2 connecting rooms", "Separate living area", "Balcony and private garden", "Large bathtub and outdoor rain shower", "Wi-Fi", "Large TV", "Hair dryer", "Iron and ironing board", "The Level private lounge & pool access", "Non-smoking"],
                extra_bed_allowed=True
            ),
            _room(
                "Prestige Suite", "Suite",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-danang-beach-resort/rooms/prestige-suite",
                area=100.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Private pool", "Living room", "Work desk", "Bathtub facing sea views", "Large TV", "Kettle or coffee machine", "Hair dryer", "Iron and ironing board", "The Level private lounge access", "Turndown service", "Non-smoking"],
                extra_bed_allowed=True
            ),
        ],
    },
    512: {
        "official_website_verified": "https://www.dananggoldenbay.com/",
        "rooms_page_url": "https://www.dananggoldenbay.com/en/rooms",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior", "Superior",
                "https://www.dananggoldenbay.com/en/rooms/superior",
                area=37.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["24K gold-plated bathroom fittings", "Non-smoking", "Building view"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True
            ),
            _room(
                "Deluxe", "Deluxe",
                "https://www.dananggoldenbay.com/en/rooms/deluxe",
                area=37.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Private balcony", "41-inch LCD TV", "High-speed internet", "Minibar", "Work desk", "24K gold-plated bathroom fixtures", "Walk-in shower", "Non-smoking"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True
            ),
            _room(
                "Deluxe Golden Bay", "Deluxe",
                "https://www.dananggoldenbay.com/en/rooms/deluxe-golden-bay",
                area=37.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Private balcony with Da Nang Bay and Thuan Phuoc Bridge view", "24K gold-plated bathroom fixtures", "Private bathtub or walk-in shower", "Non-smoking"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True
            ),
            _room(
                "Executive", "Executive",
                "https://www.dananggoldenbay.com/en/rooms/executive",
                area=37.0,
                beds=[],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Exclusive Executive Lounge access", "Non-smoking"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True,
                notes="Official page displays 'Being updated' for bed configuration so beds left empty."
            ),
            _room(
                "Corner Suite", "Family Suite",
                "https://www.dananggoldenbay.com/en/rooms/corner-suite",
                area=72.0,
                beds=[],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["2 separate bedrooms", "Large living room and lounge area", "Dining table", "Private balcony with bay or city view", "Gold-plated bathroom fixtures", "Walk-in shower and private bathtub", "Flat-screen TV", "Minibar", "High-speed Wi-Fi", "Large wardrobe", "Non-smoking"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True,
                notes="Official page displays 'Being updated' for bed configuration so beds left empty."
            ),
            _room(
                "President Suite", "Suite",
                "https://www.dananggoldenbay.com/en/rooms/president-suite",
                area=136.0,
                beds=[],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["2 separate bedrooms", "Spacious living room", "6-seat dining room with gold-plated tableware", "Private balcony with panoramic Da Nang Bay view", "Gold-plated bathtub and 24K gold-plated fixtures", "Non-smoking"],
                child_policy="2nd child 6-11 yrs surcharge VND 250,000/day sharing parents' bed",
                extra_bed_allowed=True,
                notes="Official page displays 'Being updated' for bed configuration so beds left empty."
            ),
        ],
    },
    513: {
        "official_website_verified": "https://sontraseahotel.com/",
        "rooms_page_url": "https://sontraseahotel.com/phong-can-ho/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Phòng View Núi", "Standard",
                "https://sontraseahotel.com/loai-phong/phong-view-nui-khu-a/",
                area=20.0,
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Son Tra mountain view", "Window or balcony", "Air conditioning", "Flat-screen TV", "Minibar", "Private bathroom"],
                extra_bed_allowed=True,
                notes="Official spec states 1 bed (1.6m x 2m); extra bed surcharge VND 250,000/bed/person."
            ),
            _room(
                "Phòng View Biển", "Deluxe",
                "https://sontraseahotel.com/loai-phong/phong-view-bien/",
                area=30.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private balcony with panoramic sea view", "Air conditioning", "Flat-screen TV", "Minibar", "Private bathroom"],
                extra_bed_allowed=True,
                notes="Official spec states 1 bed (1.8m x 2m)."
            ),
            _room(
                "Căn Hộ Studio", "Studio",
                "https://sontraseahotel.com/loai-phong/can-ho-studio/",
                area=38.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Mini kitchen", "Rice cooker", "Small seating area", "Sea or city view window"],
                extra_bed_allowed=True,
                notes="Official spec states 1 double bed (1.8m x 2m)."
            ),
            _room(
                "Phòng Gia Đình", "Family Room",
                "https://sontraseahotel.com/loai-phong/phong-gia-dinh/",
                area=38.0,
                beds=[{"bed_type": "queen", "qty": 2, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["Private seating area", "Flat-screen TV", "Air conditioning", "Minibar"],
                extra_bed_allowed=True,
                notes="Official spec states 2 double beds (1.6m x 2m each)."
            ),
            _room(
                "Phòng View Biển 02 Phòng Ngủ", "Family Suite",
                "https://sontraseahotel.com/loai-phong/phong-view-bien-02-phong-ngu/",
                area=45.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                ],
                max_adults=3, max_children=1, total_cap=4,
                amenities=["2 separate bedrooms", "Shared living room", "Spacious balcony with direct sea view", "Air conditioning", "Flat-screen TV", "Minibar", "Modern bathroom"],
                extra_bed_allowed=True,
                notes="Official spec states 1 bed (1.4m x 2m) and 1 bed (1.6m x 2m)."
            ),
            _room(
                "Căn Hộ View Biển 02 Phòng Ngủ", "Apartment",
                "https://sontraseahotel.com/loai-phong/can-ho-view-bien-02-phong-ngu/",
                area=70.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                ],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["2 separate bedrooms", "Spacious living room with sofa and dining table", "Sea view", "Rice cooker", "Air conditioning"],
                extra_bed_allowed=True,
                notes="Official spec states 1 bed (1.4m x 2m) and 1 bed (1.6m x 2m)."
            ),
        ],
    },
    514: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "Candidate official domain failed DNS resolution / no accessible static official room catalog found.",
        "verified_rooms": [],
    },
    515: {
        "official_website_verified": "https://www.ihg.com/crowneplaza/hotels/us/en/da-nang/dadcc/hoteldetail",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "IHG property page loads room inventory dynamically via client-side JavaScript without static HTML room catalog.",
        "verified_rooms": [],
    },
    516: {
        "official_website_verified": "https://www.sanouvadanang.com/",
        "rooms_page_url": "https://www.sanouvadanang.com/en/room-suite.html",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Double", "Deluxe",
                "https://www.sanouvadanang.com/en/room-suite.html",
                area=32.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Marble bathroom"],
                notes="Vietnamese page specifies 2m wide King-size bed."
            ),
            _room(
                "Deluxe Twin", "Twin",
                "https://www.sanouvadanang.com/en/room-suite.html",
                area=32.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["Marble bathroom"]
            ),
            _room(
                "Deluxe Triple", "Triple",
                "https://www.sanouvadanang.com/en/room-suite.html",
                area=27.0,
                beds=[
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                ],
                amenities=["Marble bathroom"],
                notes="Official page explicitly specifies 'one double bed and one single bed (1m6 and 1m4)'."
            ),
            _room(
                "Premier Deluxe Queen", "Deluxe",
                "https://www.sanouvadanang.com/en/room-suite.html",
                area=None,
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                amenities=["Separate bedroom", "Wooden flooring", "Panoramic city / Dragon Bridge / Han River views"]
            ),
            _room(
                "Signature Suite", "Suite",
                "https://www.sanouvadanang.com/en/signature-suite.html",
                area=52.0,
                beds=[],
                amenities=["Separate bedroom and lounge area", "Oak flooring", "Bathtub and hot/cold shower", "Sofa", "Work desk", "Air conditioning", "LCD TV with cable", "Free Wi-Fi", "In-room safe", "Minibar", "Bathrobes and slippers", "Blackout curtains", "Non-smoking", "Panoramic Han River and Dragon Bridge views"]
            ),
            _room(
                "Sanouva Executive", "Executive",
                "https://www.sanouvadanang.com/en/room-suite.html/p-2",
                area=None,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                amenities=["2 bedrooms", "Separate living room with sofa for up to 6 people", "Private in-room kitchen", "2 bathrooms (marble bathroom with bathtub and walk-in shower)", "City view"]
            ),
        ],
    },
    517: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "No live official website domain resolved for Khách sạn Green Plaza.",
        "verified_rooms": [],
    },
    518: {
        "official_website_verified": "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront",
        "rooms_page_url": "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Room", "Deluxe",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
                area=41.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Balcony", "City view", "LCD TV", "Minibar", "Safe", "Bathrobe and slippers", "Free Wi-Fi"]
            ),
            _room(
                "Deluxe Room Horizon View", "Deluxe",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
                area=41.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Floors 25-36 panoramic city view", "Balcony", "Air conditioning", "Ceiling fan", "Sofa", "Large TV", "Bathrobe and slippers", "Free Wi-Fi"]
            ),
            _room(
                "Junior Suite", "Suite",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
                area=60.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Separate lounge with sofa and 4-seat dining table", "Balcony", "City view", "Large TV", "Bathrobe and slippers", "Free Wi-Fi"]
            ),
            _room(
                "Suite", "Suite",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
                area=53.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Separate bedroom and lounge", "Balcony", "City view", "2 large TVs", "Bathrobe and slippers", "Free Wi-Fi", "Free mineral water"]
            ),
            _room(
                "Suite Panoramic River View", "Suite",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms/suite-panoramic-river-view",
                area=53.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Han River panoramic view", "Balcony", "Separate living room with sofa and 2-seat dining table", "Flat-screen TV", "Air conditioning", "Fan", "Electric kettle", "Minibar", "Free Wi-Fi", "Hair dryer", "Blackout curtains", "Bathrobe and slippers"]
            ),
            _room(
                "Family Suite", "Family Suite",
                "https://www.melia.com/en/hotels/vietnam/da-nang/melia-vinpearl-danang-riverfront/rooms",
                area=53.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                amenities=["2 separate sleeping areas (adults double bed + children's bunk bed)", "Balcony", "2 large TVs", "Bathrobe and slippers", "Free Wi-Fi"]
            ),
        ],
    },
    519: {
        "official_website_verified": "https://grandmercuredanang.com/",
        "rooms_page_url": "https://grandmercuredanang.com/our-rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior Room", "Superior",
                "https://grandmercuredanang.com/our-rooms/superior-room/",
                area=26.0,
                beds=[
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Floors 6-16 Han River or Ba Na Hills view", "Ergonomic workspace", "32-inch LCD TV", "Free Wi-Fi", "In-room safe", "Walk-in shower", "Hair dryer", "Bathrobes", "Coffee and tea-making facilities", "Minibar", "Air conditioning", "24-hour room service"],
                notes="Features bullet lists '2 single beds or 1 queen-sized bed' (intro text also mentions king); 14 connecting rooms available."
            ),
            _room(
                "Deluxe Room", "Deluxe",
                "https://grandmercuredanang.com/our-rooms/deluxe-room/",
                area=26.0,
                beds=[
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Floors 17-20 Han River or mountain view", "21st-floor Privilege Lounge access", "Pillow menu", "32-inch LCD TV", "Free Wi-Fi", "In-room safe", "Walk-in shower", "Hair dryer", "Microfibre bathrobes", "Coffee and tea-making facilities", "Minibar", "Air conditioning", "24-hour room service"]
            ),
            _room(
                "Suite", "Suite",
                "https://grandmercuredanang.com/our-rooms/suite/",
                area=52.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "sofa_bed", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                    {"bed_type": "sofa_bed", "qty": 1, "group_no": 2},
                ],
                amenities=["Floors 19-21 panoramic views", "Separate living room with sofa bed and workspace", "21st-floor Privilege Lounge access", "Walk-in wardrobe", "Standalone bathtub and walk-in shower", "Separate powder room", "Espresso maker and tea-making facilities", "40-inch LCD TV", "Free Wi-Fi", "In-room safe", "Minibar", "Air conditioning", "Pillow menu", "24-hour room service"]
            ),
        ],
    },
    520: {
        "official_website_verified": "https://www.vandahotel.vn/",
        "rooms_page_url": "https://www.vandahotel.vn/rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior City View Double/Twin", "Superior",
                "https://www.vandahotel.vn/rooms/superior-city-view-doubletwin/",
                area=28.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["City view", "32-inch TV", "High-speed wireless internet", "Electric kettle", "Safety box", "Slippers", "2 complimentary bottles of mineral water daily", "Coffee and tea", "Bathrobes / nightgown"]
            ),
            _room(
                "Deluxe City View Double/Twin", "Deluxe",
                "https://www.vandahotel.vn/rooms/deluxe-city-view-doubletwin/",
                area=32.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["High-floor city view", "32-inch TV", "High-speed wireless internet", "Electric kettle", "Safety box", "Slippers", "2 complimentary bottles of mineral water daily", "Coffee and tea", "Nightgown"]
            ),
            _room(
                "Deluxe River View Double/Twin", "Deluxe",
                "https://www.vandahotel.vn/rooms/deluxe-river-view-doubletwin-room/",
                area=32.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Han River view", "32-inch TV", "High-speed wireless internet", "Electric kettle", "Safety box", "Slippers", "2 complimentary bottles of mineral water daily", "Coffee and tea", "Bathrobes"]
            ),
            _room(
                "Family Junior Suite", "Family Suite",
                "https://www.vandahotel.vn/rooms/family-junior-suite/",
                area=36.0,
                beds=[
                    {"bed_type": "queen", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["River view", "32-inch TV", "High-speed wireless internet", "Electric kettle", "Safety box", "Slippers", "2 complimentary bottles of mineral water daily", "Coffee and tea", "Nightgown"]
            ),
            _room(
                "Grand Suite", "Suite",
                "https://www.vandahotel.vn/rooms/grand-suite/",
                area=62.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["River or city view", "32-inch TV", "High-speed wireless internet", "Electric kettle", "Safety box", "Slippers", "2 complimentary bottles of mineral water daily", "Coffee and tea", "Nightgown"]
            ),
        ],
    },
    521: {
        "official_website_verified": "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
        "rooms_page_url": "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Strictly scoped to Wink Icon Danang Riverside (351 Tran Hung Dao), excluding Wink Danang Centre.",
        "verified_rooms": [
            _room(
                "1 Queen Bed City View", "Standard",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=20.0,
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["City view", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"]
            ),
            _room(
                "2 Twin Beds River View", "Twin",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=20.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=2, max_children=0, total_cap=2,
                amenities=["Han River view", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"]
            ),
            _room(
                "1 King Bed River View Deluxe", "Deluxe",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=30.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                max_adults=3, max_children=1, total_cap=4,
                amenities=["Han River view", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"]
            ),
            _room(
                "2 Twin Beds River View Deluxe", "Deluxe",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=30.0,
                beds=[
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                max_adults=3, max_children=1, total_cap=3,
                amenities=["Han River view", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"],
                child_policy="3 adults or 2 adults + 1 child"
            ),
            _room(
                "1 King Bed Suite River View", "Suite",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=35.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Han River view", "Fully-equipped kitchen", "Living area", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"]
            ),
            _room(
                "2 Bedroom Suite River View", "Family Suite",
                "https://wink-hotels.com/hotel/wink-icon-danang-riverside/",
                area=55.0,
                beds=[{"bed_type": "king", "qty": 2, "group_no": 1}],
                max_adults=4, max_children=2, total_cap=6,
                amenities=["2 bedrooms", "Han River view", "Fully-equipped kitchen", "Living area", "Floor-to-ceiling windows", "Black-out blinds", "Power shower", "Smart TV", "Superfast Wi-Fi", "Working desk with USB-C", "Mobile key", "Full 24-hour stay", "Pet-friendly"]
            ),
        ],
    },
}
