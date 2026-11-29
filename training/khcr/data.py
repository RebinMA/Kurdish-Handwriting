"""Dataset scanning, counting and frozen splits.

The class label always comes from the folder name. The form set (writer group)
comes from the file name ``<letter>_<set>_<position>.jpg``. The parser accepts
the irregular names found in the published files (extra underscores, stray
spaces, ``13_08257.jpg``) and records every irregularity in the report.

Usage::

    python -m khcr.data download            # Mendeley Data v3 into training/data/
    python -m khcr.data splits              # write splits/*.txt and splits/report.json
"""

from __future__ import annotations

import argparse
import hashlib
import itertools
import json
import re
import shutil
import urllib.request
import zipfile
from collections import Counter, defaultdict
from dataclasses import dataclass
from pathlib import Path

from sklearn.model_selection import train_test_split

from khcr.config import load_config
from khcr.paths import DATA_DIR, SPLITS_DIR, TRAINING_DIR, dataset_dir

FILENAME = re.compile(r"^(\d{2})_+(\d{2})_*(\d+)\.jpg$", re.IGNORECASE)

# Mendeley Data, "An extensive dataset of handwritten central Kurdish isolated
# characters", version 3 (doi:10.17632/f8z9jts5nb.3), CC BY 4.0.
DATASET_URL = (
    "https://data.mendeley.com/public-files/datasets/f8z9jts5nb/files/"
    "1b12f3cf-2da5-4f9d-8c5b-4b47ab23e674/file_downloaded"
)
DATASET_SHA256 = "2f63ae6dec21d6054c533563b58247bdcc0f59e9861c58a0ac0b31ef6c5c8b55"


@dataclass(frozen=True, order=True)
class Record:
    path: str  # relative to the dataset root, e.g. "02/02_01_94.jpg"
    class_id: str
    form_set: str
    position: int
    letter_prefix: str


def parse_name(name: str) -> tuple[str, str, int] | None:
    """Return (letter prefix, form set, position) or None when unparseable."""
    match = FILENAME.match(name.replace(" ", ""))
    if not match:
        return None
    return match[1], match[2], int(match[3])


def scan(root: Path) -> tuple[list[Record], dict[str, list[str]]]:
    """List every image under ``root/<class>/``; return records and irregularities."""
    records: list[Record] = []
    issues: dict[str, list[str]] = defaultdict(list)
    class_dirs = sorted(p for p in root.iterdir() if p.is_dir() and re.fullmatch(r"\d{2}", p.name))
    if len(class_dirs) != 35:
        raise ValueError(f"expected 35 class folders in {root}, found {len(class_dirs)}")
    for class_dir in class_dirs:
        for file in sorted(class_dir.iterdir()):
            if file.suffix.lower() != ".jpg":
                continue
            rel = f"{class_dir.name}/{file.name}"
            parsed = parse_name(file.name)
            if parsed is None:
                issues["unparseable"].append(rel)
                continue
            prefix, form_set, position = parsed
            if file.name != f"{prefix}_{form_set}_{position:02d}.jpg" and file.name != f"{prefix}_{form_set}_{position}.jpg":
                issues["irregular_name"].append(rel)
            if prefix != class_dir.name:
                issues["prefix_differs_from_folder"].append(rel)
            records.append(Record(rel, class_dir.name, form_set, position, prefix))
    return records, dict(issues)


def count_matrix(records: list[Record]) -> dict[str, dict[str, int]]:
    """{class_id: {form_set: count}} for every class and set seen."""
    sets = sorted({r.form_set for r in records})
    matrix: dict[str, dict[str, int]] = {}
    for class_id in sorted({r.class_id for r in records}):
        counts = Counter(r.form_set for r in records if r.class_id == class_id)
        matrix[class_id] = {s: counts.get(s, 0) for s in sets}
    return matrix


def writer_split(
    records: list[Record], train_sets: list[str], val_sets: list[str], test_sets: list[str]
) -> dict[str, list[Record]]:
    groups = {"train": set(train_sets), "val": set(val_sets), "test": set(test_sets)}
    for (a, sa), (b, sb) in itertools.combinations(groups.items(), 2):
        if sa & sb:
            raise ValueError(f"form sets {sorted(sa & sb)} are in both {a} and {b}")
    split: dict[str, list[Record]] = {name: [] for name in groups}
    unassigned = sorted({r.form_set for r in records} - set().union(*groups.values()))
    if unassigned:
        raise ValueError(f"form sets {unassigned} are not assigned to any split")
    for record in records:
        for name, sets in groups.items():
            if record.form_set in sets:
                split[name].append(record)
    return split


def random_split(records: list[Record], test_fraction: float, val_fraction: float, seed: int) -> dict[str, list[Record]]:
    """Stratified random split. Not writer-independent: only for comparison with the published 96%."""
    labels = [r.class_id for r in records]
    rest, test = train_test_split(records, test_size=test_fraction, stratify=labels, random_state=seed)
    train, val = train_test_split(rest, test_size=val_fraction, stratify=[r.class_id for r in rest], random_state=seed)
    return {"train": sorted(train), "val": sorted(val), "test": sorted(test)}


def coverage(matrix: dict[str, dict[str, int]], sets: tuple[str, ...]) -> int:
    """Number of classes with at least one image in ``sets``."""
    return sum(1 for counts in matrix.values() if any(counts.get(s, 0) for s in sets))


def pairings(items: list[str]) -> list[list[tuple[str, str]]]:
    if not items:
        return [[]]
    first, rest = items[0], items[1:]
    result = []
    for i, partner in enumerate(rest):
        for tail in pairings(rest[:i] + rest[i + 1 :]):
            result.append([(first, partner), *tail])
    return result


def choose_cv_folds(matrix: dict[str, dict[str, int]]) -> list[dict[str, list[str]]]:
    """Pair the form sets into test folds that each cover as many classes as possible.

    Score: maximise the worst fold's class coverage, then the total coverage;
    ties go to the lexicographically smallest pairing. Each fold's validation
    set is the remaining set that covers the most classes (lowest number on ties).
    """
    sets = sorted({s for counts in matrix.values() for s in counts})
    if len(sets) % 2:
        raise ValueError("cross-validation needs an even number of form sets")
    best = max(
        pairings(sets),
        key=lambda pairs: (
            min(coverage(matrix, p) for p in pairs),
            sum(coverage(matrix, p) for p in pairs),
            [tuple(-int(s) for s in p) for p in pairs],
        ),
    )
    folds = []
    for pair in best:
        remaining = [s for s in sets if s not in pair]
        val = max(remaining, key=lambda s: (coverage(matrix, (s,)), -int(s)))
        folds.append({"test": list(pair), "val": [val], "train": [s for s in remaining if s != val]})
    return folds


def write_split(directory: Path, prefix: str, split: dict[str, list[Record]]) -> None:
    directory.mkdir(parents=True, exist_ok=True)
    for name, records in split.items():
        (directory / f"{prefix}{name}.txt").write_text("".join(f"{r.path}\n" for r in sorted(records)))


def read_split(path: Path) -> list[str]:
    return [line for line in path.read_text().splitlines() if line]


def class_of(path: str) -> str:
    return path.split("/", 1)[0]


def download(target: Path = DATA_DIR) -> Path:
    """Download and verify Mendeley Data v3, extract to ``target/KHCR``."""
    target.mkdir(parents=True, exist_ok=True)
    archive = target / "download" / "khcr_v3.zip"
    archive.parent.mkdir(parents=True, exist_ok=True)
    digest = hashlib.sha256(archive.read_bytes()).hexdigest() if archive.exists() else ""
    if digest != DATASET_SHA256:
        # Mendeley can be slow; resume a partial file with an HTTP Range request.
        offset = archive.stat().st_size if archive.exists() else 0
        print(f"downloading {DATASET_URL} (from byte {offset})")
        request = urllib.request.Request(DATASET_URL, headers={"Range": f"bytes={offset}-"} if offset else {})
        with urllib.request.urlopen(request) as response, archive.open("ab" if response.status == 206 else "wb") as out:
            shutil.copyfileobj(response, out)
        digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    if digest != DATASET_SHA256:
        raise ValueError(f"checksum mismatch for {archive}: {digest}")
    destination = target / "KHCR"
    with zipfile.ZipFile(archive) as zf:
        members = [m for m in zf.namelist() if m.lower().endswith(".jpg") and "__MACOSX" not in m]
        for member in members:
            parts = Path(member).parts
            class_dir = next((p for p in reversed(parts[:-1]) if re.fullmatch(r"\d{2}", p)), None)
            if class_dir is None:
                continue
            out = destination / class_dir / parts[-1]
            out.parent.mkdir(parents=True, exist_ok=True)
            with zf.open(member) as src, out.open("wb") as dst:
                shutil.copyfileobj(src, dst)
    print(f"extracted to {destination}")
    return destination


def build_splits(config: dict) -> dict:
    root = dataset_dir(config["data"].get("dir"))
    records, issues = scan(root)
    matrix = count_matrix(records)
    split_cfg = config["split"]

    writer = writer_split(records, split_cfg["train_sets"], split_cfg["val_sets"], split_cfg["test_sets"])
    write_split(SPLITS_DIR, "", writer)
    rand = random_split(records, split_cfg["random"]["test_fraction"], split_cfg["random"]["val_fraction"], config["seed"])
    write_split(SPLITS_DIR, "random_", rand)

    report = {
        "dataset_dir": str(root.resolve().relative_to(TRAINING_DIR)) if root.resolve().is_relative_to(TRAINING_DIR) else "KHCR_DATA_DIR",
        "total_images": len(records),
        "per_class": {c: sum(v.values()) for c, v in matrix.items()},
        "per_set": {s: sum(v[s] for v in matrix.values()) for s in next(iter(matrix.values()))},
        "class_by_set": matrix,
        "issues": {k: {"count": len(v), "examples": v[:10]} for k, v in issues.items()},
        "writer_split": {
            name: {
                "sets": split_cfg[f"{name}_sets"],
                "images": len(rs),
                "classes_present": len({r.class_id for r in rs}),
                "classes_missing": sorted(set(matrix) - {r.class_id for r in rs}),
            }
            for name, rs in writer.items()
        },
        "random_split": {name: len(rs) for name, rs in rand.items()},
        "cv_folds": [
            {**fold, "test_classes_missing": sorted(c for c, v in matrix.items() if not any(v.get(s) for s in fold["test"]))}
            for fold in choose_cv_folds(matrix)
        ],
    }
    (SPLITS_DIR / "report.json").write_text(json.dumps(report, indent=2) + "\n")
    return report


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=["download", "splits"])
    parser.add_argument("--config", default=None)
    args = parser.parse_args()
    if args.command == "download":
        download()
        return
    report = build_splits(load_config(args.config))
    print(json.dumps({k: report[k] for k in ("total_images", "writer_split", "random_split", "cv_folds", "issues")}, indent=2))


if __name__ == "__main__":
    main()
