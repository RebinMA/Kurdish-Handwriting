import itertools

import pytest

from khcr.config import load_config
from khcr.data import (
    Record,
    choose_cv_folds,
    class_of,
    count_matrix,
    parse_name,
    random_split,
    read_split,
    writer_split,
)
from khcr.paths import SPLITS_DIR


@pytest.mark.parametrize(
    ("name", "expected"),
    [
        ("02_01_94.jpg", ("02", "01", 94)),
        ("14_01__116.jpg", ("14", "01", 116)),
        ("16_01___02.jpg", ("16", "01", 2)),
        ("19 _01_119 .jpg", ("19", "01", 119)),
        ("13_08257.jpg", ("13", "08", 257)),
        ("readme.txt", None),
    ],
)
def test_parse_name_handles_published_irregular_names(name, expected):
    assert parse_name(name) == expected


def records_for(sets_by_class):
    return [
        Record(f"{c}/{c}_{s}_{i:02d}.jpg", c, s, i, c)
        for c, sets in sets_by_class.items()
        for s in sets
        for i in range(1, 4)
    ]


def test_writer_split_keeps_each_form_set_in_one_split():
    records = records_for({"01": ["01", "02", "03", "04"], "02": ["01", "02", "03", "04"]})
    split = writer_split(records, ["01", "02"], ["03"], ["04"])
    sets = {name: {r.form_set for r in rs} for name, rs in split.items()}
    assert sets == {"train": {"01", "02"}, "val": {"03"}, "test": {"04"}}


def test_writer_split_rejects_overlap_and_unassigned_sets():
    records = records_for({"01": ["01", "02", "03"]})
    with pytest.raises(ValueError, match="both"):
        writer_split(records, ["01", "02"], ["02"], ["03"])
    with pytest.raises(ValueError, match="not assigned"):
        writer_split(records, ["01"], [], ["03"])


def test_random_split_is_stratified_and_disjoint():
    records = records_for({f"{c:02d}": [f"{s:02d}" for s in range(1, 11)] for c in range(1, 6)})
    split = random_split(records, 0.2, 0.1, seed=1)
    paths = [set(r.path for r in rs) for rs in split.values()]
    assert all(not (a & b) for a, b in itertools.combinations(paths, 2))
    assert sum(map(len, paths)) == len(records)
    assert {r.class_id for r in split["test"]} == {f"{c:02d}" for c in range(1, 6)}


def test_cv_folds_pair_sets_to_cover_classes():
    # Class 02 is missing from sets 01 and 02, so they must not form one fold.
    matrix = count_matrix(records_for({"01": ["01", "02", "03", "04"], "02": ["03", "04"]}))
    folds = choose_cv_folds(matrix)
    assert sorted(s for f in folds for s in f["test"]) == ["01", "02", "03", "04"]
    assert all(set(f["test"]) & {"03", "04"} for f in folds)
    for fold in folds:
        assert not set(fold["test"]) & set(fold["val"]) and not set(fold["val"]) & set(fold["train"])


def form_set_of(path):
    return parse_name(path.split("/", 1)[1])[1]


@pytest.mark.skipif(not (SPLITS_DIR / "test.txt").exists(), reason="splits not generated")
def test_frozen_splits_have_no_form_set_overlap():
    sets = {name: {form_set_of(p) for p in read_split(SPLITS_DIR / f"{name}.txt")} for name in ("train", "val", "test")}
    for a, b in itertools.combinations(sets, 2):
        assert not sets[a] & sets[b], f"{a} and {b} share form sets"
    config = load_config()["split"]
    assert sets == {name: set(config[f"{name}_sets"]) for name in ("train", "val", "test")}


@pytest.mark.skipif(not (SPLITS_DIR / "test.txt").exists(), reason="splits not generated")
def test_frozen_test_split_covers_all_classes():
    assert len({class_of(p) for p in read_split(SPLITS_DIR / "test.txt")}) == 35
