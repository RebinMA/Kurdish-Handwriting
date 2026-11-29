"""Load ``configs/default.yaml``; every training setting lives there."""

from __future__ import annotations

from pathlib import Path
from typing import Any

import yaml

from khcr.paths import CONFIG_PATH


def load_config(path: str | Path | None = None) -> dict[str, Any]:
    with Path(path or CONFIG_PATH).open(encoding="utf-8") as handle:
        return yaml.safe_load(handle)
