"""
Production multi-threaded WSGI entrypoint for BookingOne Hybrid Recommendation API.

Runs Flask `app` from `src/api_goi_y.py` behind Waitress (`waitress.serve`) with
zero Werkzeug development server banner.

Environment variables:
- FLASK_HOST       (default: 127.0.0.1)
- FLASK_PORT       (default: 5000)
- WAITRESS_THREADS (default: 8)
- BOOKINGONE_AI_CATALOG_TTL_SEC (default: 20; 0 disables catalog cache)
"""

from __future__ import annotations

import os
import sys
import threading

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
if BASE_DIR not in sys.path:
    sys.path.insert(0, BASE_DIR)

import waitress  # noqa: E402
from src.api_goi_y import app, logger  # noqa: E402

application = app


def _prewarm_ai_caches_worker() -> None:
    """Nạp sẵn bộ đệm danh mục & chỉ mục Hybrid/Service để triệt tiêu độ trễ cold-start đầu tiên."""
    try:
        stats = app.warm_caches()  # type: ignore[attr-defined]
        logger.info(
            "BookingOne-AI startup cache pre-warm completed (rooms=%s, services=%s)",
            stats.get("rooms_loaded"),
            stats.get("services_loaded"),
        )
    except Exception as exc:
        logger.warning("BookingOne-AI startup cache pre-warm skipped (%s)", type(exc).__name__)


def serve_production() -> None:
    host = os.getenv("FLASK_HOST", "127.0.0.1").strip() or "127.0.0.1"
    port = int(os.getenv("FLASK_PORT", "5000"))
    threads = max(1, int(os.getenv("WAITRESS_THREADS", "8")))
    prewarm_sync = os.getenv("BOOKINGONE_AI_PREWARM_SYNC", "0").strip() == "1"
    if os.getenv("BOOKINGONE_AI_PREWARM_DISABLED", "0").strip() != "1":
        if prewarm_sync:
            _prewarm_ai_caches_worker()
        else:
            threading.Thread(
                target=_prewarm_ai_caches_worker,
                name="bookingone-ai-prewarm",
                daemon=True,
            ).start()
    logger.info(
        "Starting BookingOne-AI Waitress WSGI server on http://%s:%d (threads=%d)",
        host,
        port,
        threads,
    )
    waitress.serve(
        app,
        host=host,
        port=port,
        threads=threads,
        ident="BookingOne-AI",
    )


if __name__ == "__main__":
    serve_production()
