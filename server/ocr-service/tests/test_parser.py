import unittest

from app.parser import OCRLine, OCRWord, group_ocr_words, parse_psa_birth_certificate


def line(text: str, y: float, x: float = 30) -> OCRLine:
    width = max(30, len(text) * 8)
    return OCRLine((OCRWord(text, 0.99, x, y, x + width, y + 24),))


class BirthCertificateParserTests(unittest.TestCase):
    def test_extracts_labeled_psa_fields_and_name_parts(self) -> None:
        source = [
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
        ]
        lines = [line(text, index * 36) for index, text in enumerate(source)]

        fields = parse_psa_birth_certificate(lines)

        self.assertEqual(fields, {
            "firstName": "MARIA",
            "middleName": "LOURDES REYES",
            "lastName": "SANTOS",
            "suffix": "Jr.",
            "fullName": "MARIA LOURDES REYES SANTOS Jr.",
            "dateOfBirth": "1994-06-14",
            "placeOfBirth": "PILAR, SORSOGON",
            "sex": "Female",
            "fatherFullName": "JUAN PEDRO SANTOS",
            "fatherCitizenship": "FILIPINO",
            "motherMaidenName": "ANA MARIA REYES",
            "motherCitizenship": "FILIPINO",
            "address": None,
            "contactNumber": None,
        })

    def test_extracts_only_explicit_address_and_contact_labels(self) -> None:
        lines = [
            line("CHILD INFORMATION", 0),
            line("ADDRESS: PUTIAO, PILAR, SORSOGON", 36),
            line("CONTACT NUMBER: 09991234567", 72),
            line("FATHER INFORMATION", 108),
            line("FATHER FULL NAME: JUAN PEDRO REYES", 144),
            line("MOTHER INFORMATION", 180),
            line("MOTHER FULL NAME: ANA MARIA REYES", 216),
        ]

        fields = parse_psa_birth_certificate(lines)

        self.assertEqual(fields["address"], "PUTIAO, PILAR, SORSOGON")
        self.assertEqual(fields["contactNumber"], "09991234567")
        self.assertEqual(fields["fatherFullName"], "JUAN PEDRO REYES")
        self.assertEqual(fields["motherMaidenName"], "ANA MARIA REYES")

    def test_rejects_section_caption_and_short_contact_value(self) -> None:
        fields = parse_psa_birth_certificate([
            line("RESIDENCE OF MOTHER", 0),
            line("CONTACT NUMBER: 12345", 36),
        ])

        self.assertIsNone(fields["address"])
        self.assertIsNone(fields["contactNumber"])

    def test_uses_bounding_boxes_for_split_name_columns(self) -> None:
        header = OCRLine((
            OCRWord("1 NAME", 0.99, 20, 10, 100, 30),
            OCRWord("(First)", 0.99, 180, 10, 240, 30),
            OCRWord("(Middle)", 0.99, 360, 10, 440, 30),
            OCRWord("(Last)", 0.99, 560, 10, 620, 30),
        ))
        values = OCRLine((
            OCRWord("MARIA", 0.99, 180, 45, 250, 66),
            OCRWord("LOURDES", 0.99, 360, 45, 455, 66),
            OCRWord("SANTOS", 0.99, 560, 45, 645, 66),
        ))
        later = [
            line("2 SEX: FEMALE", 90),
            line("FATHER INFORMATION", 126),
            line("FATHER FULL NAME: JUAN SANTOS", 162),
            line("MOTHER INFORMATION", 198),
            line("MOTHER MAIDEN NAME: ANA REYES", 234),
        ]

        fields = parse_psa_birth_certificate([header, values, *later])

        self.assertEqual(fields["firstName"], "MARIA")
        self.assertEqual(fields["middleName"], "LOURDES")
        self.assertEqual(fields["lastName"], "SANTOS")
        self.assertEqual(fields["fullName"], "MARIA LOURDES SANTOS")

    def test_ignores_ambiguous_sex_and_invalid_date(self) -> None:
        lines = [
            line("1 NAME OF CHILD: ANA REYES", 0),
            line("2 SEX: MALE FEMALE", 36),
            line("3 DATE OF BIRTH: 31 FEBRUARY 2000", 72),
            line("FATHER INFORMATION", 108),
            line("FATHER FULL NAME: JOSE REYES", 144),
            line("MOTHER INFORMATION", 180),
            line("MOTHER MAIDEN NAME: MARIA SANTOS", 216),
        ]

        fields = parse_psa_birth_certificate(lines)

        self.assertIsNone(fields["sex"])
        self.assertIsNone(fields["dateOfBirth"])

    def test_groups_paddle_words_by_vertical_position(self) -> None:
        lines = group_ocr_words((
            OCRWord("DATE", 0.99, 10, 10, 48, 30),
            OCRWord("OF", 0.99, 52, 11, 72, 30),
            OCRWord("BIRTH:", 0.99, 80, 10, 145, 30),
            OCRWord("14", 0.99, 155, 11, 178, 30),
            OCRWord("JUNE", 0.99, 185, 10, 236, 30),
            OCRWord("1994", 0.99, 242, 11, 291, 30),
            OCRWord("NEXT", 0.99, 10, 60, 55, 80),
        ))

        self.assertEqual(len(lines), 2)
        self.assertEqual(lines[0].text, "DATE OF BIRTH: 14 JUNE 1994")


if __name__ == "__main__":
    unittest.main()
