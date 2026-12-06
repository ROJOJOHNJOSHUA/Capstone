from __future__ import annotations

import tempfile
import unittest
from pathlib import Path

import numpy as np
from PIL import Image, ImageDraw, ImageFont

from app.main import _recognized_words, get_engine
from app.parser import group_ocr_words, parse_psa_birth_certificate
from app.preprocessing import preprocess_birth_certificate_image


def make_synthetic_certificate(path: Path) -> None:
    image = Image.new("RGB", (1700, 1243), "white")
    draw = ImageDraw.Draw(image)
    font_candidates = (
        Path("C:/Windows/Fonts/arial.ttf"),
        Path("C:/Windows/Fonts/Arial.ttf"),
    )
    font_path = next((candidate for candidate in font_candidates if candidate.exists()), None)
    font = ImageFont.truetype(str(font_path), 27) if font_path else ImageFont.load_default()

    rows = (
        "REPUBLIC OF THE PHILIPPINES",
        "PHILIPPINE STATISTICS AUTHORITY",
        "CERTIFICATE OF LIVE BIRTH",
        "CHILD INFORMATION",
        "1 NAME OF CHILD: MARIA LOURDES REYES SANTOS JR.",
        "2 SEX: FEMALE",
        "3 DATE OF BIRTH: 14 JUNE 1994",
        "4 PLACE OF BIRTH: PILAR, SORSOGON",
        "FATHER INFORMATION",
        "8 FATHER FULL NAME: JUAN PEDRO SANTOS",
        "9 FATHER CITIZENSHIP: FILIPINO",
        "MOTHER INFORMATION",
        "11 MOTHER MAIDEN NAME: ANA MARIA REYES",
        "12 MOTHER CITIZENSHIP: FILIPINO",
    )
    y = 140
    for text in rows:
        draw.text((740, y), text, fill="black", font=font)
        y += 42
        if text in {
            "CERTIFICATE OF LIVE BIRTH",
            "CHILD INFORMATION",
            "FATHER INFORMATION",
            "MOTHER INFORMATION",
        }:
            y += 22
    image.save(path, format="PNG")


class SyntheticPaddleRecognitionTests(unittest.TestCase):
    def test_actual_cpu_ocr_extracts_synthetic_psa_fields(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            image_path = Path(directory) / "synthetic_birth_certificate.png"
            make_synthetic_certificate(image_path)
            image = Image.open(image_path).convert("RGB")
            processed = preprocess_birth_certificate_image(np.asarray(image))
            raw_result = get_engine().ocr(processed, cls=True)

        recognized = _recognized_words(raw_result)
        fields = parse_psa_birth_certificate(group_ocr_words(recognized))

        self.assertGreater(len(recognized), 10)
        self.assertEqual(fields["firstName"], "MARIA")
        self.assertEqual(fields["middleName"], "LOURDES REYES")
        self.assertEqual(fields["lastName"], "SANTOS")
        self.assertEqual(fields["suffix"], "Jr.")
        self.assertEqual(fields["dateOfBirth"], "1994-06-14")
        self.assertEqual(fields["placeOfBirth"], "PILAR, SORSOGON")
        self.assertEqual(fields["sex"], "Female")
        self.assertEqual(fields["fatherFullName"], "JUAN PEDRO SANTOS")
        self.assertEqual(fields["fatherCitizenship"], "FILIPINO")
        self.assertEqual(fields["motherMaidenName"], "ANA MARIA REYES")
        self.assertEqual(fields["motherCitizenship"], "FILIPINO")


if __name__ == "__main__":
    unittest.main()
