"""Checks the anomaly endpoints with generated numbers (test data only)."""

import random

import pytest
from fastapi.testclient import TestClient

from app import main
from app.storage import ModelStore


@pytest.fixture()
def client(tmp_path, monkeypatch):
    monkeypatch.setattr(main, "store", ModelStore(tmp_path))
    monkeypatch.setenv("ML_SERVICE_TOKEN", "secret")
    return TestClient(main.app, headers={"X-ML-Token": "secret"})


def normal_row(rng):
    return {
        "amount_log": rng.gauss(3.5, 0.2),
        "vs_category": rng.gauss(0, 0.3),
        "vs_dept_category": rng.gauss(0, 0.3),
        "vs_payee": rng.gauss(0, 0.2),
        "payee_seen": rng.gauss(2.0, 0.3),
        "payee_category_share": 1.0,
        "lines": rng.gauss(1.0, 0.2),
        "near_duplicates": 0,
    }


def test_not_enough_data_is_422(client):
    rng = random.Random(1)
    r = client.post("/anomaly/train", json={"model_key": "company-1", "rows": [normal_row(rng) for _ in range(10)]})
    assert r.status_code == 422 and r.json()["detail"]["code"] == "NOT_ENOUGH_DATA"


def test_score_before_training_is_404(client):
    r = client.post("/anomaly/score", json={"model_key": "company-1", "rows": [{"amount_log": 3}]})
    assert r.status_code == 404


def test_an_unusual_voucher_scores_far_above_a_normal_one(client):
    rng = random.Random(7)
    r = client.post("/anomaly/train", json={"model_key": "company-1", "rows": [normal_row(rng) for _ in range(300)]})
    assert r.status_code == 200 and r.json()["data"]["samples"] == 300

    odd = {**normal_row(rng), "amount_log": 5.2, "vs_category": 3.0, "vs_payee": 2.8}
    # the middle of the crowd (a random normal row may by chance sit at the 91st percentile)
    typical = {"amount_log": 3.5, "vs_category": 0, "vs_dept_category": 0, "vs_payee": 0, "payee_seen": 2.0,
               "payee_category_share": 1.0, "lines": 1.0, "near_duplicates": 0}
    answers = client.post("/anomaly/score", json={"model_key": "company-1", "rows": [odd, typical]}).json()["data"]

    assert answers[0]["percentile"] >= 0.99
    assert answers[1]["percentile"] < 0.5
    assert {d["feature"] for d in answers[0]["drivers"]} >= {"vs_category", "vs_payee"}
    assert answers[1]["drivers"] == []
    assert client.get("/anomaly/status/company-1").json()["data"]["algorithm"] == "isolation_forest"


def test_missing_features_count_as_zero(client):
    rng = random.Random(3)
    client.post("/anomaly/train", json={"model_key": "company-2", "rows": [normal_row(rng) for _ in range(40)]})
    r = client.post("/anomaly/score", json={"model_key": "company-2", "rows": [{"amount_log": 3.5}]})
    assert r.status_code == 200 and 0 <= r.json()["data"][0]["percentile"] <= 1
