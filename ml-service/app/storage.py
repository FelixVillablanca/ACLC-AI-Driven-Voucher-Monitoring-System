"""Where trained models live: one joblib file per kind + company, e.g. models/classifier/company-3.joblib."""

from __future__ import annotations

import os
import re
import tempfile
import threading
from pathlib import Path
from typing import Any

import joblib

# A model key becomes part of a file name, so only safe characters (no "../").
KEY_PATTERN = re.compile(r"^[a-z0-9][a-z0-9_-]{0,63}$")


class ModelStore:
    def __init__(self, root: Path):
        self.root = root
        self._cache: dict[tuple[str, str], tuple[float, Any]] = {}
        self._lock = threading.Lock()

    def path(self, kind: str, key: str) -> Path:
        if not KEY_PATTERN.match(key):
            raise ValueError("Invalid model key.")
        return self.root / kind / f"{key}.joblib"

    def save(self, kind: str, key: str, value: Any) -> None:
        target = self.path(kind, key)
        target.parent.mkdir(parents=True, exist_ok=True)
        # write to a temp file, then swap it in: a half-written model is never read
        fd, tmp = tempfile.mkstemp(dir=target.parent, suffix=".tmp")
        os.close(fd)
        joblib.dump(value, tmp)
        os.replace(tmp, target)
        with self._lock:
            self._cache.pop((kind, key), None)

    def load(self, kind: str, key: str) -> Any | None:
        target = self.path(kind, key)
        if not target.exists():
            return None
        mtime = target.stat().st_mtime
        with self._lock:
            hit = self._cache.get((kind, key))
            if hit and hit[0] == mtime:
                return hit[1]
        value = joblib.load(target)  # only files this service wrote itself
        with self._lock:
            self._cache[(kind, key)] = (mtime, value)
        return value

    def count(self, kind: str) -> int:
        folder = self.root / kind
        return len(list(folder.glob("*.joblib"))) if folder.exists() else 0
