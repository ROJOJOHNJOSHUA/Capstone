import assert from 'node:assert/strict';
import test from 'node:test';
import {
  getMarriageDocumentVerificationContextKey,
  verifyMarriageDocumentAnalysis,
} from './marriageDocumentVerification.js';

const brideName = { firstName: 'Maria', middleName: 'Clara', lastName: 'Santos' };
const groomName = { firstName: 'Jose', middleName: 'Rizal', lastName: 'Reyes' };

test('accepts a CENOMAR only when the matching name and no-marriage wording are present', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    groomName,
    analysis: {
      content: 'AIRAH CARDIENTE VIBAR does not appear in our National Indicis of Marriage',
    },
  });
  assert.equal(result.status, 'verified');
});

test('blocks a matching CENOMAR that says the name appears in the national marriage index', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    analysis: {
      content: 'AIRAH CARDIENTE VIBAR appears on our National Indicis of Marriage',
    },
  });
  assert.equal(result.status, 'ineligible');
});

test('accepts a matching name that does not appear on the national marriage index', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    analysis: {
      content: 'AIRAH CARDIENTE VIBAR does not appear on our National Indicis of Marriage',
    },
  });
  assert.equal(result.status, 'verified');
});

test('does not misread repeated negative index text as a positive marriage result', () => {
  const indexStatement = 'AIRAH CARDIENTE VIBAR does not appear in our National Indicis of Marriage';
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    analysis: {
      content: indexStatement,
      pages: [{ lines: [{ content: indexStatement }] }],
    },
  });
  assert.equal(result.status, 'verified');
});

test('blocks a matching CENOMAR that says the person is already married', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'groom_cenomar',
    groomName,
    analysis: { content: 'CENOMAR Jose Rizal Reyes is already married' },
  });
  assert.equal(result.status, 'ineligible');
});

test('requires manual review when the CENOMAR name does not match', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName,
    analysis: { content: 'CENOMAR certificate of no marriage record Maria Clara Cruz' },
  });
  assert.equal(result.status, 'review-required');
});

test('requires manual review when no-marriage-record wording is absent', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'groom_cenomar',
    groomName,
    analysis: { content: 'CENOMAR certificate of marriage record Jose Rizal Reyes' },
  });
  assert.equal(result.status, 'review-required');
});

test('does not confirm eligibility when the no-record and marriage wording conflict', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'bride_cenomar',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    analysis: {
      content: 'CENOMAR AIRAH CARDIENTE VIBAR does not appear in our National Indicis of Marriage but is already married',
    },
  });
  assert.equal(result.status, 'review-required');
});

test('verifies a sponsor document when marriage certificate wording is present', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'marriage_certificate_of_sponsor',
    brideName,
    groomName,
    analysis: { content: 'REPUBLIC OF THE PHILIPPINES CERTIFICATE OF MARRIAGE' },
  });
  assert.equal(result.status, 'verified');
});

test('requires review when a sponsor document does not contain marriage certificate wording', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'marriage_certificate_of_sponsor',
    brideName,
    groomName,
    analysis: { content: 'Birth Certificate' },
  });
  assert.equal(result.status, 'review-required');
});

test('checks both couple names on the Pre-Cana certificate', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'pre_cana_certificate',
    brideName,
    groomName,
    analysis: { content: 'Pre-Cana Seminar Certificate Maria Clara Santos and Jose Rizal Reyes' },
  });
  assert.equal(result.status, 'verified');
});

test('matches both names on a Cana 101 certificate when middle names are shown as initials', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'pre_cana_certificate',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    groomName: { firstName: 'John Joshua', middleName: 'Nicolas', lastName: 'Rojo' },
    analysis: {
      content: 'FAMILY AND HUMAN LIFE INITIAL CANA 101 SEMINAR NAME JOHN JOSHUA N ROJO AIRAH C VIBAR',
    },
  });
  assert.equal(result.status, 'verified');
});

test('requires both couple names on a Pre-Cana certificate', () => {
  const result = verifyMarriageDocumentAnalysis({
    documentType: 'pre_cana_certificate',
    brideName: { firstName: 'Airah', middleName: 'Cardiente', lastName: 'Vibar' },
    groomName: { firstName: 'John Joshua', middleName: 'Nicolas', lastName: 'Rojo' },
    analysis: {
      content: 'FAMILY AND HUMAN LIFE INITIAL CANA 101 SEMINAR NAME JOHN JOSHUA N ROJO AIRAH C CRUZ',
    },
  });
  assert.equal(result.status, 'review-required');
});

test('invalidates shared-document verification when either person identity changes', () => {
  const context = {
    documentType: 'marriage_certificate_of_sponsor',
    validationStageId: 'stage',
    brideName: { ...brideName, dateOfBirth: '2000-01-01' },
    groomName: { ...groomName, dateOfBirth: '1999-02-02' },
  };
  const original = getMarriageDocumentVerificationContextKey(context);
  const changedBride = getMarriageDocumentVerificationContextKey({
    ...context,
    brideName: { ...context.brideName, dateOfBirth: '2000-01-02' },
  });
  const changedGroom = getMarriageDocumentVerificationContextKey({
    ...context,
    groomName: { ...context.groomName, lastName: 'Changed' },
  });
  assert.notEqual(changedBride, original);
  assert.notEqual(changedGroom, original);
});
