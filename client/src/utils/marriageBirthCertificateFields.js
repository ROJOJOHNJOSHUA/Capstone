import { calculateAgeInManila } from './birthCertificateParser.js';

const FIELD_MAP = {
  firstName: 'first_name',
  middleName: 'middle_name',
  lastName: 'last_name',
  suffix: 'suffix',
  fullName: 'full_name',
  dateOfBirth: 'birthdate',
  placeOfBirth: 'birth_place',
  sex: 'sex',
  fatherFullName: 'father_name',
  fatherCitizenship: 'father_citizenship',
  motherMaidenName: 'mother_name',
  motherCitizenship: 'mother_citizenship',
  address: 'address',
  contactNumber: 'contact_number',
};

export function mapBirthCertificateFields(parsed, role, now) {
  if (!parsed || !['Bride', 'Groom'].includes(role)) return {};

  const prefix = role.toLowerCase();
  const values = Object.fromEntries(
    Object.entries(FIELD_MAP).map(([source, destination]) => [
      `${prefix}_${destination}`,
      parsed[source] || '',
    ])
  );
  values[`${prefix}_age`] = String(calculateAgeInManila(parsed.dateOfBirth, now) || '');
  return values;
}

export function detectSexRoleMismatch(role, sex) {
  const expected = { Bride: 'Female', Groom: 'Male' }[role];
  return Boolean(sex && expected && sex !== expected);
}

// The certificate's Item 12 is the mother's residence, so it is only ever applied to the current address after the
// parishioner confirms it, and only when that address is still blank.
export function getSuggestedAddressFields(current, suggestion, role) {
  if (!['Bride', 'Groom'].includes(role)) return {};
  const value = String(suggestion || '').replace(/\s+/g, ' ').trim();
  const key = `${role.toLowerCase()}_address`;
  if (!value || String(current?.[key] || '').trim()) return {};
  return { [key]: value };
}

export function getBlankBirthCertificateFields(current, parsed, role, now) {
  const mapped = mapBirthCertificateFields(parsed, role, now);
  if (!parsed || !['Bride', 'Groom'].includes(role)) return mapped;
  const prefix = role.toLowerCase();
  const existingBirthdate = String(current?.[`${prefix}_birthdate`] || '').trim();
  if (existingBirthdate) {
    mapped[`${prefix}_age`] = String(calculateAgeInManila(existingBirthdate, now) || '');
  }
  const conflictsWithManualName = ['first_name', 'middle_name', 'last_name', 'suffix'].some((part) => {
    const key = `${prefix}_${part}`;
    const existing = String(current?.[key] || '').trim();
    const recognized = String(mapped[key] || '').trim();
    return existing && recognized && existing.toLocaleLowerCase() !== recognized.toLocaleLowerCase();
  });
  return Object.fromEntries(
    Object.entries(mapped).filter(([key, value]) => (
      String(value || '').trim() && !String(current?.[key] || '').trim()
      && !(conflictsWithManualName && key === `${prefix}_full_name`)
    ))
  );
}
