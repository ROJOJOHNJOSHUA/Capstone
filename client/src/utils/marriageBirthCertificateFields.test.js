import test from 'node:test';
import assert from 'node:assert/strict';
import {
  detectSexRoleMismatch,
  getBlankBirthCertificateFields,
  getSuggestedAddressFields,
  mapBirthCertificateFields,
} from './marriageBirthCertificateFields.js';

test('flags a certificate whose sex does not match its Bride/Groom role', () => {
  assert.equal(detectSexRoleMismatch('Bride', 'Male'), true);
  assert.equal(detectSexRoleMismatch('Groom', 'Female'), true);
  assert.equal(detectSexRoleMismatch('Bride', 'Female'), false);
  assert.equal(detectSexRoleMismatch('Groom', 'Male'), false);
  assert.equal(detectSexRoleMismatch('Groom', ''), false);
});

const extracted = {
  firstName: 'Maria',
  middleName: null,
  lastName: 'Dela Cruz',
  suffix: 'Jr.',
  fullName: 'Maria Dela Cruz Jr.',
  dateOfBirth: '2000-07-13',
  placeOfBirth: 'Pilar, Sorsogon',
  sex: 'Female',
  fatherFullName: 'Juan Dela Cruz',
  fatherCitizenship: 'Filipino',
  motherMaidenName: 'Ana Santos',
  motherCitizenship: 'Filipino',
  address: 'Putiao, Pilar, Sorsogon',
  contactNumber: '09991234567',
};

test('maps structured certificate values to Bride or Groom fields and calculates Manila age', () => {
  const bride = mapBirthCertificateFields(
    extracted,
    'Bride',
    new Date('2026-07-12T16:00:00.000Z')
  );

  assert.equal(bride.bride_first_name, 'Maria');
  assert.equal(bride.bride_suffix, 'Jr.');
  assert.equal(bride.bride_full_name, 'Maria Dela Cruz Jr.');
  assert.equal(bride.bride_birthdate, '2000-07-13');
  assert.equal(bride.bride_age, '26');
  assert.equal(bride.bride_father_citizenship, 'Filipino');
  assert.equal(bride.bride_mother_name, 'Ana Santos');
  assert.equal(bride.bride_address, 'Putiao, Pilar, Sorsogon');
  assert.equal(bride.bride_contact_number, '09991234567');
  assert.equal(bride.groom_first_name, undefined);
  assert.deepEqual(mapBirthCertificateFields(extracted, 'Other'), {});
});

test('keeps extracted data out of filled fields and leaves unreadable values blank', () => {
  const fields = getBlankBirthCertificateFields({
    bride_first_name: 'Manually entered',
    bride_birthdate: '',
    bride_full_name: '',
  }, extracted, 'Bride', new Date('2026-07-14T00:00:00.000Z'));

  assert.equal(fields.bride_first_name, undefined);
  assert.equal(fields.bride_middle_name, undefined);
  assert.equal(fields.bride_birthdate, '2000-07-13');
  assert.equal(fields.bride_full_name, undefined);
  const matching = getBlankBirthCertificateFields({ groom_first_name: 'maria' }, extracted, 'Groom');
  assert.equal(matching.groom_full_name, 'Maria Dela Cruz Jr.');
  assert.deepEqual(getBlankBirthCertificateFields({}, extracted, 'Other'), {});
});

test('calculates age from an existing birth date instead of a different OCR date', () => {
  const fields = getBlankBirthCertificateFields(
    { bride_birthdate: '1990-01-02' }, extracted, 'Bride', new Date('2026-07-14T00:00:00.000Z')
  );
  assert.equal(fields.bride_birthdate, undefined);
  assert.equal(fields.bride_age, '36');
});

test('the mother residence is never applied to the address automatically and never replaces a typed address', () => {
  const parsed = { ...extracted, suggestedAddress: 'Purok 5, Dalisay, Norte', address: null };
  // Extracted values do not fill the current address from Item 12.
  assert.equal(getBlankBirthCertificateFields({}, parsed, 'Groom').groom_address, undefined);
  assert.equal(mapBirthCertificateFields(parsed, 'Groom').groom_address, '');
  // Only a confirmed, possibly edited suggestion is applied, and only to a blank address.
  assert.deepEqual(getSuggestedAddressFields({}, 'Purok 5,  Dalisay, Norte', 'Groom'), { groom_address: 'Purok 5, Dalisay, Norte' });
  assert.deepEqual(getSuggestedAddressFields({ groom_address: 'Typed by parishioner' }, 'Purok 5', 'Groom'), {});
  assert.deepEqual(getSuggestedAddressFields({}, '', 'Bride'), {});
  assert.deepEqual(getSuggestedAddressFields({}, 'Purok 5', 'Other'), {});
});
