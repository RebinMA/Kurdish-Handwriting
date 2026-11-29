"""Preprocessing shared by training, the Laravel server and the browser.

Every step is defined with integer arithmetic (plus a few IEEE-754 double
operations evaluated in a fixed order), so the Python, PHP and JavaScript
implementations produce bit-identical results. The parameters live in
``preprocess.json``; this module is the reference implementation.

Pipeline (see ``describe()`` for the machine-readable version):

0. Decode to RGBA; composite alpha over white.
1. Grayscale: ``g = (299 R + 587 G + 114 B + 500) // 1000``.
1b. If the larger side exceeds ``max_side``, area-downscale the gray image.
2. Polarity: mean of the border frame; if it is below ``polarity_threshold``
   (light ink on a dark background) invert ``g = 255 - g``.
3. Otsu threshold ``t`` on the 256-bin histogram. Ink is ``g <= t``. The image
   is blank when Otsu finds no split or the class means differ by less than
   ``min_contrast``. With ``binarize`` the image becomes 0 (ink) / 255.
3b. Edge cleanup: 8-connected ink components that touch the border frame and
   hold fewer than ``edge_component_ratio * total_ink`` pixels are removed
   (set to background). They are neighbouring cells or leftover form borders.
4. Crop to the ink bounding box. A row/column counts as ink when it holds at
   least ``max(1, floor(max(W, H) * min_ink_ratio))`` ink pixels.
5. Pad to a square of side ``s + 2 * floor(s * margin_ratio)`` (``s`` = larger
   bbox side), filled with the background value, content centred.
6. Exact area resize to ``size x size`` using integer overlap weights.
7. ``value = total / (S * S * 255)`` as float32, shape ``[1, N, N, 1]``;
   dark ink is near 0, background near 1.
"""

from __future__ import annotations

import hashlib
import math
from dataclasses import asdict, dataclass, field
from pathlib import Path
from typing import Any

import numpy as np
from PIL import Image, ImageOps
from scipy import ndimage

PREPROCESS_VERSION = 1


@dataclass(frozen=True)
class PreprocessConfig:
    size: int = 64
    binarize: bool = True
    margin_ratio: float = 0.10
    border_ratio: float = 0.02
    polarity_threshold: int = 128
    min_ink_ratio: float = 0.01
    min_contrast: float = 64.0
    max_side: int = 1024
    edge_component_ratio: float = 0.10

    @classmethod
    def from_dict(cls, values: dict[str, Any]) -> PreprocessConfig:
        known = {f for f in cls.__dataclass_fields__}
        return cls(**{k: v for k, v in values.items() if k in known})

    def describe(self) -> dict[str, Any]:
        """The content of ``preprocess.json``."""
        return {
            "version": PREPROCESS_VERSION,
            "params": asdict(self),
            "input": {"shape": [1, self.size, self.size, 1], "dtype": "float32", "layout": "NHWC", "name": "input"},
            "steps": [
                {"step": "decode", "alpha": "composite over white: c = (c*a + 255*(255-a) + 127) // 255", "exif_orientation": "apply"},
                {"step": "grayscale", "formula": "(299*R + 587*G + 114*B + 500) // 1000"},
                {"step": "limit_size", "max_side": self.max_side, "method": "exact area resize to (floor(W*max_side/L), floor(H*max_side/L)) with L = max(W, H), each at least 1, rounded half up to uint8"},
                {"step": "polarity", "border_width": "max(1, floor(min(W, H) * border_ratio))", "rule": "invert (g = 255 - g) if sum(border) < polarity_threshold * count(border)"},
                {"step": "otsu", "ink": "g <= t", "blank": "no split found, or mean(background) - mean(ink) < min_contrast", "binarize": self.binarize},
                {"step": "edge_cleanup", "connectivity": 8, "rule": "remove a component if it has a pixel in the border frame and size < edge_component_ratio * total_ink; removed pixels become background and are not ink"},
                {"step": "crop", "min_ink_per_line": "max(1, floor(max(W, H) * min_ink_ratio))"},
                {"step": "pad_square", "margin": "floor(side * margin_ratio)", "background": "255 if binarize else round_half_up(mean(border))", "offset": "margin + (side - extent) // 2"},
                {"step": "resize", "method": "exact area: weight(i, j) = overlap([i*S, (i+1)*S), [j*N, (j+1)*N))"},
                {"step": "scale", "formula": "total / (S * S * 255)", "dtype": "float32", "blank_image": "all ones"},
            ],
            "checksum": "sha256 of little-endian float32(round_half_up(total * 10000 / (S*S*255)) / 10000)",
        }


@dataclass
class PreprocessResult:
    """Integer totals plus the denominator, so values and checksums are exact."""

    totals: np.ndarray  # int64 [N, N]
    denominator: int
    blank: bool
    inverted: bool
    threshold: int
    bbox: tuple[int, int, int, int] | None = None  # x0, y0, x1, y1 inclusive
    info: dict[str, Any] = field(default_factory=dict)

    @property
    def array(self) -> np.ndarray:
        """Float32 values in [0, 1], shape [N, N]."""
        return (self.totals.astype(np.float64) / self.denominator).astype(np.float32)

    def tensor(self) -> np.ndarray:
        """Model input, shape [1, N, N, 1]."""
        return self.array[None, :, :, None]

    def rounded(self) -> np.ndarray:
        """Values rounded half up to 4 decimals, as float32."""
        k = (2 * self.totals * 10000 + self.denominator) // (2 * self.denominator)
        return (k.astype(np.float64) / 10000).astype(np.float32)

    def checksum(self) -> str:
        return hashlib.sha256(self.rounded().astype("<f4").tobytes()).hexdigest()


def load_rgba(source: str | Path | Image.Image) -> np.ndarray:
    """Decode an image to a uint8 RGBA array, applying EXIF orientation."""
    image = source if isinstance(source, Image.Image) else Image.open(source)
    image = ImageOps.exif_transpose(image)
    return np.asarray(image.convert("RGBA"), dtype=np.uint8)


def to_gray(rgba: np.ndarray) -> np.ndarray:
    """Composite over white, then integer luma. Returns int64 [H, W] in 0..255."""
    channels = rgba.astype(np.int64)
    alpha = channels[..., 3]
    rgb = channels[..., :3]
    rgb = (rgb * alpha[..., None] + 255 * (255 - alpha[..., None]) + 127) // 255
    return (299 * rgb[..., 0] + 587 * rgb[..., 1] + 114 * rgb[..., 2] + 500) // 1000


def area_weights(source: int, target: int) -> np.ndarray:
    """Integer weights [target, source]; each row sums to ``source``.

    Output pixel i covers source interval [i*S/N, (i+1)*S/N). Scaling both
    intervals by N makes every overlap an integer.
    """
    i = np.arange(target, dtype=np.int64)[:, None]
    j = np.arange(source, dtype=np.int64)[None, :]
    lo = np.maximum(i * source, j * target)
    hi = np.minimum((i + 1) * source, (j + 1) * target)
    return np.maximum(hi - lo, 0)


def area_totals(gray: np.ndarray, out_h: int, out_w: int) -> np.ndarray:
    """Weighted integer sums; divide by (H * W) for the mean."""
    h, w = gray.shape
    return area_weights(h, out_h) @ gray.astype(np.int64) @ area_weights(w, out_w).T


def limit_size(gray: np.ndarray, max_side: int) -> np.ndarray:
    h, w = gray.shape
    longest = max(h, w)
    if longest <= max_side:
        return gray
    out_h = max(1, h * max_side // longest)
    out_w = max(1, w * max_side // longest)
    denominator = h * w
    totals = area_totals(gray, out_h, out_w)
    return (2 * totals + denominator) // (2 * denominator)


def border_mask(shape: tuple[int, int], ratio: float) -> np.ndarray:
    h, w = shape
    width = max(1, math.floor(min(h, w) * ratio))
    mask = np.zeros(shape, dtype=bool)
    mask[:width, :] = mask[-width:, :] = True
    mask[:, :width] = mask[:, -width:] = True
    return mask


def border_stats(gray: np.ndarray, ratio: float) -> tuple[int, int]:
    mask = border_mask(gray.shape, ratio)
    return int(gray[mask].sum()), int(mask.sum())


def remove_edge_components(ink: np.ndarray, frame: np.ndarray, ratio: float) -> np.ndarray:
    """Drop small 8-connected ink components touching the frame. Returns the kept ink mask."""
    if ratio <= 0:
        return ink
    labels, count = ndimage.label(ink, structure=np.ones((3, 3), dtype=bool))
    if count == 0:
        return ink
    sizes = np.bincount(labels.ravel(), minlength=count + 1)
    total = int(sizes[1:].sum())
    touching = np.zeros(count + 1, dtype=bool)
    touching[np.unique(labels[frame])] = True
    remove = touching & (sizes < ratio * total)
    remove[0] = False
    return ink & ~remove[labels]


def otsu(histogram: list[int]) -> tuple[int, float, float] | None:
    """Return (threshold, mean_ink, mean_background) or None when no split exists.

    Plain Python scalars in a fixed evaluation order, mirrored exactly in PHP and JS.
    """
    total = sum(histogram)
    sum_all = sum(i * c for i, c in enumerate(histogram))
    weight_b = 0
    sum_b = 0
    best = -1.0
    result = None
    for i in range(256):
        weight_b += histogram[i]
        if weight_b == 0:
            continue
        weight_f = total - weight_b
        if weight_f == 0:
            break
        sum_b += i * histogram[i]
        mean_b = sum_b / weight_b
        mean_f = (sum_all - sum_b) / weight_f
        diff = mean_b - mean_f
        between = (weight_b * weight_f) * diff * diff
        if between > best:
            best = between
            result = (i, mean_b, mean_f)
    return result


def ink_bbox(ink: np.ndarray, min_count: int) -> tuple[int, int, int, int] | None:
    rows = np.flatnonzero(ink.sum(axis=1) >= min_count)
    cols = np.flatnonzero(ink.sum(axis=0) >= min_count)
    if rows.size == 0 or cols.size == 0:
        return None
    return int(cols[0]), int(rows[0]), int(cols[-1]), int(rows[-1])


def preprocess_gray(gray: np.ndarray, config: PreprocessConfig) -> PreprocessResult:
    n = config.size
    gray = limit_size(gray.astype(np.int64), config.max_side)
    h, w = gray.shape

    border_sum, border_count = border_stats(gray, config.border_ratio)
    inverted = border_sum < config.polarity_threshold * border_count
    if inverted:
        gray = 255 - gray
        border_sum = 255 * border_count - border_sum

    blank_result = PreprocessResult(
        totals=np.ones((n, n), dtype=np.int64), denominator=1, blank=True, inverted=inverted, threshold=-1
    )

    split = otsu(np.bincount(gray.ravel(), minlength=256).tolist())
    if split is None or split[2] - split[1] < config.min_contrast:
        return blank_result
    threshold = split[0]
    raw_ink = gray <= threshold
    ink = remove_edge_components(raw_ink, border_mask(gray.shape, config.border_ratio), config.edge_component_ratio)

    bbox = ink_bbox(ink, max(1, math.floor(max(h, w) * config.min_ink_ratio)))
    if bbox is None:
        blank_result.threshold = threshold
        return blank_result
    x0, y0, x1, y1 = bbox

    if config.binarize:
        content = np.where(ink, 0, 255)
        background = 255
    else:
        background = (2 * border_sum + border_count) // (2 * border_count)
        content = np.where(raw_ink & ~ink, background, gray)

    box_w, box_h = x1 - x0 + 1, y1 - y0 + 1
    side = max(box_w, box_h)
    margin = math.floor(side * config.margin_ratio)
    square = side + 2 * margin
    canvas = np.full((square, square), background, dtype=np.int64)
    off_x = margin + (side - box_w) // 2
    off_y = margin + (side - box_h) // 2
    canvas[off_y : off_y + box_h, off_x : off_x + box_w] = content[y0 : y1 + 1, x0 : x1 + 1]

    return PreprocessResult(
        totals=area_totals(canvas, n, n),
        denominator=square * square * 255,
        blank=False,
        inverted=inverted,
        threshold=threshold,
        bbox=bbox,
        info={"square": square, "background": background},
    )


def preprocess(source: str | Path | Image.Image | np.ndarray, config: PreprocessConfig) -> PreprocessResult:
    """Preprocess a path, PIL image or RGBA uint8 array."""
    rgba = source if isinstance(source, np.ndarray) else load_rgba(source)
    return preprocess_gray(to_gray(rgba), config)
