// Builds the structured label/value record for each extracted field. It only reports what the
// layout read actually found: coordinates and confidences come from Azure word data, never from guesses.

export const LOW_CONFIDENCE_THRESHOLD = 0.8;
export const UNREADABLE_CONFIDENCE = 0.5;

const SUFFIX_PATTERN = /^(.*\S)\s+(JR|SR|II|III|IV)\.?$/i;
const NAME_PATTERN = /^[\p{L}\p{M}][\p{L}\p{M}.,'’\- ]*$/u;

function textOf(words) {
  return (words || []).map((word) => String(word.text || '').trim()).filter(Boolean).join(' ');
}

function unionBounds(words) {
  const boxes = (words || []).map((word) => word.bbox).filter((box) => box && box.x1 > box.x0 && box.y1 > box.y0);
  if (!boxes.length) return null;
  return {
    x0: Math.min(...boxes.map((box) => box.x0)),
    y0: Math.min(...boxes.map((box) => box.y0)),
    x1: Math.max(...boxes.map((box) => box.x1)),
    y1: Math.max(...boxes.map((box) => box.y1)),
  };
}

// The mean of Azure word confidences, or null when any word has no reported confidence.
function meanConfidence(words) {
  if (!words?.length) return null;
  const scores = words.map((word) => word.confidence);
  if (!scores.every((score) => typeof score === 'number' && Number.isFinite(score) && score >= 0 && score <= 1)) {
    return null;
  }
  return scores.reduce((sum, score) => sum + score, 0) / scores.length;
}

function validName(value) {
  const text = String(value || '').replace(/\s+/g, ' ').trim();
  return text && text.length <= 80 && NAME_PATTERN.test(text) ? text : null;
}

// Explains, in terms of the OCR engine versus the parser, why a value is missing or flagged.
function explain(status, evidence, confidence, hasRaw) {
  if (status === 'valid') return null;
  const percent = confidence === null ? null : Math.round(confidence * 100);
  if (status === 'ambiguous') {
    return evidence.ambiguous
      ? 'Parser: the column boundaries could not be verified, or a word crossed or touched the edge of its column.'
      : `OCR recognition: Azure confidence${percent === null ? '' : ` ${percent}%`} is below the readable minimum, so the value was withheld.`;
  }
  if (status === 'low_confidence') {
    return `OCR recognition: Azure confidence ${percent}% is below ${Math.round(LOW_CONFIDENCE_THRESHOLD * 100)}%; the value is kept but needs review.`;
  }
  if (status === 'invalid') return 'Parser validation: the recognized text is not a valid value for this field.';
  return hasRaw
    ? 'Parser: words were found but none could be accepted as the value.'
    : 'No words were recognized inside this field region.';
}

function field(section, key, label, normalized, evidence = {}, { optional = false } = {}) {
  const value = normalized || null;
  const used = evidence.used || [];
  const confidence = meanConfidence(used);
  let validationStatus = 'valid';
  if (evidence.ambiguous) {
    validationStatus = 'ambiguous';
  } else if (confidence !== null && confidence < UNREADABLE_CONFIDENCE) {
    // Azure itself barely recognised these words, so the value is withheld rather than guessed.
    validationStatus = 'ambiguous';
  } else if (confidence !== null && confidence < LOW_CONFIDENCE_THRESHOLD) {
    validationStatus = 'low_confidence';
  } else if (!value) {
    validationStatus = evidence.rawText && !optional ? 'invalid' : 'missing';
  }
  const requiresManualReview = validationStatus !== 'valid' && !(optional && validationStatus === 'missing');
  return {
    section,
    field: key,
    label,
    rawValue: evidence.rawText || null,
    normalizedValue: value,
    bbox: value ? unionBounds(used) : null,
    words: used.map((word) => ({ text: String(word.text || ''), bbox: word.bbox, confidence: word.confidence ?? null })),
    confidence,
    validationStatus,
    // An optional field that is simply blank on the certificate does not need review.
    requiresManualReview,
    reason: requiresManualReview ? explain(validationStatus, evidence, confidence, Boolean(evidence.rawText)) : null,
  };
}

function evidenceFor(parts, key) {
  const part = parts?.evidence?.[key];
  return {
    used: part?.used || [],
    rawText: textOf(part?.raw),
    ambiguous: Boolean(parts?.evidence?.ambiguous || part?.ambiguous),
  };
}

function splitSuffix(lastName) {
  const match = String(lastName || '').match(SUFFIX_PATTERN);
  return match ? { lastName: match[1], suffix: match[2] } : { lastName: lastName || '', suffix: '' };
}

function nameFields(section, parts, { withSuffix, fullKey, fullLabel, fullValue }) {
  const last = withSuffix ? splitSuffix(parts?.lastName) : { lastName: parts?.lastName || '', suffix: '' };
  const layoutSuffix = withSuffix ? (parts?.suffix || last.suffix) : '';
  const suffixEvidence = parts?.evidence?.suffix?.used?.length
    ? { used: parts.evidence.suffix.used, rawText: textOf(parts.evidence.suffix.raw) }
    : { used: [], rawText: layoutSuffix };
  const entries = [
    field(section, 'firstName', 'First Name', validName(parts?.firstName), evidenceFor(parts, 'firstName')),
    field(section, 'middleName', 'Middle Name', validName(parts?.middleName), evidenceFor(parts, 'middleName'), { optional: true }),
    field(section, 'lastName', 'Last Name', validName(last.lastName), evidenceFor(parts, 'lastName')),
  ];
  if (withSuffix) {
    entries.push(field(section, 'suffix', 'Suffix', validName(layoutSuffix), suffixEvidence, { optional: true }));
  }
  const full = field(section, fullKey, fullLabel, fullValue, {
    used: ['firstName', 'middleName', 'lastName'].flatMap((key) => parts?.evidence?.[key]?.used || []),
    rawText: ['firstName', 'middleName', 'lastName'].map((key) => textOf(parts?.evidence?.[key]?.raw)).filter(Boolean).join(' '),
    ambiguous: Boolean(parts?.evidence?.ambiguous),
  });
  // A full name is only as reliable as its weakest component, whatever the average confidence is.
  const weakest = entries.find((entry) => entry.validationStatus === 'low_confidence' && entry.normalizedValue);
  if (weakest && full.validationStatus === 'valid') {
    full.validationStatus = 'low_confidence';
    full.requiresManualReview = true;
    full.reason = `OCR recognition: ${weakest.label} has only ${Math.round(weakest.confidence * 100)}% Azure confidence; the full name needs review.`;
  }
  entries.push(full);
  return entries;
}

function simpleEvidence(part) {
  return {
    used: part?.used || part?.words || [],
    rawText: textOf(part?.raw || part?.words),
    ambiguous: Boolean(part?.ambiguous),
  };
}

// layout: result of the layout parse (null when only plain text was available).
// fields: the validated, normalized form fields that are returned to the form.
export function buildStructuredFields(layout, fields) {
  const child = layout?.childName;
  const mother = layout?.motherName;
  const father = layout?.fatherName;
  const evidence = layout?.evidence;
  return [
    ...nameFields('CHILD', child || {
      firstName: fields.firstName,
      middleName: fields.middleName,
      lastName: fields.lastName,
    }, { withSuffix: true, fullKey: 'fullName', fullLabel: 'Full Name', fullValue: fields.fullName }).map((entry) => (
      entry.field === 'lastName' ? { ...entry, normalizedValue: fields.lastName || null } : entry
    )),
    field('CHILD', 'dateOfBirth', 'Date of Birth', fields.dateOfBirth, simpleEvidence(evidence?.dateOfBirth)),
    field('CHILD', 'placeOfBirth', 'Place of Birth', fields.placeOfBirth, simpleEvidence(evidence?.place)),
    field('CHILD', 'sex', 'Sex', fields.sex, simpleEvidence(evidence?.sex)),
    ...nameFields('MOTHER', mother || {}, {
      withSuffix: false,
      fullKey: 'maidenName',
      fullLabel: 'Complete Maiden Name',
      fullValue: fields.motherMaidenName,
    }),
    field('MOTHER', 'citizenship', 'Citizenship', fields.motherCitizenship, simpleEvidence(evidence?.motherCitizenship)),
    // Item 12 is the mother's residence, offered only as a suggested address.
    field('MOTHER', 'residence', 'Residence (suggested address)', fields.suggestedAddress, simpleEvidence(evidence?.residence), { optional: true }),
    ...nameFields('FATHER', father || {}, {
      withSuffix: true,
      fullKey: 'fullName',
      fullLabel: 'Full Name',
      fullValue: fields.fatherFullName,
    }),
    field('FATHER', 'citizenship', 'Citizenship', fields.fatherCitizenship, simpleEvidence(evidence?.fatherCitizenship)),
  ];
}
