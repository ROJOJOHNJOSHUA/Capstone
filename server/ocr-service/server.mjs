import { createServer } from 'node:http';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import Busboy from 'busboy';
import { imageSize } from 'image-size';
import { createWorker } from 'tesseract.js';
import { parseBirthCertificateOcrFields } from '../../client/src/utils/birthCertificateParser.js';

const HOST = '127.0.0.1';
const PORT = 8001;
const MAX_FILE_SIZE = 5 * 1024 * 1024;
const MAX_IMAGE_PIXELS = 24_000_000;
const PORTRAIT_ADDRESS_CITY_ROI = {
  left: 0.626566,
  top: 0.608444,
  width: 0.175438,
  height: 0.037252,
};
const SERVICE_DIR = dirname(fileURLToPath(import.meta.url));
const LANGUAGE_DATA = join(
  SERVICE_DIR,
  'node_modules',
  '@tesseract.js-data',
  'eng',
  '4.0.0_best_int',
);
const KNOWN_SUFFIXES = new Map([
  ['jr', 'Jr.'],
  ['sr', 'Sr.'],
  ['ii', 'II'],
  ['iii', 'III'],
  ['iv', 'IV'],
  ['v', 'V'],
]);

class ServiceError extends Error {
  constructor(statusCode, message) {
    super(message);
    this.statusCode = statusCode;
  }
}

function sendJson(response, statusCode, payload) {
  response.writeHead(statusCode, {
    'Cache-Control': 'no-store',
    'Content-Type': 'application/json; charset=utf-8',
    'X-Content-Type-Options': 'nosniff',
  });
  response.end(JSON.stringify(payload));
}

function readUpload(request) {
  return new Promise((resolve, reject) => {
    let upload = null;
    let failure = null;
    let parser;

    try {
      parser = Busboy({
        headers: request.headers,
        limits: {
          fields: 0,
          files: 1,
          fileSize: MAX_FILE_SIZE,
          parts: 2,
        },
      });
    } catch {
      reject(new ServiceError(422, 'Send one JPG or PNG document for local OCR.'));
      return;
    }

    parser.on('file', (fieldName, stream, info) => {
      if (fieldName !== 'document') {
        failure = new ServiceError(422, 'The upload field must be named document.');
        stream.resume();
        return;
      }

      const chunks = [];
      stream.on('data', (chunk) => chunks.push(chunk));
      stream.on('limit', () => {
        failure = new ServiceError(413, 'The OCR image must be no larger than 5 MB.');
      });
      stream.on('end', () => {
        if (!stream.truncated && !failure) {
          upload = {
            filename: info.filename,
            mimeType: info.mimeType,
            buffer: Buffer.concat(chunks),
          };
        }
      });
    });

    parser.on('field', () => {
      failure = new ServiceError(422, 'Only the document upload is accepted by the OCR service.');
    });
    parser.on('filesLimit', () => {
      failure = new ServiceError(422, 'Upload one image at a time.');
    });
    parser.on('partsLimit', () => {
      failure = new ServiceError(422, 'Only one document upload is accepted.');
    });
    parser.on('error', () => reject(new ServiceError(422, 'The multipart upload is invalid.')));
    parser.on('close', () => {
      if (failure) {
        reject(failure);
      } else if (!upload) {
        reject(new ServiceError(422, 'Choose a JPG or PNG image to extract.'));
      } else {
        resolve(upload);
      }
    });

    request.pipe(parser);
  });
}

function validateImage(upload) {
  const isPng = upload.buffer.subarray(0, 8).equals(
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
  );
  const isJpeg = upload.buffer.length >= 3
    && upload.buffer[0] === 0xff
    && upload.buffer[1] === 0xd8
    && upload.buffer[2] === 0xff;
  const expectedType = isPng ? 'image/png' : isJpeg ? 'image/jpeg' : null;
  if (!expectedType || upload.mimeType !== expectedType) {
    throw new ServiceError(422, 'Only valid JPG and PNG images are supported for OCR.');
  }

  let dimensions;
  try {
    dimensions = imageSize(upload.buffer);
  } catch {
    throw new ServiceError(422, 'The uploaded OCR image is invalid or unreadable.');
  }
  if (
    !dimensions.width
    || !dimensions.height
    || dimensions.width * dimensions.height > MAX_IMAGE_PIXELS
  ) {
    throw new ServiceError(413, 'The OCR image exceeds the processing dimensions limit.');
  }
  return dimensions;
}

function cleanField(value) {
  const text = String(value || '').replace(/\s+/g, ' ').trim();
  return text || null;
}

function normalizeSuffix(value) {
  const suffix = cleanField(value);
  if (!suffix) return null;
  const normalized = suffix.toLowerCase().replace(/\.$/, '');
  return KNOWN_SUFFIXES.get(normalized) || suffix;
}

function splitName(fullName, suffix) {
  let name = String(fullName || '').replace(/\s+/g, ' ').trim();
  let normalizedSuffix = normalizeSuffix(suffix);
  const words = name.split(' ').filter(Boolean);
  if (words.length && !normalizedSuffix) {
    const lastWord = words[words.length - 1].toLowerCase().replace(/\.$/, '');
    normalizedSuffix = KNOWN_SUFFIXES.get(lastWord) || null;
    if (normalizedSuffix) words.pop();
  }
  name = words.join(' ');

  const commaIndex = name.indexOf(',');
  if (commaIndex > 0) {
    const familyName = name.slice(0, commaIndex).trim();
    const givenNames = name.slice(commaIndex + 1).trim().split(/\s+/).filter(Boolean);
    return {
      firstName: givenNames.shift() || '',
      middleName: givenNames.join(' '),
      lastName: familyName,
      suffix: normalizedSuffix,
    };
  }

  return {
    firstName: words[0] || '',
    middleName: words.length > 2 ? words.slice(1, -1).join(' ') : '',
    lastName: words.length > 1 ? words[words.length - 1] : '',
    suffix: normalizedSuffix,
  };
}

function toResponseFields(text, blocks, imageWidth) {
  const parsed = parseBirthCertificateOcrFields(text, blocks, imageWidth);
  const inferredName = splitName(parsed.fullName, parsed.suffix);
  const firstName = cleanField(parsed.firstName || inferredName.firstName);
  const middleName = cleanField(parsed.middleName || inferredName.middleName);
  const lastName = cleanField(parsed.lastName || inferredName.lastName);
  const suffix = normalizeSuffix(parsed.suffix || inferredName.suffix);
  const nameParts = [firstName, middleName, lastName, suffix].filter(Boolean);

  return {
    firstName,
    middleName,
    lastName,
    suffix,
    fullName: cleanField(nameParts.join(' ') || parsed.fullName),
    dateOfBirth: cleanField(parsed.dateOfBirth),
    placeOfBirth: cleanField(parsed.placeOfBirth),
    sex: cleanField(parsed.sex),
    fatherFullName: cleanField(parsed.fatherFullName),
    fatherCitizenship: cleanField(parsed.fatherCitizenship),
    motherMaidenName: cleanField(parsed.motherMaidenName),
    motherCitizenship: cleanField(parsed.motherCitizenship),
    address: cleanField(parsed.address),
    contactNumber: cleanField(parsed.contactNumber),
  };
}

function normalizeAddressMunicipality(value) {
  const municipality = String(value || '')
    .replace(/[\r\n]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/^[^\p{L}\p{M}]+|[^\p{L}\p{M}.'’\-]+$/gu, '');
  if (
    municipality.length < 2
    || municipality.length > 60
    || !/^[\p{L}\p{M}][\p{L}\p{M} .’'\-]*$/u.test(municipality)
    || /^(?:city|municipality|province|residence|address)$/i.test(municipality)
  ) {
    return '';
  }
  return municipality;
}

let worker;
let queuedRecognition = Promise.resolve();

async function recognize(buffer, imageWidth, imageHeight) {
  const portrait = imageHeight > imageWidth * 1.2;
  const task = queuedRecognition.then(async () => {
    await worker.setParameters({ tessedit_pageseg_mode: portrait ? '6' : '3' });
    const { data } = await worker.recognize(buffer, {}, { blocks: true });
    const fields = toResponseFields(data.text, data.blocks, imageWidth);
    const addressParts = String(fields.address || '').split(',').map((part) => part.trim());
    if (portrait && addressParts.length >= 3) {
      let municipality = '';
      try {
        await worker.setParameters({ tessedit_pageseg_mode: '8' });
        const rectangle = {
          left: Math.round(imageWidth * PORTRAIT_ADDRESS_CITY_ROI.left),
          top: Math.round(imageHeight * PORTRAIT_ADDRESS_CITY_ROI.top),
          width: Math.round(imageWidth * PORTRAIT_ADDRESS_CITY_ROI.width),
          height: Math.round(imageHeight * PORTRAIT_ADDRESS_CITY_ROI.height),
        };
        const municipalityResult = await worker.recognize(
          buffer,
          { rectangle },
          { text: true },
        );
        municipality = normalizeAddressMunicipality(municipalityResult.data.text);
      } catch (error) {
        console.warn(
          'Local OCR could not verify the portrait address municipality:',
          error?.message || 'Unknown error',
        );
      } finally {
        await worker.setParameters({ tessedit_pageseg_mode: '6' });
      }
      fields.address = municipality
        ? [addressParts[0], municipality, addressParts[2]].filter(Boolean).join(', ')
        : null;
    }
    return fields;
  });
  queuedRecognition = task.then(() => undefined, () => undefined);
  return task;
}

const server = createServer(async (request, response) => {
  const url = new URL(request.url || '/', 'http://127.0.0.1');

  if (request.method === 'GET' && url.pathname === '/health') {
    sendJson(response, 200, {
      status: 'ok',
      provider: 'tesseract.js-wasm',
      device: 'cpu',
      model_loaded: Boolean(worker),
    });
    return;
  }

  if (request.method !== 'POST' || url.pathname !== '/ocr/birth-certificate') {
    sendJson(response, 404, { detail: 'OCR route not found.' });
    return;
  }

  try {
    const upload = await readUpload(request);
    const dimensions = validateImage(upload);
    const fields = await recognize(upload.buffer, dimensions.width, dimensions.height);
    sendJson(response, 200, { fields });
  } catch (error) {
    const statusCode = error instanceof ServiceError ? error.statusCode : 503;
    if (!(error instanceof ServiceError)) {
      console.error('Local OCR processing failed:', error?.message || 'Unknown error');
    }
    sendJson(response, statusCode, {
      detail: error instanceof ServiceError
        ? error.message
        : 'Local OCR could not process this certificate.',
    });
  }
});

async function start() {
  worker = await createWorker('eng', 1, {
    langPath: LANGUAGE_DATA,
    cacheMethod: 'readOnly',
  });
  server.listen(PORT, HOST, () => {
    console.log(`Local Tesseract.js OCR ready at http://${HOST}:${PORT}`);
  });
}

async function stop() {
  server.close();
  if (worker) await worker.terminate();
}

process.once('SIGINT', () => {
  void stop().finally(() => process.exit(0));
});
process.once('SIGTERM', () => {
  void stop().finally(() => process.exit(0));
});

start().catch((error) => {
  console.error('Could not start the local OCR service:', error?.message || 'Unknown error');
  process.exitCode = 1;
});
