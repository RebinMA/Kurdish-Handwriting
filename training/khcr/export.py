"""Export the best model to ONNX, write preprocess.json and the golden vectors.

    python -m khcr.export --run runs/writer-final

Outputs:
- public/models/khcr-v2.onnx   input `input` [1, N, N, 1] float32, output `logits` [1, 35]
- public/models/preprocess.json
- public/models/labels.json
- shared/golden/               images, preprocessed arrays (.npy), checksums and expected top-3
"""

from __future__ import annotations

import argparse
import hashlib
import json
import shutil
import tempfile
from pathlib import Path
from typing import Any

import numpy as np
import onnx
import onnxruntime as ort
import yaml
from PIL import Image, ImageDraw, ImageFilter

from khcr.data import read_split
from khcr.labels import build_labels, write_labels
from khcr.model import build_model
from khcr.paths import GOLDEN_DIR, MODELS_DIR, SPLITS_DIR, TRAINING_DIR, dataset_dir
from khcr.preprocess import PreprocessConfig, preprocess

MODEL_FILE = "khcr-v2.onnx"
# The same weights as Keras, without optimizer state, so the ONNX-vs-Keras test runs in CI.
KERAS_PATH = TRAINING_DIR / "models" / "khcr-v2.keras"
OPSET = 17
TOLERANCE = 1e-4


def export_onnx(model, size: int, path: Path) -> None:
    """Keras' own ONNX export (tf2onnx under the hood), then rename the graph's input and output."""
    import tensorflow as tf

    with tempfile.TemporaryDirectory() as tmp:
        raw = Path(tmp) / "raw.onnx"
        model.export(str(raw), format="onnx", input_signature=[tf.TensorSpec([1, size, size, 1], tf.float32, name="input")], opset_version=OPSET, verbose=False)
        graph_model = onnx.load(str(raw))

    graph = graph_model.graph
    renames = {graph.input[0].name: "input", graph.output[0].name: "logits"}
    for node in graph.node:
        node.input[:] = [renames.get(n, n) for n in node.input]
        node.output[:] = [renames.get(n, n) for n in node.output]
    graph.input[0].name = "input"
    graph.output[0].name = "logits"
    graph_model.doc_string = "khcr-v2: Central Kurdish handwritten character classifier. Apply softmax to logits."
    onnx.checker.check_model(graph_model)
    path.parent.mkdir(parents=True, exist_ok=True)
    onnx.save(graph_model, str(path))


def session(path: Path) -> ort.InferenceSession:
    return ort.InferenceSession(str(path), providers=["CPUExecutionProvider"])


def onnx_logits(sess: ort.InferenceSession, tensor: np.ndarray) -> np.ndarray:
    return sess.run(["logits"], {"input": tensor.astype(np.float32)})[0][0]


def verify(model, sess: ort.InferenceSession, images: np.ndarray) -> float:
    """Largest absolute logit difference between Keras and ONNX Runtime, one image at a time."""
    keras_logits = model.predict(images[..., None], batch_size=50, verbose=0)
    onnx_out = np.stack([onnx_logits(sess, image[None, :, :, None]) for image in images])
    return float(np.max(np.abs(keras_logits - onnx_out)))


def softmax(logits: np.ndarray) -> np.ndarray:
    shifted = np.exp(logits - logits.max())
    return shifted / shifted.sum()


def top3(sess: ort.InferenceSession, tensor: np.ndarray) -> list[dict[str, Any]]:
    labels = build_labels()
    probabilities = softmax(onnx_logits(sess, tensor).astype(np.float64))
    order = np.argsort(-probabilities, kind="stable")[:3]
    return [{"index": int(i), "class": labels[i]["class"], "letter": labels[i]["letter"], "probability": round(float(probabilities[i]), 6)} for i in order]


def drawn_style_samples(scan: Path) -> dict[str, Image.Image]:
    """Edge cases for the parity tests: canvas-like drawings, polarity, alpha, colour, size, blank."""
    gray = np.asarray(Image.open(scan).convert("L"))
    ink = Image.fromarray(np.where(gray < 128, 255, 0).astype(np.uint8))  # white strokes on black
    canvas_like = Image.new("L", (280, 280), 255)
    canvas_like.paste(0, (0, 0), ink.filter(ImageFilter.MaxFilter(5)).resize((280, 280), Image.LANCZOS))

    strokes = Image.new("RGBA", (320, 320), (0, 0, 0, 0))
    draw = ImageDraw.Draw(strokes)
    draw.line([(80, 60), (90, 160), (150, 230), (240, 220)], fill=(20, 20, 20, 255), width=14, joint="curve")
    draw.ellipse((150, 80, 172, 102), fill=(20, 20, 20, 255))

    wide = Image.new("RGB", (600, 240), "white")
    ImageDraw.Draw(wide).line([(40, 150), (560, 120)], fill="black", width=12)

    # Dark-blue pen on off-white paper: blend paper and ink colours by the scan's darkness.
    darkness = (255 - gray.astype(np.float64))[..., None] / 255
    paper, pen = np.array([245, 242, 235]), np.array([20, 30, 140])
    blue = Image.fromarray(np.round(paper * (1 - darkness) + pen * darkness).astype(np.uint8))

    return {
        "drawn-canvas": canvas_like.convert("RGB"),
        "drawn-light-on-dark": Image.eval(canvas_like, lambda v: 255 - v).convert("RGB"),
        "drawn-transparent": strokes,
        "drawn-wide": wide,
        "scan-blue-ink": blue,
        "scan-large": Image.fromarray(gray).resize((1500, 1500), Image.BICUBIC).convert("RGB"),
        "blank": Image.new("RGB", (280, 280), "white"),
    }


def write_golden(sess: ort.InferenceSession, pre: PreprocessConfig, root: Path, test_paths: list[str], count: int = 20) -> list[dict[str, Any]]:
    if GOLDEN_DIR.exists():
        shutil.rmtree(GOLDEN_DIR)
    GOLDEN_DIR.mkdir(parents=True)

    # The first test file of `count` classes spread evenly over the alphabet.
    by_class: dict[str, list[str]] = {}
    for path in test_paths:
        by_class.setdefault(path.split("/", 1)[0], []).append(path)
    classes = sorted(by_class)
    chosen = [by_class[classes[round(i * (len(classes) - 1) / (count - 1))]][0] for i in range(count)]

    # (image, source file, true class); scans are stored as PNG so every decoder reads identical pixels.
    samples: dict[str, tuple[Image.Image, str | None, str | None]] = {
        f"scan-{rel.replace('/', '-').removesuffix('.jpg')}": (Image.open(root / rel).convert("RGB"), rel, rel.split("/", 1)[0]) for rel in chosen
    }
    source = chosen[0]
    for name, image in drawn_style_samples(root / source).items():
        derived = name in ("drawn-canvas", "drawn-light-on-dark", "scan-blue-ink", "scan-large")
        samples[name] = (image, source if derived else None, source.split("/", 1)[0] if derived else None)

    manifest = []
    for name, (image, source_path, true_class) in samples.items():
        image_path = GOLDEN_DIR / f"{name}.png"
        image.save(image_path, optimize=False)
        result = preprocess(image_path, pre)
        np.save(GOLDEN_DIR / f"{name}.npy", result.array)
        manifest.append({
            "name": name,
            "image": image_path.name,
            "array": f"{name}.npy",
            "source": source_path,
            "true_class": true_class,
            "blank": result.blank,
            "inverted": result.inverted,
            "sha256": result.checksum(),
            "top3": top3(sess, result.tensor()),
        })
    (GOLDEN_DIR / "manifest.json").write_text(json.dumps({"preprocess_version": pre.describe()["version"], "size": pre.size, "samples": manifest}, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    return manifest


def main() -> None:
    import keras

    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--run", type=Path, required=True)
    args = parser.parse_args()

    config = yaml.safe_load((args.run / "config.yaml").read_text())
    pre = PreprocessConfig.from_dict(config["preprocess"])
    trained = keras.models.load_model(args.run / "best.keras")
    model = build_model(pre.size, config["model"]["filters"], config["model"]["dropout"])
    model.set_weights(trained.get_weights())
    KERAS_PATH.parent.mkdir(parents=True, exist_ok=True)
    model.save(KERAS_PATH)
    model_path = MODELS_DIR / MODEL_FILE

    export_onnx(model, pre.size, model_path)
    sess = session(model_path)

    root = dataset_dir(config["data"].get("dir"))
    test_paths = read_split(SPLITS_DIR / "test.txt")
    rng = np.random.default_rng(config["seed"])
    picked = [test_paths[i] for i in sorted(rng.choice(len(test_paths), 200, replace=False))]
    images = np.stack([preprocess(root / p, pre).array for p in picked])
    max_diff = verify(model, sess, images)
    if max_diff > TOLERANCE:
        raise SystemExit(f"ONNX output differs from Keras by {max_diff:.2e} (> {TOLERANCE})")

    (MODELS_DIR / "preprocess.json").write_text(json.dumps(pre.describe(), indent=2) + "\n")
    write_labels(MODELS_DIR / "labels.json")
    manifest = write_golden(sess, pre, root, test_paths)

    size_mb = model_path.stat().st_size / 1e6
    info = {
        "model": str(model_path.relative_to(MODELS_DIR.parent.parent)),
        "bytes": model_path.stat().st_size,
        "sha256": hashlib.sha256(model_path.read_bytes()).hexdigest(),
        "opset": OPSET,
        "max_abs_logit_diff_200_test_images": max_diff,
        "golden_samples": len(manifest),
        "keras": str(KERAS_PATH.relative_to(TRAINING_DIR)),
    }
    (args.run / "export.json").write_text(json.dumps(info, indent=2) + "\n")
    print(json.dumps(info, indent=2))
    if size_mb >= 5:
        print(f"warning: {MODEL_FILE} is {size_mb:.2f} MB (target < 5 MB)")


if __name__ == "__main__":
    main()
