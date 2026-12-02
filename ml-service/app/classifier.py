"""
Automatic Classification: which expense category a voucher belongs to.

How it learns (supervised learning):
  1. Laravel sends the company's past vouchers as (text, category) pairs. The text is the voucher's
     description, purpose, payee and line items; the category is the one people confirmed.
  2. TF-IDF turns each text into numbers: every word (and pair of words) gets a weight that is high when
     the word is common in THIS voucher but rare across all vouchers ("toner" says more than "for").
  3. Multinomial Naive Bayes learns, per category, how likely each word is. For a new voucher it multiplies
     those likelihoods and answers "Office supplies, 87% sure".

One model per company (model_key), saved to disk with joblib, so a restart keeps it.
The service never sees the database: Laravel decides what it may learn from.
"""

from __future__ import annotations

from collections import Counter
from datetime import datetime, timezone

import numpy as np
import sklearn
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.model_selection import StratifiedKFold, cross_val_score
from sklearn.naive_bayes import MultinomialNB
from sklearn.pipeline import Pipeline

from .storage import ModelStore

KIND = "classifier"

# Below these, the model would mostly be guessing: Laravel only sends categories with enough examples,
# and this is the last check.
MIN_SAMPLES = 20
MIN_PER_LABEL = 5
MIN_LABELS = 2


class NotEnoughData(ValueError):
    pass


def _pipeline() -> Pipeline:
    return Pipeline(
        [
            (
                "tfidf",
                TfidfVectorizer(
                    lowercase=True,
                    strip_accents="unicode",
                    ngram_range=(1, 2),  # single words and word pairs ("bond paper")
                    sublinear_tf=True,  # a word said 10 times isn't 10x more important
                    min_df=1,
                    token_pattern=r"(?u)\b[^\W\d_][\w-]+\b",  # words of 2+ letters; numbers (amounts, dates) say little
                ),
            ),
            ("nb", MultinomialNB(alpha=0.3)),
        ]
    )


def train(store: ModelStore, model_key: str, samples: list[tuple[str, str]]) -> dict:
    """Trains and saves the model. Returns what Laravel shows: counts, accuracy, when."""
    counts = Counter(label for _, label in samples)
    usable = [(text, label) for text, label in samples if counts[label] >= MIN_PER_LABEL and text.strip()]
    used_counts = Counter(label for _, label in usable)

    if len(usable) < MIN_SAMPLES or len(used_counts) < MIN_LABELS:
        raise NotEnoughData(
            f"Needs at least {MIN_SAMPLES} vouchers in {MIN_LABELS}+ categories with {MIN_PER_LABEL}+ each; "
            f"got {len(usable)} usable in {len(used_counts)} categories."
        )

    texts = [t for t, _ in usable]
    labels = [label for _, label in usable]

    # Accuracy: train on 4/5 of the vouchers, test on the 1/5 it never saw, 5 times (cross-validation).
    # This is the honest "how often is it right" number shown to people.
    folds = min(5, min(used_counts.values()))
    cv = StratifiedKFold(n_splits=folds, shuffle=True, random_state=42)
    accuracy = float(np.mean(cross_val_score(_pipeline(), texts, labels, cv=cv, scoring="accuracy")))

    model = _pipeline().fit(texts, labels)
    meta = {
        "trained_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "samples": len(usable),
        "skipped": len(samples) - len(usable),
        "labels": dict(sorted(used_counts.items())),
        "accuracy": round(accuracy, 4),
        "folds": folds,
        "algorithm": "tfidf+multinomial_nb",
        "sklearn": sklearn.__version__,
    }
    store.save(KIND, model_key, {"model": model, "meta": meta})
    return meta


def predict(store: ModelStore, model_key: str, text: str, top: int = 3) -> dict | None:
    """None = no model for this company yet."""
    saved = store.load(KIND, model_key)
    if saved is None:
        return None

    model: Pipeline = saved["model"]
    probabilities = model.predict_proba([text])[0]
    order = np.argsort(probabilities)[::-1][:top]
    ranked = [{"label": str(model.classes_[i]), "confidence": round(float(probabilities[i]), 4)} for i in order]

    # A text with no word the model knows gets the "prior" (just how common each category is): not a real suggestion.
    known_words = model.named_steps["tfidf"].transform([text]).nnz

    return {
        "label": ranked[0]["label"],
        "confidence": ranked[0]["confidence"],
        "alternatives": ranked[1:],
        "known_words": int(known_words),
        "trained_at": saved["meta"]["trained_at"],
    }


def status(store: ModelStore, model_key: str) -> dict | None:
    saved = store.load(KIND, model_key)
    return None if saved is None else saved["meta"]
