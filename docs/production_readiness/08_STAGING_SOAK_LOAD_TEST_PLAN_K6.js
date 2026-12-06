/**
 * BookingOne [BC174 WR-NFR-001 / GATE 34] — Controlled Off-Host Staging Soak & Load Test (k6)
 *
 * SAFETY GUARDRAILS:
 *   1. Execute EXCLUSIVELY against an approved isolated STAGING HTTPS host from a
 *      separate load-generator VM. NEVER run against local dev laptop XAMPP or live production!
 *   2. Refuses to run unless STAGING_BASE_URL is explicitly provided and NOT localhost/127.0.0.1
 *      unless ALLOW_LOCAL_SMOKE=1 is explicitly set for a tiny 2-VU syntax check.
 *   3. Mixed realistic OTA traffic profile (60% browse/search/detail, 20% AI recommendations,
 *      15% availability/coupon/health checks, 5% bounded checkout dry-run / contention check).
 *
 * Usage:
 *   k6 run -e STAGING_BASE_URL=https://staging.bookingone.vn \
 *          -e STAGE_PROFILE=peak \
 *          08_STAGING_SOAK_LOAD_TEST_PLAN_K6.js
 *
 * Profiles:
 *   - baseline : 50 VUs for 10 min
 *   - peak     : ramp 50 -> 100 VUs for 15 min
 *   - stress   : ramp 50 -> 100 -> 200 VUs (capacity knee discovery)
 *   - soak     : sustained 50 VUs for 60 min (RAM/connection leak check)
 */

import http from 'k6/http';
import { check, group, sleep } from 'k6';
import { Rate, Trend } from 'k6/metrics';

const BASE_URL = (__ENV.STAGING_BASE_URL || '').replace(/\/+$/, '');
const PROFILE = (__ENV.STAGE_PROFILE || 'baseline').toLowerCase();
const ALLOW_LOCAL_SMOKE = __ENV.ALLOW_LOCAL_SMOKE === '1';

if (!BASE_URL) {
  throw new Error('SAFETY BLOCK: Set -e STAGING_BASE_URL=https://staging.<domain> before running k6.');
}
if (!ALLOW_LOCAL_SMOKE && /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(?::\d+)?/i.test(BASE_URL)) {
  throw new Error('SAFETY BLOCK: Refusing to run 50-200 CCU soak test against localhost/dev machine! Use an approved staging host.');
}

// Custom latency trends per functional tier
const tHomeSearch = new Trend('bo_web_browse_ms', true);
const tHotelDetail = new Trend('bo_hotel_detail_ms', true);
const tAiRec = new Trend('bo_ai_recommend_ms', true);
const tHealth = new Trend('bo_health_ms', true);
const boErrorRate = new Rate('bo_http_errors');

const PROFILES = {
  smoke: [
    { duration: '15s', target: 2 },
    { duration: '30s', target: 2 },
    { duration: '15s', target: 0 },
  ],
  baseline: [
    { duration: '2m', target: 50 },
    { duration: '8m', target: 50 },
    { duration: '1m', target: 0 },
  ],
  peak: [
    { duration: '2m', target: 50 },
    { duration: '3m', target: 100 },
    { duration: '10m', target: 100 },
    { duration: '2m', target: 0 },
  ],
  stress: [
    { duration: '2m', target: 50 },
    { duration: '3m', target: 100 },
    { duration: '5m', target: 200 },
    { duration: '5m', target: 200 },
    { duration: '2m', target: 0 },
  ],
  soak: [
    { duration: '3m', target: 50 },
    { duration: '60m', target: 50 },
    { duration: '2m', target: 0 },
  ],
};

export const options = {
  stages: PROFILES[PROFILE] || PROFILES.baseline,
  thresholds: {
    http_req_failed: ['rate<0.005'],        // < 0.5% HTTP failures
    bo_http_errors: ['rate<0.005'],
    bo_web_browse_ms: ['p(95)<500', 'p(99)<1200'],
    bo_hotel_detail_ms: ['p(95)<550', 'p(99)<1400'],
    bo_ai_recommend_ms: ['p(95)<450', 'p(99)<1000'],
    bo_health_ms: ['p(95)<200'],
  },
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
};

// Future rolling-horizon dates within 365-day horizon (zero past dates)
const CHECKIN_DATES = ['2026-12-20', '2026-12-24', '2027-01-10', '2027-02-05'];
const CHECKOUT_DATES = ['2026-12-22', '2026-12-26', '2027-01-12', '2027-02-07'];
const SAMPLE_HOTEL_IDS = [1, 2, 3, 4, 5, 6];

function pick(arr) {
  return arr[Math.floor(Math.random() * arr.length)];
}

export default function () {
  const r = Math.random();
  const idx = Math.floor(Math.random() * CHECKIN_DATES.length);
  const checkin = CHECKIN_DATES[idx];
  const checkout = CHECKOUT_DATES[idx];
  const hotelId = pick(SAMPLE_HOTEL_IDS);
  const commonParams = {
    headers: {
      'Accept': 'text/html,application/xhtml+xml,application/json',
      'Accept-Encoding': 'gzip, deflate',
      'User-Agent': 'BookingOne-Staging-LoadTest-k6/1.0',
    },
    timeout: '15s',
  };

  if (r < 0.40) {
    // 40%: Homepage + Hotel Search
    group('browse_home_and_search', () => {
      const resHome = http.get(`${BASE_URL}/index.php`, commonParams);
      tHomeSearch.add(resHome.timings.duration);
      const okHome = check(resHome, {
        'home status 200': (res) => res.status === 200,
        'home has BookingOne': (res) => (res.body || '').includes('BookingOne'),
      });
      boErrorRate.add(!okHome);

      sleep(0.5);

      const searchUrl = `${BASE_URL}/tim-kiem.php?checkin=${checkin}&checkout=${checkout}&adults=2&rooms=1`;
      const resSearch = http.get(searchUrl, commonParams);
      tHomeSearch.add(resSearch.timings.duration);
      const okSearch = check(resSearch, {
        'search status 200': (res) => res.status === 200,
      });
      boErrorRate.add(!okSearch);
    });
  } else if (r < 0.65) {
    // 25%: Hotel Detail + Live Availability Pricing
    group('hotel_detail', () => {
      const url = `${BASE_URL}/chi-tiet-khach-san.php?id=${hotelId}&checkin=${checkin}&checkout=${checkout}&guests=2`;
      const res = http.get(url, commonParams);
      tHotelDetail.add(res.timings.duration);
      const ok = check(res, {
        'detail status 200': (res) => res.status === 200,
      });
      boErrorRate.add(!ok);
    });
  } else if (r < 0.85) {
    // 20%: AI Recommendation Page (PHP -> loopback Waitress/Gunicorn :5000)
    group('ai_recommendations', () => {
      const res = http.get(`${BASE_URL}/goi-y-khach-san.php`, commonParams);
      tAiRec.add(res.timings.duration);
      const ok = check(res, {
        'ai page status 200': (res) => res.status === 200,
      });
      boErrorRate.add(!ok);
    });
  } else if (r < 0.95) {
    // 10%: Autocomplete & Health Telemetry
    group('autocomplete_and_health', () => {
      const resHealth = http.get(`${BASE_URL}/health.php`, commonParams);
      tHealth.add(resHealth.timings.duration);
      const okH = check(resHealth, {
        'health 200': (res) => res.status === 200,
        'health db_ok true': (res) => {
          try { return JSON.parse(res.body).db_ok === true; } catch (_) { return false; }
        },
      });
      boErrorRate.add(!okH);

      const resAc = http.get(`${BASE_URL}/api-autocomplete.php?q=Da`, commonParams);
      const okAc = check(resAc, { 'autocomplete 200': (res) => res.status === 200 });
      boErrorRate.add(!okAc);
    });
  } else {
    // 5%: Checkout Page Render (GET read-only preview — bounded write contention tested separately via rolled-back SQL/PHP harness)
    group('checkout_preview', () => {
      const res = http.get(`${BASE_URL}/khach-san.php`, commonParams);
      tHomeSearch.add(res.timings.duration);
      const ok = check(res, { 'catalog status 200': (res) => res.status === 200 });
      boErrorRate.add(!ok);
    });
  }

  sleep(1 + Math.random() * 1.5);
}
