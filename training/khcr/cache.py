"""Preprocess the whole dataset once and keep the arrays on disk.

The cache key is a hash of ``preprocess.json``, so changing any parameter
(size, binarize, margins...) builds a separate cache.

    python -m khcr.cache            # uses configs/default.yaml
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
from concurrent.futures import ProcessPoolExecutor
from dataclasses import dataclass
from pathlib import Path

import numpy as np

from khcr.config import load_config
from khcr.data import scan
from khcr.paths import TRAINING_DIR, dataset_dir
from khcr.preprocess import PreprocessConfig, preprocess

CACHE_DIR = TRAINING_DIR / "cache"


@dataclass
class Cache:
    directory: Path
    paths: list[str]
    images: np.ndarray  # float32 [count, N, N] (memory-mapped)
    blank: set[str]

    def index(self) -> dict[str, int]:
        return {p: i for i, p in enumerate(self.paths)}

    def select(self, paths: list[str], drop_blank: bool = True) -> tuple[np.ndarray, np.ndarray, list[str]]:
        """Arrays and integer labels (sorted folder order) for the given relative paths."""
        lookup = self.index()
        kept = [p for p in paths if not (drop_blank and p in self.blank)]
        missing = [p for p in kept if p not in lookup]
        if missing:
            raise KeyError(f"{len(missing)} split paths are not in the cache, e.g. {missing[:3]}")
        rows = np.array([lookup[p] for p in kept], dtype=np.int64)
        labels = np.array([int(p.split("/", 1)[0]) - 1 for p in kept], dtype=np.int64)
        return np.asarray(self.images[rows]), labels, kept


def cache_key(config: PreprocessConfig, root: Path) -> str:
    payload = json.dumps({"preprocess": config.describe(), "root": str(root.resolve())}, sort_keys=True)
    return hashlib.sha256(payload.encode()).hexdigest()[:12]


def _work(args: tuple[str, str, dict]) -> tuple[np.ndarray, bool]:
    root, rel, params = args
    result = preprocess(Path(root) / rel, PreprocessConfig.from_dict(params))
    return result.array, result.blank


def build(root: Path, config: PreprocessConfig, workers: int | None = None) -> Cache:
    directory = CACHE_DIR / f"n{config.size}-{'bin' if config.binarize else 'gray'}-{cache_key(config, root)}"
    if (directory / "done").exists():
        return open_cache(directory)
    directory.mkdir(parents=True, exist_ok=True)
    records, _ = scan(root)
    paths = [r.path for r in sorted(records)]
    images = np.lib.format.open_memmap(directory / "images.npy", mode="w+", dtype=np.float32, shape=(len(paths), config.size, config.size))
    blank = []
    params = config.__dict__
    with ProcessPoolExecutor(max_workers=workers or os.cpu_count()) as pool:
        jobs = ((str(root), p, params) for p in paths)
        for i, (array, is_blank) in enumerate(pool.map(_work, jobs, chunksize=64)):
            images[i] = array
            if is_blank:
                blank.append(paths[i])
            if i % 5000 == 0:
                print(f"  {i}/{len(paths)}", flush=True)
    images.flush()
    (directory / "paths.txt").write_text("".join(f"{p}\n" for p in paths))
    (directory / "blank.txt").write_text("".join(f"{p}\n" for p in blank))
    (directory / "preprocess.json").write_text(json.dumps(config.describe(), indent=2))
    (directory / "done").write_text(str(root))
    return open_cache(directory)


def open_cache(directory: Path) -> Cache:
    return Cache(
        directory=directory,
        paths=(directory / "paths.txt").read_text().splitlines(),
        images=np.load(directory / "images.npy", mmap_mode="r"),
        blank=set((directory / "blank.txt").read_text().splitlines()),
    )


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--config", default=None)
    parser.add_argument("--size", type=int, default=None)
    parser.add_argument("--binarize", choices=["true", "false"], default=None)
    args = parser.parse_args()
    config = load_config(args.config)
    params = dict(config["preprocess"])
    if args.size:
        params["size"] = args.size
    if args.binarize:
        params["binarize"] = args.binarize == "true"
    cache = build(dataset_dir(config["data"].get("dir")), PreprocessConfig.from_dict(params))
    print(f"{cache.directory}: {len(cache.paths)} images, {len(cache.blank)} blank")


if __name__ == "__main__":
    main()
