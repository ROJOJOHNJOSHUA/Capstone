import { extractBirthCertificateLayout, parseBirthCertificateOcrFields } from './birthCertificateParser.js';
import { buildStructuredFields } from './birthCertificateStructured.js';
import {
  PSA_UPRIGHT_CROP,
  createImage,
  createInkSampler,
  processBirthCertificatePixels,
} from './birthCertificateImage.js';

const MAX_FILE_SIZE = 5 * 1024 * 1024;
const ALLOWED_FILE_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];
const MAX_IMAGE_PIXELS = 12_000_000;
const FIELD_MAX_LENGTHS = {
  firstName: 100,
  middleName: 100,
  lastName: 100,
  suffix: 20,
  fullName: 200,
  placeOfBirth: 200,
  sex: 10,
  fatherFullName: 200,
  fatherCitizenship: 100,
  motherMaidenName: 200,
  motherCitizenship: 100,
  address: 300,
  suggestedAddress: 300,
  contactNumber: 40,
};

export function validateBirthCertificateFile(file) {
  if (!file) return 'Choose a birth certificate file.';
  if (!ALLOWED_FILE_TYPES.includes(file.type)) {
    return 'Only JPG, JPEG, PNG, and PDF files are allowed.';
  }
  if (file.size > MAX_FILE_SIZE) return 'File size exceeds the 5 MB limit.';
  return '';
}

export async function hashBirthCertificateFile(file) {
  if (!globalThis.crypto?.subtle) {
    throw new Error('Secure browser support is required to check for duplicate certificate files.');
  }
  const data = await file.arrayBuffer();
  const digest = await globalThis.crypto.subtle.digest('SHA-256', data);
  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export function createOcrSubmissionId() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  if (!globalThis.crypto?.getRandomValues) {
    throw new Error('Secure browser support is required for Azure document processing.');
  }
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const value = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${value.slice(0, 8)}-${value.slice(8, 12)}-${value.slice(12, 16)}-${value.slice(16, 20)}-${value.slice(20)}`;
}

function canvasBlob(canvas, type, quality) {
  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => {
      if (blob) resolve(blob);
      else reject(new Error('Could not prepare the certificate image for OCR.'));
    }, type, quality);
  });
}

export function getBirthCertificateCropBounds() {
  return { ...PSA_UPRIGHT_CROP };
}

function imageToCanvasBlob(image, canvas) {
  canvas.width = image.width;
  canvas.height = image.height;
  const context = canvas.getContext('2d', { alpha: false });
  if (!context) throw new Error('Could not prepare the certificate image for OCR.');
  context.putImageData(new ImageData(image.data, image.width, image.height), 0, 0);
  return canvasBlob(canvas, 'image/png');
}

async function sha256Hex(blob) {
  if (!globalThis.crypto?.subtle) return null;
  const digest = await globalThis.crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

let workerRequestId = 0;

// Processes pixels in a Web Worker; falls back to the main thread only where workers are unavailable.
function processPixels(source, options, includeDebug) {
  if (typeof Worker === 'undefined') {
    return Promise.resolve(processBirthCertificatePixels(source, options));
  }
  return new Promise((resolve, reject) => {
    const worker = new Worker(new URL('./birthCertificateImage.worker.js', import.meta.url), { type: 'module' });
    const id = ++workerRequestId;
    const finish = (callback) => {
      worker.terminate();
      callback();
    };
    worker.onmessage = ({ data }) => finish(() => {
      if (data.error) reject(new Error(data.error));
      else resolve(data);
    });
    worker.onerror = () => finish(() => reject(new Error('The image could not be enhanced. You can still enter the information manually.')));
    const copy = source.data.slice().buffer;
    worker.postMessage({ id, width: source.width, height: source.height, buffer: copy, options, includeDebug }, [copy]);
  });
}

// variant: 'auto' (best-scoring gentle version), 'grayscale', 'corrected' (orientation/crop only) or 'binary' (forced threshold).
export async function prepareBirthCertificateForAzure(file, {
  includeDebug = false,
  rotation = null,
  variant = 'auto',
  cropMode = 'auto',
} = {}) {
  if (file.type === 'application/pdf') {
    return { file, previews: null, metadata: null, quality: null };
  }

  const bitmap = await createImageBitmap(file);
  const canvas = document.createElement('canvas');
  try {
    if (bitmap.width * bitmap.height > MAX_IMAGE_PIXELS) {
      throw new Error('The image is too large to process safely at its original resolution. Upload a smaller scan or enter the information manually.');
    }
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const context = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
    if (!context) throw new Error('Could not prepare the certificate image for OCR.');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    const source = context.getImageData(0, 0, canvas.width, canvas.height);

    // Lossless PNG is encoded once; a colour result that exceeds the size limit falls back to grayscale.
    let selectedVariant = variant;
    let processed;
    let outputBlob;
    for (let attempt = 0; attempt < 2; attempt += 1) {
      processed = await processPixels(
        createImage(source.width, source.height, source.data),
        { rotation, cropMode, variant: selectedVariant, debug: includeDebug },
        includeDebug,
      );
      if (processed.metadata.binaryUsed && !processed.metadata.binaryVerified) {
        throw new Error('The black-and-white certificate image could not be verified. Retry with the grayscale image.');
      }
      outputBlob = await imageToCanvasBlob(processed.stages.output, canvas);
      if (outputBlob.size <= MAX_FILE_SIZE || selectedVariant === 'grayscale') break;
      selectedVariant = 'grayscale';
    }
    const { stages, metadata, quality } = processed;
    const output = stages.output;
    if (outputBlob.size > MAX_FILE_SIZE) {
      throw new Error('The prepared image exceeds the 5 MB limit. Upload a smaller scan or use the original file.');
    }

    const processedFile = new File(
      [outputBlob],
      `${file.name.replace(/\.[^.]+$/, '') || 'birth-certificate'}-ocr.png`,
      { type: 'image/png', lastModified: file.lastModified },
    );
    const preparedMetadata = {
      ...metadata,
      variant: metadata.binaryUsed ? 'binary' : metadata.grayscale ? 'grayscale' : 'corrected',
      requestedVariant: variant,
      processedSize: { width: output.width, height: output.height },
      format: 'image/png',
      bytes: processedFile.size,
      sha256: includeDebug ? await sha256Hex(processedFile) : null,
    };

    let previews = null;
    if (includeDebug) {
      previews = {
        rotated: await imageToCanvasBlob(stages.rotated, canvas),
        cropped: await imageToCanvasBlob(stages.cropped, canvas),
        grayscale: await imageToCanvasBlob(stages.grayscale, canvas),
        enhanced: await imageToCanvasBlob(stages.enhanced, canvas),
        legacy: stages.legacy ? await imageToCanvasBlob(stages.legacy, canvas) : null,
        // The same Blob that is submitted, so preview and request bytes are identical.
        processed: processedFile,
      };
    }
    return { file: processedFile, previews, metadata: preparedMetadata, quality, inkAt: createInkSampler(output) };
  } finally {
    bitmap.close();
    canvas.width = 0;
    canvas.height = 0;
  }
}

// Crops the already-processed image to the region Azure located (CHILD, MOTHER and FATHER), at exactly the same
// pixels and without resampling, so a targeted re-read sees only the relevant part of the certificate.
export async function cropPreparedBirthCertificate(prepared, region, { includeDebug = false } = {}) {
  if (!prepared?.file || !region) throw new Error('No detected region is available to re-read.');
  const bitmap = await createImageBitmap(prepared.file);
  const canvas = document.createElement('canvas');
  try {
    const padding = Math.round(bitmap.height * 0.01);
    const x = Math.max(0, Math.floor(region.x0 - padding));
    const y = Math.max(0, Math.floor(region.y0 - padding));
    const width = Math.min(bitmap.width, Math.ceil(region.x1 + padding)) - x;
    const height = Math.min(bitmap.height, Math.ceil(region.y1 + padding)) - y;
    if (!(width >= 200 && height >= 100) || width * height > bitmap.width * bitmap.height * 0.92) {
      throw new Error('The detected region is not smaller than the submitted page, so a re-read would not help.');
    }
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
    if (!context) throw new Error('Could not prepare the detected region for OCR.');
    context.imageSmoothingEnabled = false;
    context.drawImage(bitmap, x, y, width, height, 0, 0, width, height);
    const pixels = context.getImageData(0, 0, width, height);
    const blob = await canvasBlob(canvas, 'image/png');
    if (blob.size > MAX_FILE_SIZE) throw new Error('The detected region exceeds the 5 MB limit.');
    const file = new File(
      [blob],
      prepared.file.name.replace(/-ocr\.png$/, '') + '-region-ocr.png',
      { type: 'image/png', lastModified: prepared.file.lastModified },
    );
    return {
      file,
      previews: includeDebug ? { ...(prepared.previews || {}), processed: file } : null,
      metadata: {
        ...(prepared.metadata || {}),
        cropApplied: true,
        cropReason: 'azure-region',
        cropRectangle: { x, y, width, height },
        processedSize: { width, height },
        bytes: file.size,
        sha256: includeDebug ? await sha256Hex(file) : null,
      },
      quality: prepared.quality || null,
      inkAt: createInkSampler(createImage(width, height, pixels.data)),
    };
  } finally {
    bitmap.close();
    canvas.width = 0;
    canvas.height = 0;
  }
}

function polygonBounds(polygon) {
  if (!Array.isArray(polygon) || polygon.length < 6) {
    return { x0: 0, y0: 0, x1: 0, y1: 0 };
  }
  const xs = [];
  const ys = [];
  for (let index = 0; index + 1 < polygon.length; index += 2) {
    xs.push(Number(polygon[index]));
    ys.push(Number(polygon[index + 1]));
  }
  return {
    x0: Math.min(...xs),
    y0: Math.min(...ys),
    x1: Math.max(...xs),
    y1: Math.max(...ys),
  };
}

function normalizeAzurePage(page) {
  const scale = page.unit === 'inch' ? 100 : 1;
  const scaledBounds = (polygon) => {
    const box = polygonBounds(polygon);
    return Object.fromEntries(Object.entries(box).map(([key, value]) => [key, value * scale]));
  };
  const lines = (page.lines || []).map((line) => ({
    text: line.content || '',
    bbox: scaledBounds(line.polygon),
    spans: line.spans || [],
    words: [],
  }));
  const pageWords = Array.isArray(page.words) ? page.words : [];
  const containsSpan = (line, word) => {
    const wordSpan = word.span;
    return wordSpan && line.spans.some((span) => (
      Number.isFinite(span.offset) && Number.isFinite(span.length)
      && Number.isFinite(wordSpan.offset) && Number.isFinite(wordSpan.length)
      && wordSpan.offset >= span.offset
      && wordSpan.offset + wordSpan.length <= span.offset + span.length
    ));
  };
  const addWord = (line, word) => {
    const bbox = scaledBounds(word.polygon);
    if (bbox.x1 <= bbox.x0 || bbox.y1 <= bbox.y0) return;
    line.words.push({
      text: word.content || '',
      confidence: typeof word.confidence === 'number' ? word.confidence : null,
      bbox,
    });
  };
  if (pageWords.length) {
    pageWords.forEach((word) => {
      let matches = lines.filter((line) => containsSpan(line, word));
      if (!matches.length) {
        const box = scaledBounds(word.polygon);
        const x = (box.x0 + box.x1) / 2;
        const y = (box.y0 + box.y1) / 2;
        matches = lines.filter((line) => x >= line.bbox.x0 && x <= line.bbox.x1
          && y >= line.bbox.y0 && y <= line.bbox.y1);
      }
      if (matches.length === 1) addWord(matches[0], word);
    });
  } else {
    (page.lines || []).forEach((line, index) => (line.words || []).forEach((word) => addWord(lines[index], word)));
  }
  (page.selectionMarks || []).filter((mark) => mark.state === 'selected').forEach((mark) => {
    const bounds = scaledBounds(mark.polygon);
    const centerY = (bounds.y0 + bounds.y1) / 2;
    let nearest = null;
    let nearestDistance = Number.POSITIVE_INFINITY;
    lines.forEach((line) => {
      const lineCenter = (line.bbox.y0 + line.bbox.y1) / 2;
      const distance = Math.abs(centerY - lineCenter);
      if (distance < nearestDistance) {
        nearest = line;
        nearestDistance = distance;
      }
    });
    const nearestLineHeight = nearest ? nearest.bbox.y1 - nearest.bbox.y0 : 0;
    const maximumDistance = Math.max(nearestLineHeight * 1.5, (Number(page.height) || 0) * scale * 0.02, 0.5);
    if (nearest && nearestDistance < maximumDistance) {
      const alreadyRecognized = lines.some((line) => line.words.some((word) => (
        /^[xv×✓✔✗✘☒☑]$/i.test(word.text.trim())
        && word.bbox.x0 < bounds.x1 && word.bbox.x1 > bounds.x0
        && word.bbox.y0 < bounds.y1 && word.bbox.y1 > bounds.y0
      )));
      if (alreadyRecognized) return;
      nearest.words.push({
        text: 'X',
        confidence: typeof mark.confidence === 'number' ? mark.confidence : null,
        bbox: bounds,
        selectionMark: true,
      });
    }
  });
  return {
    paragraphs: [{ lines }],
    width: (Number(page.width) || 0) * scale,
    height: (Number(page.height) || 0) * scale,
    lines,
  };
}

function validDateOfBirth(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return null;
  const [year, month, day] = value.split('-').map(Number);
  const parsed = new Date(Date.UTC(year, month - 1, day));
  if (
    parsed.getUTCFullYear() !== year
    || parsed.getUTCMonth() !== month - 1
    || parsed.getUTCDate() !== day
  ) return null;

  const today = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date());
  return value <= today ? value : null;
}

function validField(value, maximumLength) {
  if (typeof value !== 'string') return null;
  const cleaned = value.replace(/\s+/g, ' ').trim();
  return cleaned && cleaned.length <= maximumLength ? cleaned : null;
}

function qualifiedKeyValues(pairs) {
  const keys = {
    'child first name': 'firstName',
    'child middle name': 'middleName',
    'child last name': 'lastName',
    'child suffix': 'suffix',
    'child date of birth': 'dateOfBirth',
    'child place of birth': 'placeOfBirth',
    'mother complete maiden name': 'motherMaidenName',
    'mother maiden name': 'motherMaidenName',
    'mother citizenship': 'motherCitizenship',
    'father full name': 'fatherFullName',
    'father citizenship': 'fatherCitizenship',
  };
  const matches = {};
  pairs.forEach((pair) => {
    const key = String(pair.key?.content || '').toLowerCase()
      .replace(/['’]s\b/g, '').replace(/[^a-z ]/g, ' ').replace(/\s+/g, ' ').trim();
    const field = keys[key];
    const value = String(pair.value?.content || '').trim();
    if (!field || !value || value.toLowerCase() === key) return;
    if (typeof pair.confidence === 'number' && pair.confidence < 0.8) return;
    (matches[field] ||= []).push(pair);
  });
  const values = {};
  for (const [field, entries] of Object.entries(matches)) {
    if (entries.length !== 1) continue;
    const spans = entries[0].value?.spans || [];
    const reused = spans.some((span) => Object.entries(matches).some(([otherField, otherEntries]) => (
      otherField !== field && otherEntries.some((other) => (other.value?.spans || []).some((otherSpan) => (
        span.offset === otherSpan.offset && span.length === otherSpan.length
      )))
    )));
    if (!reused) values[field] = entries[0];
  }
  return values;
}

export function parseAzureBirthCertificateAnalysis(analysis, { inkAt = null } = {}) {
  const pages = Array.isArray(analysis?.pages) ? analysis.pages.filter((page) => page && typeof page === 'object') : [];
  const normalizedPages = pages.map(normalizeAzurePage);
  const keyValuePairs = Array.isArray(analysis?.keyValuePairs) ? analysis.keyValuePairs : [];
  const content = analysis?.content || '';
  // The right edge of the printed form is the widest first-page table, which excludes the administrative column.
  const tableScale = pages[0]?.unit === 'inch' ? 100 : 1;
  const formRight = (Array.isArray(analysis?.tables) ? analysis.tables : [])
    .filter((table) => (table.boundingRegions?.[0]?.pageNumber ?? 1) === 1 && table.columnCount >= 2)
    .map((table) => polygonBounds(table.boundingRegions?.[0]?.polygon).x1 * tableScale)
    .filter((edge) => edge > (normalizedPages[0]?.width || 0) * 0.3)
    .reduce((widest, edge) => Math.max(widest, edge), 0) || null;
  const parsed = parseBirthCertificateOcrFields(
    content,
    normalizedPages.slice(0, 1),
    normalizedPages[0]?.width || 0,
    { inkAt, formRight },
  );
  const hasSpatialLines = normalizedPages[0]?.lines.some((line) => line.words.length);
  let pairs = {};
  if (!hasSpatialLines) {
    pairs = qualifiedKeyValues(keyValuePairs);
    Object.entries(pairs).forEach(([field, pair]) => {
      parsed[field] = field === 'dateOfBirth'
        ? parseBirthCertificateOcrFields(`DATE OF BIRTH: ${pair.value.content}`).dateOfBirth
        : pair.value.content;
    });
  }
  const firstName = validField(parsed.firstName, FIELD_MAX_LENGTHS.firstName);
  const middleName = validField(parsed.middleName, FIELD_MAX_LENGTHS.middleName);
  const lastName = validField(parsed.lastName, FIELD_MAX_LENGTHS.lastName);
  const suffix = validField(parsed.suffix, FIELD_MAX_LENGTHS.suffix);
  const nameParts = [firstName, middleName, lastName, suffix].filter(Boolean);
  const sex = ['Male', 'Female'].includes(parsed.sex) ? parsed.sex : null;
  const fields = {
    firstName,
    middleName,
    lastName,
    suffix,
    fullName: firstName && lastName ? validField(nameParts.join(' '), FIELD_MAX_LENGTHS.fullName) : null,
    dateOfBirth: validDateOfBirth(parsed.dateOfBirth),
    placeOfBirth: validField(parsed.placeOfBirth, FIELD_MAX_LENGTHS.placeOfBirth),
    sex,
    fatherFullName: validField(parsed.fatherFullName, FIELD_MAX_LENGTHS.fatherFullName),
    fatherCitizenship: validField(parsed.fatherCitizenship, FIELD_MAX_LENGTHS.fatherCitizenship),
    motherMaidenName: validField(parsed.motherMaidenName, FIELD_MAX_LENGTHS.motherMaidenName),
    motherCitizenship: validField(parsed.motherCitizenship, FIELD_MAX_LENGTHS.motherCitizenship),
    address: validField(parsed.address, FIELD_MAX_LENGTHS.address),
    suggestedAddress: validField(parsed.suggestedAddress, FIELD_MAX_LENGTHS.suggestedAddress),
    contactNumber: validField(parsed.contactNumber, FIELD_MAX_LENGTHS.contactNumber),
  };
  const layout = extractBirthCertificateLayout(normalizedPages.slice(0, 1), normalizedPages[0]?.width || 0, { inkAt, formRight });
  let structuredFields = buildStructuredFields(layout, fields);
  const fieldSources = {
    firstName: ['CHILD', 'firstName'], middleName: ['CHILD', 'middleName'],
    lastName: ['CHILD', 'lastName'], suffix: ['CHILD', 'suffix'],
    fullName: ['CHILD', 'fullName'], dateOfBirth: ['CHILD', 'dateOfBirth'],
    placeOfBirth: ['CHILD', 'placeOfBirth'], sex: ['CHILD', 'sex'],
    motherMaidenName: ['MOTHER', 'maidenName'], motherCitizenship: ['MOTHER', 'citizenship'],
    fatherFullName: ['FATHER', 'fullName'], fatherCitizenship: ['FATHER', 'citizenship'],
    suggestedAddress: ['MOTHER', 'residence'],
  };
  const attachPairEvidence = (entries) => entries.map((entry) => {
    const field = Object.keys(fieldSources).find((key) => (
      fieldSources[key][0] === entry.section && fieldSources[key][1] === entry.field && pairs[key]
    ));
    if (!field || !fields[field]) return entry;
    const pair = pairs[field];
    const box = polygonBounds(pair.value?.boundingRegions?.[0]?.polygon);
    return {
      ...entry,
      rawValue: pair.value.content,
      normalizedValue: fields[field],
      bbox: box.x1 > box.x0 && box.y1 > box.y0 ? box : null,
      confidence: typeof pair.confidence === 'number' && pair.confidence <= 1 ? pair.confidence : null,
      validationStatus: 'valid',
      requiresManualReview: false,
    };
  });
  structuredFields = attachPairEvidence(structuredFields);
  const fieldConfidenceScores = Object.fromEntries(Object.keys(fields).map((field) => {
    const source = fieldSources[field];
    const entry = source && structuredFields.find((item) => item.section === source[0] && item.field === source[1]);
    if (entry && entry.validationStatus === 'ambiguous') fields[field] = null;
    return [field, entry?.confidence ?? null];
  }));
  fields.fullName = fields.firstName && fields.lastName
    ? validField([fields.firstName, fields.middleName, fields.lastName, fields.suffix].filter(Boolean).join(' '), FIELD_MAX_LENGTHS.fullName)
    : null;
  structuredFields = attachPairEvidence(buildStructuredFields(layout, fields));
  return {
    fields,
    fieldConfidence: fieldConfidenceScores,
    structuredFields,
    regions: layout?.regions || null,
  };
}
