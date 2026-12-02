"""
ADVMS ML service (Phase 5): the machine-learning part of the system, as a small web service.
Laravel calls it over HTTP (with a timeout); if it's down, vouchers still work and say "not available".

  GET  /health                              alive? (no token needed; System health asks every minute)
  POST /classify/train      {model_key, samples: [{text, label}]}    -> what was learned + accuracy
  POST /classify/predict    {model_key, text}                        -> {label, confidence, alternatives}
  GET  /classify/status/{model_key}                                  -> when trained, how many vouchers
  POST /anomaly/train       {model_key, rows: [{feature: number}]}   -> how many vouchers it learned from
  POST /anomaly/score       {model_key, rows: [{feature: number}]}   -> [{percentile, raw, drivers}]
  GET  /anomaly/status/{model_key}
  POST /forecast            {series: [{key, values: [monthly totals]}], horizon} -> line + next months

Run (from ml-service):  .venv\\Scripts\\python -m uvicorn app.main:app --host 127.0.0.1 --port 8001
Settings (environment): ML_SERVICE_TOKEN (shared secret with Laravel), ML_MODELS_DIR (default ./models)
"""

from __future__ import annotations

import hmac
import os
from pathlib import Path

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

from . import anomaly, classifier, forecast
from .storage import KEY_PATTERN, ModelStore

VERSION = "1.0.0"

store = ModelStore(Path(os.environ.get("ML_MODELS_DIR", Path(__file__).resolve().parent.parent / "models")))

app = FastAPI(title="ADVMS ML service", version=VERSION, docs_url=None, redoc_url=None, openapi_url=None)


def require_token(x_ml_token: str | None = Header(default=None)) -> None:
    """Only Laravel may call it: the same secret on both sides (empty = local development without one)."""
    expected = os.environ.get("ML_SERVICE_TOKEN", "")
    if expected and not hmac.compare_digest(expected, x_ml_token or ""):
        raise HTTPException(status_code=401, detail={"code": "BAD_TOKEN", "message": "Missing or wrong ML token."})


ModelKey = Field(pattern=KEY_PATTERN.pattern)


class Sample(BaseModel):
    text: str = Field(max_length=5000)
    label: str = Field(min_length=1, max_length=64)


class TrainRequest(BaseModel):
    model_key: str = ModelKey
    samples: list[Sample] = Field(max_length=50000)


class PredictRequest(BaseModel):
    model_key: str = ModelKey
    text: str = Field(min_length=1, max_length=5000)


@app.get("/health")
def health() -> dict:
    return {
        "status": "ok",
        "version": VERSION,
        "models": {"classifier": store.count(classifier.KIND), "anomaly": store.count(anomaly.KIND)},
    }


@app.post("/classify/train", dependencies=[Depends(require_token)])
def classify_train(body: TrainRequest) -> dict:
    try:
        meta = classifier.train(store, body.model_key, [(s.text, s.label) for s in body.samples])
    except classifier.NotEnoughData as e:
        raise HTTPException(status_code=422, detail={"code": "NOT_ENOUGH_DATA", "message": str(e)})
    return {"data": meta}


@app.post("/classify/predict", dependencies=[Depends(require_token)])
def classify_predict(body: PredictRequest) -> dict:
    result = classifier.predict(store, body.model_key, body.text)
    if result is None:
        raise HTTPException(status_code=404, detail={"code": "MODEL_NOT_TRAINED", "message": "No model for this company yet."})
    return {"data": result}


@app.get("/classify/status/{model_key}", dependencies=[Depends(require_token)])
def classify_status(model_key: str) -> dict:
    if not KEY_PATTERN.match(model_key):
        raise HTTPException(status_code=422, detail={"code": "BAD_KEY", "message": "Invalid model key."})
    meta = classifier.status(store, model_key)
    if meta is None:
        raise HTTPException(status_code=404, detail={"code": "MODEL_NOT_TRAINED", "message": "No model for this company yet."})
    return {"data": meta}


class AnomalyRows(BaseModel):
    model_key: str = ModelKey
    rows: list[dict[str, float]] = Field(min_length=1, max_length=50000)


def _not_trained() -> HTTPException:
    return HTTPException(status_code=404, detail={"code": "MODEL_NOT_TRAINED", "message": "No model for this company yet."})


@app.post("/anomaly/train", dependencies=[Depends(require_token)])
def anomaly_train(body: AnomalyRows) -> dict:
    try:
        meta = anomaly.train(store, body.model_key, body.rows)
    except anomaly.NotEnoughData as e:
        raise HTTPException(status_code=422, detail={"code": "NOT_ENOUGH_DATA", "message": str(e)})
    return {"data": meta}


@app.post("/anomaly/score", dependencies=[Depends(require_token)])
def anomaly_score(body: AnomalyRows) -> dict:
    answers = anomaly.score(store, body.model_key, body.rows)
    if answers is None:
        raise _not_trained()
    return {"data": answers}


@app.get("/anomaly/status/{model_key}", dependencies=[Depends(require_token)])
def anomaly_status(model_key: str) -> dict:
    if not KEY_PATTERN.match(model_key):
        raise HTTPException(status_code=422, detail={"code": "BAD_KEY", "message": "Invalid model key."})
    meta = anomaly.status(store, model_key)
    if meta is None:
        raise _not_trained()
    return {"data": meta}


class Series(BaseModel):
    key: str = Field(max_length=64)
    values: list[float] = Field(max_length=120)


class ForecastRequest(BaseModel):
    series: list[Series] = Field(max_length=1000)
    horizon: int = Field(default=3, ge=0, le=12)


@app.post("/forecast", dependencies=[Depends(require_token)])
def forecast_series(body: ForecastRequest) -> dict:
    """One answer per series (null = fewer than 3 months: no forecast)."""
    return {"data": [{"key": s.key, "forecast": forecast.forecast(s.values, body.horizon)} for s in body.series]}
