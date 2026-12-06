import { useEffect, useRef, useState } from 'react';
import { analyzeMassIntentionReceipt } from '../../services/api';
import { createOcrSubmissionId } from '../../utils/birthCertificateOcr';
import { prepareMassIntentionReceipt } from '../../utils/massIntentionReceiptOcr';

export default function MassIntentionReceiptUpload({
  file,
  onFileChange,
  validation,
  onValidationChange,
  validationStageId,
  onValidationStageIdChange,
  consentGranted,
  onConsentChange,
}) {
  const inputRef = useRef(null);
  const activeRequest = useRef(null);
  const requestSequence = useRef(0);
  const [previewUrl, setPreviewUrl] = useState('');

  useEffect(() => () => {
    requestSequence.current += 1;
    activeRequest.current = null;
  }, []);

  useEffect(() => {
    if (!file) {
      setPreviewUrl('');
      return undefined;
    }
    const url = URL.createObjectURL(file);
    setPreviewUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [file]);

  const processReceipt = async (sourceFile, stageId, alreadyPrepared = false) => {
    if (!sourceFile || !consentGranted) return;
    const savedValidation = validation?.file === sourceFile ? validation : null;
    if (['Passed', 'Failed', 'Requires Review'].includes(savedValidation?.status)) return;
    if (activeRequest.current?.sourceFile === sourceFile || activeRequest.current?.preparedFile === sourceFile) return;

    const requestId = ++requestSequence.current;
    const request = { requestId, sourceFile, preparedFile: alreadyPrepared ? sourceFile : null };
    activeRequest.current = request;
    const publish = (result) => {
      if (activeRequest.current?.requestId !== requestId) return;
      onValidationChange({ ...result, file: request.preparedFile || sourceFile, stageId });
    };

    publish({ status: 'Processing', message: 'Preparing receipt image...', preprocessed: alreadyPrepared });
    try {
      let preparedFile = sourceFile;
      let preprocessing = savedValidation?.preprocessing || null;
      if (!alreadyPrepared) {
        const prepared = await prepareMassIntentionReceipt(sourceFile);
        if (activeRequest.current?.requestId !== requestId) return;
        preparedFile = prepared.file;
        preprocessing = prepared.metadata;
        request.preparedFile = preparedFile;
        onFileChange(preparedFile);
      }

      if (activeRequest.current?.requestId !== requestId) return;
      onValidationChange({
        status: 'Validating',
        message: 'Extracting and validating receipt details...',
        file: preparedFile,
        stageId,
        preprocessed: true,
        preprocessing,
      });
      const result = await analyzeMassIntentionReceipt(preparedFile, {
        validationStageId: stageId,
      });
      if (activeRequest.current?.requestId !== requestId) return;
      onValidationChange({
        ...result,
        file: preparedFile,
        stageId,
        preprocessed: true,
        preprocessing,
      });
    } catch (error) {
      if (activeRequest.current?.requestId !== requestId) return;
      onValidationChange({
        status: error.status === 422 ? 'Failed' : 'Requires Review',
        message: error.message || 'Receipt OCR could not be completed. Upload a clearer receipt or try again.',
        file: request.preparedFile || sourceFile,
        stageId,
        preprocessed: Boolean(request.preparedFile),
      });
    } finally {
      if (activeRequest.current?.requestId === requestId) {
        activeRequest.current = null;
      }
    }
  };

  useEffect(() => {
    if (!file || !consentGranted) return;
    const savedValidation = validation?.file === file ? validation : null;
    if (['Passed', 'Failed', 'Requires Review'].includes(savedValidation?.status)) return;
    if (activeRequest.current?.sourceFile === file || activeRequest.current?.preparedFile === file) return;
    processReceipt(
      file,
      savedValidation?.stageId || validationStageId || createOcrSubmissionId(),
      Boolean(savedValidation?.preprocessed)
    );
  }, [file, validation?.status, consentGranted]);

  const handleFile = (selectedFile) => {
    if (!selectedFile) return;
    const stageId = createOcrSubmissionId();
    requestSequence.current += 1;
    activeRequest.current = null;
    onValidationStageIdChange(stageId);
    onFileChange(selectedFile);
    onValidationChange({
      status: 'Processing',
      message: 'Preparing receipt image...',
      file: selectedFile,
      stageId,
      preprocessed: false,
    });
  };

  const removeReceipt = () => {
    requestSequence.current += 1;
    activeRequest.current = null;
    const stageId = createOcrSubmissionId();
    onValidationStageIdChange(stageId);
    onFileChange(null);
    onValidationChange({ status: 'Awaiting Upload', file: null, stageId });
    if (inputRef.current) inputRef.current.value = '';
  };

  const hasCurrentValidation = validation?.file === file;
  const receiptStatus = hasCurrentValidation ? validation.status : null;
  const amountIsProcessing = Boolean(
    file
    && consentGranted
    && (!hasCurrentValidation || ['Processing', 'Validating'].includes(validation.status))
  );

  return (
    <section className="space-y-4 rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:p-5" aria-label="Mass Intention payment receipt validation">
      <div>
        <h3 className="text-sm font-semibold text-slate-900">Payment Receipt Validation</h3>
      </div>

      <label className="flex items-start gap-2 text-sm leading-5 text-slate-700">
        <input
          type="checkbox"
          className="mt-1 accent-[#0f2337]"
          checked={consentGranted}
          disabled={Boolean(file)}
          onChange={(event) => onConsentChange(event.target.checked)}
        />
        <span>I consent to sending this payment receipt to Microsoft Azure for OCR processing.</span>
      </label>

      <div className="flex flex-wrap items-center gap-2">
        <input
          ref={inputRef}
          type="file"
          accept=".jpg,.jpeg,.png,.pdf"
          className="sr-only"
          disabled={!consentGranted}
          onChange={(event) => {
            handleFile(event.target.files?.[0]);
            event.target.value = '';
          }}
        />
        <button
          type="button"
          disabled={!consentGranted}
          onClick={() => inputRef.current?.click()}
          className="min-h-10 rounded-lg border border-[#d8c69e] bg-white px-3 py-2 text-sm font-semibold text-[#6d552b] hover:bg-[#fffaf0] disabled:cursor-not-allowed disabled:opacity-50"
        >
          {file ? 'Replace Receipt' : 'Upload Receipt'}
        </button>
        {file && (
          <button
            type="button"
            onClick={removeReceipt}
            className="min-h-10 rounded-lg border border-rose-200 bg-white px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50"
          >
            Remove Receipt
          </button>
        )}
        {file && <span className="min-w-0 break-all text-xs text-slate-600">{file.name}</span>}
      </div>

      {file && previewUrl && (
        <div className="space-y-2 rounded-xl border border-slate-200 bg-white p-3">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-600">Uploaded Receipt Preview</p>
          {file.type === 'application/pdf' ? (
            <iframe title="Payment receipt preview" src={previewUrl} className="h-80 w-full rounded-lg border border-slate-200" />
          ) : (
            <img src={previewUrl} alt="Uploaded payment receipt" className="max-h-96 max-w-full rounded-lg border border-slate-200 object-contain" />
          )}
        </div>
      )}

      <div className="text-sm font-semibold" role="status" aria-live="polite">
        {amountIsProcessing ? (
          <span
            className="inline-block h-5 w-5 animate-spin rounded-full border-[3px] border-emerald-600 border-t-transparent align-middle"
            role="img"
            aria-label="Checking receipt amount"
            title="Checking receipt amount"
          />
        ) : receiptStatus === 'Passed' ? (
          <span
            className="inline-flex h-5 w-5 items-center justify-center rounded-full bg-emerald-600 text-xs text-white"
            role="img"
            aria-label="Receipt validation passed"
            title="Receipt validation passed"
          >
            ✓
          </span>
        ) : receiptStatus === 'Failed' ? (
          <span className="text-rose-700">{validation.message || 'Receipt validation failed. Replace the receipt.'}</span>
        ) : receiptStatus === 'Requires Review' ? (
          <span className="text-amber-800">{validation.message || 'Receipt details could not be read clearly.'}</span>
        ) : file ? (
          <span className="text-emerald-700">Checking amount...</span>
        ) : (
          <span className="text-slate-600">Upload a receipt.</span>
        )}
      </div>

    </section>
  );
}
