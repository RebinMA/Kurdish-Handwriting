"""Training-only augmentation on batches of preprocessed images.

All randomness is stateless and seeded per batch, so a run is reproducible.
No flips: mirroring changes Arabic-script letters.
"""

from __future__ import annotations

import math
from dataclasses import dataclass
from typing import Any

import tensorflow as tf


@dataclass(frozen=True)
class AugmentConfig:
    rotation_deg: float = 10.0
    shift: float = 0.08
    zoom_min: float = 0.9
    zoom_max: float = 1.1
    shear_deg: float = 8.0
    elastic_px: float = 1.5
    elastic_grid: int = 6
    thickness_probs: tuple[float, float, float, float] = (0.15, 0.45, 0.25, 0.15)  # thin2, none, thick2, thick3
    blur_prob: float = 0.3
    blur_sigma: tuple[float, float] = (0.3, 1.0)
    noise_prob: float = 0.5
    noise_std_max: float = 0.06

    @classmethod
    def from_dict(cls, values: dict[str, Any]) -> AugmentConfig:
        converted = {k: tuple(v) if isinstance(v, list) else v for k, v in values.items() if k in cls.__dataclass_fields__}
        return cls(**converted)


def _uniform(seed, shape, low, high):
    return tf.random.stateless_uniform(shape, seed=seed, minval=low, maxval=high)


def _sample_bilinear(images: tf.Tensor, xs: tf.Tensor, ys: tf.Tensor) -> tf.Tensor:
    """Sample [B, H, W, 1] at float pixel coordinates [B, H, W]; outside is 0 (background)."""
    shape = tf.shape(images)
    batch, height, width = shape[0], shape[1], shape[2]
    x0, y0 = tf.floor(xs), tf.floor(ys)
    wx, wy = xs - x0, ys - y0
    x0, y0 = tf.cast(x0, tf.int32), tf.cast(y0, tf.int32)
    b = tf.broadcast_to(tf.reshape(tf.range(batch), [-1, 1, 1]), tf.shape(x0))

    def fetch(ix, iy):
        valid = (ix >= 0) & (ix < width) & (iy >= 0) & (iy < height)
        idx = tf.stack([b, tf.clip_by_value(iy, 0, height - 1), tf.clip_by_value(ix, 0, width - 1)], axis=-1)
        return tf.where(valid, tf.gather_nd(images[..., 0], idx), 0.0)

    top = fetch(x0, y0) * (1 - wx) + fetch(x0 + 1, y0) * wx
    bottom = fetch(x0, y0 + 1) * (1 - wx) + fetch(x0 + 1, y0 + 1) * wx
    return (top * (1 - wy) + bottom * wy)[..., None]


def _geometry(ink, seeds, cfg: AugmentConfig):
    batch = tf.shape(ink)[0]
    size = tf.cast(tf.shape(ink)[1], tf.float32)
    rot = _uniform(seeds[0], [batch], -1.0, 1.0) * cfg.rotation_deg * math.pi / 180
    shear = _uniform(seeds[1], [batch], -1.0, 1.0) * cfg.shear_deg * math.pi / 180
    zoom = _uniform(seeds[2], [batch], cfg.zoom_min, cfg.zoom_max)
    shift = _uniform(seeds[3], [batch, 2], -cfg.shift, cfg.shift) * size

    # Inverse mapping: source = M @ (dest - centre) / zoom + centre - shift.
    cos, sin, tan = tf.cos(rot), tf.sin(rot), tf.tan(shear)
    m00, m01 = cos, cos * tan - sin
    m10, m11 = sin, sin * tan + cos
    centre = (size - 1) / 2
    grid = tf.range(size) - centre
    gx, gy = tf.meshgrid(grid, grid)
    gx, gy = gx[None] / zoom[:, None, None], gy[None] / zoom[:, None, None]
    src_x = m00[:, None, None] * gx + m01[:, None, None] * gy + centre - shift[:, 0, None, None]
    src_y = m10[:, None, None] * gx + m11[:, None, None] * gy + centre - shift[:, 1, None, None]

    if cfg.elastic_px > 0:
        coarse = tf.random.stateless_normal([batch, cfg.elastic_grid, cfg.elastic_grid, 2], seed=seeds[4]) * cfg.elastic_px
        field = tf.image.resize(coarse, tf.shape(ink)[1:3], method="bicubic")
        src_x += field[..., 0]
        src_y += field[..., 1]
    return _sample_bilinear(ink, src_x, src_y)


def _thickness(ink, seed, cfg: AugmentConfig):
    batch = tf.shape(ink)[0]
    choice = tf.random.stateless_categorical(tf.math.log([list(cfg.thickness_probs)]), batch, seed=seed)[0]
    variants = tf.stack(
        [
            -tf.nn.max_pool2d(-ink, 2, 1, "SAME"),  # thinner
            ink,
            tf.nn.max_pool2d(ink, 2, 1, "SAME"),  # thicker by about 1 px
            tf.nn.max_pool2d(ink, 3, 1, "SAME"),  # thicker by about 2 px
        ],
        axis=1,
    )
    return tf.gather(variants, choice, batch_dims=1)


def _blur(ink, seeds, cfg: AugmentConfig):
    batch = tf.shape(ink)[0]
    sigma = _uniform(seeds[0], [batch], *cfg.blur_sigma)
    taps = tf.range(-2.0, 3.0)
    kernel = tf.exp(-(taps[None, :] ** 2) / (2 * sigma[:, None] ** 2))
    kernel /= tf.reduce_sum(kernel, axis=1, keepdims=True)  # [B, 5]
    # One depthwise channel per sample, so each image gets its own sigma.
    stacked = tf.transpose(ink, [3, 1, 2, 0])  # [1, H, W, B]
    horizontal = tf.reshape(tf.transpose(kernel), [1, 5, batch, 1])
    vertical = tf.reshape(tf.transpose(kernel), [5, 1, batch, 1])
    blurred = tf.nn.depthwise_conv2d(stacked, horizontal, [1, 1, 1, 1], "SAME")
    blurred = tf.nn.depthwise_conv2d(blurred, vertical, [1, 1, 1, 1], "SAME")
    blurred = tf.transpose(blurred, [3, 1, 2, 0])
    apply = _uniform(seeds[1], [batch, 1, 1, 1], 0.0, 1.0) < cfg.blur_prob
    return tf.where(apply, blurred, ink)


def _noise(ink, seeds, cfg: AugmentConfig):
    batch = tf.shape(ink)[0]
    std = _uniform(seeds[0], [batch, 1, 1, 1], 0.0, cfg.noise_std_max)
    apply = tf.cast(_uniform(seeds[1], [batch, 1, 1, 1], 0.0, 1.0) < cfg.noise_prob, tf.float32)
    return ink + apply * std * tf.random.stateless_normal(tf.shape(ink), seed=seeds[2])


def augment(images: tf.Tensor, seed: tf.Tensor, cfg: AugmentConfig) -> tf.Tensor:
    """Augment a batch [B, N, N, 1] (dark ink near 0, background near 1). ``seed`` is int64 [2]."""
    seeds = tf.random.experimental.stateless_split(tf.cast(seed, tf.int64), 12)
    ink = 1.0 - images
    ink = _geometry(ink, seeds[0:5], cfg)
    ink = _thickness(ink, seeds[5], cfg)
    ink = _blur(ink, seeds[6:8], cfg)
    ink = _noise(ink, seeds[8:11], cfg)
    return 1.0 - tf.clip_by_value(ink, 0.0, 1.0)
