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

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
if BASE_DIR not in sys.path:
    sys.path.insert(0, BASE_DIR)

import waitress  # noqa: E402
from src.api_goi_y import app, logger  # noqa: E402

application = app


def serve_production() -> None:
    host = os.getenv("FLASK_HOST", "127.0.0.1").strip() or "127.0.0.1"
    port = int(os.getenv("FLASK_PORT", "5000"))
    threads = max(1, int(os.getenv("WAITRESS_THREADS", "8")))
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
