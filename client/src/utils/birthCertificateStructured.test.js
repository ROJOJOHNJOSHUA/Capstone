import test from 'node:test';
import assert from 'node:assert/strict';
import { buildStructuredFields } from './birthCertificateStructured.js';

const box = (x0) => ({ x0, y0: 10, x1: x0 + 50, y1: 28 });
const word = (text, x0, confidence = 0.97) => ({ text, bbox: box(x0), confidence });
const part = (...words) => ({ raw: words, used: words });

const fields = {
  firstName: 'Ana Marie', middleName: '', lastName: 'Cruz', fullName: 'Ana Marie Cruz',
  dateOfBirth: '2000-01-02', placeOfBirth: '', sex: '', motherMaidenName: 'Rosa Lim Tan',
  motherCitizenship: '', fatherFullName: 'Ben Cruz', fatherCitizenship: 'Filipino',
};
const layout = {
  childName: {
    firstName: 'Ana Marie', middleName: '', lastName: 'Cruz',
    evidence: { firstName: part(word('Ana', 10), word('Marie', 70)), middleName: part(), lastName: part(word('Cruz', 400, 0.5)) },
  },
  motherName: {
    firstName: 'Rosa', middleName: 'Lim', lastName: 'Tan',
    evidence: { firstName: part(word('Rosa', 10)), middleName: part(word('Lim', 200)), lastName: part(word('Tan', 400)) },
  },
  fatherName: {
    firstName: 'Ben', middleName: '', lastName: 'Cruz',
    evidence: { firstName: part(word('Ben', 10)), middleName: part(), lastName: part(word('Cruz', 400)), ambiguous: [word('Jr.', 300)] },
  },
  evidence: {
    dateOfBirth: { value: '2000-01-02', words: [word('2', 10, 0.99)] },
    fatherCitizenship: { raw: [word('Filipino', 10)], used: [word('Filipino', 10)] },
  },
};

const find = (list, section, key) => list.find((entry) => entry.section === section && entry.field === key);

test('keeps child, mother and father separate with Azure word confidences and boxes', () => {
  const list = buildStructuredFields(layout, fields);
  assert.equal(find(list, 'MOTHER', 'middleName').normalizedValue, 'Lim');
  assert.equal(find(list, 'CHILD', 'middleName').normalizedValue, null);
  assert.equal(find(list, 'CHILD', 'firstName').confidence, 0.97);
  assert.deepEqual(find(list, 'CHILD', 'firstName').bbox, { x0: 10, y0: 10, x1: 120, y1: 28 });
});

test('missing values stay null and optional blanks are not flagged', () => {
  const list = buildStructuredFields(layout, fields);
  assert.equal(find(list, 'CHILD', 'placeOfBirth').normalizedValue, null);
  assert.equal(find(list, 'CHILD', 'placeOfBirth').requiresManualReview, true);
  assert.equal(find(list, 'CHILD', 'middleName').requiresManualReview, false);
  assert.equal(find(list, 'MOTHER', 'citizenship').normalizedValue, null);
});

test('flags low confidence and ambiguous words, and never invents confidence', () => {
  const list = buildStructuredFields(layout, fields);
  assert.equal(find(list, 'CHILD', 'lastName').validationStatus, 'low_confidence');
  assert.equal(find(list, 'FATHER', 'firstName').validationStatus, 'ambiguous');
  const noScores = buildStructuredFields({
    ...layout,
    childName: { ...layout.childName, evidence: { ...layout.childName.evidence, firstName: part({ text: 'Ana', bbox: box(10) }) } },
  }, fields);
  assert.equal(find(noScores, 'CHILD', 'firstName').confidence, null);
});

test('splits a generational suffix off the last name', () => {
  const list = buildStructuredFields({
    ...layout,
    fatherName: { ...layout.fatherName, lastName: 'Cruz Jr.' },
  }, fields);
  assert.equal(find(list, 'FATHER', 'lastName').normalizedValue, 'Cruz');
  assert.equal(find(list, 'FATHER', 'suffix').normalizedValue, 'Jr');
});
