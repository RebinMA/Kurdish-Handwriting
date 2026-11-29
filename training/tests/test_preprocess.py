import numpy as np
import pytest
from PIL import Image

from khcr.preprocess import (
    PreprocessConfig,
    area_totals,
    area_weights,
    otsu,
    preprocess,
    preprocess_gray,
    to_gray,
)

CONFIG = PreprocessConfig(size=16, binarize=True, margin_ratio=0.1)


def canvas(height=100, width=100, background=255):
    return np.full((height, width), background, dtype=np.int64)


def test_grayscale_uses_integer_luma_and_composites_alpha_over_white():
    rgba = np.array([[[255, 0, 0, 255], [0, 0, 0, 0], [10, 20, 30, 128]]], dtype=np.uint8)
    gray = to_gray(rgba)
    assert gray[0, 0] == (299 * 255 + 500) // 1000
    assert gray[0, 1] == 255
    composite = [(c * 128 + 255 * 127 + 127) // 255 for c in (10, 20, 30)]
    assert gray[0, 2] == (299 * composite[0] + 587 * composite[1] + 114 * composite[2] + 500) // 1000


def test_dark_ink_on_light_background_is_not_inverted():
    image = canvas()
    image[30:70, 45:55] = 0
    result = preprocess_gray(image, CONFIG)
    assert not result.inverted and not result.blank


def test_light_ink_on_dark_background_is_inverted_to_the_same_result():
    dark_on_light = canvas()
    dark_on_light[30:70, 45:55] = 0
    light_on_dark = 255 - dark_on_light
    a = preprocess_gray(dark_on_light, CONFIG)
    b = preprocess_gray(light_on_dark, CONFIG)
    assert b.inverted
    assert a.checksum() == b.checksum()


def test_crop_finds_the_ink_bounding_box():
    image = canvas(120, 100)
    image[20:61, 10:31] = 0
    assert preprocess_gray(image, CONFIG).bbox == (10, 20, 30, 60)


def test_crop_ignores_isolated_specks_but_keeps_strokes():
    image = canvas(200, 200)
    image[50:150, 90:110] = 0
    image[5, 5] = 0  # one-pixel speck: fewer than floor(200 * 0.01) = 2 ink pixels per line
    assert preprocess_gray(image, CONFIG).bbox == (90, 50, 109, 149)


def test_crop_is_position_invariant():
    a, b = canvas(), canvas()
    a[10:40, 10:20] = 0
    b[55:85, 70:80] = 0
    assert preprocess_gray(a, CONFIG).checksum() == preprocess_gray(b, CONFIG).checksum()


def test_square_padding_centres_a_wide_stroke():
    image = canvas()
    image[48:52, 10:90] = 0  # 80 x 4 horizontal bar
    values = preprocess_gray(image, PreprocessConfig(size=32, margin_ratio=0.1)).array
    assert np.allclose(values, values[::-1, :])  # vertically centred
    assert np.allclose(values, values[:, ::-1])  # horizontally centred
    assert values[0].min() == 1.0 and values[16].min() < 0.5


def test_output_is_float32_tensor_with_ink_dark():
    image = canvas()
    image[30:70, 45:55] = 0
    result = preprocess_gray(image, CONFIG)
    tensor = result.tensor()
    assert tensor.shape == (1, 16, 16, 1) and tensor.dtype == np.float32
    assert tensor.min() == 0.0 and tensor.max() == 1.0


def test_blank_image_is_flagged_and_all_background():
    image = canvas()
    image += np.random.default_rng(0).integers(-3, 4, image.shape)  # scanner noise only
    result = preprocess_gray(image, CONFIG)
    assert result.blank
    assert np.all(result.array == 1.0)


def test_area_weights_rows_sum_to_source_length():
    for source, target in [(460, 64), (37, 64), (64, 64), (5, 3)]:
        weights = area_weights(source, target)
        assert weights.shape == (target, source)
        assert np.all(weights.sum(axis=1) == source)
        assert np.all(weights.sum(axis=0) == target)


def test_area_resize_averages_exactly():
    gray = np.array([[0, 255], [255, 255]], dtype=np.int64)
    assert area_totals(gray, 1, 1)[0, 0] == 765  # 3 * 255, divide by 2*2 for the mean


def test_otsu_splits_a_bimodal_histogram():
    histogram = [0] * 256
    histogram[20], histogram[230] = 100, 900
    threshold, mean_ink, mean_background = otsu(histogram)
    assert 20 <= threshold < 230
    assert (mean_ink, mean_background) == (20.0, 230.0)


def test_otsu_returns_none_for_a_single_value():
    histogram = [0] * 256
    histogram[255] = 10
    assert otsu(histogram) is None


def test_large_images_are_limited_before_processing():
    big = canvas(3000, 2000)
    big[1000:2000, 900:1100] = 0
    small = canvas(1500, 1000)
    small[500:1000, 450:550] = 0
    config = PreprocessConfig(size=16, max_side=1500)
    assert preprocess_gray(big, config).checksum() == preprocess_gray(small, config).checksum()


def test_checksum_rounds_half_up_to_four_decimals():
    result = preprocess_gray(canvas(), CONFIG)
    result.totals = np.array([[1, 3]], dtype=np.int64)
    result.denominator = 20000  # 0.00005 -> 0.0001, 0.00015 -> 0.0002
    assert result.rounded().ravel().tolist() == pytest.approx([0.0001, 0.0002])


def test_preprocess_accepts_files(tmp_path):
    image = Image.new("RGB", (80, 60), "white")
    image.paste((0, 0, 0), (20, 10, 40, 50))
    path = tmp_path / "x.png"
    image.save(path)
    from_file = preprocess(path, CONFIG)
    from_array = preprocess_gray(to_gray(np.asarray(image.convert("RGBA"))), CONFIG)
    assert from_file.checksum() == from_array.checksum()


def test_edge_cleanup_removes_small_fragments_touching_the_border():
    image = canvas(200, 200)
    image[60:140, 90:110] = 0  # the letter: 1600 ink pixels
    image[0:6, 0:20] = 0  # bleed from a neighbouring cell: 120 pixels, touches the edge
    assert preprocess_gray(image, CONFIG).bbox == (90, 60, 109, 139)


def test_edge_cleanup_keeps_a_large_stroke_that_reaches_the_border():
    image = canvas(200, 200)
    image[60:200, 90:110] = 0  # main stroke runs off the bottom edge
    assert preprocess_gray(image, CONFIG).bbox == (90, 60, 109, 199)


def test_edge_cleanup_can_be_disabled():
    image = canvas(200, 200)
    image[60:140, 90:110] = 0
    image[0:6, 0:20] = 0
    config = PreprocessConfig(size=16, edge_component_ratio=0.0)
    assert preprocess_gray(image, config).bbox == (0, 0, 109, 139)
