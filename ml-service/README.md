# ADVMS ML service (Phase 5)

The machine-learning part of the system: a small Python web service (FastAPI + scikit-learn).
Laravel calls it over HTTP with a short timeout. If it's down, vouchers still work, just without AI suggestions.

| AI feature | Model | Status |
|---|---|---|
| Automatic Classification (category suggestion) | TF-IDF + Multinomial Naive Bayes, one per company | **Built 2026-11-30** |
| Anomaly Detection | Isolation Forest, one per company (plain rules for duplicates / budget beside it) | **Built 2026-11-30** |
| Utilization Forecasting | Linear Regression per monthly series (stateless; Laravel's identical LinearTrend is the fallback) | **Built 2026-11-30** |

## Install (once)

```powershell
cd ml-service
python -m venv .venv
.venv\Scripts\python -m pip install -r requirements.txt
```

`dev.ps1` then starts it automatically on `127.0.0.1:8001` as `[ml]`, passing it `ML_SERVICE_TOKEN` from `backend/.env`
(or `.env.testing` with `-Testing`). Restart `dev.ps1` after changing Python code.

Run it alone: `$env:ML_SERVICE_TOKEN = "<same as backend/.env>"; .venv\Scripts\python -m uvicorn app.main:app --host 127.0.0.1 --port 8001`

## Endpoints

| Call | What |
|---|---|
| `GET /health` | alive? (no token; System health asks it every minute) |
| `POST /classify/train {model_key, samples:[{text,label}]}` | learn a company's categories; 422 `NOT_ENOUGH_DATA` below 20 samples / 2 categories / 5 each |
| `POST /classify/predict {model_key, text}` | `{label, confidence, alternatives, known_words}`; 404 `MODEL_NOT_TRAINED` |
| `GET /classify/status/{model_key}` | when trained, on how many vouchers, accuracy |
| `POST /anomaly/train {model_key, rows:[{feature: number}]}` | learn what normal looks like; 422 below 30 rows |
| `POST /anomaly/score {model_key, rows}` | `[{percentile, raw, drivers:[{feature, z}]}]`; 404 `MODEL_NOT_TRAINED` |
| `GET /anomaly/status/{model_key}` | when trained, on how many vouchers |
| `POST /forecast {series:[{key, values}], horizon}` | per series: slope, R², months used, this month + `horizon` more with an 80% range; `null` below 3 months |

Every call except `/health` needs the header `X-ML-Token` (= `ML_SERVICE_TOKEN`). Models are saved in `models/` (not in git).
The service never reads the database: Laravel decides what it learns from (`Domain/AI/Classification/CategoryTrainingSet`).

## Train / test

- Train now: `php artisan ai:train [--company=ID] [--only=classifier|anomaly]` (backend). Also runs every night at 02:30.
- Python tests: `.venv\Scripts\python -m pytest -q` (ml-service). Laravel tests: `php artisan test --filter="CategorySuggestionTest|AnomalyModelTest"`.
