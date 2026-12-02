"""Checks the classification endpoints with a small made-up training set (test data only)."""

import pytest
from fastapi.testclient import TestClient

from app import main
from app.storage import ModelStore

SUPPLIES = ["bond paper and toner", "ballpen folders stapler", "printer ink cartridges", "office paper reams", "toner and staples",
            "folders and envelopes", "notebooks ballpens", "printer paper a4"]
TRAVEL = ["bus fare to client site", "grab ride meeting", "airfare manila cebu", "hotel stay seminar", "taxi fare airport",
          "fuel for company car", "toll fees trip", "plane ticket davao"]
MEALS = ["lunch for team meeting", "snacks for seminar", "dinner with client", "catering for training", "coffee and pastries",
         "meals during overtime", "pizza for staff", "breakfast for workshop"]


@pytest.fixture()
def client(tmp_path, monkeypatch):
    monkeypatch.setattr(main, "store", ModelStore(tmp_path))
    monkeypatch.setenv("ML_SERVICE_TOKEN", "secret")
    return TestClient(main.app, headers={"X-ML-Token": "secret"})


def samples():
    return [{"text": t, "label": label} for label, texts in (("1", SUPPLIES), ("2", TRAVEL), ("3", MEALS)) for t in texts]


def test_health_needs_no_token(client):
    assert TestClient(main.app).get("/health").json()["status"] == "ok"


def test_wrong_token_is_refused(client):
    r = TestClient(main.app, headers={"X-ML-Token": "nope"}).post("/classify/predict", json={"model_key": "company-1", "text": "x"})
    assert r.status_code == 401


def test_predict_before_training_is_404(client):
    r = client.post("/classify/predict", json={"model_key": "company-1", "text": "toner"})
    assert r.status_code == 404 and r.json()["detail"]["code"] == "MODEL_NOT_TRAINED"


def test_not_enough_data_is_422(client):
    r = client.post("/classify/train", json={"model_key": "company-1", "samples": samples()[:6]})
    assert r.status_code == 422 and r.json()["detail"]["code"] == "NOT_ENOUGH_DATA"


def test_train_then_predict(client):
    r = client.post("/classify/train", json={"model_key": "company-1", "samples": samples()})
    assert r.status_code == 200
    meta = r.json()["data"]
    assert meta["samples"] == 24 and meta["labels"] == {"1": 8, "2": 8, "3": 8}
    assert 0 <= meta["accuracy"] <= 1

    p = client.post("/classify/predict", json={"model_key": "company-1", "text": "toner for the printer"}).json()["data"]
    assert p["label"] == "1" and p["known_words"] > 0
    assert len(p["alternatives"]) == 2

    assert client.get("/classify/status/company-1").json()["data"]["samples"] == 24


def test_bad_model_key_is_rejected(client):
    r = client.post("/classify/predict", json={"model_key": "../etc", "text": "x"})
    assert r.status_code == 422
