"""
BookingOne BC178B — Isolated Offline Research & Benchmarking Package.

All Waves 3-8 data engineering, feature engineering, machine learning,
recommender systems, and NLP experiments live strictly inside `src.bc178b`
and write exclusively to `bc178b` namespaces, leaving all 235 pre-existing
AS-IS runtime/model/data files in `BookingOne_AI` 100% untouched.
"""

from __future__ import annotations

__all__ = ["BC178B_SEED", "BC178B_BATCH_ID"]

BC178B_SEED: int = 178
BC178B_BATCH_ID: str = "BC178B"
