"""Compact CNN: blocks of (Conv-BatchNorm-ReLU) x 2 + MaxPool, global average pooling, Dropout, Dense."""

from __future__ import annotations

import keras
from keras import layers

NUM_CLASSES = 35


def conv_bn_relu(x, filters: int, name: str):
    x = layers.Conv2D(filters, 3, padding="same", use_bias=False, name=f"{name}_conv")(x)
    x = layers.BatchNormalization(name=f"{name}_bn")(x)
    return layers.ReLU(name=f"{name}_relu")(x)


def build_model(size: int, filters: list[int], dropout: float, num_classes: int = NUM_CLASSES) -> keras.Model:
    """Input: [batch, size, size, 1] float32, dark ink near 0 on a light background near 1.

    Output: logits [batch, num_classes]. Softmax is applied by the caller, so the
    ONNX graph and every runtime share one definition.
    """
    inputs = keras.Input(shape=(size, size, 1), name="input")
    # Invert inside the graph so ink is 1 and background (and conv zero padding) is 0.
    x = layers.Rescaling(-1.0, offset=1.0, name="invert")(inputs)
    for block, width in enumerate(filters, start=1):
        x = conv_bn_relu(x, width, f"block{block}a")
        x = conv_bn_relu(x, width, f"block{block}b")
        x = layers.MaxPooling2D(2, name=f"block{block}_pool")(x)
    x = layers.GlobalAveragePooling2D(name="gap")(x)
    x = layers.Dropout(dropout, name="dropout")(x)
    outputs = layers.Dense(num_classes, name="logits")(x)
    return keras.Model(inputs, outputs, name="khcr_v2")
