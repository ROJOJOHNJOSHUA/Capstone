import test from 'node:test';
import assert from 'node:assert/strict';
import {
  calculateAgeInManila,
  parseBirthCertificateOcrFields,
  parseBirthCertificateText,
} from './birthCertificateParser.js';

function makeOcrLine(text, y, words = []) {
  return {
    text,
    bbox: { x0: 0, y0: y, x1: 800, y1: y + 20 },
    words: words.map(({ text: word, x, width = 24 }) => ({
      text: word,
      confidence: 90,
      bbox: { x0: x - width / 2, y0: y, x1: x + width / 2, y1: y + 20 },
    })),
  };
}

function makeOcrWord(text, x) {
  return { text, x };
}

test('parses labeled birth certificate fields and sex', () => {
  const parsed = parseBirthCertificateText([
    "NAME OF CHILD: MARIA CLARA DELA CRUZ",
    'SEX: FEMALE',
    'DATE OF BIRTH: 13 July 2000',
    'PLACE OF BIRTH: PILAR, SORSOGON',
    "NAME OF FATHER: JUAN DELA CRUZ",
    "NAME OF MOTHER: ANA SANTOS",
  ].join('\n'));

  assert.equal(parsed.sex, 'Female');
  assert.equal(parsed.sexConfidence, 'high');
  assert.deepEqual(parsed.fields, {
    fullName: 'MARIA CLARA DELA CRUZ',
    birthdate: '2000-07-13',
    birthPlace: 'PILAR, SORSOGON',
    fatherName: 'JUAN DELA CRUZ',
    motherName: 'ANA SANTOS',
  });
});

test('leaves sex unassigned when both choices appear on a certificate', () => {
  const parsed = parseBirthCertificateText('SEX: Male / Female');
  assert.equal(parsed.sex, '');
  assert.equal(parsed.sexConfidence, 'none');
});

test('parses numbered Certificate of Live Birth fields', () => {
  const parsed = parseBirthCertificateText([
    '1. NAME (First) MARIA (Middle) CLARA (Last) DELA CRUZ',
    '2. SEX FEMALE 3. DTE OF BIRTH (month) 07 (day) 13 (year) 2000',
    '4. PLACE (City/Municipality) PILAR (Province) SORSOGON',
    '5. MAIDEN NAME (First) ANA (Middle) SANTOS (Last) DELA CRUZ',
    '6. CITIZENSHIP FILIPINO',
    '7. RELIGION CATHOLIC',
    '8. NAME OF FATHER (First) JUAN (Middle) SANTOS (Last) DELA CRUZ',
  ].join('\n'));

  assert.equal(parsed.sex, 'Female');
  assert.deepEqual(parsed.fields, {
    fullName: 'MARIA CLARA DELA CRUZ',
    birthdate: '2000-07-13',
    birthPlace: 'PILAR SORSOGON',
    fatherName: 'JUAN SANTOS DELA CRUZ',
    motherName: 'ANA SANTOS DELA CRUZ',
  });
});

test('does not split a full child name into guessed components without column geometry', () => {
  const parsed = parseBirthCertificateOcrFields([
    '1. NAME (First) (Middle) (Last)',
    'ALICIA MARIE TESTON',
    '2. SEX FEMALE',
    '3. DATE OF BIRTH 14 JUNE 1994',
    '6. MAIDEN NAME (First) (Middle) (Last)',
    'MARIA LUZ MENDOZA',
    '7. CITIZENSHIP FILIPINO',
    '13. NAME (First) (Middle) (Last)',
    'PEDRO JOSE ALVAREZ',
    '14. CITIZENSHIP FILIPINO',
  ].join('\n'));

  assert.equal(parsed.firstName, '');
  assert.equal(parsed.middleName, '');
  assert.equal(parsed.lastName, '');
  assert.equal(parsed.fullName, '');
  assert.equal(parsed.motherMaidenName, 'MARIA LUZ MENDOZA');
  assert.equal(parsed.fatherFullName, 'PEDRO JOSE ALVAREZ');
});

test('parses OCR fields from a synthetic Philippine birth certificate', () => {
  const parsed = parseBirthCertificateOcrFields([
    '1 NAME OF CHILD: MARIA CLARA REYES SANTOS JR.',
    'FIRST NAME: MARIA',
    'MIDDLE NAME: CLARA REYES',
    'LAST NAME: SANTOS',
    'SUFFIX: JR.',
    '2 SEX: FEMALE',
    '3 DATE OF BIRTH: 14 JUNE 1994',
    '4 PLACE OF BIRTH: PILAR, SORSOGON',
    '5 MOTHER MAIDEN NAME: ANA MARIA REYES',
    '6 MOTHER CITIZENSHIP: FILIPINO',
    '8 NAME OF FATHER: JUAN PEDRO SANTOS',
    '9 FATHER CITIZENSHIP: FILIPINO',
  ].join('\n'));

  assert.equal(parsed.firstName, 'MARIA');
  assert.equal(parsed.middleName, 'CLARA REYES');
  assert.equal(parsed.lastName, 'SANTOS');
  assert.equal(parsed.suffix, 'JR');
  assert.equal(parsed.fullName, 'MARIA CLARA REYES SANTOS JR');
  assert.equal(parsed.dateOfBirth, '1994-06-14');
  assert.equal(parsed.placeOfBirth, 'PILAR, SORSOGON');
  assert.equal(parsed.sex, '');
  assert.equal(parsed.fatherFullName, 'JUAN PEDRO SANTOS');
  assert.equal(parsed.fatherCitizenship, 'FILIPINO');
  assert.equal(parsed.motherMaidenName, 'ANA MARIA REYES');
  assert.equal(parsed.motherCitizenship, 'FILIPINO');
});

test('keeps parent names bounded and reads explicit address and contact labels', () => {
  const parsed = parseBirthCertificateOcrFields([
    'CHILD INFORMATION',
    '1 NAME OF CHILD: MARIA CLARA REYES',
    '2 SEX: FEMALE',
    '3 DATE OF BIRTH: 14 JUNE 1994',
    '4 PLACE OF BIRTH: PILAR, SORSOGON',
    'FATHER INFORMATION',
    '8 FATHER FULL NAME: JUAN PEDRO REYES',
    '9 FATHER CITIZENSHIP: FILIPINO',
    'MOTHER INFORMATION',
    '11 MOTHER FULL NAME: ANA MARIA REYES',
    '12 MOTHER CITIZENSHIP: FILIPINO',
    'ADDRESS: PUTIAO, PILAR, SORSOGON',
    'CONTACT NUMBER: 09991234567',
  ].join('\n'));

  assert.equal(parsed.fatherFullName, 'JUAN PEDRO REYES');
  assert.equal(parsed.motherMaidenName, 'ANA MARIA REYES');
  assert.equal(parsed.address, 'PUTIAO, PILAR, SORSOGON');
  assert.equal(parsed.contactNumber, '09991234567');
});

test('does not mistake section captions or short numbers for address and contact values', () => {
  const parsed = parseBirthCertificateOcrFields([
    'RESIDENCE OF MOTHER',
    'CONTACT NUMBER: 12345',
  ].join('\n'));

  assert.equal(parsed.address, '');
  assert.equal(parsed.contactNumber, '');
});

test('uses PSA form columns and checkmark position for portrait field extraction', () => {
  const lines = [
    makeOcrLine('1. NAME (First) (Middle) (Last)', 100, [
      makeOcrWord('1.', 45), makeOcrWord('NAME', 90),
      makeOcrWord('(First)', 252), makeOcrWord('(Middle)', 439), makeOcrWord('(Last)', 638),
    ]),
    makeOcrLine('John Joshua Nario Rojo', 120, [
      makeOcrWord('John', 220), makeOcrWord('Joshua', 302),
      makeOcrWord('Nario', 476), makeOcrWord('Rojo', 636),
    ]),
    makeOcrLine('2. SEX 3. DATE OF BIRTH', 150, [
      makeOcrWord('2.', 45), makeOcrWord('SEX', 90), makeOcrWord('3.', 400),
      makeOcrWord('DATE', 450), makeOcrWord('OF', 500), makeOcrWord('BIRTH', 550),
    ]),
    makeOcrLine('X Male Female 14 October 2004', 170, [
      makeOcrWord('X1', 132), makeOcrWord('Male', 220), makeOcrWord('Female', 304),
      makeOcrWord('14', 565), makeOcrWord('October', 655), makeOcrWord('2004', 761),
    ]),
    makeOcrLine('4. PLACE OF BIRTH', 210, [
      makeOcrWord('4.', 45), makeOcrWord('PLACE', 110), makeOcrWord('OF', 160), makeOcrWord('BIRTH', 200),
    ]),
    makeOcrLine('Baclayon Bacacay Albay', 240, [
      makeOcrWord('Baclayon', 399), makeOcrWord('Bacacay', 584), makeOcrWord('Albay', 752),
    ]),
    makeOcrLine('5a. TYPE OF BIRTH', 280, [
      makeOcrWord('5a.', 45), makeOcrWord('TYPE', 100), makeOcrWord('OF', 150), makeOcrWord('BIRTH', 200),
    ]),
    makeOcrLine('6. MAIDEN NAME (First) (Middle) (Last)', 300, [
      makeOcrWord('6.', 45), makeOcrWord('MAIDEN', 100), makeOcrWord('NAME', 150),
      makeOcrWord('(First)', 254), makeOcrWord('(Middle)', 436), makeOcrWord('(Last)', 635),
    ]),
    makeOcrLine('Helen Lorania Narlo', 320, [
      makeOcrWord('Helen', 272), makeOcrWord('Lorania', 460), makeOcrWord('Narlo', 637),
    ]),
    makeOcrLine('7. CITIZENSHIP 8. RELIGION', 350, [
      makeOcrWord('7.', 45), makeOcrWord('CITIZENSHIP', 120), makeOcrWord('8.', 495),
      makeOcrWord('RELIGION', 565),
    ]),
    makeOcrLine('Filipino Roman Catholic', 370, [
      makeOcrWord('Filipino', 199), makeOcrWord('Roman', 565), makeOcrWord('Catholic', 650),
    ]),
    makeOcrLine('8. RELIGION', 400, [makeOcrWord('8.', 45), makeOcrWord('RELIGION', 100)]),
    makeOcrLine('12. RESIDENCE (House No, Street, Barangay) (City) (Province)', 450, [
      makeOcrWord('12.', 45), makeOcrWord('RESIDENCE', 120),
    ]),
    makeOcrLine('Putiao Bacacay Albay', 470, [
      makeOcrWord('Putiao', 388), makeOcrWord('Bacacay', 555), makeOcrWord('Albay', 726),
    ]),
    makeOcrLine('NAME (First) (Middle) (Last)', 500, [
      makeOcrWord('NAME', 120), makeOcrWord('(First)', 277),
      makeOcrWord('(Middle)', 458), makeOcrWord('(Last)', 601),
    ]),
    makeOcrLine('Rey Jr Balisa Rojo', 520, [
      makeOcrWord('Rey', 286), makeOcrWord('Jr.', 344),
      makeOcrWord('Balisa', 469), makeOcrWord('Rojo', 627),
    ]),
    makeOcrLine('14. CITIZENSHIP 15. RELIGION', 550, [
      makeOcrWord('14.', 45), makeOcrWord('CITIZENSHIP', 120),
      makeOcrWord('15.', 495), makeOcrWord('RELIGION', 565),
    ]),
    makeOcrLine('Filipino Roman Catholic', 570, [
      makeOcrWord('Filipino', 172), makeOcrWord('Roman', 576), makeOcrWord('Catholic', 680),
    ]),
    makeOcrLine('15. RELIGION', 600, [makeOcrWord('15.', 45), makeOcrWord('RELIGION', 100)]),
  ];
  const blocks = [{ paragraphs: [{ lines }] }];
  const text = [
    '1. NAME (First) (Middle) (Last)',
    'John Joshua Nario Rojo',
    '2. SEX 3. DATE OF BIRTH: 14 October 2004',
    'X1 Male Female',
    '4. PLACE OF BIRTH: Baclayon Bacacay Albay',
    '6. MAIDEN NAME: Helen Lorania Narlo',
    '7. CITIZENSHIP: Filipino',
    '12. RESIDENCE: Putiao Bacacay Albay',
    '13. NAME: Rey Jr Balisa Rojo',
    '14. CITIZENSHIP: Filipino',
  ].join('\n');

  const parsed = parseBirthCertificateOcrFields(text, blocks, 800);

  assert.equal(parsed.firstName, 'John Joshua');
  assert.equal(parsed.middleName, 'Nario');
  assert.equal(parsed.lastName, 'Rojo');
  assert.equal(parsed.dateOfBirth, '2004-10-14');
  assert.equal(parsed.sex, 'Male');
  assert.equal(parsed.placeOfBirth, 'Baclayon, Bacacay, Albay');
  assert.equal(parsed.motherMaidenName, 'Helen Lorania Narlo');
  assert.equal(parsed.motherCitizenship, 'Filipino');
  assert.equal(parsed.fatherFullName, 'Rey Balisa Rojo Jr.');
  assert.equal(parsed.fatherCitizenship, 'Filipino');
  assert.equal(parsed.address, '');
});

test('derives name columns from the printed captions of a cropped image and keeps multi-word names', () => {
  const lines = [
    makeOcrLine('1. NAME (First) (Middle) (Last)', 100, [
      makeOcrWord('1.', 20), makeOcrWord('NAME', 60),
      makeOcrWord('(First)', 100), makeOcrWord('(Middle)', 300), makeOcrWord('(Last)', 385),
    ]),
    makeOcrLine('JUAN CARLOS SANTOS DELA CRUZ', 120, [
      makeOcrWord('JUAN', 60), makeOcrWord('CARLOS', 160), makeOcrWord('SANTOS', 310),
      makeOcrWord('DELA', 360), makeOcrWord('CRUZ', 410),
    ]),
    makeOcrLine('2. SEX 3. DATE OF BIRTH', 150, [
      makeOcrWord('2.', 20), makeOcrWord('SEX', 60), makeOcrWord('3.', 250),
      makeOcrWord('DATE', 300), makeOcrWord('OF', 340), makeOcrWord('BIRTH', 380),
    ]),
    makeOcrLine('Male Female 14 JUNE 1994', 170, [
      makeOcrWord('Male', 60), makeOcrWord('Female', 120), makeOcrWord('14', 290),
      makeOcrWord('JUNE', 340), makeOcrWord('1994', 410),
    ]),
    makeOcrLine('4. PLACE OF BIRTH', 220, [makeOcrWord('4.', 20), makeOcrWord('PLACE', 60)]),
  ];
  const parsed = parseBirthCertificateOcrFields('', [{ paragraphs: [{ lines }] }], 450);

  assert.equal(parsed.firstName, 'JUAN CARLOS');
  assert.equal(parsed.middleName, 'SANTOS');
  assert.equal(parsed.lastName, 'DELA CRUZ');
  assert.equal(parsed.fullName, 'JUAN CARLOS SANTOS DELA CRUZ');
  assert.equal(parsed.dateOfBirth, '1994-06-14');
});

test('does not copy the first name into the last name when the columns are not readable', () => {
  const parsed = parseBirthCertificateOcrFields('1. NAME (First) (Middle) (Last)\nJUSTIN', [], 0);
  assert.equal(parsed.firstName, '');
  assert.equal(parsed.lastName, '');
});

test('does not guess physical name columns when captions are missing', () => {
  const lines = [
    makeOcrLine('1. NAME', 100, [makeOcrWord('1.', 45), makeOcrWord('NAME', 90)]),
    makeOcrLine('ALEX MARIE SAMPLE', 120, [
      makeOcrWord('ALEX', 220), makeOcrWord('MARIE', 302), makeOcrWord('SAMPLE', 636),
    ]),
    makeOcrLine('2. SEX', 150, [makeOcrWord('2.', 45), makeOcrWord('SEX', 90)]),
  ];
  const parsed = parseBirthCertificateOcrFields('FIRST NAME: WRONG FALLBACK', [{ paragraphs: [{ lines }] }], 800);
  assert.equal(parsed.firstName, '');
  assert.equal(parsed.middleName, '');
  assert.equal(parsed.lastName, '');
});

test('keeps fields bounded when adjacent labels are separate OCR lines on the same row', () => {
  const lines = [
    makeOcrLine('3. DATE OF BIRTH', 100, [
      makeOcrWord('3.', 400), makeOcrWord('DATE', 450), makeOcrWord('OF', 500), makeOcrWord('BIRTH', 550),
    ]),
    makeOcrLine('2. SEX', 101, [makeOcrWord('2.', 45), makeOcrWord('SEX', 90)]),
    makeOcrLine('15 March 2001', 130, [
      makeOcrWord('15', 490), makeOcrWord('March', 570), makeOcrWord('2001', 690),
    ]),
    makeOcrLine('4. PLACE OF BIRTH', 160, [makeOcrWord('4.', 45), makeOcrWord('PLACE', 90)]),
    makeOcrLine('7. CITIZENSHIP', 220, [makeOcrWord('7.', 45), makeOcrWord('CITIZENSHIP', 110)]),
    makeOcrLine('8. RELIGION', 221, [makeOcrWord('8.', 495), makeOcrWord('RELIGION', 570)]),
    makeOcrLine('Filipino', 250, [makeOcrWord('Filipino', 200)]),
    makeOcrLine('Catholic', 250, [makeOcrWord('Catholic', 570)]),
    makeOcrLine('12. RESIDENCE', 300, [makeOcrWord('12.', 45), makeOcrWord('RESIDENCE', 110)]),
  ];
  const parsed = parseBirthCertificateOcrFields('', [{ paragraphs: [{ lines }] }], 800);
  assert.equal(parsed.dateOfBirth, '2001-03-15');
  assert.equal(parsed.motherCitizenship, 'Filipino');
});

test('calculates age using the Manila calendar date', () => {
  const now = new Date('2026-04-29T17:00:00.000Z');
  assert.equal(calculateAgeInManila('2008-04-30', now), 18);
  assert.equal(calculateAgeInManila('2008-05-01', now), 17);
  assert.equal(calculateAgeInManila('2030-01-01', now), '');
});
