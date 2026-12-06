from __future__ import annotations

import re
import statistics
from dataclasses import dataclass
from typing import Iterable, Sequence


@dataclass(frozen=True)
class OCRWord:
    text: str
    confidence: float
    x0: float
    y0: float
    x1: float
    y1: float

    @property
    def center_x(self) -> float:
        return (self.x0 + self.x1) / 2

    @property
    def center_y(self) -> float:
        return (self.y0 + self.y1) / 2

    @property
    def height(self) -> float:
        return max(1.0, self.y1 - self.y0)


@dataclass(frozen=True)
class OCRLine:
    words: tuple[OCRWord, ...]

    @property
    def text(self) -> str:
        return " ".join(word.text for word in self.words).strip()

    @property
    def x0(self) -> float:
        return min(word.x0 for word in self.words)

    @property
    def y0(self) -> float:
        return min(word.y0 for word in self.words)

    @property
    def x1(self) -> float:
        return max(word.x1 for word in self.words)

    @property
    def y1(self) -> float:
        return max(word.y1 for word in self.words)

    @property
    def center_y(self) -> float:
        return (self.y0 + self.y1) / 2


def _clean(text: str) -> str:
    return re.sub(r"\s+", " ", str(text or "").replace("\u00a0", " ")).strip(" \t\r\n:;,.|-")


def group_ocr_words(words: Iterable[OCRWord]) -> list[OCRLine]:
    candidates = [word for word in words if _clean(word.text)]
    if not candidates:
        return []

    median_height = statistics.median(word.height for word in candidates)
    tolerance = max(8.0, median_height * 0.7)
    rows: list[list[OCRWord]] = []
    row_centers: list[float] = []

    for word in sorted(candidates, key=lambda item: (item.center_y, item.x0)):
        match = next(
            (
                index
                for index, center in enumerate(row_centers)
                if abs(word.center_y - center) <= tolerance
            ),
            None,
        )
        if match is None:
            rows.append([word])
            row_centers.append(word.center_y)
            continue
        rows[match].append(word)
        row_centers[match] = sum(item.center_y for item in rows[match]) / len(rows[match])

    return [
        OCRLine(tuple(sorted(row, key=lambda item: item.x0)))
        for row in sorted(rows, key=lambda row: min(word.y0 for word in row))
    ]


_NEXT_FIELD = re.compile(
    r"\s+\d{1,2}\s*[.)]?\s*(?:sex|gender|date\s+of\s+birth|place\s+of\s+birth|"
    r"(?:(?:father|mother)(?:'s)?\s+)?citizenship|occupation|religion|"
    r"type\s+of\s+birth|name\s+of\s+father|name\s+of\s+mother|"
    r"(?:father|mother)(?:'s)?\s+(?:full\s+)?name|address|residence|"
    r"contact(?:\s+number)?|telephone\s+number|phone\s+number)\b",
    re.IGNORECASE,
)
_FIELD_START = re.compile(
    r"^(?:\d{1,2}\s*[.)]?\s*)?(?:sex|gender|date\s+of\s+birth|place\s+of\s+birth|"
    r"citizenship|occupation|religion|type\s+of\s+birth|first\s+name|middle\s+name|"
    r"last\s+name|suffix|father|mother|maiden\s+name|address|residence|"
    r"contact(?:\s+number)?|telephone\s+number|phone\s+number)\b",
    re.IGNORECASE,
)


def _candidate_value(lines: Sequence[OCRLine], index: int, match: re.Match[str]) -> str:
    line = lines[index]
    inline = _clean(_NEXT_FIELD.split(line.text[match.end() :], maxsplit=1)[0])
    if inline and not re.fullmatch(r"[\W_]*", inline):
        return inline

    maximum_gap = max(100.0, (line.y1 - line.y0) * 4.5)
    for candidate in lines[index + 1 : index + 4]:
        if candidate.y0 - line.y1 > maximum_gap:
            break
        value = _clean(candidate.text)
        if not value:
            continue
        if _FIELD_START.search(value) or _NEXT_FIELD.search(f" {value}"):
            break
        if re.fullmatch(r"(?:(?:first|middle|last|suffix)\s*){2,}", value, re.IGNORECASE):
            continue
        return value
    return ""


def _find_value(lines: Sequence[OCRLine], patterns: Sequence[str]) -> str:
    for pattern in patterns:
        compiled = re.compile(pattern, re.IGNORECASE)
        for index, line in enumerate(lines):
            match = compiled.search(line.text)
            if match:
                value = _candidate_value(lines, index, match)
                if value:
                    return value[:240]
    return ""


def _find_index(lines: Sequence[OCRLine], patterns: Sequence[str]) -> int | None:
    for index, line in enumerate(lines):
        if any(re.search(pattern, line.text, re.IGNORECASE) for pattern in patterns):
            return index
    return None


def _name_from_grid(lines: Sequence[OCRLine]) -> tuple[str, str, str] | None:
    header_index = None
    anchors: dict[str, float] = {}

    for index, line in enumerate(lines):
        if not re.search(r"\b(?:1\s*[.)]?\s*)?name\b", line.text, re.IGNORECASE):
            continue
        for nearby in lines[index : min(index + 3, len(lines))]:
            for word in nearby.words:
                token = re.sub(r"[^a-z]", "", word.text.lower())
                if token in {"first", "middle", "last"}:
                    anchors[token] = word.center_x
        if len(anchors) == 3:
            header_index = index
            break

    if header_index is None:
        return None

    for candidate in lines[header_index + 1 : header_index + 5]:
        if _FIELD_START.search(candidate.text):
            break
        if candidate.y0 - lines[header_index].y1 > 180:
            break
        assigned: dict[str, list[str]] = {"first": [], "middle": [], "last": []}
        for word in candidate.words:
            field = min(anchors, key=lambda name: abs(word.center_x - anchors[name]))
            assigned[field].append(word.text)
        values = tuple(_clean(" ".join(assigned[key])) for key in ("first", "middle", "last"))
        if any(values):
            return values
    return None


_SUFFIXES = {
    "jr": "Jr.",
    "sr": "Sr.",
    "ii": "II",
    "iii": "III",
    "iv": "IV",
    "v": "V",
}


def _normalize_suffix(value: str) -> str:
    normalized = _clean(value).lower().rstrip(".")
    return _SUFFIXES.get(normalized, _clean(value))


def _split_name(value: str) -> tuple[str, str, str, str]:
    name = _clean(value)
    if not name:
        return "", "", "", ""

    suffix = ""
    words = name.split()
    if words and words[-1].lower().rstrip(".") in _SUFFIXES:
        suffix = _normalize_suffix(words.pop())
        name = " ".join(words)

    if "," in name:
        last, given = [part.strip() for part in name.split(",", 1)]
        given_parts = given.split()
        if given_parts:
            return given_parts[0], " ".join(given_parts[1:]), last, suffix

    words = name.split()
    if len(words) >= 3:
        return words[0], " ".join(words[1:-1]), words[-1], suffix
    if len(words) == 2:
        return words[0], "", words[1], suffix
    return "", "", "", suffix


def _parse_date(value: str) -> str | None:
    import datetime

    text = _clean(value).upper()
    text = re.sub(r"\b(?:DAY|MONTH|YEAR)\b", " ", text)
    text = re.sub(r"\s+", " ", text).strip()
    formats = (
        "%B %d, %Y",
        "%B %d %Y",
        "%d %B %Y",
        "%b %d, %Y",
        "%b %d %Y",
        "%d %b %Y",
        "%d/%m/%Y",
        "%d-%m-%Y",
        "%d.%m.%Y",
        "%Y-%m-%d",
        "%Y/%m/%d",
    )
    for date_format in formats:
        try:
            parsed = datetime.datetime.strptime(text, date_format).date()
        except ValueError:
            continue
        if parsed > datetime.date.today():
            return None
        return parsed.isoformat()
    return None


def _as_text(value: str) -> str | None:
    value = re.sub(r"\s+", " ", str(value or "").replace("\u00a0", " ")).strip(" \t\r\n:;,|")
    return value or None


def _as_address(value: str) -> str | None:
    normalized = _as_text(value)
    if not normalized or normalized.lower() in {
        "of mother",
        "of the mother",
        "of father",
        "of the father",
        "address",
        "residence",
    }:
        return None
    return normalized


def _as_contact_number(value: str) -> str | None:
    normalized = _as_text(value)
    digits = re.sub(r"\D", "", normalized or "")
    return normalized if 7 <= len(digits) <= 15 else None


def parse_psa_birth_certificate(lines: Sequence[OCRLine]) -> dict[str, str | None]:
    normalized_lines = [line for line in lines if _clean(line.text)]
    father_index = _find_index(
        normalized_lines,
        (
            r"\b(?:father(?:'s)?\s+(?:full\s+)?name|name\s+of\s+father)\b",
            r"^\s*(?:8|16)\s*[.)]?\s*(?:father|name)\b",
            r"\bfather\s+information\b",
        ),
    )
    mother_index = _find_index(
        normalized_lines,
        (
            r"\b(?:mother(?:'s)?\s+(?:(?:maiden|full)\s+)?name|name\s+of\s+mother|maiden\s+name)\b",
            r"^\s*(?:11|17)\s*[.)]?\s*(?:mother|maiden|name)\b",
            r"\bmother\s+information\b",
        ),
    )

    child_end = father_index if father_index is not None else len(normalized_lines)
    father_start = father_index if father_index is not None else 0
    mother_start = mother_index if mother_index is not None else len(normalized_lines)
    if mother_start < father_start:
        father_start, mother_start = 0, len(normalized_lines)
    child_lines = normalized_lines[:child_end]
    father_lines = normalized_lines[father_start:mother_start]
    mother_lines = normalized_lines[mother_start:]

    child_name_patterns = (
        r"\b(?:child(?:'s)?\s+name|name\s+of\s+(?:the\s+)?child|registrant(?:'s)?\s+name)\b",
        r"\b1\s*[.)]?\s*name\b",
    )
    full_name = _find_value(child_lines, child_name_patterns)

    first_name = _find_value(
        child_lines,
        (r"\bfirst\s+name\s*[:\-]", r"\bfirst\s+name\b"),
    )
    middle_name = _find_value(
        child_lines,
        (r"\bmiddle\s+name\s*[:\-]", r"\bmiddle\s+name\b"),
    )
    last_name = _find_value(
        child_lines,
        (r"\blast\s+name\s*[:\-]", r"\blast\s+name\b"),
    )
    suffix = _normalize_suffix(_find_value(child_lines, (r"\bsuffix\s*[:\-]?",)))

    grid_name = _name_from_grid(child_lines)
    if grid_name:
        first_name = first_name or grid_name[0]
        middle_name = middle_name or grid_name[1]
        last_name = last_name or grid_name[2]

    if full_name:
        split_first, split_middle, split_last, split_suffix = _split_name(full_name)
        first_name = first_name or split_first
        middle_name = middle_name or split_middle
        last_name = last_name or split_last
        suffix = suffix or split_suffix

    if not full_name and any((first_name, middle_name, last_name)):
        full_name = " ".join(
            part for part in (first_name, middle_name, last_name, suffix) if part
        )
    elif full_name:
        full_name = " ".join(
            part for part in (first_name, middle_name, last_name, suffix) if part
        ) or full_name

    date_text = _find_value(
        child_lines,
        (
            r"\b(?:3\s*[.)]?\s*)?date\s+of\s+birth\b",
            r"\bbirth\s+date\b",
        ),
    )
    place_of_birth = _find_value(
        child_lines,
        (
            r"\b(?:4\s*[.)]?\s*)?place\s+of\s+birth\b",
            r"\bbirthplace\b",
        ),
    )
    sex_text = _find_value(
        child_lines,
        (r"\b(?:2\s*[.)]?\s*)?(?:sex|gender)\b",),
    )
    sex_values = set(re.findall(r"\b(female|male)\b", sex_text, re.IGNORECASE))
    sex = next(iter(sex_values)).capitalize() if len(sex_values) == 1 else None

    father_name = _find_value(
        father_lines,
        (
            r"\b(?:father(?:'s)?\s+(?:full\s+)?name|name\s+of\s+(?:the\s+)?father)\b",
            r"\b(?:8|16)\s*[.)]?\s*(?:father|name)\b",
        ),
    )
    father_citizenship = _find_value(
        father_lines,
        (
            r"\b(?:father(?:'s)?\s+)?citizenship\b",
            r"\bcitizenship\s+of\s+(?:the\s+)?father\b",
            r"\b(?:9|16)\s*[.)]?\s*citizenship\b",
        ),
    )
    mother_name = _find_value(
        mother_lines,
        (
            r"\b(?:mother(?:'s)?\s+maiden\s+name|mother(?:'s)?\s+name|"
            r"mother(?:'s)?\s+full\s+name|maiden\s+name|name\s+of\s+(?:the\s+)?mother)\b",
            r"\b(?:11|17)\s*[.)]?\s*(?:mother|maiden|name)\b",
        ),
    )
    mother_citizenship = _find_value(
        mother_lines,
        (
            r"\b(?:mother(?:'s)?\s+)?citizenship\b",
            r"\bcitizenship\s+of\s+(?:the\s+)?mother\b",
            r"\b(?:12|17)\s*[.)]?\s*citizenship\b",
        ),
    )
    address = _find_value(
        normalized_lines,
        (r"^\s*(?:\d{1,2}\s*[.)]?\s*)?(?:residence\s+address|address|residence)\b",),
    )
    contact_number = _find_value(
        normalized_lines,
        (r"^\s*(?:\d{1,2}\s*[.)]?\s*)?(?:contact(?:\s+number)?|telephone\s+number|phone\s+number)\b",),
    )

    return {
        "firstName": _as_text(first_name),
        "middleName": _as_text(middle_name),
        "lastName": _as_text(last_name),
        "suffix": _as_text(suffix),
        "fullName": _as_text(full_name),
        "dateOfBirth": _parse_date(date_text),
        "placeOfBirth": _as_text(place_of_birth),
        "sex": sex,
        "fatherFullName": _as_text(father_name),
        "fatherCitizenship": _as_text(father_citizenship),
        "motherMaidenName": _as_text(mother_name),
        "motherCitizenship": _as_text(mother_citizenship),
        "address": _as_address(address),
        "contactNumber": _as_contact_number(contact_number),
    }
