"""Evaluate a trained run on its frozen test split, and the old model as a baseline.

    python -m khcr.evaluate --run runs/writer-n64-bin
    python -m khcr.evaluate --run runs/writer-n64-bin --baseline ~/py/khcr/"new classification w/20/HCR_20Epoch_LargerFilters_07_april.h5" --baseline-data ~/py/khcr/KHCR

Writes ``<run>/eval/``: metrics.json, confusion.csv, confusion.png.
"""

from __future__ import annotations

import argparse
import csv
import json
from pathlib import Path
from typing import Any

import numpy as np
import yaml
from sklearn.metrics import confusion_matrix, precision_recall_fscore_support

from khcr.cache import build
from khcr.labels import build_labels
from khcr.model import NUM_CLASSES
from khcr.paths import dataset_dir
from khcr.preprocess import PreprocessConfig
from khcr.train import split_paths, topk_accuracy

LABELS = build_labels()
CLASS_IDS = [entry["class"] for entry in LABELS]


def metrics_for(logits: np.ndarray, labels: np.ndarray) -> dict[str, Any]:
    predicted = logits.argmax(axis=1)
    precision, recall, f1, support = precision_recall_fscore_support(
        labels, predicted, labels=list(range(NUM_CLASSES)), zero_division=0
    )
    matrix = confusion_matrix(labels, predicted, labels=list(range(NUM_CLASSES)))
    pairs = []
    for a in range(NUM_CLASSES):
        for b in range(a + 1, NUM_CLASSES):
            if matrix[a, b] + matrix[b, a]:
                pairs.append({
                    "classes": [CLASS_IDS[a], CLASS_IDS[b]],
                    "letters": [LABELS[a]["letter"], LABELS[b]["letter"]],
                    "errors": int(matrix[a, b] + matrix[b, a]),
                    f"{CLASS_IDS[a]}_as_{CLASS_IDS[b]}": int(matrix[a, b]),
                    f"{CLASS_IDS[b]}_as_{CLASS_IDS[a]}": int(matrix[b, a]),
                })
    pairs.sort(key=lambda p: (-p["errors"], p["classes"]))
    present = support > 0
    return {
        "images": int(len(labels)),
        "top1": topk_accuracy(logits, labels, 1),
        "top3": topk_accuracy(logits, labels, 3),
        "macro_f1": float(f1[present].mean()),
        "per_class": [
            {"class": CLASS_IDS[i], "letter": LABELS[i]["letter"], "precision": float(precision[i]), "recall": float(recall[i]), "f1": float(f1[i]), "support": int(support[i])}
            for i in range(NUM_CLASSES)
        ],
        "most_confused_pairs": pairs[:15],
        "_confusion": matrix,
    }


def write_confusion(matrix: np.ndarray, directory: Path, title: str) -> None:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    with (directory / "confusion.csv").open("w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        writer.writerow(["true\\pred", *CLASS_IDS])
        for class_id, row in zip(CLASS_IDS, matrix):
            writer.writerow([class_id, *row.tolist()])

    normalised = matrix / np.maximum(matrix.sum(axis=1, keepdims=True), 1)
    fig, ax = plt.subplots(figsize=(11, 10))
    image = ax.imshow(normalised, cmap="Blues", vmin=0, vmax=1)
    ax.set_xticks(range(NUM_CLASSES), CLASS_IDS, rotation=90, fontsize=7)
    ax.set_yticks(range(NUM_CLASSES), CLASS_IDS, fontsize=7)
    ax.set_xlabel("predicted class")
    ax.set_ylabel("true class")
    ax.set_title(title)
    for (i, j), count in np.ndenumerate(matrix):
        if count and i != j:
            ax.text(j, i, str(count), ha="center", va="center", fontsize=5, color="crimson")
    fig.colorbar(image, ax=ax, fraction=0.046, label="share of true class")
    fig.tight_layout()
    fig.savefig(directory / "confusion.png", dpi=150)
    plt.close(fig)


def evaluate_run(run_dir: Path) -> dict[str, Any]:
    import keras

    config = yaml.safe_load((run_dir / "config.yaml").read_text())
    root = dataset_dir(config["data"].get("dir"))
    cache = build(root, PreprocessConfig.from_dict(config["preprocess"]))
    paths = split_paths(config["run"]["split"], cache, root)
    x, y, kept = cache.select(paths["test"])
    model = keras.models.load_model(run_dir / "best.keras")
    logits = model.predict(x[..., None], batch_size=512, verbose=0)
    result = metrics_for(logits, y)
    result["blank_dropped"] = len(paths["test"]) - len(kept)
    result["test_files"] = kept
    return result


def evaluate_baseline(h5_path: Path, data_root: Path, test_paths: list[str]) -> dict[str, Any]:
    """Old Keras 2 model: 180x180 RGB, its own resize, raw 0-255 input (it rescales internally).

    It was trained on a random 80/20 split (``image_dataset_from_directory``, seed 123),
    so most writer-split test images were in its training data. The subset it did not
    train on is rebuilt with the same function and seed, and reported separately.
    """
    import tensorflow as tf
    import tf_keras

    model = tf_keras.models.load_model(h5_path)
    validation = tf_keras.utils.image_dataset_from_directory(
        str(data_root), validation_split=0.2, subset="validation", seed=123, image_size=(180, 180), batch_size=32
    )
    held_out = {str(Path(p).relative_to(data_root)) for p in validation.file_paths}

    def load(rel: str) -> np.ndarray:
        raw = tf.io.read_file(str(data_root / rel))
        image = tf.io.decode_image(raw, channels=3, expand_animations=False)
        return tf.image.resize(image, (180, 180), method="bilinear").numpy()

    labels = np.array([int(p.split("/", 1)[0]) - 1 for p in test_paths])
    logits = np.concatenate([
        model.predict(np.stack([load(p) for p in test_paths[i : i + 256]]), verbose=0)
        for i in range(0, len(test_paths), 256)
    ])
    unseen = np.array([p in held_out for p in test_paths])
    full = metrics_for(logits, labels)
    clean = metrics_for(logits[unseen], labels[unseen])
    return {
        "model": str(h5_path.name),
        "note": "Trained on a random split; 'all_test' includes images it was trained on. 'unseen_test' is the part of the test split in its own validation subset (rebuilt with image_dataset_from_directory, seed 123, on the current files).",
        "all_test": {k: v for k, v in full.items() if not k.startswith("_")},
        "unseen_test": {k: v for k, v in clean.items() if not k.startswith("_")},
        "unseen_share": float(unseen.mean()),
    }


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--run", required=True, type=Path)
    parser.add_argument("--baseline", type=Path)
    parser.add_argument("--baseline-data", type=Path, help="dataset copy the old model was trained on")
    args = parser.parse_args()

    # Evaluate on the CPU: tensorflow-metal 1.2.0 computes the legacy (tf_keras) baseline
    # model wrongly on the Apple GPU (2% vs 98% accuracy on the same images).
    import tensorflow as tf

    tf.config.set_visible_devices([], "GPU")

    out = args.run / "eval"
    out.mkdir(exist_ok=True)
    result = evaluate_run(args.run)
    write_confusion(result.pop("_confusion"), out, f"{args.run.name}: test confusion")
    test_files = result.pop("test_files")
    metrics: dict[str, Any] = {"run": args.run.name, "test": result}

    if args.baseline:
        try:
            # The old model is scored on the same files; only those present in its dataset copy.
            root = args.baseline_data or dataset_dir(None)
            present = [p for p in test_files if (root / p).exists()]
            metrics["baseline"] = evaluate_baseline(args.baseline.expanduser(), root.expanduser(), present)
            metrics["baseline"]["files_scored"] = len(present)
        except Exception as error:  # reported, never estimated
            metrics["baseline"] = {"model": args.baseline.name, "error": f"{type(error).__name__}: {error}"}

    (out / "metrics.json").write_text(json.dumps(metrics, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    print(json.dumps({"test": {k: metrics["test"][k] for k in ("images", "top1", "top3", "macro_f1")}, "baseline": {k: v for k, v in metrics.get("baseline", {}).items() if k in ("error", "unseen_share")}}, indent=2))


if __name__ == "__main__":
    main()
