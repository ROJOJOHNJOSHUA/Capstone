import { useEffect, useRef, useState } from 'react';
import {
  extractBirthCertificate,
} from '../../services/api';
import {
  hashBirthCertificateFile,
  validateBirthCertificateFile,
  createOcrSubmissionId,
  prepareBirthCertificateForAzure,
  cropPreparedBirthCertificate,
} from '../../utils/birthCertificateOcr';
import { getBlankBirthCertificateFields, detectSexRoleMismatch } from '../../utils/marriageBirthCertificateFields';

const DOCUMENT_TYPES = {
  Bride: 'bride_birth_certificate',
  Groom: 'groom_birth_certificate',
};

const ROLES = ['Bride', 'Groom'];

function slotIndicator(slot, entry) {
  if (!slot.file) return '';
  if (slot.error) return 'Extraction Failed';
  if (slot.loading && /Checking/.test(slot.status || '')) return 'Document Uploaded';
  if (entry?.busy) return 'Enhancing Image Quality';
  if (slot.loading) return /Validat/.test(slot.status || '') ? 'Validating Extracted Values' : 'Extracting Information';
  if (slot.parsed) {
    const missing = [...REVIEW_FIELDS].some((key) => !slot.parsed[key]);
    return missing || slot.sexMismatch || slot.needsReview ? 'Requires Review' : 'Information Extracted Successfully';
  }
  return 'Document Uploaded';
}

const PREVIEW_FIELDS = [
  ['firstName', 'First name'],
  ['middleName', 'Middle name'],
  ['lastName', 'Last name'],
  ['suffix', 'Suffix'],
  ['fullName', "Child's full name"],
  ['age', 'Age'],
  ['dateOfBirth', 'Date of birth'],
  ['placeOfBirth', 'Place of birth'],
  ['sex', 'Sex'],
  ['address', 'Address'],
  ['contactNumber', 'Contact'],
  ['fatherFullName', "Father's full name"],
  ['fatherCitizenship', "Father's citizenship"],
  ['motherMaidenName', "Mother's full name"],
  ['motherCitizenship', "Mother's citizenship"],
];

const REVIEW_FIELDS = new Set([
  'firstName',
  'lastName',
  'dateOfBirth',
  'placeOfBirth',
  'sex',
  'fatherFullName',
  'motherMaidenName',
]);

function createEmptySlot() {
  return {
    file: null,
    hash: '',
    parsed: null,
    assignment: '',
    assignmentConfirmed: false,
    loading: false,
    status: '',
    error: '',
    extractionApplied: false,
    appliedTo: '',
    appliedFields: {},
    assignmentMessage: '',
  };
}

function isStructuredAnnotation(value) {
  return value && typeof value === 'object' && !value.fields && (
    'firstName' in value || 'dateOfBirth' in value || 'fatherFullName' in value
  );
}

function initialSlots(scanState, initialFiles) {
  if (Array.isArray(scanState?.slots) && scanState.slots.length === 2) {
    return scanState.slots.map((slot, index) => {
      const hadLocalOcrResult = Boolean(slot.parsed?.fields);
      return {
        ...createEmptySlot(),
        ...slot,
        parsed: isStructuredAnnotation(slot.parsed) ? slot.parsed : null,
        assignment: ROLES[index],
        assignmentConfirmed: true,
        loading: false,
        status: slot.loading
          ? 'Previous extraction stopped. Consent and retry when ready.'
          : hadLocalOcrResult
            ? (slot.extractionApplied ? 'Information was extracted earlier and is in the form below.' : 'Enhanced certificate is ready. Extraction starts automatically after consent is recorded.')
            : slot.status,
      };
    });
  }

  return [
    { ...createEmptySlot(), file: initialFiles?.[DOCUMENT_TYPES.Bride] || null, assignment: 'Bride', assignmentConfirmed: true },
    { ...createEmptySlot(), file: initialFiles?.[DOCUMENT_TYPES.Groom] || null, assignment: 'Groom', assignmentConfirmed: true },
  ];
}

function hasExtractedValues(parsed) {
  return Boolean(parsed && PREVIEW_FIELDS.some(([key]) => parsed[key]));
}

// Lists only operations that actually ran for this image.
function processingLog(metadata) {
  if (!metadata) return [];
  const ran = new Set(metadata.operations || []);
  const log = [];
  if (ran.has('perspective')) log.push('Detected the document boundary and corrected perspective');
  if (ran.has('rotation')) log.push(`Corrected image orientation (${metadata.rotation}° clockwise)`);
  if (ran.has('deskew')) log.push(`Straightened the page (${Math.abs(metadata.deskewAngle).toFixed(1)}° tilt)`);
  if (ran.has('crop')) log.push('Kept the Child, Mother and Father sections');
  return log;
}

const STRUCTURED_STATUS_LABELS = {
  valid: 'Recognized',
  missing: 'Not found',
  invalid: 'Invalid',
  ambiguous: 'Ambiguous',
  low_confidence: 'Low confidence',
};

// Form field (without the bride_/groom_ prefix) that each structured entry fills.
const STRUCTURED_FORM_KEYS = {
  'CHILD.firstName': 'first_name',
  'CHILD.middleName': 'middle_name',
  'CHILD.lastName': 'last_name',
  'CHILD.suffix': 'suffix',
  'CHILD.fullName': 'full_name',
  'CHILD.dateOfBirth': 'birthdate',
  'CHILD.placeOfBirth': 'birth_place',
  'CHILD.sex': 'sex',
  'MOTHER.maidenName': 'mother_name',
  'MOTHER.citizenship': 'mother_citizenship',
  'FATHER.fullName': 'father_name',
  'FATHER.citizenship': 'father_citizenship',
};

export default function MarriageBirthCertificateUpload({
  visibleRole,
  initialFiles = {},
  serviceDetails = {},
  onFilesChange,
  onServiceDetailsChange,
  scanState,
  onScanStateChange,
  onDetailsReplaced,
  consentDecision = 'pending',
  onConsentDecisionChange,
}) {
  const [slots, setSlots] = useState(() => initialSlots(scanState, initialFiles));
  const [activeSlot, setActiveSlot] = useState(null);
  const [debugDetails, setDebugDetails] = useState([null, null]);
  const [debugUrls, setDebugUrls] = useState([null, null]);
  const rotations = [null, null];
  const cropModes = ['auto', 'auto'];
  const [preprocessing, setPreprocessing] = useState([null, null]);
  const [zoom, setZoom] = useState(1);
  const [prep, setPrep] = useState([null, null]);
  const [previewUrls, setPreviewUrls] = useState([null, null]);
  const [previewView, setPreviewView] = useState(['enhanced', 'enhanced']);
  const [structured, setStructured] = useState([null, null]);
  const [highlighted, setHighlighted] = useState(null);
  const prepRef = useRef(prep);
  const externalSlotsSyncInitialized = useRef(false);
  const prepIds = useRef([0, 0]);
  const preparedFiles = useRef([null, null]);
  const slotsRef = useRef(slots);
  const requestIds = useRef([0, 0]);
  const submissionIds = useRef([null, null]);
  const processingRef = useRef(false);
  const aliveRef = useRef(true);
  const isLocalDevelopment = import.meta.env.DEV
    && typeof window !== 'undefined'
    && ['localhost', '127.0.0.1'].includes(window.location.hostname);
  const localConsent = consentDecision === 'granted';
  const uploadDisabled = activeSlot !== null || consentDecision === 'pending';

  useEffect(() => {
    aliveRef.current = true;
    return () => {
      aliveRef.current = false;
      requestIds.current = requestIds.current.map((requestId) => requestId + 1);
    };
  }, []);

  useEffect(() => {
    if (!externalSlotsSyncInitialized.current) {
      externalSlotsSyncInitialized.current = true;
      return;
    }
    const externalSlots = scanState?.slots;
    if (!Array.isArray(externalSlots) || externalSlots.length !== 2 || externalSlots === slotsRef.current) return;
    slotsRef.current = externalSlots;
    setSlots(externalSlots);
  }, [scanState?.slots]);

  useEffect(() => {
    const urls = debugDetails.map((detail) => {
      if (!detail) return null;
      return {
        original: URL.createObjectURL(detail.file),
        rotated: detail.previews?.rotated ? URL.createObjectURL(detail.previews.rotated) : null,
        cropped: detail.previews?.cropped ? URL.createObjectURL(detail.previews.cropped) : null,
        legacy: detail.previews?.legacy ? URL.createObjectURL(detail.previews.legacy) : null,
        grayscale: detail.previews?.grayscale ? URL.createObjectURL(detail.previews.grayscale) : null,
        enhanced: detail.previews?.enhanced ? URL.createObjectURL(detail.previews.enhanced) : null,
        processed: detail.previews?.processed ? URL.createObjectURL(detail.previews.processed) : null,
      };
    });
    setDebugUrls(urls);
    return () => {
      urls.forEach((entry) => Object.values(entry || {}).forEach((url) => {
        if (url) URL.revokeObjectURL(url);
      }));
    };
  }, [debugDetails]);

  const commitSlots = (nextSlots) => {
    slotsRef.current = nextSlots;
    setSlots(nextSlots);
    onScanStateChange?.({ slots: nextSlots });
    onFilesChange?.((currentFiles) => {
      const nextFiles = { ...currentFiles };
      delete nextFiles[DOCUMENT_TYPES.Bride];
      delete nextFiles[DOCUMENT_TYPES.Groom];
      nextSlots.forEach((slot) => {
        if (slot.file && slot.assignment) nextFiles[DOCUMENT_TYPES[slot.assignment]] = slot.file;
      });
      return nextFiles;
    });
  };

  const updateSlot = (slotIndex, update) => {
    const nextSlots = slotsRef.current.map((slot, index) => (
      index === slotIndex
        ? typeof update === 'function' ? update(slot) : update
        : slot
    ));
    commitSlots(nextSlots);
    return nextSlots[slotIndex];
  };

  const setPrepEntry = (slotIndex, entry) => {
    const next = prepRef.current.map((current, index) => (index === slotIndex ? entry : current));
    prepRef.current = next;
    setPrep(next);
  };

  // Enhancement runs locally as soon as an image is selected; nothing is sent to Azure here.
  const prepareSlot = async (slotIndex, file, rotation = null, cropMode = 'auto') => {
    const token = prepIds.current[slotIndex] + 1;
    prepIds.current[slotIndex] = token;
    setPrepEntry(slotIndex, { busy: true, message: 'Enhancing image quality...' });
    try {
      const result = await prepareBirthCertificateForAzure(file, { includeDebug: isLocalDevelopment, rotation, cropMode });
      if (!aliveRef.current || prepIds.current[slotIndex] !== token) return;
      setPrepEntry(slotIndex, { busy: false, result });
      setPreviewView((current) => current.map((view, index) => (index === slotIndex ? 'enhanced' : view)));
    } catch (prepError) {
      if (!aliveRef.current || prepIds.current[slotIndex] !== token) return;
      setPrepEntry(slotIndex, {
        busy: false,
        error: prepError.message || 'The image could not be enhanced. You can still enter the information manually.',
      });
    }
  };

  useEffect(() => {
    slots.forEach((slot, index) => {
      const isImage = slot.file && slot.file.type !== 'application/pdf';
      if (!isImage) {
        if (preparedFiles.current[index]) {
          preparedFiles.current[index] = null;
          prepIds.current[index] += 1;
          setPrepEntry(index, null);
          setStructured((current) => current.map((entry, position) => (position === index ? null : entry)));
        }
        return;
      }
      if (slot.loading || preparedFiles.current[index] === slot.file) return;
      preparedFiles.current[index] = slot.file;
      setStructured((current) => current.map((entry, position) => (position === index ? null : entry)));
      prepareSlot(index, slot.file, rotations[index], cropModes[index]);
    });
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slots]);

  useEffect(() => {
    const urls = slots.map((slot, index) => {
      if (!slot.file || slot.file.type === 'application/pdf') return null;
      return {
        original: URL.createObjectURL(slot.file),
        enhanced: prep[index]?.result ? URL.createObjectURL(prep[index].result.file) : null,
      };
    });
    setPreviewUrls(urls);
    return () => urls.forEach((entry) => Object.values(entry || {}).forEach((url) => {
      if (url) URL.revokeObjectURL(url);
    }));
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slots[0]?.file, slots[1]?.file, prep]);

  const clearAppliedFields = (slot) => {
    if (!slot?.appliedTo || !Object.keys(slot.appliedFields || {}).length) return;
    onServiceDetailsChange?.((current) => {
      const next = { ...current };
      Object.entries(slot.appliedFields).forEach(([key, value]) => {
        if (String(current[key] || '') === value) next[key] = '';
      });
      return next;
    });
    onDetailsReplaced?.(slot.appliedTo);
  };

  const handleFileChange = async (slotIndex, event) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file || consentDecision === 'pending') return;

    const previousSlot = slotsRef.current[slotIndex] || createEmptySlot();
    const validationError = validateBirthCertificateFile(file);
    if (validationError) {
      updateSlot(slotIndex, (slot) => ({ ...slot, error: validationError }));
      return;
    }

    submissionIds.current[slotIndex] = null;
    setDebugDetails((current) => current.map((detail, index) => (index === slotIndex ? null : detail)));
    const requestId = requestIds.current[slotIndex] + 1;
    requestIds.current[slotIndex] = requestId;
    setActiveSlot(slotIndex);
    const startedSlots = slotsRef.current.map((slot, index) => (
      index === slotIndex
        ? {
          ...createEmptySlot(),
          file,
          assignment: ROLES[slotIndex],
          assignmentConfirmed: true,
          loading: true,
          status: 'Uploading document...',
        }
        : slot
    ));
    commitSlots(startedSlots);

    try {
      const hash = await hashBirthCertificateFile(file);
      if (!aliveRef.current || requestIds.current[slotIndex] !== requestId) return;

      if (previousSlot.file && previousSlot.hash === hash) {
        const unchangedSlots = slotsRef.current.map((slot, index) => (
          index === slotIndex
            ? {
              ...previousSlot,
              loading: false,
              status: 'This certificate is unchanged. Existing scanned information was kept.',
            }
            : slot
        ));
        setActiveSlot(null);
        commitSlots(unchangedSlots);
        return;
      }

      const duplicateSlot = slotsRef.current.findIndex((slot, index) => (
        index !== slotIndex && slot.file && slot.hash === hash
      ));
      if (duplicateSlot >= 0) {
        const duplicateName = slotsRef.current[duplicateSlot].file.name;
        const restoredSlots = slotsRef.current.map((slot, index) => (
          index === slotIndex
            ? {
              ...previousSlot,
              loading: false,
              error: `This is the same file as ${duplicateName}. Upload two different certificates.`,
            }
            : slot
        ));
        setActiveSlot(null);
        commitSlots(restoredSlots);
        return;
      }

      const readySlots = slotsRef.current.map((slot, index) => (
        index === slotIndex
          ? {
            ...slot,
            hash,
            loading: false,
            status: 'Preparing document...',
          }
          : slot
      ));
      clearAppliedFields(previousSlot);
      if (previousSlot.file) onDetailsReplaced?.(ROLES[slotIndex]);
      setActiveSlot(null);
      commitSlots(readySlots);
    } catch (hashError) {
      if (!aliveRef.current || requestIds.current[slotIndex] !== requestId) return;
      const failedSlots = slotsRef.current.map((slot, index) => (
        index === slotIndex
          ? {
            ...previousSlot,
            loading: false,
            error: hashError.message || 'Could not verify this file. Select it again to retry.',
          }
          : slot
      ));
      setActiveSlot(null);
      commitSlots(failedSlots);
    }
  };

  const handleExtract = async (requestedSlots = null, mode = false) => {
    const useOriginal = mode === true || mode === 'original';
    const regionMode = mode === 'region';
    const variant = mode === 'grayscale' ? 'grayscale' : 'auto';
    if (!localConsent || processingRef.current || prepRef.current.some((entry) => entry?.busy)) return;
    const indexes = requestedSlots || slotsRef.current
      .map((slot, index) => (slot.file && !slot.parsed ? index : -1))
      .filter((index) => index >= 0);
    if (activeSlot !== null || indexes.length === 0) return;

    processingRef.current = true;
    try {
      for (const slotIndex of indexes) {
        const currentSlot = slotsRef.current[slotIndex];
        if (!currentSlot?.file) continue;
        const preparedEntry = prepRef.current[slotIndex];
        if (mode === false && preparedEntry?.result?.quality?.status === 'unreadable') {
          updateSlot(slotIndex, (slot) => ({
            ...slot,
            error: 'This image is too unclear to read. Upload a clearer image, or enter the information manually.',
          }));
          continue;
        }

        const requestId = requestIds.current[slotIndex] + 1;
        requestIds.current[slotIndex] = requestId;
        if (useOriginal || mode !== false) submissionIds.current[slotIndex] = null;
        submissionIds.current[slotIndex] ||= createOcrSubmissionId();
        setActiveSlot(slotIndex);
        updateSlot(slotIndex, (slot) => ({
          ...slot,
          loading: true,
          error: '',
          status: useOriginal ? 'Submitting original certificate to Azure...' : 'Submitting enhanced document to Azure...',
        }));

        try {
          // A targeted re-read submits only the region Azure located, cropped from the same processed pixels.
          let regionPrepared = null;
          if (regionMode) {
            regionPrepared = await cropPreparedBirthCertificate(
              preparedEntry?.result,
              currentSlot.regions?.region,
              { includeDebug: isLocalDevelopment },
            );
            if (aliveRef.current && requestIds.current[slotIndex] === requestId) {
              setPrepEntry(slotIndex, { busy: false, result: regionPrepared });
            }
          }
          const result = await extractBirthCertificate(currentSlot.file, {
            submissionId: submissionIds.current[slotIndex],
            useOriginal,
            variant,
            rotation: rotations[slotIndex],
            cropMode: cropModes[slotIndex],
            prepared: regionMode ? regionPrepared : mode === false ? preparedEntry?.result : null,
            onPrepared: (preparation) => {
              if (aliveRef.current && requestIds.current[slotIndex] === requestId) {
                setPrepEntry(slotIndex, { busy: false, result: preparation });
              }
            },
            onProgress: (status) => {
              if (aliveRef.current && requestIds.current[slotIndex] === requestId) {
                const progressStatus = /validat/i.test(status)
                  ? 'Validating extracted information...'
                  : /submit|upload/i.test(status)
                    ? 'Uploading document...'
                    : /prepar|orient/i.test(status)
                      ? 'Preparing document...'
                      : /enhanc/i.test(status)
                        ? 'Enhancing image quality...'
                        : 'Extracting information...';
                updateSlot(slotIndex, (slot) => ({ ...slot, status: progressStatus }));
              }
            },
          });
          if (!aliveRef.current || requestIds.current[slotIndex] !== requestId) return;
          // A targeted re-read may only fill values that were missing; correct values already read are kept.
          const previousParsed = regionMode ? slotsRef.current[slotIndex]?.parsed : null;
          const previousStructured = structured[slotIndex];
          const mergedStructured = previousParsed && previousStructured
            ? (result.structuredFields || []).map((next) => {
              const old = previousStructured.find((item) => item.section === next.section && item.field === next.field);
              return old?.normalizedValue ? old : next;
            })
            : result.structuredFields || null;
          setStructured((current) => current.map((entry, index) => (index === slotIndex ? mergedStructured : entry)));
          const role = ROLES[slotIndex];
          const parsed = {
            ...Object.fromEntries(Object.entries(result.fields).map(([key, value]) => [key, previousParsed?.[key] || value])),
            fieldConfidence: result.fieldConfidence,
          };
          const sexMismatch = detectSexRoleMismatch(role, parsed.sex);
          const assignment = role;
          const reviewFields = (mergedStructured || [])
            .filter((entry) => entry.requiresManualReview)
            .map((entry) => STRUCTURED_FORM_KEYS[`${entry.section}.${entry.field}`])
            .filter(Boolean)
            .map((field) => `${role.toLowerCase()}_${field}`);
          const assignmentMessage = sexMismatch
            ? `The certificate shows ${parsed.sex}, which does not match the ${role} section. Nothing was filled in. Replace the document, or confirm it belongs to the ${role}.`
            : '';
          const preserveManualAssignment = true;
          const orientationNotice = result.autoRotated
            ? ' The image orientation was corrected automatically.'
            : result.preprocessing?.orientationUncertain
              ? ' The document may not be upright. Upload a clearer, upright copy and retry.'
              : '';
          const reviewStatus = (hasExtractedValues(parsed)
            ? 'Information extracted. Review the values and edit anything that is wrong.'
            : 'No personal details were recognized. Retry or enter the information manually.') + orientationNotice;
          setPreprocessing((current) => current.map((entry, index) => (
            index === slotIndex ? result.preprocessing : entry
          )));
          updateSlot(slotIndex, (slot) => ({
            ...slot,
            parsed,
            reviewFields,
            regions: result.regions || null,
            regionRetried: regionMode ? true : false,
            needsReview: Boolean(mergedStructured?.some((entry) => entry.requiresManualReview)),
            assignment,
            assignmentConfirmed: preserveManualAssignment,
            assignmentMessage,
            sexMismatch,
            sexMismatchAcknowledged: false,
            loading: false,
            status: result.retentionDeleteFailed
              ? `${reviewStatus} Azure deletion was not confirmed; the provider retention period may apply.`
              : reviewStatus,
          }));
          if (!sexMismatch) handleApplyExtractedFields(slotIndex);
          setDebugDetails((current) => current.map((detail, index) => (
            index === slotIndex && result.debug
              ? { ...result.debug, file: currentSlot.file }
              : index === slotIndex ? null : detail
          )));
          submissionIds.current[slotIndex] = null;
        } catch (extractionError) {
          if (!aliveRef.current || requestIds.current[slotIndex] !== requestId) return;
          updateSlot(slotIndex, (slot) => ({
            ...slot,
            loading: false,
            status: slot.parsed ? slot.status : '',
            error: extractionError.message || 'Could not extract this certificate. Retry or enter the information manually.',
          }));
        }
      }
    } finally {
      processingRef.current = false;
      if (aliveRef.current) setActiveSlot(null);
    }
  };

  const handleAssignmentChange = (slotIndex, assignment) => {
    const nextSlots = slotsRef.current.map((slot, index) => {
      if (index === slotIndex) {
        return {
          ...slot,
          assignment,
          assignmentConfirmed: false,
          extractionApplied: false,
          appliedTo: '',
          appliedFields: {},
          assignmentMessage: '',
        };
      }
      if (assignment && slot.assignment === assignment) {
        return { ...slot, assignment: '', assignmentConfirmed: false };
      }
      return slot;
    });
    commitSlots(nextSlots);
    onDetailsReplaced?.();
  };

  const handleApplyExtractedFields = (slotIndex) => {
    const slot = slotsRef.current[slotIndex];
    if (!slot?.parsed || !slot.assignmentConfirmed || !slot.assignment) return;
    if (slot.extractionApplied && slot.appliedTo !== slot.assignment) return;

    const newFields = getBlankBirthCertificateFields(serviceDetails, slot.parsed, slot.assignment);

    onServiceDetailsChange?.((current) => {
      const next = { ...current };
      Object.entries(newFields).forEach(([key, value]) => {
        if (!String(current[key] || '').trim()) next[key] = value;
      });
      return next;
    });

    updateSlot(slotIndex, (current) => ({
      ...current,
      extractionApplied: true,
      appliedTo: slot.assignment,
      appliedFields: { ...current.appliedFields, ...newFields },
      status: Object.keys(newFields).length
        ? `Information successfully extracted and applied to blank ${slot.assignment} fields.`
        : `Information successfully extracted. Existing ${slot.assignment} information was preserved.`,
    }));
    onDetailsReplaced?.(slot.assignment);
  };

  const handleConfirmMismatch = (slotIndex) => {
    updateSlot(slotIndex, (current) => ({
      ...current,
      sexMismatchAcknowledged: true,
      assignmentMessage: '',
    }));
    handleApplyExtractedFields(slotIndex);
  };

  const handleChangeAppliedAssignment = (slotIndex) => {
    const slot = slotsRef.current[slotIndex];
    if (!slot?.extractionApplied) return;
    clearAppliedFields(slot);
    updateSlot(slotIndex, (current) => ({
      ...current,
      assignmentConfirmed: false,
      extractionApplied: false,
      appliedTo: '',
      appliedFields: {},
      status: 'Confirm the document assignment again before copying extracted values.',
    }));
  };

  const handleRemove = (slotIndex) => {
    const removedSlot = slotsRef.current[slotIndex];
    requestIds.current[slotIndex] += 1;
    submissionIds.current[slotIndex] = null;
    setDebugDetails((current) => current.map((detail, index) => (index === slotIndex ? null : detail)));
    clearAppliedFields(removedSlot);
    const nextSlots = slotsRef.current.map((slot, index) => (
      index === slotIndex ? createEmptySlot() : slot
    ));
    setActiveSlot(null);
    commitSlots(nextSlots);
    onDetailsReplaced?.(ROLES[slotIndex]);
  };

  const canAssign = (slotIndex, role) => {
    const otherSlot = slots[1 - slotIndex];
    return !otherSlot?.assignment || otherSlot.assignment !== role;
  };

  const hasPendingExtraction = slots.some((slot, index) => (
    (!visibleRole || ROLES[index] === visibleRole) && slot.file && !slot.parsed
  ));

  const autoTried = useRef([null, null]);
  useEffect(() => {
    if (!localConsent || processingRef.current || activeSlot !== null) return;
    const index = slots.findIndex((slot, position) => {
      const entry = prep[position];
      const readyToSend = slot.file?.type === 'application/pdf' || Boolean(entry?.result);
      return slot.file && slot.hash && !slot.loading && !slot.parsed && !slot.error && !slot.extractionApplied
        && !entry?.busy && readyToSend && autoTried.current[position] !== slot.file;
    });
    if (index < 0) return;
    autoTried.current[index] = slots[index].file;
    handleExtract([index]);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slots, prep, localConsent, activeSlot]);

  return (
    <section className="space-y-4 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
      <div>
        <h3 className="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Birth Certificate Upload &amp; Review</h3>
      </div>

      {(consentDecision !== 'granted' || (hasPendingExtraction && activeSlot !== null)) && (
      <div className="rounded-xl border border-slate-200 bg-white p-3">
        {consentDecision === 'pending' ? (
          <>
            <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-800" role="alert">
              Please review all scanned documents carefully. If the scanned information is not correct, edit it before continuing.
            </p>
            <div className="mt-3 flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => onConsentDecisionChange?.('granted')}
                className="rounded-lg bg-[#0f2337] px-3.5 py-2.5 text-xs font-semibold text-white hover:bg-[#1b354c]"
              >
                Allow Document Scanning
              </button>
              <button
                type="button"
                onClick={() => onConsentDecisionChange?.('manual')}
                className="rounded-lg border border-slate-200 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                Continue with manual entry
              </button>
            </div>
          </>
        ) : consentDecision === 'manual' ? (
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-sm leading-5 text-slate-700" role="status">
              Manual entry selected. Documents will not be sent to Azure; review each requirement manually before continuing.
            </p>
            <button
              type="button"
              onClick={() => onConsentDecisionChange?.('granted')}
              className="rounded-lg border border-[#e3d9c7] bg-white px-3 py-2 text-xs font-semibold text-[#6d552b] hover:bg-[#fdfbf7]"
            >
              Enable Azure OCR for this reservation
            </button>
          </div>
        ) : null}
        {hasPendingExtraction && (!localConsent || activeSlot !== null) && (
          <p className="mt-3 text-xs font-medium text-[#6d552b]" role="status">
            {localConsent
              ? slots[activeSlot]?.status || 'Extracting information...'
              : 'Enter the information manually in the fields below. The original certificate remains available for Requirements.'}
          </p>
        )}
      </div>
      )}

      {slots.map((slot, index) => (!visibleRole || ROLES[index] === visibleRole) && (
        <div key={index} className="rounded-2xl border border-slate-200 bg-white p-4">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div className="min-w-0">
              <p className="text-sm font-semibold text-[#302b24]">{ROLES[index]}&apos;s Birth Certificate</p>
              <p className="mt-1 break-all text-xs text-slate-500">{slot.file?.name || 'JPG, PNG, or PDF · maximum 5 MB'}</p>
              {slotIndicator(slot, prep[index]) && (
                <p
                  className={`mt-2 inline-flex rounded-full px-2.5 py-1 text-[11px] font-semibold ${
                    ['Extraction Failed'].includes(slotIndicator(slot, prep[index])) ? 'bg-rose-100 text-rose-800'
                      : slotIndicator(slot, prep[index]) === 'Requires Review' ? 'bg-amber-100 text-amber-900'
                        : slotIndicator(slot, prep[index]) === 'Information Extracted Successfully' ? 'bg-emerald-100 text-emerald-800'
                          : 'bg-slate-100 text-slate-700'
                  }`}
                  role="status"
                >
                  {slotIndicator(slot, prep[index])}
                </p>
              )}
              {(slot.loading || prep[index]?.busy) && (
                <div className="mt-2 h-1.5 w-48 overflow-hidden rounded-full bg-slate-200" aria-hidden="true">
                  <div className="h-full w-1/2 animate-pulse rounded-full bg-[#0f2337]" />
                </div>
              )}
            </div>
            {slot.file && !slot.loading && (
              <button
                type="button"
                onClick={() => handleRemove(index)}
                className="self-start rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50"
              >
                Remove
              </button>
            )}
          </div>

          {!slot.file && (
            <label className={`mt-3 inline-flex items-center rounded-lg border border-[#e3d9c7] bg-[#f5e8c9] px-3.5 py-2.5 text-xs font-semibold text-[#6d552b] hover:bg-[#eddbb3] ${uploadDisabled ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'}`}>
              Select certificate
              <input
                type="file"
                className="sr-only"
                accept=".jpg,.jpeg,.png,.pdf"
                disabled={uploadDisabled}
                onChange={(event) => handleFileChange(index, event)}
              />
            </label>
          )}

          {slot.file && !slot.loading && (
            <label className={`mt-3 inline-flex items-center rounded-lg border border-[#e3d9c7] bg-white px-3.5 py-2.5 text-xs font-semibold text-[#6d552b] hover:bg-[#fdfbf7] ${uploadDisabled ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'}`}>
              Replace Document
              <input
                type="file"
                className="sr-only"
                accept=".jpg,.jpeg,.png,.pdf"
                disabled={uploadDisabled}
                onChange={(event) => handleFileChange(index, event)}
              />
            </label>
          )}

          {slot.loading && (
            <div className="mt-3" role="status" aria-live="polite">
              <p className="text-xs font-medium text-[#6d552b]">{slot.status || 'Processing certificate...'}</p>
            </div>
          )}

          {slot.file && !slot.loading && slot.file.type !== 'application/pdf' && (
            <div className="mt-3 rounded-xl border border-slate-200 bg-white p-3" aria-live="polite">
              <div className="flex flex-wrap items-center gap-2">
                {[['enhanced', 'Enhanced Image'], ['original', 'Original Image']].map(([view, label]) => (
                  <button
                    key={view}
                    type="button"
                    disabled={view === 'enhanced' && !previewUrls[index]?.enhanced}
                    onClick={() => setPreviewView((current) => current.map((entry, position) => (position === index ? view : entry)))}
                    className={`rounded-lg border px-3 py-1.5 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-50 ${previewView[index] === view ? 'border-[#0f2337] bg-[#0f2337] text-white' : 'border-slate-200 bg-white text-slate-700'}`}
                  >
                    {label}
                  </button>
                ))}
              </div>
              {prep[index]?.busy && <p className="mt-2 flex items-center gap-2 text-xs font-medium text-[#6d552b]" role="status" aria-live="polite">
                <span className="h-3 w-3 animate-spin rounded-full border-2 border-[#d9c79e] border-t-[#6d552b]" aria-hidden="true" />
                {prep[index].message}
              </p>}
              {prep[index]?.error && <p className="mt-2 text-xs text-rose-700" role="alert">{prep[index].error}</p>}
              {prep[index]?.error && slot.file && localConsent && (
                <button
                  type="button"
                  disabled={activeSlot !== null}
                  onClick={() => handleExtract([index], true)}
                  className="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                >
                  Retry extraction with original image
                </button>
              )}
              {previewUrls[index] && (previewView[index] === 'original' || previewUrls[index].enhanced) && (
                <div className="relative mt-2">
                  <img
                    src={previewView[index] === 'original' ? previewUrls[index].original : previewUrls[index].enhanced}
                    alt={previewView[index] === 'original' ? 'Original birth certificate' : 'Enhanced birth certificate that will be sent to Azure'}
                    className="max-h-72 w-full rounded-lg border border-slate-200 bg-white object-contain"
                  />
                </div>
              )}
              {previewView[index] === 'original' && prep[index]?.result?.metadata?.documentQuad && (
                <p className="mt-1 text-xs text-slate-600">
                  Document boundary detected at {prep[index].result.metadata.documentQuad
                    .map(([x, y]) => `(${Math.round(x * 100)}%, ${Math.round(y * 100)}%)`).join(' ')}.
                </p>
              )}
              {prep[index]?.result && (
                <>
                  <ul className="mt-2 space-y-0.5 text-xs text-slate-600">
                    {processingLog(prep[index].result.metadata).map((entry) => <li key={entry}>{entry}</li>)}
                  </ul>
                  {prep[index].result.quality?.issues.map((issue) => (
                    <p
                      key={issue.code}
                      className={`mt-1 text-xs ${issue.severity === 'fail' ? 'font-semibold text-rose-700' : 'text-amber-800'}`}
                      role={issue.severity === 'fail' ? 'alert' : 'status'}
                    >
                      {issue.message}
                    </p>
                  ))}
                  {prep[index].result.quality?.status !== 'unreadable' && (
                    <p className="mt-1 text-xs font-semibold text-emerald-700" role="status">Document ready for extraction.</p>
                  )}
                </>
              )}
            </div>
          )}

          {slot.sexMismatch && !slot.sexMismatchAcknowledged && (
            <div className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs leading-5 text-amber-900" role="alert">
              <p>{slot.assignmentMessage}</p>
              <button
                type="button"
                onClick={() => handleConfirmMismatch(index)}
                className="mt-2 rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-amber-900 hover:bg-amber-100"
              >
                Confirm this belongs to the {slot.assignment}
              </button>
            </div>
          )}

          {slot.error && (
            <>
              <p className="mt-3 text-sm text-rose-700" role="alert">{slot.error}</p>
              <p className="mt-1 text-xs leading-5 text-slate-600">
                You can retry extraction or enter the information manually in the fields below.
              </p>
            </>
          )}
          {slot.error && slot.file && (
            <button
              type="button"
              disabled={!localConsent || activeSlot !== null}
              onClick={() => { updateSlot(index, (current) => ({ ...current, error: '' })); handleExtract([index]); }}
              className="mr-2 mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Retry extraction
            </button>
          )}
          {slot.error && slot.file && slot.file.type !== 'application/pdf' && (
            <button
              type="button"
              disabled={!localConsent || activeSlot !== null}
              onClick={() => handleExtract([index], true)}
              className="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Retry with original image
            </button>
          )}
          {isLocalDevelopment && debugDetails[index] && debugUrls[index] && (
            <section className="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-slate-800">
              <h4 className="font-semibold">Development OCR diagnostics (temporary, not saved)</h4>
              <label className="mt-2 flex items-center gap-2">
                <span className="font-semibold">Zoom {Math.round(zoom * 100)}%</span>
                <input type="range" min="1" max="4" step="0.25" value={zoom} onChange={(event) => setZoom(Number(event.target.value))} />
              </label>
              <dl className="mt-2 grid gap-1 sm:grid-cols-2">
                <div><dt className="inline font-semibold">Azure status: </dt><dd className="inline">Succeeded</dd></div>
                <div><dt className="inline font-semibold">Processing duration: </dt><dd className="inline">{debugDetails[index].processingDurationMs} ms</dd></div>
                <div><dt className="inline font-semibold">Sanitized HTTP status: </dt><dd className="inline">{debugDetails[index].httpStatus}</dd></div>
                <div><dt className="inline font-semibold">Submission HTTP status: </dt><dd className="inline">{debugDetails[index].submissionHttpStatus}</dd></div>
                <div><dt className="inline font-semibold">Analyze result deletion requested: </dt><dd className="inline">{debugDetails[index].deleteRequested ? 'Yes' : 'No (retention policy applies)'}</dd></div>
                <div><dt className="inline font-semibold">Request used: </dt><dd className="inline">{debugDetails[index].usedOriginal ? 'Original image' : 'Processed PNG (same bytes as preview)'}</dd></div>
                {debugDetails[index].preprocessing && (
                  <>
                    <div><dt className="inline font-semibold">Rotation applied: </dt><dd className="inline">{debugDetails[index].preprocessing.rotation}° clockwise</dd></div>
                    <div><dt className="inline font-semibold">Original size: </dt><dd className="inline">{debugDetails[index].preprocessing.originalSize.width}×{debugDetails[index].preprocessing.originalSize.height}</dd></div>
                    <div><dt className="inline font-semibold">Processed size: </dt><dd className="inline">{debugDetails[index].preprocessing.processedSize.width}×{debugDetails[index].preprocessing.processedSize.height}</dd></div>
                    <div><dt className="inline font-semibold">Crop (px): </dt><dd className="inline">x{debugDetails[index].preprocessing.cropRectangle.x} y{debugDetails[index].preprocessing.cropRectangle.y} {debugDetails[index].preprocessing.cropRectangle.width}×{debugDetails[index].preprocessing.cropRectangle.height}</dd></div>
                    <div><dt className="inline font-semibold">Grayscale / brightness / contrast: </dt><dd className="inline">{debugDetails[index].preprocessing.grayscale ? 'grayscale' : 'colour'} / ×{debugDetails[index].preprocessing.brightness} / ×{debugDetails[index].preprocessing.contrast}</dd></div>
                    <div><dt className="inline font-semibold">Selected version: </dt><dd className="inline">{debugDetails[index].preprocessing.selectedCandidate} ({(debugDetails[index].preprocessing.operations || []).join(', ')})</dd></div>
                    <div className="sm:col-span-2"><dt className="inline font-semibold">Local quality scores: </dt><dd className="inline">{Object.entries(debugDetails[index].preprocessing.candidates || {}).map(([key, candidate]) => `${key} ${candidate.score} (${candidate.size.width}×${candidate.size.height}; ${candidate.methods.join(', ')})`).join(' · ')}</dd></div>
                    <div><dt className="inline font-semibold">Threshold: </dt><dd className="inline">{debugDetails[index].preprocessing.variant === 'binary' ? `${debugDetails[index].preprocessing.thresholdMethod}${debugDetails[index].preprocessing.thresholdValue !== null ? ` (${debugDetails[index].preprocessing.thresholdValue})` : ''}, binary ${debugDetails[index].preprocessing.binaryVerified ? 'verified' : 'NOT verified'}` : 'not applied'}</dd></div>
                    <div><dt className="inline font-semibold">Output: </dt><dd className="inline">{debugDetails[index].preprocessing.format}, {debugDetails[index].preprocessing.bytes} bytes</dd></div>
                    <div className="sm:col-span-2 break-all"><dt className="inline font-semibold">SHA-256: </dt><dd className="inline">{debugDetails[index].preprocessing.sha256}</dd></div>
                  </>
                )}
              </dl>
              <div className="mt-3 grid gap-3 md:grid-cols-2">
                {[
                  ['Original upload', debugUrls[index].original],
                  ['Previous processed image (aggressive, comparison only)', debugUrls[index].legacy],
                  ['Orientation-corrected', debugUrls[index].rotated],
                  ['Cropped', debugUrls[index].cropped],
                  ['Grayscale', debugUrls[index].grayscale],
                  ['Improved grayscale (brightness + mild contrast)', debugUrls[index].enhanced],
                  ['Selected final OCR image (the file submitted to Azure)', debugUrls[index].processed],
                ].filter(([, url]) => url).map(([label, url]) => (
                  <figure key={label}>
                    <figcaption className="mb-1 font-semibold">{label}</figcaption>
                    {slot.file.type === 'application/pdf' && label === 'Original upload'
                      ? <iframe title="Original birth certificate PDF" src={url} className="h-64 w-full rounded border bg-white" />
                      : (
                        <div className="max-h-96 overflow-auto rounded border bg-white">
                          <img src={url} alt={label} className="w-full origin-top-left" style={{ width: `${zoom * 100}%`, maxWidth: 'none' }} />
                        </div>
                      )}
                  </figure>
                ))}
              </div>
              {(debugDetails[index].fieldConfidence || {}).firstName !== undefined && (
                <p className="mt-3">
                  Field confidence: {Object.entries(debugDetails[index].fieldConfidence)
                    .filter(([, confidence]) => typeof confidence === 'number')
                    .map(([field, confidence]) => `${field}: ${(confidence * 100).toFixed(1)}%`)
                    .join(' · ') || 'No reliable field-level scores returned'}
                </p>
              )}
              {debugDetails[index].analysis?.pages?.map((page, pageIndex) => (
                <div key={pageIndex} className="mt-3">
                  <p className="font-semibold">OCR bounding boxes — page {pageIndex + 1}</p>
                  <div className="mt-1 max-h-80 overflow-auto rounded border bg-white p-2">
                    <svg
                      viewBox={`0 0 ${page.width || 1} ${page.height || 1}`}
                      className="max-h-72 min-w-[240px] text-emerald-700"
                      role="img"
                      aria-label={`OCR line bounding boxes for page ${pageIndex + 1}`}
                    >
                      {(page.lines || []).map((line, lineIndex) => (
                        Array.isArray(line.polygon) && line.polygon.length >= 6 ? (
                          <polygon
                            key={lineIndex}
                            points={Array.from({ length: line.polygon.length / 2 }, (_, pointIndex) => (
                              `${line.polygon[pointIndex * 2]},${line.polygon[pointIndex * 2 + 1]}`
                            )).join(' ')}
                            fill="rgba(16, 185, 129, 0.08)"
                            stroke="currentColor"
                            strokeWidth="0.015"
                          >
                            <title>{line.content}</title>
                          </polygon>
                        ) : null
                      ))}
                      {(() => {
                        const entry = pageIndex === 0 && highlighted?.index === index
                          ? structured[index]?.find((item) => `${item.section}.${item.field}` === highlighted.key)
                          : null;
                        const scale = page.unit === 'inch' ? 0.01 : 1;
                        return (entry?.words || []).map((sourceWord, wordIndex) => (
                          <rect
                            key={`source-${wordIndex}`}
                            x={sourceWord.bbox.x0 * scale}
                            y={sourceWord.bbox.y0 * scale}
                            width={(sourceWord.bbox.x1 - sourceWord.bbox.x0) * scale}
                            height={(sourceWord.bbox.y1 - sourceWord.bbox.y0) * scale}
                            fill="rgba(244, 63, 94, 0.25)"
                            stroke="#e11d48"
                            strokeWidth={0.02 * (page.unit === 'inch' ? 1 : 100)}
                          >
                            <title>{sourceWord.text}</title>
                          </rect>
                        ));
                      })()}
                      {(() => {
                        // Regions of interest derived from Azure polygons: form region (blue), sections (purple), fields (amber).
                        const regions = pageIndex === 0 ? slot.regions : null;
                        if (!regions) return null;
                        const scale = page.unit === 'inch' ? 0.01 : 1;
                        const boxes = [
                          ['region', regions.region, '#2563eb'],
                          ...Object.entries(regions.sections || {}).map(([name, box]) => [`section-${name}`, box, '#7c3aed']),
                          ...Object.entries(regions.fields || {}).map(([name, box]) => [`field-${name}`, box, '#d97706']),
                        ].filter(([, box]) => box);
                        return boxes.map(([name, box, color]) => (
                          <rect
                            key={name}
                            x={box.x0 * scale}
                            y={box.y0 * scale}
                            width={(box.x1 - box.x0) * scale}
                            height={(box.y1 - box.y0) * scale}
                            fill="none"
                            stroke={color}
                            strokeWidth={0.015 * (page.unit === 'inch' ? 1 : 100)}
                          >
                            <title>{name}</title>
                          </rect>
                        ));
                      })()}
                    </svg>
                  </div>
                </div>
              ))}
              {structured[index] && (
                <details className="mt-3" open>
                  <summary className="cursor-pointer font-semibold">Field-level diagnostics (select a row to highlight its source words above)</summary>
                  <div className="mt-1 overflow-x-auto rounded border bg-white p-2">
                    <table className="w-full text-left text-[11px]">
                      <thead>
                        <tr className="text-slate-500">
                          {['Field', 'Raw Azure words', 'Source region (px)', 'Parsed value', 'Final form value', 'Confidence', 'Reason'].map((heading) => (
                            <th key={heading} className="pr-2 font-medium">{heading}</th>
                          ))}
                        </tr>
                      </thead>
                      <tbody>
                        {structured[index].map((entry) => {
                          const key = `${entry.section}.${entry.field}`;
                          const formKey = STRUCTURED_FORM_KEYS[key];
                          const finalValue = formKey ? serviceDetails[`${ROLES[index].toLowerCase()}_${formKey}`] : null;
                          const box = entry.words.length
                            ? {
                              x0: Math.min(...entry.words.map((item) => item.bbox.x0)),
                              y0: Math.min(...entry.words.map((item) => item.bbox.y0)),
                              x1: Math.max(...entry.words.map((item) => item.bbox.x1)),
                              y1: Math.max(...entry.words.map((item) => item.bbox.y1)),
                            }
                            : null;
                          const active = highlighted?.index === index && highlighted.key === key;
                          return (
                            <tr
                              key={key}
                              tabIndex={0}
                              onClick={() => setHighlighted(active ? null : { index, key })}
                              onKeyDown={(event) => {
                                if (event.key === 'Enter' || event.key === ' ') {
                                  event.preventDefault();
                                  setHighlighted(active ? null : { index, key });
                                }
                              }}
                              className={`cursor-pointer align-top ${active ? 'bg-rose-50' : ''} ${entry.requiresManualReview ? 'text-amber-800' : ''}`}
                            >
                              <td className="pr-2 font-semibold">{entry.section} · {entry.label}</td>
                              <td className="pr-2 break-words">{entry.rawValue || '—'}</td>
                              <td className="pr-2 whitespace-nowrap">{box ? `${Math.round(box.x0)},${Math.round(box.y0)} → ${Math.round(box.x1)},${Math.round(box.y1)}` : '—'}</td>
                              <td className="pr-2 break-words">{entry.normalizedValue || 'null'}</td>
                              <td className="pr-2 break-words">{formKey ? (finalValue || '—') : 'not a form field'}</td>
                              <td className="pr-2">{entry.confidence === null ? 'n/a' : `${Math.round(entry.confidence * 100)}%`}</td>
                              <td>{entry.reason || STRUCTURED_STATUS_LABELS[entry.validationStatus]}</td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </details>
              )}
              <div className="mt-3 grid gap-3 md:grid-cols-2">
                <div>
                  <p className="font-semibold">Child, mother, father extraction</p>
                  <pre className="mt-1 max-h-48 overflow-auto whitespace-pre-wrap rounded border bg-white p-2">
                    {JSON.stringify({
                      childName: slot.parsed?.fullName || null,
                      motherMaidenName: slot.parsed?.motherMaidenName || null,
                      fatherFullName: slot.parsed?.fatherFullName || null,
                    }, null, 2)}
                  </pre>
                </div>
                <div>
                  <p className="font-semibold">Recognized key-value pairs</p>
                  <pre className="mt-1 max-h-48 overflow-auto whitespace-pre-wrap rounded border bg-white p-2">
                    {JSON.stringify(debugDetails[index].analysis?.keyValuePairs || [], null, 2)}
                  </pre>
                </div>
              </div>
              <details className="mt-3">
                <summary className="cursor-pointer font-semibold">Complete raw recognized text and Azure analysis JSON</summary>
                <pre className="mt-1 max-h-96 overflow-auto whitespace-pre-wrap rounded border bg-white p-2">
                  {debugDetails[index].analysis?.content || 'No recognized text returned.'}
                  {'\n\n'}
                  {JSON.stringify(debugDetails[index].analysis || {}, null, 2)}
                </pre>
              </details>
            </section>
          )}
        </div>
      ))}
      <p className="text-xs leading-5 text-slate-500">
        Review every value in the Bride and Groom steps. Unreadable or missing required values remain blank for manual entry.
      </p>
    </section>
  );
}
