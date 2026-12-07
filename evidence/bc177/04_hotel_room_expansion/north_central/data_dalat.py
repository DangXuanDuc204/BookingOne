# Verified official-source room catalogs for the 28 newly added Đà Lạt hotels (Ma_Khach_San 464..491)
# Every single attribute below was read verbatim from live official hotel websites on 2026-12-07.
# ZERO OTA scraping, ZERO fabrication, ZERO PII, ZERO cross-property contamination.

from data_hanoi import _room

DALAT_DATA = {
    464: {
        "official_website_verified": "https://www.dalatedensee.com/",
        "rooms_page_url": "https://www.dalatedensee.com/phong-nghi/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Mimosa Deluxe", "Deluxe",
                "https://www.dalatedensee.com/phong-nghi/phong-mimosa-deluxe/",
                area=40.0,
                beds=[
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                    {"bed_type": "double", "qty": 1, "group_no": 2},
                ],
                amenities=["Private balcony (2.5 m² with seating)", "Marble fireplace", "Single sofa chair", "Modern bathroom", "Jacuzzi bathtub (selected rooms)", "Pine hill view"],
                notes="Official page states 2 single beds (1m wide) convertible into 1 double bed upon request."
            ),
            _room(
                "Jasmine Luxury", "Deluxe",
                "https://www.dalatedensee.com/phong-nghi/phong-jasmine-luxury/",
                area=46.0,
                beds=[
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                    {"bed_type": "double", "qty": 1, "group_no": 2},
                ],
                amenities=["Private balcony with seating", "Marble fireplace", "Single sofa chair", "Jacuzzi bathtub", "Double vanity sinks", "Pine hill or partial lake view"],
                notes="Official page states 2 single beds (1m wide) convertible into 1 double bed."
            ),
            _room(
                "Camellia Junior Suite", "Suite",
                "https://www.dalatedensee.com/phong-nghi/phong-camellia-suites/",
                area=70.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Private balcony (3 m² with seating)", "Two-seater sofa", "Free Wi-Fi", "Marble fireplace", "Separate living room toilet", "Lake or garden view"]
            ),
            _room(
                "Camellia Eden Suite", "Suite",
                "https://www.dalatedensee.com/phong-nghi/phong-camellia-suites/",
                area=70.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Private balcony (3 m² with seating)", "Two-seater sofa", "Free Wi-Fi", "Marble fireplace", "Separate living room toilet", "Lake or garden view"]
            ),
            _room(
                "LaRose Villa", "Villa",
                "https://www.dalatedensee.com/phong-nghi/phong-larose-luxury/",
                area=34.0, area_range="34-49 m²",
                beds=[],
                amenities=["Fireplace", "Work desk", "Single sofa chair"],
                notes="Official villa unit comprising 10 rooms (5 Double, 3 Triple, 2 Master rooms >70 m²); room size range 34-49 m²."
            ),
            _room(
                "Sakura Villa", "Villa",
                "https://www.dalatedensee.com/phong-nghi/biet-thu-sakura/",
                area=900.0,
                beds=[],
                amenities=["3-story classic European villa (12 rooms)", "Fireplace", "Private pine hill setting"]
            ),
        ],
    },
    465: {
        "official_website_verified": "https://samtuyenlamresort.com.vn/",
        "rooms_page_url": "https://samtuyenlamresort.com.vn/category-stay/accommodation/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Sacom Resort officially operates as SAM Tuyền Lâm Resort at the same Tuyền Lâm Lake address (Hoa Phượng Tím).",
        "verified_rooms": [
            _room(
                "Standard Room", "Standard",
                "https://samtuyenlamresort.com.vn/stay/standard-room/",
                area=25.0, area_range="25-40 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Bathtub", "Standing shower", "Wi-Fi", "Pine hill or Tuyen Lam Lake view"],
                price_vnd=1050000, price_url="https://samtuyenlamresort.com.vn/stay/standard-room/",
                notes="Published 'Chỉ từ 1.050.000 VNĐ' on official Vietnamese room detail page; English archive lists 'From 1.550.000 VNĐ / Night'."
            ),
            _room(
                "Deluxe Lake View", "Deluxe",
                "https://samtuyenlamresort.com.vn/stay/deluxe-lake-view/",
                area=25.0, area_range="25-40 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Bathtub", "Standing shower", "Vanity table", "Tuyen Lam Lake view"],
                price_vnd=1490000, price_url="https://samtuyenlamresort.com.vn/stay/deluxe-lake-view/"
            ),
            _room(
                "Deluxe Garden View", "Deluxe",
                "https://samtuyenlamresort.com.vn/stay/deluxe-garden-view/",
                area=25.0, area_range="25-48 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Modern European-style interior", "Garden view"],
                price_vnd=1490000, price_url="https://samtuyenlamresort.com.vn/stay/deluxe-garden-view/"
            ),
            _room(
                "Suite Lake View", "Suite",
                "https://samtuyenlamresort.com.vn/stay/suite-lake-view/",
                area=42.0, area_range="42-63 m²",
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                amenities=["Spacious balcony", "Panoramic Tuyen Lam Lake view"],
                price_vnd=2990000, price_url="https://samtuyenlamresort.com.vn/stay/suite-lake-view/"
            ),
        ],
    },
    466: {
        "official_website_verified": "https://sites.google.com/view/thelakehousedalat",
        "rooms_page_url": None,
        "room_research_status": "official_site_blocked",
        "status_note": "OSM URL points to a private Google Sites page redirecting to Google Accounts sign-in; login gate respected strictly.",
        "verified_rooms": [],
    },
    467: {
        "official_website_verified": "https://newcenturyhotel.vn/",
        "rooms_page_url": "https://newcenturyhotel.vn/phong-nghi",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior Double", "Superior",
                "https://newcenturyhotel.vn/phong-superior-double.6.html",
                area=20.0, area_range="20-25 m²",
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Large window with natural light", "Temperature-display shower", "Fan and heater"],
                price_vnd=1850000, price_url="https://newcenturyhotel.vn/phong-superior-double-balcony.5.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states 1 double bed (1.6m x 2m)."
            ),
            _room(
                "Superior Double Balcony", "Superior",
                "https://newcenturyhotel.vn/phong-superior-double-balcony.5.html",
                area=20.0, area_range="20-25 m²",
                beds=[{"bed_type": "queen", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Spacious private balcony", "Separate standing shower", "Temperature-display shower", "Fan and heater"],
                price_vnd=2050000, price_url="https://newcenturyhotel.vn/phong-superior-double.6.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states 1 double bed (1.6m x 2m)."
            ),
            _room(
                "Deluxe Double", "Deluxe",
                "https://newcenturyhotel.vn/phong-deluxe.4.html",
                area=25.0, area_range="25-30 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Large window with Da Lat view", "Jacuzzi massage bathtub"],
                price_vnd=1950000, price_url="https://newcenturyhotel.vn/phong-deluxe-double-balcony.3.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states 1 double bed (1.8m x 2m; page text also calls it Queen-size 1m8 x 2m)."
            ),
            _room(
                "Deluxe Double Balcony", "Deluxe",
                "https://newcenturyhotel.vn/phong-deluxe-double-balcony.3.html",
                area=25.0, area_range="25-30 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Private balcony", "Jacuzzi bathtub", "Smarthome controls", "Temperature-display shower", "Illuminated mirror"],
                price_vnd=2150000, price_url="https://newcenturyhotel.vn/phong-deluxe.4.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states 1 double bed (1.8m x 2m)."
            ),
            _room(
                "Executive Double", "Executive",
                "https://newcenturyhotel.vn/phong-executive.2.html",
                area=40.0, area_range="40-45 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Double Jacuzzi bathtub", "Panoramic Da Lat city view", "Smart room controls"],
                price_vnd=3000000, price_url="https://newcenturyhotel.vn/phong-duplex-suite-balcony.1.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states 1 double bed (1.8m x 2m)."
            ),
            _room(
                "Duplex Suite Balcony", "Suite",
                "https://newcenturyhotel.vn/phong-duplex-suite-balcony.1.html",
                area=50.0, area_range="50-55 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Two-story duplex layout", "Separate living room with sofa and wooden table", "Private balcony with panoramic Da Lat city view"],
                price_vnd=3300000, price_url="https://newcenturyhotel.vn/phong-executive.2.html",
                child_policy="2 adults + 1 child under 6 years old",
                notes="Official spec states King-size bed 2m x 2m."
            ),
        ],
    },
    468: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No verified independent official hotel website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    469: {
        "official_website_verified": "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
        "rooms_page_url": "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe", "Deluxe",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=36.0,
                beds=[],
                amenities=["Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Heater", "Fan", "Telephone", "24/7 room service"]
            ),
            _room(
                "Deluxe Lake View", "Deluxe",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=38.0,
                beds=[],
                amenities=["Xuan Huong Lake view", "Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Heater", "Fan", "Telephone", "24/7 room service"]
            ),
            _room(
                "Premium Deluxe", "Deluxe",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=52.0,
                beds=[],
                amenities=["Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Heater", "Fan", "Telephone", "24/7 room service"]
            ),
            _room(
                "Suite Lake View", "Suite",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=69.0,
                beds=[],
                amenities=["Separate living room", "Xuan Huong Lake view", "Fireplace", "Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Telephone", "24/7 room service"]
            ),
            _room(
                "Premium Suite", "Suite",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=75.0,
                beds=[],
                amenities=["Separate living room", "Fireplace", "Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Telephone", "Fax machine", "24/7 room service"]
            ),
            _room(
                "Presidential Suite", "Suite",
                "https://ttchospitality.vn/ttc-hotel/ttc-hotel-ngoc-lan",
                area=110.0,
                beds=[],
                amenities=["Separate living room", "Kitchen", "Microwave", "Induction hob", "Fireplace", "Wi-Fi", "Bottled water, tea & coffee", "Minibar", "TV", "Safe", "Telephone", "Fax machine", "24/7 room service"]
            ),
        ],
    },
    470: {
        "official_website_verified": "https://hotelcolline.com/",
        "rooms_page_url": "https://hotelcolline.com/colline-da-lat",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior", "Superior",
                "https://hotelcolline.com/colline-da-lat",
                area=22.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Non-smoking", "Separate shower"],
                notes="Official card specifies King Bed 1.8m."
            ),
            _room(
                "Deluxe Double", "Deluxe",
                "https://hotelcolline.com/colline-da-lat",
                area=25.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["City view", "Non-smoking", "Separate shower"],
                notes="Official card specifies King Bed 1.8m."
            ),
            _room(
                "Deluxe Twin", "Twin",
                "https://hotelcolline.com/colline-da-lat",
                area=25.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                amenities=["City view", "Non-smoking", "Separate shower"],
                notes="Official card specifies Twin bed 1.2m."
            ),
            _room(
                "Deluxe Family", "Family Room",
                "https://hotelcolline.com/colline-da-lat",
                area=42.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["City view", "Non-smoking", "Separate shower"],
                notes="Official card specifies oversized King Bed 2.2m."
            ),
            _room(
                "Colline Junior Suite", "Suite",
                "https://hotelcolline.com/colline-suite-colline-junior-suite-rooms",
                area=80.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Lake view", "Bathtub", "Non-smoking", "Complimentary tea, coffee & bottled water", "Daily afternoon tea"],
                child_policy="Free surcharge for up to 2 children under 11 years old",
                extra_bed_allowed=True,
                notes="Official card specifies King Bed 2.0m."
            ),
            _room(
                "Family Penthouse", "Family Suite",
                "https://hotelcolline.com/colline-da-lat",
                area=90.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["City view", "Bathtub", "Separate shower"],
                notes="Official card specifies King Bed 1.8m."
            ),
        ],
    },
    471: {
        "official_website_verified": "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
        "rooms_page_url": "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Golf Valley Hotel (94 Bùi Thị Xuân, Đà Lạt) officially rebranded as Nesta Valley Dalat Hotel (page title: 'Nesta Valley Dalat Hotel (Formerly Golf Valley Dalat)').",
        "verified_rooms": [
            _room(
                "Phòng Superior", "Superior",
                "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
                area=28.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                total_cap=2,
                amenities=["Balcony / terrace", "Window sofa", "Hot water", "Minibar", "Safe", "Refrigerator", "Hair dryer", "Bathrobes", "Smart TV", "Work desk", "Standing shower", "City or valley view"]
            ),
            _room(
                "Phòng Deluxe", "Deluxe",
                "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
                area=35.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                total_cap=2,
                amenities=["Balcony / terrace", "Sofa set", "Hot water", "Minibar", "Safe", "Refrigerator", "Hair dryer", "Bathrobes", "Smart TV", "Work desk", "Standing shower", "City or valley view"]
            ),
            _room(
                "Phòng Premium Deluxe", "Deluxe",
                "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
                area=43.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                total_cap=2,
                amenities=["Balcony / terrace", "Sofa set", "Hot water", "Minibar", "Safe", "Refrigerator", "Hair dryer", "Bathrobes", "Smart TV", "Work desk", "Standing shower", "City or valley view"]
            ),
            _room(
                "Phòng Valley Suite", "Suite",
                "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
                area=59.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["Private balcony", "Bathtub", "Standing shower", "Air conditioning", "Sofa set", "Minibar", "Safe", "Refrigerator", "Smart TV", "Work desk", "Bathrobes", "Hot water", "City or valley view"]
            ),
            _room(
                "Phòng Family Suite", "Family Suite",
                "https://nestahotel.com.vn/accommodation/nesta-valley-dalat-hotel/",
                area=59.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 1},
                ],
                total_cap=4,
                amenities=["2 separate bedrooms", "Separate living room", "Private balcony", "Air conditioning", "Sofa set", "Minibar", "Safe", "Refrigerator", "Smart TV", "Work desk", "Standing shower", "Hair dryer", "Bathrobes", "City or valley view"]
            ),
        ],
    },
    472: {
        "official_website_verified": "https://saigondalathotel.com/",
        "rooms_page_url": "https://saigondalathotel.com/phong-nghi",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior Double", "Superior",
                "https://saigondalathotel.com/phong-superior.html",
                area=32.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=2, total_cap=2,
                amenities=["City view", "Air conditioning", "Free Wi-Fi", "LCD TV", "Minibar", "Complimentary mineral water", "Private bathroom with bathtub and shower", "Wooden flooring"]
            ),
            _room(
                "Superior Twin", "Twin",
                "https://saigondalathotel.com/phong-superior.html",
                area=32.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=2, total_cap=2,
                amenities=["City view", "Work desk", "Air conditioning", "Free Wi-Fi", "LCD TV", "Minibar", "Complimentary mineral water", "Private bathroom with bathtub and shower", "Wooden flooring"]
            ),
            _room(
                "Superior Triple", "Triple",
                "https://saigondalathotel.com/phong-superior.html",
                area=32.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                total_cap=3,
                amenities=["City view", "Air conditioning", "Free Wi-Fi", "LCD TV", "Minibar", "Complimentary mineral water", "Private bathroom with bathtub and shower"]
            ),
            _room(
                "Phòng Deluxe", "Deluxe",
                "https://saigondalathotel.com/phong-deluxe.html",
                area=34.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                max_adults=2, total_cap=2,
                amenities=["Private balcony with city view", "Air conditioning", "Free Wi-Fi", "LCD TV", "Minibar", "Complimentary mineral water", "Private bathroom with bathtub and shower"]
            ),
            _room(
                "Phòng Junior Suite", "Suite",
                "https://saigondalathotel.com/phong-junior-suite.html",
                area=54.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                max_adults=2, total_cap=2,
                amenities=["Private balcony with city view", "Sofa and seating area", "Air conditioning", "Free Wi-Fi", "LCD TV", "Minibar", "Complimentary mineral water", "Private bathroom with bathtub and standing shower"]
            ),
            _room(
                "Phòng Presidential Suite", "Suite",
                "https://saigondalathotel.com/phong-presidential-suite.html",
                area=350.0,
                beds=[],
                max_adults=6, total_cap=6,
                amenities=["3 separate bedrooms", "Large living room", "Private dining room", "Private meeting room for 12 guests", "Jacuzzi bathtub in master bedroom", "Master bedroom sofa", "City view"],
                notes="3-bedroom suite; official page does not enumerate individual bed sizes across all 3 bedrooms so beds left empty."
            ),
        ],
    },
    473: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "Candidate official domain redirected to Plesk hosting login panel with no live hotel content.",
        "verified_rooms": [],
    },
    474: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "Historic Empress Hotel Dalat (5 Trần Quốc Toản, OSM node/1152315678, Q117326363) has no verified official website; empressdalathotel.com lists a different property address (50 Phan Như Thạch / Sky View Dalat) and contains template placeholder text, so strictly excluded.",
        "verified_rooms": [],
    },
    475: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM URL points only to a Facebook social page; no independent official website found.",
        "verified_rooms": [],
    },
    476: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    477: {
        "official_website_verified": "https://prettybackpackershouse.com/",
        "rooms_page_url": None,
        "room_research_status": "official_site_unreachable",
        "status_note": "OSM domain prettybackpackershouse.com failed DNS/connection resolution.",
        "verified_rooms": [],
    },
    478: {
        "official_website_verified": "https://merperledalat.vn/",
        "rooms_page_url": "https://merperledalat.vn/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Deluxe Double", "Deluxe",
                "https://merperledalat.vn/luu-tru-nghi-duong/deluxe-double/",
                area=32.0,
                beds=[{"bed_type": "double", "qty": 1, "group_no": 1}],
                total_cap=2,
                amenities=["City or pine hill view", "Standing shower", "Smart toilet", "Work desk", "Minibar", "Electric kettle", "Complimentary tea, coffee & water", "Hair dryer", "Safe", "IPTV & TV", "Wi-Fi", "Wardrobe", "Telephone", "Room service"]
            ),
            _room(
                "Deluxe Twin", "Twin",
                "https://merperledalat.vn/luu-tru-nghi-duong/deluxe-twin/",
                area=32.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=2, total_cap=2,
                amenities=["City or pine hill view", "Standing shower", "Smart toilet", "Work desk", "Minibar", "Electric kettle", "Complimentary tea, coffee & water", "Hair dryer", "Safe", "IPTV & TV", "Wi-Fi", "Wardrobe", "Telephone", "Room service"]
            ),
            _room(
                "Deluxe Triple", "Triple",
                "https://merperledalat.vn/luu-tru-nghi-duong/deluxe-triple/",
                area=48.0,
                beds=[{"bed_type": "single", "qty": 3, "group_no": 1}],
                total_cap=3,
                amenities=["City view", "Standing shower", "Smart toilet", "Work desk", "Minibar", "Electric kettle", "Complimentary tea, coffee & water", "Hair dryer", "Safe", "IPTV & TV", "Wi-Fi", "Wardrobe", "Telephone", "Room service"]
            ),
            _room(
                "Deluxe Family", "Family Room",
                "https://merperledalat.vn/luu-tru-nghi-duong/phong-gia-dinh-tai-merperle/",
                area=40.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Pine hill view", "Standing shower", "Work desk", "Minibar", "Electric kettle", "Tea/coffee making facilities", "Hair dryer", "Safe", "IPTV & TV", "Wi-Fi", "Wardrobe", "Telephone", "Room service"],
                child_policy="Maximum 2 adults and 2 children under 12 years old"
            ),
            _room(
                "Executive Suite", "Suite",
                "https://merperledalat.vn/luu-tru-nghi-duong/executive-suite/",
                area=65.0,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "sofa_bed", "qty": 1, "group_no": 1},
                ],
                max_adults=2, total_cap=4,
                amenities=["Separate living room", "Bathtub and separate standing shower", "Work desk", "Dressing table", "Multi-purpose bar counter", "Electric kettle", "Tea/coffee making facilities", "Welcome fruits", "Turndown service", "Hair dryer", "Safe", "IPTV & TV", "Wi-Fi", "Wardrobe"],
                notes="Detail page lists '02 Người lớn' while official homepage summary card lists 'Tối đa 04 khách'; sofa bed is available on request with possible surcharge."
            ),
            _room(
                "Garden Grand Suite", "Suite",
                "https://merperledalat.vn/",
                area=None,
                beds=[
                    {"bed_type": "double", "qty": 1, "group_no": 1},
                    {"bed_type": "sofa_bed", "qty": 1, "group_no": 1},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=[],
                child_policy="Maximum 4 guests (2 adults and 2 children under 12 years old)"
            ),
        ],
    },
    479: {
        "official_website_verified": "https://www.grandmercuredalat.com/",
        "rooms_page_url": "https://www.grandmercuredalat.com/rooms-suites/",
        "room_research_status": "verified_official_rooms",
        "status_note": "Mercure Dalat Resort (Wikidata Q140184446) officially operates as Grand Mercure Dalat Resort at the same Phó Đức Chính property.",
        "verified_rooms": [
            _room(
                "Superior Room, 1 double bed", "Superior",
                "https://www.grandmercuredalat.com/rooms-suites/superior-room-double-bed/",
                area=35.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Garden view", "Bathroom with shower and separate restroom", "Coffee/tea making facilities"]
            ),
            _room(
                "Superior Room, 2 Single Beds", "Twin",
                "https://www.grandmercuredalat.com/rooms-suites/superior-room-twin/",
                area=35.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Garden view", "Coffee/tea making facilities"]
            ),
            _room(
                "Junior Suite, Ideal for Family, 1 double bed and 1 bunk bed", "Family Suite",
                "https://www.grandmercuredalat.com/rooms-suites/junior-suite/",
                area=50.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Living area", "Separate shower", "Bathtub", "Private restroom", "43-inch Smart TV", "Free high-speed Wi-Fi", "Two-way air conditioning and heating", "Coffee/tea making facilities", "Park or garden view"]
            ),
            _room(
                "Junior Suite with balcony, ideal for family, 1 double bed and 1 bunk bed", "Family Suite",
                "https://www.grandmercuredalat.com/rooms-suites/junior-suite-with-balcony/",
                area=50.0,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "bunk", "qty": 1, "group_no": 1},
                ],
                max_adults=2, max_children=2, total_cap=4,
                amenities=["Balcony or terrace", "Spacious living area", "Standalone bathtub", "Additional restroom", "Coffee/tea making facilities", "Park or garden view"]
            ),
            _room(
                "Executive Room, 1 double bed - Executive Pass", "Executive",
                "https://www.grandmercuredalat.com/rooms-suites/executive-king-executive-pass/",
                area=45.0,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Garden or park view", "Separate shower and restroom", "43-inch TV", "Free Wi-Fi", "Coffee/tea making facilities", "Executive Pass dining credit privilege"]
            ),
            _room(
                "Executive Room, 2 single beds - Executive Pass", "Executive",
                "https://www.grandmercuredalat.com/rooms-suites/executive-twin-executive-pass/",
                area=45.0,
                beds=[{"bed_type": "single", "qty": 2, "group_no": 1}],
                max_adults=2, max_children=1, total_cap=3,
                amenities=["Garden or park view", "Separate shower and restroom", "43-inch TV", "Free Wi-Fi", "Illy coffee machine", "Coffee/tea making facilities", "Executive Pass dining credit privilege"]
            ),
        ],
    },
    480: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    481: {
        "official_website_verified": "http://www.bietthulehoang.com/",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "Official site hosts general overview text only without a structured public room-type catalog.",
        "verified_rooms": [],
    },
    482: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    483: {
        "official_website_verified": "https://ladalathotel.com.vn/",
        "rooms_page_url": "https://ladalathotel.com.vn/vi/phong",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Phòng Standard", "Standard",
                "https://ladalathotel.com.vn/vi/phong/phong-standard",
                area=30.0, area_range="30-40 m²",
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Modern interior", "Located on Floor B2"],
                price_vnd=1728000, price_url="https://ladalathotel.com.vn/vi/phong/phong-standard",
                notes="Official spec states 1 King bed (1.8m x 2m)."
            ),
            _room(
                "Phòng Standard Triple", "Triple",
                "https://ladalathotel.com.vn/vi/phong/phong-standard-triple",
                area=30.0, area_range="30-40 m²",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Located on Floor B2"],
                price_vnd=2529000, price_url="https://ladalathotel.com.vn/vi/phong/phong-standard-triple",
                notes="Official spec states 1 double bed (1.8m x 2m) & 1 single bed (1.2m x 2m)."
            ),
            _room(
                "Phòng Superior", "Superior",
                "https://ladalathotel.com.vn/vi/phong/phong-superior",
                area=40.0, area_range="40-50 m²",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Window with natural light", "Located on Floor B2"],
                price_vnd=2160000, price_url="https://ladalathotel.com.vn/vi/phong/phong-superior",
                notes="Official spec lists 1 King bed (1.8m x 2m) or 2 Single beds (1.1m x 2m)."
            ),
            _room(
                "Phòng Superior Triple", "Triple",
                "https://ladalathotel.com.vn/vi/phong/phong-superior-triple",
                area=40.0, area_range="40-50 m²",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                amenities=["Located on Floor B2"],
                price_vnd=3024000, price_url="https://ladalathotel.com.vn/vi/phong/phong-superior-triple",
                notes="Official spec states 1 double bed (1.8m x 2m) & 1 single bed (1.2m x 2m)."
            ),
            _room(
                "Phòng Superior Family", "Family Room",
                "https://ladalathotel.com.vn/vi/phong/phong-superior-family",
                area=40.0, area_range="40-50 m²",
                beds=[{"bed_type": "king", "qty": 2, "group_no": 1}],
                amenities=["Located on Floor B2"],
                price_vnd=3780000, price_url="https://ladalathotel.com.vn/vi/phong/phong-superior-family",
                notes="Official spec states 2 double beds (1.8m x 2m each)."
            ),
            _room(
                "Phòng Deluxe", "Deluxe",
                "https://ladalathotel.com.vn/vi/phong/phong-deluxe",
                area=50.0, area_range="50-70 m²",
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 2, "group_no": 2},
                ],
                amenities=["Semi-classic or modern spacious interior"],
                price_vnd=2808000, price_url="https://ladalathotel.com.vn/vi/phong/phong-deluxe",
                notes="Official spec lists 1 King bed (2m x 2m) or 2 Single beds (1.1m x 2m)."
            ),
        ],
    },
    484: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM website field points to Booking.com (OTA); strictly skipped per anti-OTA policy and no independent official website found.",
        "verified_rooms": [],
    },
    485: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    486: {
        "official_website_verified": "https://zenvalleydalat.vn/",
        "rooms_page_url": "https://zenvalleydalat.vn/rooms/",
        "room_research_status": "verified_official_rooms",
        "verified_rooms": [
            _room(
                "Superior King Room", "Superior",
                "https://zenvalleydalat.vn/superior-king-room/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["In-room bathtub", "Large glass window", "Flat-screen TV", "Free Wi-Fi", "Work desk", "Washbasin area"]
            ),
            _room(
                "Deluxe King Room", "Deluxe",
                "https://zenvalleydalat.vn/deluxe-king-room/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Hanging bathtub overlooking pine hills", "Large glass window", "Natural wooden floor", "Flat-screen TV", "Minibar", "High-speed Wi-Fi", "Private bathroom"]
            ),
            _room(
                "Deluxe Triple Room", "Triple",
                "https://zenvalleydalat.vn/deluxe-triple-room/",
                area=None,
                beds=[
                    {"bed_type": "king", "qty": 1, "group_no": 1},
                    {"bed_type": "single", "qty": 1, "group_no": 1},
                ],
                total_cap=3,
                amenities=["Round bathtub by large glass window", "Balcony with pine forest view", "Flat-screen TV", "Free Wi-Fi", "Minibar", "Private bathroom"]
            ),
            _room(
                "Superior Bungalow", "Bungalow",
                "https://zenvalleydalat.vn/superior-bungalow/",
                area=None,
                beds=[{"bed_type": "king", "qty": 1, "group_no": 1}],
                amenities=["Detached wooden bungalow", "Private balcony with valley and pine hill view", "Flat-screen TV", "Minibar", "Free Wi-Fi", "Work desk", "Private bathroom"]
            ),
            _room(
                "Family Bungalow", "Bungalow",
                "https://zenvalleydalat.vn/family-bungalow/",
                area=None,
                beds=[{"bed_type": "double", "qty": 2, "group_no": 1}],
                total_cap=4,
                amenities=["Wooden bungalow", "Private balcony with wooden table and chairs", "Valley and pine hill view", "Flat-screen TV", "Minibar", "High-speed Wi-Fi", "Work desk", "Private bathroom"],
                notes="Official page states '2 giường lớn' for families or groups of 3-4 guests."
            ),
            _room(
                "Deluxe Family Bungalow", "Bungalow",
                "https://zenvalleydalat.vn/deluxe-family-bungalow/",
                area=None,
                beds=[{"bed_type": "double", "qty": 2, "group_no": 1}],
                total_cap=4,
                amenities=["Detached wooden bungalow", "Private balcony facing valley and pine forest", "Flat-screen TV", "Minibar", "High-speed Wi-Fi", "Work desk", "Private bathroom"],
                notes="Official page states '2 giường đôi lớn' for families or groups of 4 guests."
            ),
        ],
    },
    487: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM URL points only to a Facebook profile; no independent official website found.",
        "verified_rooms": [],
    },
    488: {
        "official_website_verified": "http://dhousedalatvilla.com/",
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM domain returned an empty page with zero text/room content.",
        "verified_rooms": [],
    },
    489: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    490: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "No official website found in OSM, Wikidata, or official web search.",
        "verified_rooms": [],
    },
    491: {
        "official_website_verified": None,
        "rooms_page_url": None,
        "room_research_status": "no_public_official_room_page",
        "status_note": "OSM URL points to third-party listing platform airbtc.online rather than an official property website.",
        "verified_rooms": [],
    },
}
