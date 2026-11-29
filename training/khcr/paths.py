"""Repository paths, resolved from this file so commands work from any directory."""

from __future__ import annotations

import os
from pathlib import Path

TRAINING_DIR = Path(__file__).resolve().parent.parent
REPO_ROOT = TRAINING_DIR.parent
MODELS_DIR = REPO_ROOT / "public" / "models"
GOLDEN_DIR = REPO_ROOT / "shared" / "golden"
SPLITS_DIR = TRAINING_DIR / "splits"
DATA_DIR = TRAINING_DIR / "data"
RUNS_DIR = TRAINING_DIR / "runs"
CONFIG_PATH = TRAINING_DIR / "configs" / "default.yaml"


def dataset_dir(configured: str | None = None) -> Path:
    """``KHCR_DATA_DIR`` wins, then the config value, then ``training/data/KHCR``."""
    value = os.environ.get("KHCR_DATA_DIR") or configured
    return Path(value).expanduser() if value else DATA_DIR / "KHCR"
