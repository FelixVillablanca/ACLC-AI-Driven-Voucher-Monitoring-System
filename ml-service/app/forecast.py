"""
Utilization Forecasting: how much will a department (or the whole company) spend in the coming months?

Linear Regression (supervised learning on a time series): the months are numbered 0, 1, 2 … and the model
learns the straight line  spend = intercept + slope × month  that is closest to every past month (least squares).
Continuing the line gives the next months. Around each prediction there is an 80% PREDICTION INTERVAL: spending
should land inside it about 4 times out of 5 if the trend continues; a wide range = low confidence.
R² says how well the line follows the past (1 = perfectly, 0 = not at all).

Stateless: a monthly series is tiny, so each request fits its own models (nothing is saved).
The same formulas as Laravel's fallback (backend/app/Domain/AI/Forecasting/LinearTrend.php).
"""

from __future__ import annotations

import math

import numpy as np
from sklearn.linear_model import LinearRegression

MIN_MONTHS = 3
Z_80 = 1.2816  # 80% of a normal distribution lies within ±1.2816 standard deviations


def forecast(values: list[float], horizon: int) -> dict | None:
    """values = one total per finished month, oldest first. Returns this month (index n) + `horizon` more."""
    y = np.asarray(values, dtype=float)
    n = len(y)
    if n < MIN_MONTHS:
        return None

    x = np.arange(n, dtype=float).reshape(-1, 1)
    model = LinearRegression().fit(x, y)
    fitted = model.predict(x)

    sse = float(np.sum((y - fitted) ** 2))
    sst = float(np.sum((y - y.mean()) ** 2))
    r2 = max(0.0, 1 - sse / sst) if sst > 0 else (1.0 if sse == 0 else 0.0)
    std_error = math.sqrt(sse / (n - 2)) if n > 2 else 0.0
    mean_x = (n - 1) / 2
    sxx = float(np.sum((x.ravel() - mean_x) ** 2))

    points = []
    for k in range(horizon + 1):
        at = n + k
        raw = float(model.predict(np.array([[at]], dtype=float))[0])
        half = Z_80 * std_error * math.sqrt(1 + 1 / n + (at - mean_x) ** 2 / sxx)
        value = max(0.0, raw)
        confidence = max(0.0, min(1.0, 1 - half / value)) if value > 0 else 0.0
        points.append(
            {
                "value": round(value, 2),
                "lower": round(max(0.0, raw - half), 2),
                "upper": round(max(0.0, raw + half), 2),
                "confidence": round(confidence, 4),
            }
        )

    return {
        "slope": round(float(model.coef_[0]), 2),
        "intercept": round(float(model.intercept_), 2),
        "r_squared": round(r2, 4),
        "months_used": n,
        "points": points,
    }
