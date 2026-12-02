"""
AI Anomaly Detection: how unusual is a voucher compared with this company's past vouchers?

How it learns (unsupervised learning: nobody labels vouchers "normal" or "odd"):
  1. Laravel describes each past voucher with a few numbers (FEATURES below), each worked out only from the
     vouchers BEFORE it: e.g. "amount vs the usual for its category", "how often this payee was paid".
  2. An Isolation Forest builds 200 random trees that keep splitting the vouchers on random numbers.
     A normal voucher sits in a crowd and needs many splits to be separated; an odd one is isolated after
     a few. Few splits = unusual.
  3. The answer is turned into a PERCENTILE: "more unusual than 97% of this company's past vouchers", which
     people can understand and Laravel compares with the Super Admin's sensitivity.
  4. To say WHY, each number is compared with what is typical for the company (median and spread); the ones
     furthest away in the suspicious direction are the "drivers".
"""

from __future__ import annotations

from datetime import datetime, timezone

import numpy as np
import sklearn
from sklearn.ensemble import IsolationForest

from .storage import ModelStore

KIND = "anomaly"

# Order matters: the model sees columns, not names. Laravel sends a dict; we line it up here.
# Each feature's "suspicious direction": +1 = high is odd, -1 = low is odd.
FEATURES: dict[str, int] = {
    "amount_log": +1,  # log10(1 + amount): very large amounts
    "vs_category": +1,  # log2(amount / usual amount for this category)
    "vs_dept_category": +1,  # log2(amount / usual for this category in this department)
    "vs_payee": +1,  # log2(amount / usual amount paid to this payee)
    "payee_seen": -1,  # log(1 + times this payee was paid before): new payees
    "payee_category_share": -1,  # share of the payee's past vouchers in this category: unusual category
    "lines": +1,  # log(1 + line items)
    "near_duplicates": +1,  # same payee, amount within 10%, last 45 days
}

MIN_SAMPLES = 30


class NotEnoughData(ValueError):
    pass


def _matrix(rows: list[dict[str, float]]) -> np.ndarray:
    return np.array([[float(r.get(name, 0.0) or 0.0) for name in FEATURES] for r in rows], dtype=float)


def train(store: ModelStore, model_key: str, rows: list[dict[str, float]]) -> dict:
    if len(rows) < MIN_SAMPLES:
        raise NotEnoughData(f"Needs at least {MIN_SAMPLES} past vouchers; got {len(rows)}.")

    x = _matrix(rows)
    model = IsolationForest(n_estimators=200, contamination="auto", random_state=42).fit(x)

    # what "typical" looks like, for the percentile and the explanation
    training_scores = np.sort(-model.score_samples(x))  # higher = more unusual
    median = np.median(x, axis=0)
    q1, q3 = np.percentile(x, [25, 75], axis=0)
    spread = np.maximum(np.maximum(q3 - q1, np.std(x, axis=0)), 1e-6)  # never divide by 0 (a feature that never changes)

    meta = {
        "trained_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "samples": len(rows),
        "features": list(FEATURES),
        "algorithm": "isolation_forest",
        "sklearn": sklearn.__version__,
    }
    store.save(KIND, model_key, {"model": model, "scores": training_scores, "median": median, "spread": spread, "meta": meta})
    return meta


def score(store: ModelStore, model_key: str, rows: list[dict[str, float]]) -> list[dict] | None:
    """None = no model for this company yet. One answer per row, same order."""
    saved = store.load(KIND, model_key)
    if saved is None:
        return None

    x = _matrix(rows)
    raw = -saved["model"].score_samples(x)
    scores: np.ndarray = saved["scores"]
    directions = np.array(list(FEATURES.values()), dtype=float)
    z = (x - saved["median"]) / saved["spread"] * directions  # > 0 = in the suspicious direction

    answers = []
    for i in range(len(rows)):
        percentile = float(np.searchsorted(scores, raw[i], side="left") / len(scores))
        order = np.argsort(z[i])[::-1]
        drivers = [
            {"feature": list(FEATURES)[j], "z": round(float(z[i][j]), 2)}
            for j in order[:3]
            if z[i][j] >= 1.5  # clearly away from typical
        ]
        answers.append({"percentile": round(percentile, 4), "raw": round(float(raw[i]), 4), "drivers": drivers})
    return answers


def status(store: ModelStore, model_key: str) -> dict | None:
    saved = store.load(KIND, model_key)
    return None if saved is None else saved["meta"]
