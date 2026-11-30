"""Checks on the exported model and golden vectors (no dataset or training needed)."""

import json

import numpy as np
import onnx
import pytest

from khcr.export import KERAS_PATH, MODEL_FILE, onnx_logits, session, top3
from khcr.paths import GOLDEN_DIR, MODELS_DIR
from khcr.preprocess import PreprocessConfig, preprocess

MODEL_PATH = MODELS_DIR / MODEL_FILE
pytestmark = pytest.mark.skipif(not MODEL_PATH.exists(), reason="model not exported")


@pytest.fixture(scope="module")
def manifest():
    return json.loads((GOLDEN_DIR / "manifest.json").read_text(encoding="utf-8"))


@pytest.fixture(scope="module")
def config():
    return PreprocessConfig.from_dict(json.loads((MODELS_DIR / "preprocess.json").read_text())["params"])


@pytest.fixture(scope="module")
def sess():
    return session(MODEL_PATH)


def test_onnx_contract():
    model = onnx.load(str(MODEL_PATH))
    onnx.checker.check_model(model)
    dims = lambda value: [d.dim_value for d in value.type.tensor_type.shape.dim]  # noqa: E731
    assert [i.name for i in model.graph.input] == ["input"]
    assert [o.name for o in model.graph.output] == ["logits"]
    assert dims(model.graph.input[0])[0] == 1 and dims(model.graph.input[0])[3] == 1
    assert dims(model.graph.output[0]) == [1, 35]
    assert max(o.version for o in model.opset_import if o.domain in ("", "ai.onnx")) >= 13
    assert MODEL_PATH.stat().st_size < 5_000_000


def test_golden_vectors_regenerate_identically(manifest, config):
    assert manifest["size"] == config.size
    for sample in manifest["samples"]:
        result = preprocess(GOLDEN_DIR / sample["image"], config)
        assert result.checksum() == sample["sha256"], sample["name"]
        assert np.array_equal(result.array, np.load(GOLDEN_DIR / sample["array"])), sample["name"]
        assert result.blank == sample["blank"]


def test_onnx_gives_the_golden_top3(manifest, sess):
    for sample in manifest["samples"]:
        tensor = np.load(GOLDEN_DIR / sample["array"])[None, :, :, None]
        predictions = top3(sess, tensor)
        assert [p["class"] for p in predictions] == [p["class"] for p in sample["top3"]], sample["name"]
        for got, want in zip(predictions, sample["top3"]):
            assert got["probability"] == pytest.approx(want["probability"], abs=1e-4)


@pytest.mark.skipif(not KERAS_PATH.exists(), reason="Keras copy of the model not exported")
def test_onnx_matches_keras(manifest, sess):
    import keras

    model = keras.models.load_model(KERAS_PATH)
    images = np.stack([np.load(GOLDEN_DIR / s["array"]) for s in manifest["samples"]])[..., None]
    keras_logits = model.predict(images, verbose=0)
    onnx_out = np.stack([onnx_logits(sess, image[None]) for image in images])
    assert np.max(np.abs(keras_logits - onnx_out)) < 1e-4
