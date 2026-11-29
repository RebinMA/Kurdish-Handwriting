import json
import unicodedata

from khcr.labels import TABLE4, build_labels, letter_name
from khcr.paths import MODELS_DIR

# Table 4 of doi:10.1016/j.dib.2021.107479, written independently of khcr.labels as code points.
TABLE4_CODEPOINTS = {
    "01": [0x0640, 0x0626], "02": [0x0627], "03": [0x0628], "04": [0x067E], "05": [0x062A],
    "06": [0x062C], "07": [0x0686], "08": [0x062D], "09": [0x062E], "10": [0x062F],
    "11": [0x0631], "12": [0x0695], "13": [0x0632], "14": [0x0698], "15": [0x0633],
    "16": [0x0634], "17": [0x0639], "18": [0x063A], "19": [0x0641], "20": [0x06A4],
    "21": [0x0642], "22": [0x06A9], "23": [0x0643], "24": [0x06AF], "25": [0x0644],
    "26": [0x06B5], "27": [0x0645], "28": [0x0646], "29": [0x0640, 0x0647], "30": [0x06D5],
    "31": [0x0648], "32": [0x06C6], "33": [0x0648, 0x0648], "34": [0x06CC], "35": [0x06CE],
}


def test_table_matches_paper_codepoints():
    assert {k: [ord(c) for c in v] for k, v in TABLE4.items()} == TABLE4_CODEPOINTS


def test_labels_are_35_unique_entries_in_sorted_folder_order():
    labels = build_labels()
    assert len(labels) == 35
    assert [entry["class"] for entry in labels] == [f"{i:02d}" for i in range(1, 36)]
    assert [entry["index"] for entry in labels] == list(range(35))
    assert len({entry["letter"] for entry in labels}) == 35
    assert len({entry["name"] for entry in labels}) == 35


def test_labels_have_no_placeholders():
    for entry in build_labels():
        assert entry["letter"] and entry["name"]
        assert all(unicodedata.category(c).startswith("L") for c in entry["letter"]), entry
        assert "?" not in entry["name"] and "todo" not in entry["name"].lower()


def test_keheh_and_kaf_stay_separate_classes():
    assert TABLE4["22"] == "ک" and TABLE4["23"] == "ك"


def test_letter_name_drops_tatweel():
    assert letter_name("ـه") == "heh"
    assert letter_name("وو") == "waw + waw"


def test_published_labels_json_matches_table():
    path = MODELS_DIR / "labels.json"
    assert json.loads(path.read_text(encoding="utf-8")) == build_labels()
