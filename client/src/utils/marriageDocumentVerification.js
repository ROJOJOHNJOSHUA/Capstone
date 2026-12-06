function normalizeText(value) {
  return String(value || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
}

function getAnalysisText(analysis) {
  const pageLines = Array.isArray(analysis?.pages)
    ? analysis.pages.flatMap((page) => (page.lines || []).map((line) => line.content || ''))
    : [];
  return normalizeText([analysis?.content, ...pageLines].filter(Boolean).join(' '));
}

function hasExpectedName(text, person, { allowMiddleInitial = false } = {}) {
  const documentTokens = new Set(text.split(/\s+/));
  const requiredTokens = [
    person?.firstName,
    person?.lastName,
    person?.suffix,
  ]
    .flatMap((value) => normalizeText(value).split(/\s+/))
    .filter(Boolean);
  const middleNameTokens = normalizeText(person?.middleName).split(/\s+/).filter(Boolean);

  return requiredTokens.length > 0
    && requiredTokens.every((token) => documentTokens.has(token))
    && middleNameTokens.every((token) => documentTokens.has(token)
      || (allowMiddleInitial && documentTokens.has(token[0])));
}

function requiresNameMatch(documentType) {
  return documentType.startsWith('bride_')
    || documentType.startsWith('groom_')
    || documentType === 'pre_cana_certificate';
}

export function getMarriageDocumentVerificationContextKey({
  documentType,
  consentDecision,
  validationStageId,
  brideName,
  groomName,
}) {
  const relevantNames = documentType.startsWith('bride_')
    ? [brideName]
    : documentType.startsWith('groom_')
      ? [groomName]
      : [brideName, groomName];
  return JSON.stringify([
    documentType,
    consentDecision,
    validationStageId || '',
    ...relevantNames.map((person) => [
      person?.firstName || '',
      person?.middleName || '',
      person?.lastName || '',
      person?.suffix || '',
      person?.dateOfBirth || '',
    ]),
  ]);
}

export function verifyMarriageDocumentAnalysis({
  documentType,
  analysis,
  brideName,
  groomName,
}) {
  const text = getAnalysisText(analysis);
  if (!text) {
    return { status: 'review-required', message: 'OCR could not read document text. Review it manually or replace the file.' };
  }

  const nameMatch = documentType.startsWith('bride_')
    ? hasExpectedName(text, brideName)
    : documentType.startsWith('groom_')
      ? hasExpectedName(text, groomName)
      : documentType === 'pre_cana_certificate'
      ? hasExpectedName(text, brideName, { allowMiddleInitial: true })
        && hasExpectedName(text, groomName, { allowMiddleInitial: true })
        : true;

  if (requiresNameMatch(documentType) && !nameMatch) {
    return {
      status: 'review-required',
      message: 'The expected name was not clearly matched. Check the document or replace it.',
    };
  }

  if (documentType === 'bride_cenomar' || documentType === 'groom_cenomar') {
    const isCenomar = /\bcenomar\b/.test(text)
      || /\bcertificate of no (?:marriage|record of marriage)\b/.test(text);
    const nationalMarriageIndex = '(?:our )?national (?:indices|indicies|indicis|indexes?|index) of marriage';
    const indexPreposition = '(?:in|on)';
    const absentFromIndexPattern = new RegExp(`\\b(?:does not|do not|did not|not) appear ${indexPreposition} ${nationalMarriageIndex}\\b`);
    const indicatesIndexAbsence = absentFromIndexPattern.test(text);
    const textWithoutNegativeIndexStatement = text.replace(
      new RegExp(absentFromIndexPattern.source, 'g'),
      ' ',
    );
    const indicatesNoMarriage = /\bno\s+(?:record\s+of\s+)?marriage(?:\s+record)?\b/.test(text)
      || indicatesIndexAbsence;
    const indicatesMarriage = /\b(?:already married|previously married|formerly married|has been married|is married|married before)\b/.test(text)
      || new RegExp(`\\b(?:appears?|is listed|was found|is found|appeared) ${indexPreposition} ${nationalMarriageIndex}\\b`)
        .test(textWithoutNegativeIndexStatement);

    if (indicatesMarriage && !indicatesNoMarriage) {
      return {
        status: 'ineligible',
        message: 'This CENOMAR indicates a marriage record for the matching name. This Marriage reservation cannot proceed.',
      };
    }

    if ((!isCenomar && !indicatesIndexAbsence) || !indicatesNoMarriage || indicatesMarriage) {
      return {
        status: 'review-required',
        message: 'OCR could not clearly determine whether the matching name appears in the National Indicis of Marriage. Review it manually or replace the file.',
      };
    }
    return { status: 'verified', message: 'Name and CENOMAR wording matched.' };
  }

  const typePatterns = {
    bride_baptismal_certificate: /\bbaptism(?:al)?\b/,
    groom_baptismal_certificate: /\bbaptism(?:al)?\b/,
    bride_confirmation_certificate: /\bconfirmation\b/,
    groom_confirmation_certificate: /\bconfirmation\b/,
    marriage_certificate_of_sponsor: /\b(?:marriage certificate|certificate of marriage|marriage contract)\b/,
    pre_cana_certificate: /\b(?:pre cana|premarital|marriage preparation seminar|(?:initial )?cana 101 seminar)\b/,
  };
  if (!typePatterns[documentType]?.test(text)) {
    return {
      status: 'review-required',
      message: 'OCR could not confirm the required document type. Review it manually or replace the file.',
    };
  }

  if (documentType === 'marriage_certificate_of_sponsor') {
    return {
      status: 'verified',
      message: 'Marriage certificate wording matched. Sponsor details remain subject to parish review.',
    };
  }

  return { status: 'verified', message: 'Document type and required name checks passed.' };
}
