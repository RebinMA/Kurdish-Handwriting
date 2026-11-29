"""Class labels from Table 4 of the KHCR Data in Brief paper (doi:10.1016/j.dib.2021.107479).

Folder IDs are the class IDs; the model's output index is the sorted folder order.
Letters are spelled with explicit code points so they cannot drift.
"""

from __future__ import annotations

import json
import unicodedata
from pathlib import Path

TATWEEL = "ـ"

TABLE4: dict[str, str] = {
    "01": "ـئ",  # ـئ
    "02": "ا",  # ا
    "03": "ب",  # ب
    "04": "پ",  # پ
    "05": "ت",  # ت
    "06": "ج",  # ج
    "07": "چ",  # چ
    "08": "ح",  # ح
    "09": "خ",  # خ
    "10": "د",  # د
    "11": "ر",  # ر
    "12": "ڕ",  # ڕ
    "13": "ز",  # ز
    "14": "ژ",  # ژ
    "15": "س",  # س
    "16": "ش",  # ش
    "17": "ع",  # ع
    "18": "غ",  # غ
    "19": "ف",  # ف
    "20": "ڤ",  # ڤ
    "21": "ق",  # ق
    "22": "ک",  # ک
    "23": "ك",  # ك
    "24": "گ",  # گ
    "25": "ل",  # ل
    "26": "ڵ",  # ڵ
    "27": "م",  # م
    "28": "ن",  # ن
    "29": "ـه",  # ـه
    "30": "ە",  # ە
    "31": "و",  # و
    "32": "ۆ",  # ۆ
    "33": "وو",  # وو
    "34": "ی",  # ی
    "35": "ێ",  # ێ
}


def letter_name(letter: str) -> str:
    """Unicode character names without the tatweel and the 'ARABIC LETTER' prefix."""
    parts = [unicodedata.name(c).removeprefix("ARABIC LETTER ").lower() for c in letter if c != TATWEEL]
    return " + ".join(parts)


def build_labels() -> list[dict[str, object]]:
    return [
        {
            "class": class_id,
            "index": index,
            "letter": letter,
            "name": letter_name(letter),
            "codepoints": [f"U+{ord(c):04X}" for c in letter],
        }
        for index, (class_id, letter) in enumerate(sorted(TABLE4.items()))
    ]


def write_labels(path: Path) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(build_labels(), ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def load_labels(path: Path) -> list[dict[str, object]]:
    return json.loads(path.read_text(encoding="utf-8"))


if __name__ == "__main__":
    from khcr.paths import MODELS_DIR

    write_labels(MODELS_DIR / "labels.json")
    print(f"wrote {MODELS_DIR / 'labels.json'}")
