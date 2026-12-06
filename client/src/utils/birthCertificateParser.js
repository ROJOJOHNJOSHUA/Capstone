const FIELD_LABELS = {
  fullName: [
    "child's name",
    'name of child',
    "registrant's name",
    'name of registrant',
    'full name',
    'complete name',
  ],
  birthdate: ['date of birth', 'birth date'],
  birthPlace: ['place of birth', 'birthplace'],
  fatherName: [
    "father's full name",
    'father full name',
    "father's name",
    'name of father',
  ],
  motherName: [
    "mother's full name",
    'mother full name',
    "mother's name",
    'name of mother',
    'mother maiden name',
    'maiden name',
  ],
  address: ['residence address', 'address'],
  contactNumber: ['contact number', 'telephone number', 'phone number', 'contact'],
};

const MONTHS = {
  january: 1, jan: 1,
  february: 2, feb: 2,
  march: 3, mar: 3,
  april: 4, apr: 4,
  may: 5,
  june: 6, jun: 6,
  july: 7, jul: 7,
  august: 8, aug: 8,
  september: 9, sep: 9, sept: 9,
  october: 10, oct: 10,
  november: 11, nov: 11,
  december: 12, dec: 12,
};

function escapeRegExp(value) {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function cleanValue(value) {
  return String(value || '')
    .replace(/[|_]+/g, ' ')
    .replace(/\s+/g, ' ')
    .replace(/^[\s:;,.\-]+|[\s:;,.\-]+$/g, '')
    .trim();
}

function findLabeledValue(lines, labels) {
  const labelPattern = [...labels]
    .sort((left, right) => right.length - left.length)
    .map(escapeRegExp)
    .join('|');
  const linePattern = new RegExp(
    `^\\s*(?:\\d+[a-z]?[.)]?\\s*)?(?:${labelPattern})\\b\\s*(?:[:\\-]\\s*)?(.*)$`,
    'i',
  );

  for (let index = 0; index < lines.length; index += 1) {
    const match = lines[index].match(linePattern);
    if (!match) continue;

    const inlineValue = cleanValue(match[1].split(
      /\s+(?=(?:(?:\d+[a-z]?[.)]?\s*)?(?:child|father|mother)\s+information|(?:\d+[a-z]?[.)]?\s*)?(?:first name|middle name|last name|suffix|sex|gender|date of birth|birth date|place of birth|birthplace|type of birth|citizenship|occupation|religion|address|residence|contact(?: number)?|telephone number|phone number|name of (?:child|father|mother)|(?:father|mother)(?:'s)?\s+(?:full\s+)?name))\b)/i
    )[0]);
    if (inlineValue) return inlineValue;

    for (let nextIndex = index + 1; nextIndex < Math.min(index + 4, lines.length); nextIndex += 1) {
      const candidate = cleanValue(lines[nextIndex]);
      if (!candidate) continue;
      if (/^(?:(?:\d+[a-z]?[.)]?\s*)?(?:child|father|mother)\s+information|(?:\d+[a-z]?[.)]?\s*)?(?:first name|middle name|last name|suffix|sex|gender|date of birth|birth date|place of birth|birthplace|type of birth|citizenship|occupation|religion|address|residence|contact(?: number)?|telephone number|phone number|name of (?:child|father|mother)|(?:father|mother)(?:'s)?\s+(?:full\s+)?name))\b/i.test(candidate)) {
        break;
      }
      return candidate;
    }
  }

  return '';
}

function findNumberedField(text, number, labelPattern, nextFieldPattern, maxLength = 220) {
  const startPattern = new RegExp(
    `(?:^|[\\s|])${number}\\s*[.)]?\\s*(?:${labelPattern})`,
    'i',
  );
  const start = text.match(startPattern);
  if (!start) return '';

  const valueStart = start.index + start[0].length;
  const remaining = text.slice(valueStart);
  const endPattern = new RegExp(`(?:^|\\s)(?:${nextFieldPattern})`, 'i');
  const end = remaining.search(endPattern);
  return cleanValue(remaining.slice(0, end < 0 ? maxLength : end)).slice(0, maxLength);
}

function cleanFormValue(value) {
  return cleanValue(value)
    .replace(/\([^)]*(?:first|middle|last|maiden|month|day|year|city|municipality|province)[^)]*\)/gi, ' ')
    .replace(/\b(?:first|middle|last|maiden|month|day|year)\b/gi, ' ')
    .replace(/^\s*(?:full\s+name|name(?:\s+of\s+(?:child|mother|father|registrant))?|maiden\s+name|place(?:\s+of\s+birth)?|date\s+of\s+birth)\b/i, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function cleanAddress(value) {
  const address = cleanFormValue(value);
  if (!address || /^(?:of\s+(?:the\s+)?(?:mother|father)|mother|father|residence|address)$/i.test(address)) {
    return '';
  }
  return address;
}

function cleanContactNumber(value) {
  const contact = cleanFormValue(value);
  const digitCount = contact.replace(/\D/g, '').length;
  return digitCount >= 7 && digitCount <= 15 ? contact : '';
}

function parseFormBirthdate(value) {
  const normalized = cleanFormValue(value);
  if (/^\d{4}[-/.]\d{1,2}[-/.]\d{1,2}\b/.test(normalized)) {
    return parseDate(normalized);
  }

  if (/[A-Za-z]/.test(normalized)) {
    const parsedTextDate = parseDate(normalized);
    if (parsedTextDate) return parsedTextDate;
  }

  const numbers = normalized.match(/\d{1,4}/g) || [];
  if (numbers.length >= 3) {
    return toIsoDate(Number(numbers[2]), Number(numbers[0]), Number(numbers[1]));
  }

  return parseDate(normalized);
}

function parseDate(value) {
  const text = cleanValue(value);
  if (!text) return '';

  let match = text.match(/\b(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})\b/);
  if (match) return toIsoDate(Number(match[1]), Number(match[2]), Number(match[3]));

  match = text.match(/\b([A-Za-z]+)\s+(\d{1,2}),?\s+(\d{4})\b/);
  if (match) {
    const month = MONTHS[match[1].toLowerCase()];
    if (month) return toIsoDate(Number(match[3]), month, Number(match[2]));
  }

  match = text.match(/\b(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})\b/);
  if (match) {
    const month = MONTHS[match[2].toLowerCase()];
    if (month) return toIsoDate(Number(match[3]), month, Number(match[1]));
  }

  match = text.match(/\b(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})\b/);
  if (match) {
    // Numeric dates are interpreted in the Philippines' day/month/year order.
    return toIsoDate(Number(match[3]), Number(match[2]), Number(match[1]));
  }

  return '';
}

function toIsoDate(year, month, day) {
  const date = new Date(Date.UTC(year, month - 1, day));
  if (
    date.getUTCFullYear() !== year ||
    date.getUTCMonth() !== month - 1 ||
    date.getUTCDate() !== day
  ) {
    return '';
  }
  return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function parseSex(lines, fullText) {
  const sexLine = lines.find((line) => /\b(?:sex|gender)\b/i.test(line));
  if (sexLine) {
    const value = sexLine.split(/(?:sex|gender)\b/i).slice(1).join(' ');
    const normalized = value.toLowerCase();
    const hasFemale = /\bfemale\b/.test(normalized);
    const hasMale = /\bmale\b/.test(normalized);
    if (hasFemale !== hasMale) {
      return { value: hasFemale ? 'Female' : 'Male', confidence: 'high' };
    }

    const singleLetter = normalized.match(/(?:^|[\s:;,])([mf])(?:$|[\s;,])/);
    if (singleLetter && !/female|male/.test(normalized)) {
      return { value: singleLetter[1].toLowerCase() === 'f' ? 'Female' : 'Male', confidence: 'low' };
    }
  }

  const hasFemale = /\bfemale\b/i.test(fullText);
  const hasMale = /\bmale\b/i.test(fullText);
  if (hasFemale !== hasMale) {
    return { value: hasFemale ? 'Female' : 'Male', confidence: 'low' };
  }
  return { value: '', confidence: 'none' };
}

const LAYOUT_LABEL_WORDS = new Set([
  'age', 'birth', 'barangay', 'born', 'certificate', 'children', 'citizenship',
  'city', 'day', 'date', 'delivery', 'father', 'female', 'first', 'grams', 'house',
  'hospital', 'including', 'institution', 'last', 'live', 'male', 'maiden', 'middle',
  'month', 'multiple', 'municipality', 'name', 'no', 'of', 'occupation', 'order',
  'place', 'province', 'religion', 'residence', 'sex', 'single', 'street', 'total',
  'twin', 'type', 'weight', 'year',
]);

function layoutLineNumber(line) {
  for (const word of (line.words || []).slice(0, 5)) {
    const match = String(word.text || '').match(/^\D*(\d{1,2})\D*$/);
    if (match) return Number(match[1]);
  }
  return null;
}

function flattenOcrLayout(blocks) {
  if (!Array.isArray(blocks)) return [];
  return blocks.flatMap((block) => (block.paragraphs || []).flatMap((paragraph) => (
    (paragraph.lines || []).map((line) => ({
      ...line,
      words: line.words || [],
    }))
  ))).sort((left, right) => (
    left.bbox.y0 - right.bbox.y0 || left.bbox.x0 - right.bbox.x0
  ));
}

function findNumberedLayoutLine(lines, number, labelPattern) {
  return lines.findIndex((line) => (
    layoutLineNumber(line) === number && labelPattern.test(line.text || '')
  ));
}

function findNextNumberedLayoutLine(lines, startIndex, number) {
  const fieldBottom = lines[startIndex]?.bbox.y1 ?? 0;
  for (let index = startIndex + 1; index < lines.length; index += 1) {
    const nextNumber = layoutLineNumber(lines[index]);
    if (nextNumber !== null && nextNumber > number
        && lines[index].bbox.y0 >= fieldBottom - 4
        && /^\d{1,2}[a-z]?[.)]$/i.test(String(lines[index].words[0]?.text || ''))) return index;
  }
  return lines.length;
}

function cleanLayoutNameToken(value) {
  const token = String(value || '').trim().replace(/^[^\p{L}\p{M}]+|[^\p{L}\p{M}.,'’\-]+$/gu, '');
  const normalized = token.toLowerCase().replace(/[.,'’\-]/g, '');
  if (
    !token
    || !/\p{L}/u.test(token)
    || normalized.length < 2
    || LAYOUT_LABEL_WORDS.has(normalized)
  ) {
    return '';
  }
  return token;
}

function collectLayoutFieldWords(
  lines,
  fieldIndex,
  fieldNumber,
  imageWidth,
  verticalOffset = -4,
  endIndex = null,
  maximumY = Number.POSITIVE_INFINITY,
) {
  if (fieldIndex < 0 || !imageWidth) return [];
  const field = lines[fieldIndex];
  const nextIndex = endIndex ?? findNextNumberedLayoutLine(lines, fieldIndex, fieldNumber);
  const nextY = lines[nextIndex]?.bbox.y0 ?? Number.POSITIVE_INFINITY;
  const minimumY = field.bbox.y1 + verticalOffset;
  return lines.flatMap((line) => line.words).filter((word) => {
    const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
    return centerY >= minimumY && centerY < Math.min(nextY, maximumY);
  });
}

// Assigns words to columns by their physical position. `raw` keeps every recognized word in the
// column; `used` keeps the accepted value words. A word that straddles a column boundary is ambiguous
// and is not assigned to either neighbour.
function layoutColumnEvidence(words, imageWidth, boundaries, { limits = null, skip = [] } = {}) {
  const columns = [[], [], []];
  const raw = [[], [], []];
  const ambiguous = [false, false, false];
  const outside = [];
  for (const word of words) {
    if (!String(word.text || '').trim() || skip.includes(word)) continue;
    const centerX = (word.bbox.x0 + word.bbox.x1) / 2;
    // Words beyond the printed name columns (field labels, the administrative column) belong to no name column.
    if (limits && (centerX < limits[0] || centerX >= limits[1])) {
      outside.push({ word, centerX });
      continue;
    }
    const ratio = centerX / imageWidth;
    const column = ratio < boundaries[0] ? 0 : ratio < boundaries[1] ? 1 : 2;
    raw[column].push(word);
    const token = cleanLayoutNameToken(word.text);
    if (!token) continue;
    const width = word.bbox.x1 - word.bbox.x0;
    const straddles = width > 0 && boundaries.some((boundary) => {
      const edge = boundary * imageWidth;
      return edge - word.bbox.x0 > width * 0.3 && word.bbox.x1 - edge > width * 0.3;
    });
    if (straddles) {
      const boundary = boundaries.find((edge) => (
        edge * imageWidth - word.bbox.x0 > width * 0.3
        && word.bbox.x1 - edge * imageWidth > width * 0.3
      ));
      const left = boundaries.indexOf(boundary);
      ambiguous[left] = true;
      ambiguous[left + 1] = true;
      continue;
    }
    columns[column].push({ token, centerX, word });
  }
  // A name-like word that touches the columns from outside may be a clipped part of a long name, so it
  // is reported as ambiguous instead of being silently dropped.
  if (limits) {
    const inside = columns.flat().map(({ word }) => word);
    for (const { word, centerX } of outside) {
      if (!cleanLayoutNameToken(word.text)) continue;
      const height = word.bbox.y1 - word.bbox.y0;
      const rowCenter = (word.bbox.y0 + word.bbox.y1) / 2;
      const leftSide = centerX < limits[0];
      const gap = Math.min(...inside
        .filter((other) => Math.abs((other.bbox.y0 + other.bbox.y1) / 2 - rowCenter) <= height)
        .map((other) => (leftSide ? other.bbox.x0 - word.bbox.x1 : word.bbox.x0 - other.bbox.x1)));
      if (gap <= height * 2) ambiguous[leftSide ? 0 : 2] = true;
    }
  }
  const used = columns.map((column) => column.sort((left, right) => left.centerX - right.centerX));
  return { values: used.map((column) => column.map(({ token }) => token).join(' ')), used: used.map((column) => column.map(({ word }) => word)), raw, ambiguous };
}

function editDistance(left, right) {
  const previous = Array.from({ length: right.length + 1 }, (_, index) => index);
  for (let row = 1; row <= left.length; row += 1) {
    let diagonal = previous[0];
    previous[0] = row;
    for (let column = 1; column <= right.length; column += 1) {
      const above = previous[column];
      previous[column] = Math.min(
        previous[column] + 1,
        previous[column - 1] + 1,
        diagonal + (left[row - 1] === right[column - 1] ? 0 : 1),
      );
      diagonal = above;
    }
  }
  return previous[right.length];
}

const CAPTION_NAMES = ['first', 'middle', 'last'];
const CAPTION_TOLERANCE = { first: 2, middle: 2, last: 1 };

// Identifies a printed (First)/(Middle)/(Last) caption even when OCR misspells it, e.g. "(Firmo)" or "(Las)".
function captionIdentity(text) {
  const letters = String(text || '').toLowerCase().replace(/[^a-z]/g, '');
  if (letters.length < 3) return null;
  return CAPTION_NAMES.find((name) => editDistance(letters, name) <= CAPTION_TOLERANCE[name]) || null;
}

// The three bracketed captions of one section form a single row in the fixed order First, Middle, Last.
// At least two must be recognisably spelled and none may contradict its position; an unreadable caption
// is then taken from its position in the row. Anything else is left unverified.
function findNameCaptions(words) {
  const rows = [];
  words
    .filter((word) => /^[(\[{]|[)\]}]$/.test(String(word.text || '').trim()))
    .sort((left, right) => left.bbox.y0 - right.bbox.y0)
    .forEach((word) => {
      const center = (word.bbox.y0 + word.bbox.y1) / 2;
      const row = rows.find((entry) => Math.abs(entry.center - center) <= Math.max(4, (word.bbox.y1 - word.bbox.y0) * 0.8));
      if (row) row.words.push(word);
      else rows.push({ center, words: [word] });
    });
  const verified = rows.map((row) => row.words.sort((left, right) => left.bbox.x0 - right.bbox.x0)).filter((row) => {
    if (row.length !== 3) return false;
    const identities = row.map((word) => captionIdentity(word.text));
    return identities.every((identity, index) => identity === null || identity === CAPTION_NAMES[index])
      && identities.filter(Boolean).length >= 2;
  });
  return verified.length === 1 ? verified[0] : null;
}

function nameColumnBoundaries(lines, fieldIndex, endIndex, fieldNumber, imageWidth) {
  if (fieldIndex < 0) return null;
  const nextIndex = endIndex ?? findNextNumberedLayoutLine(lines, fieldIndex, fieldNumber);
  const nextY = lines[nextIndex]?.bbox.y0 ?? Number.POSITIVE_INFINITY;
  const minimumY = lines[fieldIndex].bbox.y0 - 4;
  const bandWords = lines.flatMap((line) => line.words).filter((word) => {
    const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
    return centerY >= minimumY && centerY < nextY;
  });
  const captions = findNameCaptions(bandWords);
  if (!captions) return null;
  const [first, middle, last] = captions.map((word) => (word.bbox.x0 + word.bbox.x1) / 2);
  if (!(first < middle && middle < last)) return null;
  return {
    boundaries: [((first + middle) / 2) / imageWidth, ((middle + last) / 2) / imageWidth],
    // Each column is symmetric about its caption, so the outer columns reach half a column beyond it.
    limits: [first - (middle - first) / 2, last + (last - middle) / 2],
    captions,
  };
}

const NAME_SUFFIX = /^(?:jr|sr|ii|iii|iv)$/i;
const UNREADABLE_CONFIDENCE = 0.5;

// A generational suffix written after a name ("Rey, Jr.") is its own value, not part of the name.
function separateSuffix(used, value) {
  const tokens = value.split(' ').filter(Boolean);
  const last = tokens[tokens.length - 1];
  if (tokens.length < 2 || !NAME_SUFFIX.test(last.replace(/[.,]/g, ''))) return { name: value, suffix: '', words: [] };
  return {
    name: tokens.slice(0, -1).join(' '),
    suffix: last.replace(/^[.,]+|[,]+$/g, ''),
    words: used.filter((word) => cleanLayoutNameToken(word.text) === last).slice(-1),
  };
}

function extractLayoutName(lines, fieldIndex, fieldNumber, imageWidth, endIndex = null) {
  const words = collectLayoutFieldWords(lines, fieldIndex, fieldNumber, imageWidth, -4, endIndex);
  const columns = nameColumnBoundaries(lines, fieldIndex, endIndex, fieldNumber, imageWidth);
  if (!columns) {
    return {
      firstName: '', middleName: '', lastName: '', suffix: '',
      evidence: { ambiguous: true },
    };
  }
  const evidence = layoutColumnEvidence(words, imageWidth, columns.boundaries, {
    limits: columns.limits,
    skip: columns.captions,
  });
  // Low confidence is reported for review; only words Azure itself barely recognised are withheld.
  const values = evidence.values.map((value, index) => {
    const unreadable = evidence.used[index].some((word) => (
      typeof word.confidence === 'number' && word.confidence >= 0 && word.confidence < UNREADABLE_CONFIDENCE
    ));
    return evidence.ambiguous[index] || unreadable ? '' : value;
  });
  const firstSuffix = separateSuffix(evidence.used[0], values[0]);
  const lastSuffix = separateSuffix(evidence.used[2], values[2]);
  // Two suffixes in one name are contradictory, so neither is split off.
  const split = firstSuffix.suffix && lastSuffix.suffix ? null : (firstSuffix.suffix ? firstSuffix : lastSuffix);
  const [firstName, middleName, lastName] = [
    split === firstSuffix ? firstSuffix.name : values[0],
    values[1],
    split === lastSuffix && split.suffix ? lastSuffix.name : values[2],
  ];
  const suffixWords = split?.suffix ? split.words : [];
  return {
    firstName,
    middleName,
    lastName,
    suffix: split?.suffix || '',
    evidence: {
      firstName: { raw: evidence.raw[0], used: evidence.used[0], ambiguous: evidence.ambiguous[0] },
      middleName: { raw: evidence.raw[1], used: evidence.used[1], ambiguous: evidence.ambiguous[1] },
      lastName: { raw: evidence.raw[2], used: evidence.used[2], ambiguous: evidence.ambiguous[2] },
      suffix: { raw: suffixWords, used: suffixWords, ambiguous: false },
    },
  };
}

function extractLayoutDateOfBirth(lines) {
  // Item 3 often shares a text line with item 2 (SEX), so look for the "3." and DATE words themselves.
  const fieldIndex = lines.findIndex((line) => line.words.some((word, position) => (
    /^\D*3\D*$/.test(String(word.text || '')) && /^date$/i.test(line.words[position + 1]?.text || '')
  )));
  if (fieldIndex < 0) return { value: '', words: [] };
  const field = lines[fieldIndex];
  // Item numbers are printed with a period; a bare day number in the value row must not end the field.
  const nextIndex = findNumberedLayoutLine(lines, 4, /\bPLACE\b/i);
  const nextY = lines[nextIndex]?.bbox.y0 ?? Number.POSITIVE_INFINITY;
  const minimumX = field.words.find((word) => /^date$/i.test(word.text || ''))?.bbox.x0 ?? field.bbox.x0;
  const dateWords = lines.flatMap((line) => line.words)
    .filter((word) => {
      const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
      return centerY >= field.bbox.y1 - 4 && centerY < nextY && word.bbox.x1 > minimumX - 20;
    })
    .sort((left, right) => left.bbox.x0 - right.bbox.x0)
    .filter((word) => {
      const token = String(word.text || '').trim().replace(/[.,]/g, '');
      return /^\d{1,4}$/.test(token) || MONTHS[token.toLowerCase()];
    });
  const tokens = dateWords.map((word) => String(word.text || '').trim().replace(/[.,]/g, ''));
  const year = tokens.find((token) => /^\d{4}$/.test(token));
  const month = tokens.find((token) => MONTHS[token.toLowerCase()]);
  const numeric = tokens.filter((token) => /^\d{1,2}$/.test(token));
  let value = '';
  if (year) {
    if (month) {
      value = numeric.length ? toIsoDate(Number(year), MONTHS[month.toLowerCase()], Number(numeric[0])) : '';
    } else if (numeric.length >= 2) {
      // Day, Month, Year is the printed order of the PSA form.
      value = toIsoDate(Number(year), Number(numeric[1]), Number(numeric[0]));
    }
  }
  return { value: value || '', words: dateWords };
}

const COLUMN_CAPTIONS = {
  place: [['name', 'hospital', 'clinic', 'institution'], ['city', 'municipality'], ['province']],
  residence: [['house', 'street', 'barangay'], ['city', 'municipality'], ['province']],
};

function captionMatches(text, accepted) {
  const segments = String(text || '').toLowerCase().replace(/[^a-z/]/g, '').split('/').filter((segment) => segment.length >= 3);
  return segments.some((segment) => accepted.some((name) => editDistance(segment, name) <= Math.max(1, Math.floor(name.length / 4))));
}

const isBracketed = (word) => /^[(\[]|[)\]]$/.test(String(word.text || '').trim());

// The three bracketed captions of an address row, left to right. At least two must be recognisable and none may
// contradict its column, otherwise the columns are left unverified.
function findColumnCaptions(words, expected) {
  const rows = [];
  words
    .filter((word) => /^[(\[]/.test(String(word.text || '').trim()))
    .sort((left, right) => left.bbox.y0 - right.bbox.y0)
    .forEach((word) => {
      const center = (word.bbox.y0 + word.bbox.y1) / 2;
      const row = rows.find((entry) => Math.abs(entry.center - center) <= Math.max(4, (word.bbox.y1 - word.bbox.y0) * 0.8));
      if (row) row.words.push(word);
      else rows.push({ center, words: [word] });
    });
  return rows.map((row) => row.words.sort((left, right) => left.bbox.x0 - right.bbox.x0)).find((row) => {
    if (row.length !== 3) return false;
    const matches = row.map((word) => expected.map((accepted) => captionMatches(word.text, accepted)));
    const own = matches.map((entry, index) => entry[index]);
    const contradicts = matches.some((entry, index) => !entry[index] && entry.some(Boolean));
    return own.filter(Boolean).length >= 2 && !contradicts;
  }) || null;
}

const averageCharacterWidth = (word) => (word.bbox.x1 - word.bbox.x0) / Math.max(1, String(word.text || '').trim().length);

// Words separated by more than about two characters of white space belong to different printed columns.
function gapClusters(words) {
  const clusters = [];
  [...words].sort((left, right) => left.bbox.x0 - right.bbox.x0).forEach((word, index, sorted) => {
    const previous = sorted[index - 1];
    if (previous && word.bbox.x0 - previous.bbox.x1 <= 2.2 * Math.max(averageCharacterWidth(previous), averageCharacterWidth(word))) {
      clusters[clusters.length - 1].push(word);
    } else {
      clusters.push([word]);
    }
  });
  return clusters;
}

// Splits value words into the house/institution, city and province columns. With verified captions each column keeps
// only the contiguous run of words next to its caption, so administrative-column text is never appended.
function groupValueColumns(words, captions, imageWidth, cleanToken) {
  const join = (cluster) => cluster.map((word) => cleanToken(word.text)).filter(Boolean).join(' ');
  if (captions) {
    const edges = [captions[1].bbox.x0 - 4, captions[2].bbox.x0 - 4];
    const straddles = words.some((word) => edges.some((edge) => {
      const width = word.bbox.x1 - word.bbox.x0;
      return edge - word.bbox.x0 > width * 0.3 && word.bbox.x1 - edge > width * 0.3;
    }));
    if (!straddles) {
      const columns = [[], [], []];
      words.forEach((word) => {
        const centerX = (word.bbox.x0 + word.bbox.x1) / 2;
        columns[centerX < edges[0] ? 0 : centerX < edges[1] ? 1 : 2].push(word);
      });
      const clusters = columns.map((column) => gapClusters(column)[0] || []);
      return { parts: clusters.map(join).filter(Boolean), used: clusters.flat(), verified: true };
    }
  }
  return { parts: gapClusters(words).map(join).filter(Boolean), used: words, verified: false };
}

function extractLayoutPlace(lines, imageWidth) {
  const fieldIndex = findNumberedLayoutLine(lines, 4, /\bPLACE\b/i);
  const words = collectLayoutFieldWords(
    lines,
    fieldIndex,
    4,
    imageWidth,
    10,
    null,
    lines[fieldIndex]?.bbox.y0 + imageWidth * 0.13,
  );
  const candidates = words.filter((word) => cleanLayoutNameToken(word.text));
  const lastY = Math.max(...candidates.map((word) => (word.bbox.y0 + word.bbox.y1) / 2));
  const rowWords = candidates.filter((word) => (
    lastY - (word.bbox.y0 + word.bbox.y1) / 2 <= (word.bbox.y1 - word.bbox.y0) * 1.5
  ));
  const field = lines[fieldIndex];
  const bandWords = field ? lines.flatMap((line) => line.words).filter((word) => {
    const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
    return centerY >= field.bbox.y0 - 4 && centerY < field.bbox.y0 + imageWidth * 0.13;
  }) : [];
  // Item 4 prints three columns: house/institution, (City/Municipality) and (Province).
  const grouped = groupValueColumns(rowWords, findColumnCaptions(bandWords, COLUMN_CAPTIONS.place), imageWidth, cleanLayoutNameToken);
  const used = grouped.used.sort((left, right) => left.bbox.x0 - right.bbox.x0);
  // Words beyond the last value word (for example the administrative column) are not part of this field.
  const rightEdge = Math.max(...used.map((word) => word.bbox.x1)) + (candidates[0]?.bbox.y1 - candidates[0]?.bbox.y0 || 0);
  return {
    value: grouped.parts.join(', '),
    raw: words.filter((word) => word.bbox.x0 <= rightEdge),
    used,
    ambiguous: false,
  };
}

const cleanAddressToken = (value) => String(value || '').trim()
  .replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}.]+$/gu, '');

// Item 12 is the MOTHER's residence. It is only ever offered as a suggestion for the parishioner to confirm.
function extractLayoutResidence(lines, imageWidth, endIndex = null) {
  const empty = { value: '', raw: [], used: [], ambiguous: false };
  const fieldIndex = findNumberedLayoutLine(lines, 12, /\bRESIDENCE\b/i);
  if (fieldIndex < 0) return empty;
  const field = lines[fieldIndex];
  const nextIndex = endIndex ?? findNextNumberedLayoutLine(lines, fieldIndex, 12);
  const nextY = lines[nextIndex]?.bbox.y0 ?? field.bbox.y1 + imageWidth * 0.1;
  const band = lines.flatMap((line) => line.words).filter((word) => {
    const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
    return centerY >= field.bbox.y0 - 4 && centerY < nextY;
  });
  const captions = findColumnCaptions(band, COLUMN_CAPTIONS.residence);
  let valueWords;
  let cleanToken = cleanAddressToken;
  if (captions) {
    const captionCenter = captions.reduce((sum, word) => sum + (word.bbox.y0 + word.bbox.y1) / 2, 0) / captions.length;
    const captionHeight = Math.max(...captions.map((word) => word.bbox.y1 - word.bbox.y0));
    // Everything on the printed caption row (including "No., Street, Barangay)") is label text.
    // Only the caption columns count, so administrative-column text on the same row cannot move the boundary.
    const captionLeft = captions[0].bbox.x0 - 4;
    const captionRight = captions[2].bbox.x1 + 4;
    const captionBottom = Math.max(...band
      .filter((word) => Math.abs((word.bbox.y0 + word.bbox.y1) / 2 - captionCenter) <= captionHeight * 0.6
        && word.bbox.x0 >= captionLeft && word.bbox.x1 <= captionRight)
      .map((word) => word.bbox.y1));
    valueWords = band.filter((word) => (
      (word.bbox.y0 + word.bbox.y1) / 2 > captionBottom - captionHeight * 0.15
      && !isBracketed(word)
      && cleanAddressToken(word.text)
    ));
  } else {
    cleanToken = cleanLayoutNameToken;
    valueWords = band.filter((word) => !isBracketed(word) && cleanLayoutNameToken(word.text)
      && (word.bbox.y0 + word.bbox.y1) / 2 > field.bbox.y1);
  }
  if (!valueWords.length) return { ...empty, raw: band };
  const grouped = groupValueColumns(valueWords, captions, imageWidth, cleanToken);
  return {
    value: grouped.parts.join(', '),
    raw: band,
    used: grouped.used,
    ambiguous: false,
    verified: grouped.verified,
  };
}

const INK_SELECTED_MIN = 0.04;
const INK_SELECTED_MARGIN = 0.03;
const INK_SELECTED_RATIO = 1.6;
const SEX_MARK_GLYPHS = /^[xv×✓✔√✗✘☒☑]$/i;
const SELECTION_MARK_MIN_CONFIDENCE = 0.5;

function isSexMark(word) {
  const token = String(word.text || '').trim();
  if (SEX_MARK_GLYPHS.test(token)) return true;
  return /^x[a-z]{0,2}$/.test(token.toLowerCase().replace(/[^\p{L}]/gu, ''));
}

// The checkbox of each option is the blank (underlined) space just before its printed number, not the
// number or the word itself, so the region is bounded by the option number and the previous option.
function describeSexOptions(rowWords) {
  const found = rowWords
    .filter((word) => /^(?:male|female)$/i.test(String(word.text || '').trim()))
    .sort((left, right) => left.bbox.x0 - right.bbox.x0);
  if (found.length !== 2 || found[0].text.trim().toLowerCase() === found[1].text.trim().toLowerCase()) return null;
  return found.map((word, index) => {
    const height = Math.max(1, word.bbox.y1 - word.bbox.y0);
    const rowCenter = (word.bbox.y0 + word.bbox.y1) / 2;
    const number = rowWords
      .filter((other) => /^[12]$/.test(String(other.text || '').trim())
        && Math.abs((other.bbox.y0 + other.bbox.y1) / 2 - rowCenter) <= height
        && other.bbox.x1 <= word.bbox.x0 + 2 && word.bbox.x0 - other.bbox.x1 <= height * 2.5)
      .sort((left, right) => right.bbox.x1 - left.bbox.x1)[0];
    const right = (number ? number.bbox.x0 : word.bbox.x0) - 1;
    const left = Math.max(index === 0 ? Number.NEGATIVE_INFINITY : found[0].bbox.x1 + 1, right - height * 3.2);
    return {
      word,
      value: word.text.trim().toLowerCase() === 'male' ? 'Male' : 'Female',
      height,
      roi: right - left >= height
        ? { x0: left, x1: right, y0: word.bbox.y0 - height * 0.6, y1: word.bbox.y1 + height * 0.25 }
        : null,
    };
  });
}

function markedSexOption(mark, options, imageWidth) {
  const centerX = (mark.bbox.x0 + mark.bbox.x1) / 2;
  const centerY = (mark.bbox.y0 + mark.bbox.y1) / 2;
  const inside = options.find(({ roi, height }) => roi
    && centerX >= roi.x0 - height * 0.5 && centerX <= roi.x1 + height * 0.5
    && centerY >= roi.y0 - height && centerY <= roi.y1 + height);
  if (inside) return inside;
  // Without a usable checkbox region, a mark only belongs to the nearest option printed to its right.
  const nearest = options
    .filter(({ word }) => centerX <= word.bbox.x1 && word.bbox.x0 - centerX <= Math.max(word.bbox.y1 - word.bbox.y0, 1) * 5)
    .sort((left, right) => left.word.bbox.x0 - right.word.bbox.x0)[0];
  return nearest && nearest.word.bbox.x0 - centerX <= Math.max(imageWidth * 0.1, nearest.height * 5) ? nearest : null;
}

// Returns Male or Female only when exactly one option is marked. Both marked, neither marked, or Azure and
// the pixels disagreeing all leave the value blank for manual confirmation.
function extractLayoutSex(lines, imageWidth, inkAt = null) {
  const fieldIndex = findNumberedLayoutLine(lines, 2, /\bSEX\b/i);
  if (fieldIndex < 0) return { value: null, words: [] };
  const label = lines[fieldIndex].words.find((word) => /^sex$/i.test(String(word.text || '').trim()));
  const top = (label?.bbox.y0 ?? lines[fieldIndex].bbox.y0) - 2;
  const placeIndex = findNumberedLayoutLine(lines, 4, /\bPLACE\b/i);
  const bottom = lines[placeIndex]?.bbox.y0 ?? lines[fieldIndex].bbox.y1 + 100;
  const dateNumber = lines.flatMap((line) => line.words.map((word, position) => ({ word, next: line.words[position + 1] })))
    .find(({ word, next }) => /^\D*3\D*$/.test(String(word.text || '')) && /^date$/i.test(next?.text || ''));
  const limit = dateNumber ? dateNumber.word.bbox.x0 - 4 : Number.POSITIVE_INFINITY;
  const rowWords = lines.flatMap((line) => line.words).filter((word) => {
    const centerY = (word.bbox.y0 + word.bbox.y1) / 2;
    return centerY >= top && centerY < bottom && (word.bbox.x0 + word.bbox.x1) / 2 < limit;
  });
  const region = label ? { x0: label.bbox.x0, y0: top, x1: Number.isFinite(limit) ? limit : imageWidth, y1: bottom } : null;
  const options = describeSexOptions(rowWords);
  const allMarks = rowWords.filter(isSexMark);
  if (!options) return { value: '', words: allMarks, conflict: false, region, rois: [] };

  const ink = options.map(({ roi }) => (inkAt && roi ? inkAt(roi) : null));
  const measured = ink.every((amount) => amount !== null);
  let local = null;
  if (measured) {
    // A filled checkbox must hold clearly more ink than the other one; two equally inked boxes decide nothing.
    const decisive = (own, other) => own >= INK_SELECTED_MIN && own - other >= INK_SELECTED_MARGIN && own >= other * INK_SELECTED_RATIO;
    if (decisive(ink[0], ink[1])) local = options[0];
    else if (decisive(ink[1], ink[0])) local = options[1];
  }
  // A faint, unreadable selection mark is only trusted when it is the sole evidence and the pixels confirm it.
  const hasGlyph = allMarks.some((mark) => !mark.selectionMark);
  const marks = allMarks.filter((mark) => {
    if (!mark.selectionMark || (mark.confidence ?? 1) >= SELECTION_MARK_MIN_CONFIDENCE) return true;
    const option = markedSexOption(mark, options, imageWidth);
    return !hasGlyph && Boolean(option && local === option);
  });
  const marked = new Set();
  const used = [];
  marks.forEach((mark) => {
    const option = markedSexOption(mark, options, imageWidth);
    if (option) {
      marked.add(option);
      used.push(mark);
    }
  });
  const base = { words: used.length ? used : marks, region, rois: options.map(({ roi }) => roi), ink };
  if (marked.size > 1) return { ...base, value: '', conflict: true };
  if (marked.size === 1) {
    const [option] = [...marked];
    // Azure and the pixel analysis disagree, so the choice is left for manual confirmation.
    if (local && local !== option) return { ...base, value: '', conflict: true };
    return { ...base, value: option.value, conflict: false };
  }
  return local
    ? { ...base, value: local.value, words: [local.word], conflict: false }
    : { ...base, value: '', conflict: false };
}

function extractLayoutCitizenship(lines, fieldIndex, fieldNumber, imageWidth) {
  const raw = collectLayoutFieldWords(lines, fieldIndex, fieldNumber, imageWidth)
    .filter((word) => (word.bbox.x0 + word.bbox.x1) / 2 < imageWidth * 0.45);
  const used = raw.filter((word) => cleanLayoutNameToken(word.text));
  return { value: used.map((word) => cleanLayoutNameToken(word.text)).join(' '), raw, used };
}

function parsePsaLayout(blocks, imageWidth, { inkAt = null, formRight = null } = {}) {
  const lines = flattenOcrLayout(blocks);
  if (!lines.length || !imageWidth) return null;

  const residenceIndex = findNumberedLayoutLine(lines, 12, /\bRESIDENCE\b/i);
  const motherCitizenshipIndex = findNumberedLayoutLine(lines, 7, /\bCITIZENSHIP\b/i);
  const fatherCitizenshipIndex = findNumberedLayoutLine(lines, 14, /\bCITIZENSHIP\b/i);
  const numberedFatherNameIndex = findNumberedLayoutLine(lines, 13, /\bNAME\b/i);
  let fatherNameIndex = numberedFatherNameIndex;
  if (fatherNameIndex < 0 && residenceIndex >= 0 && fatherCitizenshipIndex > residenceIndex) {
    for (let index = residenceIndex + 1; index < fatherCitizenshipIndex; index += 1) {
      if (/\bNAME\b/i.test(lines[index].text || '')) fatherNameIndex = index;
    }
  }
  const childName = extractLayoutName(
    lines,
    findNumberedLayoutLine(lines, 1, /\bNAME\b/i),
    1,
    imageWidth,
  );
  const motherName = extractLayoutName(
    lines,
    findNumberedLayoutLine(lines, 6, /\bMAIDEN\b/i),
    6,
    imageWidth,
  );
  const fatherName = extractLayoutName(lines, fatherNameIndex, 13, imageWidth, fatherCitizenshipIndex);
  const residence = extractLayoutResidence(lines, imageWidth, fatherNameIndex > residenceIndex ? fatherNameIndex : null);

  const place = extractLayoutPlace(lines, imageWidth);
  const dateOfBirth = extractLayoutDateOfBirth(lines);
  const sex = extractLayoutSex(lines, imageWidth, inkAt);
  const motherCitizenship = extractLayoutCitizenship(lines, motherCitizenshipIndex, 7, imageWidth);
  const fatherCitizenship = extractLayoutCitizenship(lines, fatherCitizenshipIndex, 14, imageWidth);
  const regions = locateLayoutRegions(lines, imageWidth, formRight, sex.region);

  return {
    psaRecognized: findNumberedLayoutLine(lines, 1, /\bNAME\b/i) >= 0
      && findNumberedLayoutLine(lines, 6, /\bMAIDEN\b/i) >= 0,
    childName,
    motherName,
    fatherName,
    birthPlace: place.value,
    dateOfBirth: dateOfBirth.value,
    sex: sex.value,
    residence: residence.value,
    motherCitizenship: motherCitizenship.value,
    fatherCitizenship: fatherCitizenship.value,
    regions,
    evidence: {
      place,
      dateOfBirth,
      sex: { ...sex, ambiguous: Boolean(sex.conflict) },
      residence,
      motherCitizenship,
      fatherCitizenship,
    },
  };
}

// Printed item numbers that identify the supported PSA layout. They are validated by reading order before
// any region is derived from them, because other certificate versions number their fields differently.
const LAYOUT_ANCHORS = [
  [1, /\bNAME\b/i], [2, /\bSEX\b/i], [4, /\bPLACE\b/i], [6, /\bMAIDEN\b/i],
  [7, /\bCITIZENSHIP\b/i], [12, /\bRESIDENCE\b/i], [13, /\bNAME\b/i], [14, /\bCITIZENSHIP\b/i],
];

function locateLayoutRegions(lines, imageWidth, formRight, sexRegion) {
  const found = LAYOUT_ANCHORS.map(([number, pattern]) => {
    const index = findNumberedLayoutLine(lines, number, pattern);
    return { number, line: index >= 0 ? lines[index] : null };
  });
  const missing = found.filter(({ line }) => !line).map(({ number }) => number);
  const present = found.filter(({ line }) => line);
  const ordered = present.every((entry, index) => index === 0 || entry.line.bbox.y0 > present[index - 1].line.bbox.y0);
  const anchors = { found: present.map(({ number }) => number), missing, ordered };
  const line = (number) => found.find((entry) => entry.number === number)?.line || null;
  if (missing.length || !ordered) return { anchors, sections: null, region: null, fields: { sex: sexRegion || null } };

  const left = Math.min(...present.map(({ line: entry }) => entry.bbox.x0)) - 2;
  const right = formRight && formRight > left ? formRight : imageWidth;
  const occupation = findNumberedLayoutLine(lines, 16, /\bOCCUPATION\b/i);
  const fatherBottom = occupation >= 0 ? lines[occupation].bbox.y1 + 4 : null;
  const band = (top, bottom) => (bottom > top ? { x0: left, y0: top, x1: right, y1: bottom } : null);
  const sections = {
    child: band(line(1).bbox.y0 - 4, line(6).bbox.y0 - 2),
    mother: band(line(6).bbox.y0 - 2, line(13).bbox.y0 - 2),
    father: fatherBottom ? band(line(13).bbox.y0 - 2, fatherBottom) : null,
  };
  const populated = Object.values(sections).filter(Boolean);
  return {
    anchors,
    sections,
    region: sections.father && populated.length === 3
      ? { x0: left, y0: sections.child.y0, x1: right, y1: fatherBottom }
      : null,
    fields: {
      sex: sexRegion || null,
      place: band(line(4).bbox.y0 - 4, line(4).bbox.y0 + imageWidth * 0.13),
      residence: band(line(12).bbox.y0 - 4, line(13).bbox.y0 - 2),
    },
  };
}

export function extractBirthCertificateLayout(blocks, imageWidth, options) {
  return parsePsaLayout(blocks, imageWidth, options);
}

export function parseBirthCertificateText(text) {
  const source = String(text || '').replace(/\r/g, '\n');
  const lines = source
    .split(/\n+/)
    .map(cleanValue)
    .filter(Boolean);
  const birthdateText = findLabeledValue(lines, FIELD_LABELS.birthdate);
  const numberedFullName = findNumberedField(source, 1, 'NAME\\b', '2\\s*[.)]?\\s*SEX\\b');
  const numberedBirthdate = findNumberedField(
    source,
    3,
    '(?:\\w+\\s+)?OF\\s+BIRTH\\b',
    '4\\s*[.)]?\\s*PLACE\\b',
  );
  const numberedBirthPlace = findNumberedField(
    source,
    4,
    'PLACE(?:\\s+OF\\s+BIRTH)?\\b',
    '5\\s*[.)]?\\s*(?:NAME\\b|MAIDEN\\b|MOTHER\\b)',
  );
  const numberedMotherName = findNumberedField(
    source,
    5,
    '(?:NAME\\s+OF\\s+MOTHER|MOTHER(?:\\s+FULL\\s+NAME)?|MAIDEN(?:\\s+NAME)?)\\b',
    '(?:6\\s*[.)]?\\s*(?:(?:MOTHER\\s+)?(?:CITIZENSHIP|RELIGION))|7\\s*[.)]?\\s*RELIGION|8\\s*[.)]?\\s*(?:NAME|FATHER))\\b',
  );
  const numberedFatherName = findNumberedField(
    source,
    8,
    '(?:NAME\\s+OF\\s+FATHER|FATHER(?:\\s+FULL\\s+NAME)?)\\b',
    '(?:9\\s*[.)]?\\s*(?:(?:FATHER\\s+)?(?:CITIZENSHIP|RELIGION))|10\\s*[.)]?\\s*OCCUPATION)\\b',
  );
  const psaMotherName = findNumberedField(
    source,
    6,
    'MAIDEN(?:\\s+NAME)?\\b',
    '7\\s*[.)]?\\s*(?:CITIZENSHIP|RELIGION)\\b',
  );
  const psaFatherName = findNumberedField(
    source,
    13,
    'NAME\\b',
    '(?:14\\s*[.)]?\\s*(?:CITIZENSHIP|RELIGION)|15\\s*[.)]?\\s*RELIGION)\\b',
  );
  const sex = parseSex(lines, source);

  return {
    sex: sex.value,
    sexConfidence: sex.confidence,
    fields: {
      fullName: cleanFormValue(findLabeledValue(lines, FIELD_LABELS.fullName) || numberedFullName),
      birthdate: parseDate(birthdateText) || parseFormBirthdate(numberedBirthdate),
      birthPlace: cleanFormValue(findLabeledValue(lines, FIELD_LABELS.birthPlace) || numberedBirthPlace),
      fatherName: cleanFormValue(findLabeledValue(lines, FIELD_LABELS.fatherName))
        || cleanFormValue(numberedFatherName)
        || cleanFormValue(psaFatherName),
      motherName: cleanFormValue(findLabeledValue(lines, FIELD_LABELS.motherName))
        || cleanFormValue(numberedMotherName)
        || cleanFormValue(psaMotherName),
    },
  };
}

export function parseBirthCertificateOcrFields(text, blocks = null, imageWidth = 0, options = {}) {
  const parsed = parseBirthCertificateText(text);
  const layout = parsePsaLayout(blocks, imageWidth, options);
  const source = String(text || '').replace(/\r/g, '\n');
  const lines = source
    .split(/\n+/)
    .map(cleanValue)
    .filter(Boolean);
  const numberedMotherCitizenship = findNumberedField(
    source,
    6,
    'CITIZENSHIP\\b',
    '7\\s*[.)]?\\s*RELIGION\\b',
  );
  const numberedFatherCitizenship = findNumberedField(
    source,
    9,
    'CITIZENSHIP\\b',
    '10\\s*[.)]?\\s*(?:OCCUPATION|RELIGION)\\b',
  );
  const actualMotherCitizenship = findNumberedField(
    source,
    7,
    'CITIZENSHIP\\b',
    '8\\s*[.)]?\\s*RELIGION\\b',
  );
  const actualFatherCitizenship = findNumberedField(
    source,
    14,
    'CITIZENSHIP\\b',
    '15\\s*[.)]?\\s*RELIGION\\b',
  );
  const childName = layout?.childName;
  const motherName = layout?.motherName;
  const fatherName = layout?.fatherName;
  const childParts = childName
    ? [childName.firstName, childName.middleName, childName.lastName, childName.suffix].filter(Boolean)
    : [];
  const motherParts = motherName
    ? [motherName.firstName, motherName.middleName, motherName.lastName].filter(Boolean)
    : [];
  const fatherParts = fatherName
    ? [fatherName.firstName, fatherName.middleName, fatherName.lastName, fatherName.suffix].filter(Boolean)
    : [];
  const parentStart = lines.findIndex((line) => /(?:\b(?:mother|father|maiden)\b|^\s*(?:6|7|13|14)[.)]\s)/i.test(line));
  const childLines = parentStart < 0 ? lines : lines.slice(0, parentStart);
  const explicitFirstName = cleanFormValue(findLabeledValue(childLines, ['first name', 'given name']));
  const explicitMiddleName = cleanFormValue(findLabeledValue(childLines, ['middle name']));
  const explicitLastName = cleanFormValue(findLabeledValue(childLines, ['last name', 'family name']));
  const explicitSuffix = cleanFormValue(findLabeledValue(childLines, ['suffix']));

  // When the physical columns were read, never mix in text-split fallbacks (they copied neighbouring values).
  const hasSpatialLayout = Boolean(layout);

  return {
    firstName: hasSpatialLayout ? childName.firstName : explicitFirstName,
    middleName: hasSpatialLayout ? childName.middleName : explicitMiddleName,
    lastName: hasSpatialLayout ? childName.lastName : explicitLastName,
    suffix: hasSpatialLayout ? childName.suffix : explicitSuffix,
    fullName: hasSpatialLayout
      ? (childName.firstName && childName.lastName ? childParts.join(' ') : '')
      : (explicitFirstName && explicitLastName ? [explicitFirstName, explicitMiddleName, explicitLastName, explicitSuffix].filter(Boolean).join(' ') : ''),
    dateOfBirth: hasSpatialLayout ? layout.dateOfBirth : parsed.fields.birthdate,
    placeOfBirth: hasSpatialLayout ? layout.birthPlace : parsed.fields.birthPlace,
    sex: hasSpatialLayout ? layout.sex : '',
    fatherFullName: hasSpatialLayout ? (fatherName.firstName && fatherName.lastName ? fatherParts.join(' ') : '') : parsed.fields.fatherName,
    fatherCitizenship: hasSpatialLayout ? layout.fatherCitizenship : cleanFormValue(
      findLabeledValue(lines, ["father's citizenship", 'father citizenship', 'citizenship of father'])
        || numberedFatherCitizenship
        || actualFatherCitizenship,
    ),
    motherMaidenName: hasSpatialLayout ? (motherName.firstName && motherName.lastName ? motherParts.join(' ') : '') : parsed.fields.motherName,
    motherCitizenship: hasSpatialLayout ? layout.motherCitizenship : cleanFormValue(
      findLabeledValue(lines, ["mother's citizenship", 'mother citizenship', 'citizenship of mother'])
        || numberedMotherCitizenship
        || actualMotherCitizenship,
    ),
    // The mother's residence (field 12) is never used as the child's address, and on a recognised PSA form the
    // labelled "Address" lines belong to the attendant and informant, not to the child.
    address: layout?.psaRecognized ? '' : cleanAddress(findLabeledValue(lines, FIELD_LABELS.address)),
    // Item 12 is the mother's residence: a suggestion only, never applied to the current address automatically.
    suggestedAddress: hasSpatialLayout ? (layout.residence || '') : '',
    contactNumber: cleanContactNumber(findLabeledValue(lines, FIELD_LABELS.contactNumber)),
  };
}

export function calculateAgeInManila(birthdate, now = new Date()) {
  const match = String(birthdate || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!match) return '';

  const birthYear = Number(match[1]);
  const birthMonth = Number(match[2]);
  const birthDay = Number(match[3]);
  if (!toIsoDate(birthYear, birthMonth, birthDay)) return '';

  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);
  const today = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  const currentYear = Number(today.year);
  const currentMonth = Number(today.month);
  const currentDay = Number(today.day);

  let age = currentYear - birthYear;
  if (currentMonth < birthMonth || (currentMonth === birthMonth && currentDay < birthDay)) {
    age -= 1;
  }
  return age >= 0 ? age : '';
}
