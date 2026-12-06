import { prepareBirthCertificateForAzure } from './birthCertificateOcr';

const MAX_FILE_SIZE = 5 * 1024 * 1024;
const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];

export async function prepareMassIntentionReceipt(file) {
  if (!file || !ALLOWED_TYPES.includes(file.type)) {
    throw new Error('Choose a JPG, PNG, or PDF payment receipt.');
  }
  if (file.size <= 0 || file.size > MAX_FILE_SIZE) {
    throw new Error('Payment receipts must be no larger than 5 MB.');
  }

  const prepared = await prepareBirthCertificateForAzure(file, {
    includeDebug: false,
    variant: 'auto',
    cropMode: 'auto',
  });
  if (prepared.file === file) {
    return { file, metadata: prepared.metadata };
  }

  const baseName = file.name.replace(/\.[^.]+$/, '') || 'payment-receipt';
  return {
    file: new File([prepared.file], `${baseName}-receipt-ocr.png`, {
      type: 'image/png',
      lastModified: file.lastModified,
    }),
    metadata: prepared.metadata,
  };
}
