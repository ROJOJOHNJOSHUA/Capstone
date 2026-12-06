import test from 'node:test';
import assert from 'node:assert/strict';
import {
  createOcrSubmissionId,
  getBirthCertificateCropBounds,
  parseAzureBirthCertificateAnalysis,
} from './birthCertificateOcr.js';

test('exposes one upright PSA crop region that keeps child, mother and father rows', () => {
  const crop = getBirthCertificateCropBounds();
  assert.ok(crop.left >= 0 && crop.top >= 0 && crop.right <= 1 && crop.bottom <= 1);
  assert.ok(crop.right > crop.left && crop.bottom > crop.top);
});

test('parses Azure analysis text into validated marriage certificate fields', () => {
  const analysis = {
    content: [
      '1 NAME OF CHILD',
      'FIRST NAME: MARIA',
      'MIDDLE NAME: CLARA',
      'LAST NAME: SANTOS',
      'SUFFIX: JR.',
      '2 SEX: FEMALE',
      '3 DATE OF BIRTH: 14 JUNE 1994',
      '4 PLACE OF BIRTH: PILAR, SORSOGON',
      'MOTHER MAIDEN NAME: ANA REYES',
      'MOTHER CITIZENSHIP: FILIPINO',
      'FATHER FULL NAME: JUAN SANTOS',
      'FATHER CITIZENSHIP: FILIPINO',
    ].join('\n'),
    pages: [{
      width: 8,
      height: 10,
      lines: [],
      selectionMarks: [],
    }],
    keyValuePairs: [],
  };

  const result = parseAzureBirthCertificateAnalysis(analysis);
  assert.deepEqual(result.fields, {
    firstName: 'MARIA',
    middleName: 'CLARA',
    lastName: 'SANTOS',
    suffix: 'JR',
    fullName: 'MARIA CLARA SANTOS JR',
    dateOfBirth: '1994-06-14',
    placeOfBirth: 'PILAR, SORSOGON',
    sex: null,
    fatherFullName: 'JUAN SANTOS',
    fatherCitizenship: 'FILIPINO',
    motherMaidenName: 'ANA REYES',
    motherCitizenship: 'FILIPINO',
    address: null,
    suggestedAddress: null,
    contactNumber: null,
  });
  assert.equal(result.fieldConfidence.firstName, null);
});

test('rejects future birth dates and does not derive sex from names', () => {
  const analysis = {
    content: [
      'FIRST NAME: Alex',
      'LAST NAME: Doe',
      'DATE OF BIRTH: 01 January 2099',
    ].join('\n'),
    pages: [],
    keyValuePairs: [],
  };
  const result = parseAzureBirthCertificateAnalysis(analysis);
  assert.equal(result.fields.dateOfBirth, null);
  assert.equal(result.fields.sex, null);
});

test('uses explicitly section-qualified key-value pairs without copying a shared value span', () => {
  const pair = (key, value, offset) => ({
    key: { content: key },
    value: { content: value, spans: [{ offset, length: value.length }] },
    confidence: 0.96,
  });
  const result = parseAzureBirthCertificateAnalysis({
    content: '', pages: [],
    keyValuePairs: [
      pair('Child First Name', 'ALEX MARIE', 10),
      pair('Child Last Name', 'SAMPLE', 30),
      pair('Child Date of Birth', '15 March 2001', 40),
      pair('Mother Citizenship', 'FILIPINO', 80),
      pair('Father Citizenship', 'FILIPINO', 80),
    ],
  });
  assert.equal(result.fields.firstName, 'ALEX MARIE');
  assert.equal(result.fields.lastName, 'SAMPLE');
  assert.equal(result.fields.fullName, 'ALEX MARIE SAMPLE');
  assert.equal(result.fields.dateOfBirth, '2001-03-15');
  assert.equal(result.fields.motherCitizenship, null);
  assert.equal(result.fields.fatherCitizenship, null);
});

test('uses Azure layout polygons and selection marks for PSA-form name and parent fields', () => {
  const word = (content, x, y, width = 60) => ({
    content,
    confidence: 0.98,
    polygon: [x, y, x + width, y, x + width, y + 18, x, y + 18],
  });
  const line = (content, y, words) => ({
    content,
    polygon: [0, y, 800, y, 800, y + 20, 0, y + 20],
    words,
  });
  const lines = [
    line('1. NAME (First) (Middle) (Last)', 100, [
      word('1.', 30, 100, 25), word('NAME', 75, 100), word('(First)', 230, 100),
      word('(Middle)', 410, 100), word('(Last)', 610, 100),
    ]),
    line('John Joshua Nario Rojo', 120, [
      word('John', 190, 120), word('Joshua', 280, 120), word('Nario', 450, 120), word('Rojo', 610, 120),
    ]),
    line('2. SEX 3. DATE OF BIRTH', 150, [
      word('2.', 30, 150, 25), word('SEX', 75, 150), word('3.', 390, 150, 25),
      word('DATE', 430, 150), word('OF', 490, 150), word('BIRTH', 525, 150),
    ]),
    line('Male Female 14 October 2004', 170, [
      word('Male', 190, 170), word('Female', 275, 170), word('14', 555, 170),
      word('October', 610, 170), word('2004', 720, 170),
    ]),
    line('4. PLACE OF BIRTH', 210, [
      word('4.', 30, 210, 25), word('PLACE', 75, 210), word('OF', 145, 210), word('BIRTH', 180, 210),
    ]),
    line('Baclayon Bacacay Albay', 240, [
      word('Baclayon', 375, 240), word('Bacacay', 555, 240), word('Albay', 710, 240),
    ]),
    line('6. MAIDEN NAME (First) (Middle) (Last)', 300, [
      word('6.', 30, 300, 25), word('MAIDEN', 75, 300), word('NAME', 150, 300),
      word('(First)', 230, 300), word('(Middle)', 410, 300), word('(Last)', 610, 300),
    ]),
    line('Helen Lorania Narlo', 320, [
      word('Helen', 240, 320), word('Lorania', 420, 320), word('Narlo', 610, 320),
    ]),
    line('7. CITIZENSHIP', 350, [word('7.', 30, 350, 25), word('CITIZENSHIP', 75, 350)]),
    line('Filipino', 370, [word('Filipino', 170, 370)]),
    line('13. NAME (First) (Middle) (Last)', 500, [
      word('13.', 30, 500, 35), word('NAME', 75, 500), word('(First)', 230, 500),
      word('(Middle)', 410, 500), word('(Last)', 610, 500),
    ]),
    line('Rey Jr. Balisa Rojo', 520, [
      word('Rey', 240, 520, 40), word('Jr.', 285, 520, 30), word('Balisa', 420, 520), word('Rojo', 610, 520),
    ]),
    line('14. CITIZENSHIP', 550, [word('14.', 30, 550, 35), word('CITIZENSHIP', 75, 550)]),
    line('Filipino', 570, [word('Filipino', 170, 570)]),
  ];
  let offset = 0;
  const pageWords = [];
  const azureLines = lines.map((item) => {
    let position = 0;
    item.words.forEach((entry) => {
      const start = item.content.indexOf(entry.content, position);
      assert.notEqual(start, -1);
      pageWords.push({ ...entry, span: { offset: offset + start, length: entry.content.length } });
      position = start + entry.content.length;
    });
    const result = { content: item.content, polygon: item.polygon, spans: [{ offset, length: item.content.length }] };
    offset += item.content.length + 1;
    return result;
  });
  const analysis = {
    content: [
      '1. NAME (First) (Middle) (Last)',
      'John Joshua Nario Rojo',
      '2. SEX 3. DATE OF BIRTH: 14 October 2004',
      '4. PLACE OF BIRTH: Baclayon Bacacay Albay',
      '6. MAIDEN NAME: Helen Lorania Narlo',
      '7. CITIZENSHIP: Filipino',
      '13. NAME: Rey Jr. Balisa Rojo',
      '14. CITIZENSHIP: Filipino',
    ].join('\n'),
    pages: [{
      width: 800,
      height: 600,
      lines: azureLines,
      words: pageWords,
      selectionMarks: [{
        state: 'selected',
        confidence: 0.97,
        polygon: [285, 170, 300, 170, 300, 185, 285, 185],
      }],
    }],
    keyValuePairs: [],
  };
  const result = parseAzureBirthCertificateAnalysis(analysis);

  assert.equal(result.fields.firstName, 'John Joshua');
  assert.equal(result.fields.middleName, 'Nario');
  assert.equal(result.fields.lastName, 'Rojo');
  assert.equal(result.fields.sex, 'Female');
  assert.equal(result.fields.dateOfBirth, '2004-10-14');
  assert.equal(result.fields.placeOfBirth, 'Baclayon, Bacacay, Albay');
  assert.equal(result.fields.motherMaidenName, 'Helen Lorania Narlo');
  assert.equal(result.fields.fatherFullName, 'Rey Balisa Rojo Jr.');
  assert.equal(result.structuredFields.find((entry) => entry.section === 'FATHER' && entry.field === 'suffix').normalizedValue, 'Jr.');
  assert.equal(result.structuredFields.find((entry) => entry.section === 'FATHER' && entry.field === 'firstName').normalizedValue, 'Rey');
  assert.ok(result.fieldConfidence.firstName > 0.9);

  const entry = (section, key) => result.structuredFields.find((item) => item.section === section && item.field === key);
  assert.equal(entry('CHILD', 'firstName').normalizedValue, 'John Joshua');
  assert.equal(entry('CHILD', 'lastName').normalizedValue, 'Rojo');
  assert.equal(entry('MOTHER', 'firstName').normalizedValue, 'Helen');
  assert.equal(entry('MOTHER', 'lastName').normalizedValue, 'Narlo');
  assert.equal(entry('FATHER', 'firstName').normalizedValue, 'Rey');
  assert.equal(entry('FATHER', 'lastName').normalizedValue, 'Rojo');
  assert.equal(entry('FATHER', 'middleName').normalizedValue, 'Balisa');
  assert.equal(entry('CHILD', 'sex').normalizedValue, 'Female');
  assert.equal(entry('CHILD', 'firstName').rawValue, 'John Joshua');
  assert.ok(entry('CHILD', 'firstName').bbox.x1 > entry('CHILD', 'firstName').bbox.x0);
  assert.ok(entry('CHILD', 'firstName').confidence > 0.9);
  // Mother's values never leak into the child's section.
  const childValues = result.structuredFields.filter((item) => item.section === 'CHILD').map((item) => item.normalizedValue);
  assert.ok(!childValues.includes('Helen') && !childValues.includes('Narlo'));
  const uncertain = structuredClone(analysis);
  uncertain.pages[0].words.find((item) => item.content === 'John').confidence = 0.3;
  const reviewed = parseAzureBirthCertificateAnalysis(uncertain);
  assert.equal(reviewed.fields.firstName, null);
  assert.equal(reviewed.fields.fullName, null);
  assert.equal(reviewed.structuredFields.find((item) => item.section === 'CHILD' && item.field === 'firstName').requiresManualReview, true);
});

test('reads name columns when Azure misreads captions, flags low confidence and ignores the administrative column', () => {
  const word = (content, x, y, width, confidence = 0.97) => ({
    content, confidence, polygon: [x, y, x + width, y, x + width, y + 12, x, y + 12],
  });
  const lines = [
    [['1.', 145, 197, 7], ['NAME', 158, 198, 27], ['(Firmo)', 231, 197, 20, 0.34], ['(Middle]', 321, 195, 26, 0.65], ['(\u0627\u0633\u0645\u0627\u0621', 424, 194, 20, 0.23]],
    [['FOR', 527, 193, 17], ['OCRG', 547, 193, 24], ['USE', 574, 193, 16], ['ONLY:', 594, 193, 25]],
    [['ANA', 210, 204, 25, 0.64], ['MARIE', 245, 204, 35, 0.95], ['LUNA', 334, 203, 28, 0.9], ['SAMPLE', 418, 203, 35, 0.63]],
    [['Population', 527, 203, 40], ['Reference', 572, 203, 38], ['No.', 614, 203, 14]],
    [['2.', 144, 227, 10], ['SEX', 158, 227, 20]],
    [['6.', 146, 367, 8], ['MAIDEN', 160, 367, 35], ['(First)', 232, 368, 28], ['(Middle)', 320, 368, 28], ['(Last)', 422, 368, 22]],
    [['NAME', 163, 380, 24], ['Berta', 232, 381, 30], ['Cora', 321, 380, 24], ['Luna', 415, 381, 25]],
    [['1', 529, 377, 4], ['141004', 556, 373, 40]],
    [['7.', 146, 400, 8], ['CITIZENSHIP', 160, 400, 60], ['Filipino', 185, 409, 40]],
    [['13.', 144, 521, 12], ['NAME', 161, 521, 27], ['(First)', 243, 523, 20, 0.66], ['(Middle)', 330, 522, 27, 0.63], ['(Las)', 406, 522, 19, 0.67]],
    [['Carl', 234, 531, 22], [',', 255, 531, 3], ['Jr.', 261, 531, 14, 0.99], ['Mendez', 328, 530, 32, 0.68], ['Luna', 415, 531, 25, 0.93]],
    [['14.', 143, 548, 12], ['CITIZENSHIP', 160, 548, 60]],
    [['Filipino', 173, 556, 40]],
  ];
  let offset = 0;
  const pageWords = [];
  const pageLines = lines.map((entries) => {
    const content = entries.map(([text]) => text).join(' ');
    let position = 0;
    entries.forEach(([text, x, y, width, confidence]) => {
      const start = content.indexOf(text, position);
      pageWords.push({ ...word(text, x, y, width, confidence), span: { offset: offset + start, length: text.length } });
      position = start + text.length;
    });
    const top = Math.min(...entries.map((entry) => entry[2]));
    const left = Math.min(...entries.map((entry) => entry[1]));
    const right = Math.max(...entries.map((entry) => entry[1] + entry[3]));
    const result = { content, polygon: [left, top, right, top, right, top + 12, left, top + 12], spans: [{ offset, length: content.length }] };
    offset += content.length + 1;
    return result;
  });
  const result = parseAzureBirthCertificateAnalysis({
    content: pageLines.map((line) => line.content).join('\n'),
    pages: [{ width: 768, height: 1024, unit: 'pixel', lines: pageLines, words: pageWords, selectionMarks: [] }],
    keyValuePairs: [],
  });
  const entry = (section, key) => result.structuredFields.find((item) => item.section === section && item.field === key);

  assert.deepEqual(
    [result.fields.firstName, result.fields.middleName, result.fields.lastName, result.fields.fullName],
    ['ANA MARIE', 'LUNA', 'SAMPLE', 'ANA MARIE LUNA SAMPLE'],
  );
  assert.equal(entry('CHILD', 'lastName').validationStatus, 'low_confidence');
  assert.equal(entry('CHILD', 'lastName').requiresManualReview, true);
  assert.equal(entry('CHILD', 'lastName').rawValue, 'SAMPLE');
  assert.equal(result.fields.motherMaidenName, 'Berta Cora Luna');
  assert.equal(entry('MOTHER', 'firstName').rawValue, 'Berta');
  assert.equal(entry('MOTHER', 'lastName').rawValue, 'Luna');
  assert.equal(result.fields.fatherFullName, 'Carl Mendez Luna Jr.');
  assert.equal(entry('FATHER', 'firstName').normalizedValue, 'Carl');
  assert.equal(entry('FATHER', 'suffix').normalizedValue, 'Jr.');
  assert.equal(entry('FATHER', 'middleName').validationStatus, 'low_confidence');
  assert.equal(entry('FATHER', 'fullName').requiresManualReview, true);
  assert.equal(result.fields.motherCitizenship, 'Filipino');
  assert.equal(result.fields.fatherCitizenship, 'Filipino');
  assert.equal(result.fields.address, null);
});

test('sex is chosen from the marked checkbox, and a conflict between Azure and the pixels is left blank', () => {
  const word = (content, x, y, width = 60) => ({
    content, confidence: 0.98, polygon: [x, y, x + width, y, x + width, y + 18, x, y + 18],
  });
  const line = (content, y, words) => ({ content, polygon: [0, y, 800, y, 800, y + 20, 0, y + 20], words });
  const build = (marks) => ({
    content: '2. SEX\nMale Female\n4. PLACE OF BIRTH',
    pages: [{
      width: 800,
      height: 600,
      lines: [
        line('2. SEX', 150, [word('2.', 30, 150, 25), word('SEX', 75, 150)]),
        line('Male Female', 170, [word('Male', 190, 170), word('Female', 330, 170)]),
        line('4. PLACE OF BIRTH', 210, [word('4.', 30, 210, 25), word('PLACE', 75, 210)]),
      ],
      selectionMarks: marks,
    }],
    keyValuePairs: [],
  });
  const boxLeftOf = (x) => (box) => (box.x1 <= x + 2 && box.x1 > x - 40 ? 0.5 : 0.02);
  // Pixels show only the Female box filled; Azure reports no mark.
  const pixelsOnly = parseAzureBirthCertificateAnalysis(build([]), { inkAt: boxLeftOf(330) });
  assert.equal(pixelsOnly.fields.sex, 'Female');
  // Azure marks Male but the pixels show Female: ambiguous, so null.
  const conflict = parseAzureBirthCertificateAnalysis(
    build([{ state: 'selected', confidence: 0.9, polygon: [150, 170, 165, 170, 165, 185, 150, 185] }]),
    { inkAt: boxLeftOf(330) },
  );
  assert.equal(conflict.fields.sex, null);
  // Without pixel data, the Azure mark alone decides.
  const azureOnly = parseAzureBirthCertificateAnalysis(
    build([{ state: 'selected', confidence: 0.9, polygon: [150, 170, 165, 170, 165, 185, 150, 185] }]),
  );
  assert.equal(azureOnly.fields.sex, 'Male');
  const noMark = parseAzureBirthCertificateAnalysis(build([]));
  assert.equal(noMark.fields.sex, null);
  const bothMarks = parseAzureBirthCertificateAnalysis(build([
    { state: 'selected', confidence: 0.9, polygon: [150, 170, 165, 170, 165, 185, 150, 185] },
    { state: 'selected', confidence: 0.9, polygon: [295, 170, 310, 170, 310, 185, 295, 185] },
  ]));
  assert.equal(bothMarks.fields.sex, null);
});

// A fictional certificate that follows the geometry of a real PSA Certificate of Live Birth (768 x 1024 px).
function psaAnalysis({
  sexMarks = [['X', 163, 237, 10, 0.99, 12]],
  selectionMarks = [],
  residenceCaption = '(Chy/Municipality]',
  withCaptions = true,
} = {}) {
  const w = (text, x, y, width, confidence = 0.97, height = 12) => [text, x, y, width, confidence, height];
  const captions = (...entries) => (withCaptions ? entries : []);
  const rows = [
    [w('1.', 145, 197, 7), w('NAME', 158, 198, 27), w('(First)', 231, 197, 20), w('(Middle)', 321, 195, 26), w('(Last)', 424, 194, 20)],
    [w('FOR', 527, 193, 17), w('OCRG', 547, 193, 24), w('USE', 574, 193, 16), w('ONLY:', 594, 193, 25)],
    [w('ANA', 210, 204, 25), w('MARIE', 245, 204, 35), w('LUNA', 334, 203, 28), w('SAMPLE', 418, 203, 35)],
    [w('3.', 312, 224, 10), w('DATE', 330, 223, 20), w('OF', 357, 223, 10), w('BIRTH', 373, 223, 28), w('(day)', 419, 224, 20)],
    [w('2.', 144, 227, 10), w('SEX', 158, 227, 20)],
    [w('14', 388, 234, 14), w('October', 417, 235, 40), w('2004', 480, 234, 24)],
    [...sexMarks, w('.', 172, 240, 3, 0.2), w('1', 180, 241, 5, 0.9, 9), w('Male', 186, 241, 21, 0.83, 9),
      w('2', 251, 241, 5, 0.98, 9), w('Female', 258, 241, 30, 0.66, 9)],
    [w('4.', 144, 255, 8, 0.68), w('PLACE', 158, 254, 30), w('OF', 191, 254, 12),
      ...captions(w('(Name', 232, 254, 22, 0.88), w('(City/Municipality)', 349, 253, 85, 0.55), w('(Province)', 437, 252, 42, 0.79))],
    [w('REGISTRAR', 529, 258, 50)],
    [w('BIRTH', 158, 266, 28), w('House', 232, 263, 22, 0.62), w('No.,', 255, 262, 14, 0.68), w('Street,', 271, 262, 22, 0.84), w('Barangay)', 294, 262, 38, 0.65)],
    [w('Maraya', 286, 274, 42), w('Dalisay', 381, 274, 44), w('Norte', 472, 274, 30)],
    [w('41', 526, 279, 9)],
    [w('5a.', 140, 293, 12, 0.95), w('TYPE', 157, 292, 22), w('OF', 185, 292, 12), w('BIRTH', 202, 292, 30)],
    [w('6.', 146, 367, 8), w('MAIDEN', 160, 367, 35), w('(First)', 232, 368, 28), w('(Middle)', 320, 368, 28), w('(Last)', 422, 368, 22)],
    [w('NAME', 163, 380, 24), w('Berta', 232, 381, 30), w('Cora', 321, 380, 24), w('Luna', 415, 381, 25)],
    [w('1', 529, 377, 4), w('141004', 556, 373, 40)],
    [w('7.', 146, 400, 8), w('CITIZENSHIP', 160, 400, 60)],
    [w('Filipino', 185, 409, 40)],
    [w('12.', 144, 494, 14, 0.97), w('RESIDENCE', 161, 494, 50, 0.99), ...captions(w('(House', 226, 495, 26, 0.64), w('No.,', 251, 495, 14, 0.8),
      w('Street,', 267, 495, 22, 0.82), w('Barangay)', 289, 495, 38, 0.56), w(residenceCaption, 359, 495, 80, 0.56), w('(Province)', 461, 495, 42, 0.66))],
    [w('Purok', 281, 504, 30), w('5', 315, 504, 6), w('Dalisay', 375, 505, 44), w('Norte', 463, 505, 30), w('62', 521, 500, 12), w('84', 564, 500, 12)],
    [w('DAS729', 522, 511, 48, 0.12)],
    [w('13.', 144, 521, 12), w('NAME', 161, 521, 27), w('(First)', 243, 523, 20), w('(Middle)', 330, 522, 27), w('(Last)', 406, 522, 20)],
    [w('Carl', 234, 531, 22), w('Mendez', 328, 530, 32), w('Luna', 415, 531, 25)],
    [w('14.', 143, 548, 12), w('CITIZENSHIP', 160, 548, 60)],
    [w('Filipino', 173, 556, 40)],
    [w('16.', 142, 573, 12), w('OCCUPATION', 160, 572, 60)],
  ];
  let offset = 0;
  const words = [];
  const lines = rows.filter((entries) => entries.length).map((entries) => {
    const content = entries.map(([text]) => text).join(' ');
    let position = 0;
    entries.forEach(([text, x, y, width, confidence, height]) => {
      const start = content.indexOf(text, position);
      words.push({
        content: text, confidence, span: { offset: offset + start, length: text.length },
        polygon: [x, y, x + width, y, x + width, y + height, x, y + height],
      });
      position = start + text.length;
    });
    const top = Math.min(...entries.map((entry) => entry[2]));
    const left = Math.min(...entries.map((entry) => entry[1]));
    const right = Math.max(...entries.map((entry) => entry[1] + entry[3]));
    const bottom = Math.max(...entries.map((entry) => entry[2] + entry[5]));
    const line = { content, polygon: [left, top, right, top, right, bottom, left, bottom], spans: [{ offset, length: content.length }] };
    offset += content.length + 1;
    return line;
  });
  return {
    content: lines.map((line) => line.content).join('\n'),
    pages: [{ width: 768, height: 1024, unit: 'pixel', lines, words, selectionMarks }],
    tables: [{ columnCount: 5, rowCount: 7, boundingRegions: [{ pageNumber: 1, polygon: [122, 189, 516, 189, 516, 603, 122, 603] }] }],
    keyValuePairs: [],
  };
}

const sexMark = (x) => ['X', x, 237, 10, 0.99, 12];
const selectedMark = (x, confidence) => ({ state: 'selected', confidence, polygon: [x, 238, x + 10, 238, x + 10, 250, x, 250] });
const entryOf = (result, section, key) => result.structuredFields.find((item) => item.section === section && item.field === key);

test('reads Male, place of birth and the mother residence suggestion without printed labels or administrative text', () => {
  const result = parseAzureBirthCertificateAnalysis(psaAnalysis());
  assert.equal(result.fields.sex, 'Male');
  assert.equal(result.fields.placeOfBirth, 'Maraya, Dalisay, Norte');
  assert.equal(result.fields.suggestedAddress, 'Purok 5, Dalisay, Norte');
  // Item 12 is the mother's residence, so it is never copied into the current address.
  assert.equal(result.fields.address, null);
  assert.equal(entryOf(result, 'MOTHER', 'residence').normalizedValue, 'Purok 5, Dalisay, Norte');
  assert.equal(entryOf(result, 'CHILD', 'placeOfBirth').rawValue, 'Maraya Dalisay Norte');

  // Fields that already worked are unchanged.
  assert.deepEqual(
    [result.fields.firstName, result.fields.middleName, result.fields.lastName, result.fields.fullName],
    ['ANA MARIE', 'LUNA', 'SAMPLE', 'ANA MARIE LUNA SAMPLE'],
  );
  assert.equal(result.fields.dateOfBirth, '2004-10-14');
  assert.equal(result.fields.motherMaidenName, 'Berta Cora Luna');
  assert.equal(result.fields.motherCitizenship, 'Filipino');
  assert.equal(result.fields.fatherFullName, 'Carl Mendez Luna');
  assert.equal(result.fields.fatherCitizenship, 'Filipino');

  // Regions of interest come from the validated item numbers and the Azure polygons.
  assert.deepEqual(result.regions.anchors.missing, []);
  assert.ok(result.regions.anchors.ordered);
  const { sections, region, fields } = result.regions;
  assert.ok(sections.child.y1 <= sections.mother.y0 + 1 && sections.mother.y1 <= sections.father.y0 + 1);
  assert.ok(region.y0 < 200 && region.y1 > 580 && region.x1 === 516);
  assert.ok(fields.sex.y0 < 237 && fields.sex.y1 > 250 && fields.sex.x1 < 312);
  assert.ok(fields.residence.y0 < 495 && fields.residence.y1 > 516);
});

test('reads Female from a mark in the Female checkbox, including the multiplication-sign mark', () => {
  assert.equal(parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [sexMark(226)] })).fields.sex, 'Female');
  assert.equal(parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [['\u00d7', 227, 238, 9, 0.9, 11]] })).fields.sex, 'Female');
  assert.equal(parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [['\u00d7', 164, 238, 9, 0.9, 11]] })).fields.sex, 'Male');
});

test('leaves sex blank and flags review when both options or neither option are marked', () => {
  const both = parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [sexMark(163), sexMark(226)] }));
  assert.equal(both.fields.sex, null);
  assert.equal(entryOf(both, 'CHILD', 'sex').requiresManualReview, true);
  assert.equal(entryOf(both, 'CHILD', 'sex').validationStatus, 'ambiguous');
  const neither = parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [] }));
  assert.equal(neither.fields.sex, null);
  assert.equal(entryOf(neither, 'CHILD', 'sex').requiresManualReview, true);
  // Printing both option words is not a selection.
  assert.equal(neither.fields.sex, null);
});

test('measures the checkbox before each option number instead of the number itself', () => {
  const boxes = [];
  const ink = (box) => {
    boxes.push(box);
    return box.x1 < 200 ? 0.3 : 0.01;
  };
  // Azure did not recognise the X, but the Male checkbox is filled in the image.
  const pixelsOnly = parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [] }), { inkAt: ink });
  assert.equal(pixelsOnly.fields.sex, 'Male');
  assert.ok(boxes.every((box) => box.x1 <= 180 || (box.x0 >= 207 && box.x1 <= 251)));
  assert.ok(boxes.some((box) => box.x0 <= 163 && box.x1 >= 174));
  // Azure marks Male while the pixels show only the Female checkbox filled: conflict, so null.
  const conflict = parseAzureBirthCertificateAnalysis(psaAnalysis(), { inkAt: (box) => (box.x1 > 200 ? 0.3 : 0.01) });
  assert.equal(conflict.fields.sex, null);
  // Two equally inked checkboxes (printed underlines only) decide nothing, and a faint mark against a blank box does.
  assert.equal(parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [] }), { inkAt: () => 0.1 }).fields.sex, null);
  const faint = parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [] }), { inkAt: (box) => (box.x1 < 200 ? 0.056 : 0) });
  assert.equal(faint.fields.sex, 'Male');
});

test('ignores a faint unreadable selection mark when the X is recognised, but accepts a confident one', () => {
  const faint = parseAzureBirthCertificateAnalysis(psaAnalysis({ selectionMarks: [selectedMark(226, 0.1)] }));
  assert.equal(faint.fields.sex, 'Male');
  const confident = parseAzureBirthCertificateAnalysis(psaAnalysis({ sexMarks: [], selectionMarks: [selectedMark(226, 0.9)] }));
  assert.equal(confident.fields.sex, 'Female');
});

test('keeps the address columns when captions are missing and never builds an address from labels', () => {
  const result = parseAzureBirthCertificateAnalysis(psaAnalysis({ withCaptions: false }));
  assert.equal(result.fields.placeOfBirth, 'Maraya, Dalisay, Norte');
  assert.ok(!/house|street|barangay|municipality|province/i.test(`${result.fields.suggestedAddress} ${result.fields.placeOfBirth}`));
  const noResidence = psaAnalysis();
  noResidence.pages[0].lines = noResidence.pages[0].lines.filter((line) => !/^12\./.test(line.content));
  assert.equal(parseAzureBirthCertificateAnalysis(noResidence).fields.suggestedAddress, null);
});

test('creates a UUID-shaped idempotency key for an OCR submission', () => {
  assert.match(createOcrSubmissionId(), /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i);
});
