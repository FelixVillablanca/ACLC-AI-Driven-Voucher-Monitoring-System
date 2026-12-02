"""Checks the forecast endpoint against hand-worked numbers."""

import pytest
from fastapi.testclient import TestClient

from app import main


@pytest.fixture()
def client(monkeypatch):
    monkeypatch.setenv("ML_SERVICE_TOKEN", "secret")
    return TestClient(main.app, headers={"X-ML-Token": "secret"})


def test_a_perfect_line_is_continued_exactly(client):
    r = client.post("/forecast", json={"series": [{"key": "company", "values": [100, 200, 300, 400]}], "horizon": 2})
    f = r.json()["data"][0]["forecast"]
    assert f["slope"] == 100 and f["r_squared"] == 1.0 and f["months_used"] == 4
    assert [p["value"] for p in f["points"]] == [500, 600, 700]
    assert f["points"][0]["lower"] == f["points"][0]["upper"] == 500  # no scatter = no range
    assert f["points"][0]["confidence"] == 1.0


def test_noisy_months_give_a_range_and_lower_confidence(client):
    f = client.post("/forecast", json={"series": [{"key": "d1", "values": [100, 300, 150, 350, 200]}]}).json()["data"][0]["forecast"]
    p = f["points"][0]
    assert p["lower"] < p["value"] < p["upper"]
    assert 0 <= p["confidence"] < 1 and 0 <= f["r_squared"] < 1


def test_too_few_months_is_null_and_never_negative(client):
    data = client.post("/forecast", json={"series": [{"key": "a", "values": [10, 20]}, {"key": "b", "values": [300, 200, 100]}], "horizon": 3}).json()["data"]
    assert data[0]["forecast"] is None
    assert all(p["value"] >= 0 and p["lower"] >= 0 for p in data[1]["forecast"]["points"])
