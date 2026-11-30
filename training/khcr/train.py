"""Train the compact CNN.

    python -m khcr.train --config configs/default.yaml                 # writer-group split
    python -m khcr.train --split random                                # optimistic random split
    python -m khcr.train --split fold1 ... fold5                       # one cross-validation fold
    python -m khcr.train --size 48 --binarize false --name n48-gray    # preprocessing sweep

Each run writes ``runs/<name>/``: the resolved config (seeds included),
``best.keras``, ``history.csv`` and ``summary.json``.
"""

from __future__ import annotations

import argparse
import copy
import json
import platform
import time
from pathlib import Path
from typing import Any

import keras
import numpy as np
import tensorflow as tf
import yaml

from khcr.augment import AugmentConfig, augment
from khcr.cache import Cache, build
from khcr.config import load_config
from khcr.data import choose_cv_folds, count_matrix, parse_name, read_split, scan
from khcr.model import NUM_CLASSES, build_model
from khcr.paths import RUNS_DIR, SPLITS_DIR, dataset_dir
from khcr.preprocess import PreprocessConfig


def resolve_config(args: argparse.Namespace) -> dict[str, Any]:
    config = copy.deepcopy(load_config(args.config))
    if args.size:
        config["preprocess"]["size"] = args.size
    if args.binarize:
        config["preprocess"]["binarize"] = args.binarize == "true"
    if args.epochs:
        config["train"]["epochs"] = args.epochs
    if args.seed is not None:
        config["seed"] = args.seed
    config["run"] = {"split": args.split}
    return config


def split_paths(split: str, cache: Cache, root: Path) -> dict[str, list[str]]:
    """File lists for the requested split. Writer and random splits come from the frozen files."""
    if split in ("writer", "random"):
        prefix = "" if split == "writer" else "random_"
        return {name: read_split(SPLITS_DIR / f"{prefix}{name}.txt") for name in ("train", "val", "test")}
    if split.startswith("fold"):
        records, _ = scan(root)
        fold = choose_cv_folds(count_matrix(records))[int(split[4:]) - 1]
        by_set: dict[str, list[str]] = {}
        for path in cache.paths:
            by_set.setdefault(parse_name(path.split("/", 1)[1])[1], []).append(path)
        return {name: sorted(p for s in fold[name] for p in by_set.get(s, [])) for name in ("train", "val", "test")}
    raise ValueError(f"unknown split {split!r}")


def balanced_weights(labels: np.ndarray) -> np.ndarray:
    """Per-class weights so every class contributes equally to the loss."""
    counts = np.bincount(labels, minlength=NUM_CLASSES).astype(np.float64)
    weights = np.where(counts > 0, len(labels) / (NUM_CLASSES * np.maximum(counts, 1)), 0.0)
    return weights.astype(np.float32)


def make_dataset(images, labels, batch_size, seed, train, augment_cfg=None, class_weights=None):
    images = images[..., None].astype(np.float32)
    onehot = keras.utils.to_categorical(labels, NUM_CLASSES).astype(np.float32)
    if not train:
        return tf.data.Dataset.from_tensor_slices((images, onehot)).batch(batch_size).prefetch(tf.data.AUTOTUNE)
    weights = class_weights[labels] if class_weights is not None else np.ones(len(labels), np.float32)
    data = tf.data.Dataset.from_tensor_slices((images, onehot, weights))
    data = data.shuffle(len(labels), seed=seed, reshuffle_each_iteration=True).batch(batch_size, drop_remainder=True)
    seeds = tf.data.Dataset.random(seed=seed).batch(2)
    data = tf.data.Dataset.zip((data, seeds)).map(
        lambda batch, s: (augment(batch[0], s, augment_cfg), batch[1], batch[2]), num_parallel_calls=tf.data.AUTOTUNE
    )
    return data.prefetch(tf.data.AUTOTUNE)


def topk_accuracy(logits: np.ndarray, labels: np.ndarray, k: int) -> float:
    top = np.argsort(-logits, axis=1)[:, :k]
    return float(np.mean(np.any(top == labels[:, None], axis=1)))


def train(config: dict[str, Any], name: str, score_test: bool = True) -> Path:
    seed = int(config["seed"])
    keras.utils.set_random_seed(seed)  # Python, NumPy and TensorFlow
    run_dir = RUNS_DIR / name
    run_dir.mkdir(parents=True, exist_ok=True)

    root = dataset_dir(config["data"].get("dir"))
    pre = PreprocessConfig.from_dict(config["preprocess"])
    cache = build(root, pre)
    paths = split_paths(config["run"]["split"], cache, root)
    arrays = {k: cache.select(v) for k, v in paths.items()}

    tcfg = config["train"]
    x_train, y_train, _ = arrays["train"]
    class_weights = balanced_weights(y_train) if tcfg.get("class_weight") == "balanced" else None
    train_ds = make_dataset(x_train, y_train, tcfg["batch_size"], seed, True, AugmentConfig.from_dict(config.get("augment", {})), class_weights)
    val_ds = make_dataset(*arrays["val"][:2], tcfg["batch_size"], seed, False)

    steps = len(y_train) // tcfg["batch_size"]
    warmup_epochs = min(tcfg["warmup_epochs"], tcfg["epochs"] - 1)
    schedule = keras.optimizers.schedules.CosineDecay(
        initial_learning_rate=tcfg["learning_rate"] * tcfg.get("warmup_start_factor", 0.1),
        decay_steps=steps * (tcfg["epochs"] - warmup_epochs),
        alpha=tcfg.get("min_lr_factor", 0.01),
        warmup_target=tcfg["learning_rate"],
        warmup_steps=steps * warmup_epochs,
    )
    model = build_model(pre.size, config["model"]["filters"], config["model"]["dropout"])
    model.compile(
        optimizer=keras.optimizers.AdamW(learning_rate=schedule, weight_decay=tcfg["weight_decay"]),
        loss=keras.losses.CategoricalCrossentropy(from_logits=True, label_smoothing=tcfg["label_smoothing"]),
        metrics=[keras.metrics.CategoricalAccuracy(name="acc"), keras.metrics.TopKCategoricalAccuracy(k=3, name="top3")],
    )

    resolved = {**config, "run": {**config["run"], "name": name, "seeds": {"global": seed, "shuffle": seed, "augment": seed}}}
    resolved["run"]["counts"] = {k: len(v[1]) for k, v in arrays.items()}
    resolved["run"]["blank_dropped"] = {k: len(paths[k]) - len(arrays[k][1]) for k in paths}
    resolved["run"]["environment"] = {"python": platform.python_version(), "tensorflow": tf.__version__, "keras": keras.__version__, "machine": platform.machine(), "devices": [d.device_type for d in tf.config.list_physical_devices()]}
    resolved["run"]["parameters"] = int(model.count_params())
    (run_dir / "config.yaml").write_text(yaml.safe_dump(resolved, sort_keys=False, allow_unicode=True))

    started = time.time()
    history = model.fit(
        train_ds,
        validation_data=val_ds,
        epochs=tcfg["epochs"],
        verbose=2,
        callbacks=[
            keras.callbacks.ModelCheckpoint(run_dir / "best.keras", monitor="val_loss", save_best_only=True),
            keras.callbacks.EarlyStopping(monitor="val_loss", patience=tcfg["early_stopping_patience"], restore_best_weights=True),
            keras.callbacks.CSVLogger(run_dir / "history.csv"),
        ],
    )

    best = keras.models.load_model(run_dir / "best.keras")
    summary: dict[str, Any] = {
        "name": name,
        "split": config["run"]["split"],
        "epochs_run": len(history.history["loss"]),
        "best_epoch": int(np.argmin(history.history["val_loss"])) + 1,
        "train_seconds": round(time.time() - started, 1),
        "parameters": int(model.count_params()),
        "preprocess": config["preprocess"],
    }
    for split_name in ("val", "test") if score_test else ("val",):
        x, y, _ = arrays[split_name]
        if len(y) == 0:
            continue
        logits = best.predict(x[..., None], batch_size=512, verbose=0)
        summary[split_name] = {"images": len(y), "top1": topk_accuracy(logits, y, 1), "top3": topk_accuracy(logits, y, 3)}
    (run_dir / "summary.json").write_text(json.dumps(summary, indent=2) + "\n")
    print(json.dumps(summary, indent=2))
    return run_dir


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--config", default=None)
    parser.add_argument("--split", default="writer", help="writer, random or fold1..fold5")
    parser.add_argument("--size", type=int)
    parser.add_argument("--binarize", choices=["true", "false"])
    parser.add_argument("--epochs", type=int)
    parser.add_argument("--seed", type=int)
    parser.add_argument("--name")
    parser.add_argument("--skip-test", action="store_true", help="do not score the test split (model selection runs)")
    args = parser.parse_args()
    config = resolve_config(args)
    pre = config["preprocess"]
    name = args.name or f"{args.split}-n{pre['size']}-{'bin' if pre['binarize'] else 'gray'}"
    train(config, name, score_test=not args.skip_test)


if __name__ == "__main__":
    main()
