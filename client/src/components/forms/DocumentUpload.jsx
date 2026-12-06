import { useState, useRef, useEffect } from 'react';
import ImagePreviewModal from './ImagePreviewModal';
import { getMarriageDocumentVerificationContextKey } from '../../utils/marriageDocumentVerification';
import { verifyMarriageRequirementFile } from '../../services/api';

const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];
const MAX_SIZE = 5 * 1024 * 1024; // 5MB
const EMPTY_FILES = {};

export default function DocumentUpload({ 
  requirements = [], 
  onFilesChange, 
  initialFiles = EMPTY_FILES,
  existingDocuments = [],
  reservationId = null,
  onDocumentReplace = null,
  lockedTypes = [],
  title = 'Documents',
  showCompletionCount = false,
  completionTotal = requirements.length,
  completionLabel = false,
  providedTypes = [],
  managedTypes = [],
  onReplaceRequest,
  onRemoveRequest,
  verificationContext = null,
  verificationStatuses = {},
  onVerificationStatusesChange,
  uploadStates = EMPTY_FILES,
  uploadStatusMode = false,
}) {
  const [files, setFiles] = useState({});
  const [activeDropType, setActiveDropType] = useState(null);
  const [uploading, setUploading] = useState({});
  const [errors, setErrors] = useState({});
  const [previews, setPreviews] = useState({});
  const [preview, setPreview] = useState(null);
  const fileInputRefs = useRef({});
  const verificationRequests = useRef(new Map());

  useEffect(() => {
    setFiles(initialFiles || {});
  }, [initialFiles]);

  useEffect(() => () => {
    if (preview?.revokeUrl) URL.revokeObjectURL(preview.revokeUrl);
  }, [preview]);

  useEffect(() => {
    let active = true;
    const retainedPreviews = {};
    requirements.forEach(({ type: docType }) => {
      const file = files[docType];
      if (!(file instanceof File)) return;
      if (previews[docType]?.file === file) {
        retainedPreviews[docType] = previews[docType];
        return;
      }

      const reader = new FileReader();
      reader.onload = () => {
        if (active && typeof reader.result === 'string') {
          setPreviews((current) => ({
            ...current,
            [docType]: { file, src: reader.result },
          }));
        }
      };
      reader.onerror = () => {
        if (active) {
          setErrors((current) => ({
            ...current,
            [docType]: `Could not read ${file.name} to create a preview.`,
          }));
        }
      };
      reader.readAsDataURL(file);
    });
    setPreviews(retainedPreviews);

    return () => {
      active = false;
    };
  }, [files, requirements]);

  const getVerificationContextKey = (documentType) => (
    verificationContext
      ? getMarriageDocumentVerificationContextKey({
        documentType,
        consentDecision: verificationContext.consentDecision,
        validationStageId: verificationContext.validationStageId,
        brideName: verificationContext.brideName,
        groomName: verificationContext.groomName,
      })
      : ''
  );

  const updateVerificationStatus = (documentType, file, contextKey, result) => {
    onVerificationStatusesChange?.((current) => ({
      ...current,
      [documentType]: { ...result, file, contextKey },
    }));
  };

  useEffect(() => {
    if (!verificationContext) return;

    requirements.forEach(({ type: documentType }) => {
      const file = files[documentType];
      const contextKey = getVerificationContextKey(documentType);
      if (!file) {
        verificationRequests.current.delete(documentType);
        if (verificationStatuses[documentType]) {
          onVerificationStatusesChange?.((current) => {
            if (!current[documentType]) return current;
            const next = { ...current };
            delete next[documentType];
            return next;
          });
        }
        return;
      }

      const saved = verificationStatuses[documentType];
      if (
        saved?.file === file
        && saved.contextKey === contextKey
        && ['checking', 'verified', 'manual-reviewed', 'review-required', 'ineligible'].includes(saved.status)
      ) {
        return;
      }
      const activeRequest = verificationRequests.current.get(documentType);
      if (activeRequest?.file === file && activeRequest.contextKey === contextKey) return;

      const request = { file, contextKey };
      verificationRequests.current.set(documentType, request);
      const publish = (result) => {
        if (verificationRequests.current.get(documentType) !== request) return;
        updateVerificationStatus(documentType, file, contextKey, result);
      };

      if (providedTypes.includes(documentType) && !verificationContext.enabled) {
        const roleReviewed = Boolean(verificationContext.reusedTypes?.[documentType]);
        publish(roleReviewed
          ? {
            status: 'verified',
            message: verificationContext.enabled
              ? 'Birth certificate OCR and name were reviewed in the information step.'
              : 'Birth certificate and name were manually reviewed in the information step.',
          }
          : { status: 'review-required', message: 'Confirm the birth certificate information before continuing.' });
        return;
      }
      if (!verificationContext.enabled) {
        publish({
          status: 'review-required',
          message: 'Azure OCR was not selected. Review the original document manually.',
        });
        return;
      }

      publish({ status: 'checking', message: 'Checking name and document type...' });
      verifyMarriageRequirementFile(file, {
        documentType,
        brideName: verificationContext.brideName,
        groomName: verificationContext.groomName,
        validationStageId: verificationContext.validationStageId,
        onProgress: (progress) => publish({ status: 'checking', message: progress }),
      }).then((result) => {
        publish(result.retentionDeleteFailed
          ? {
            status: 'review-required',
            message: `${result.message} Early deletion by Azure could not be confirmed; review manually.`,
            retentionDeleteFailed: true,
          }
          : result);
      }).catch((verificationError) => {
        publish({
          status: 'review-required',
          message: verificationError.message || 'OCR verification failed. Review the document manually or replace it.',
        });
      });
    });
  }, [files, requirements, verificationContext, verificationStatuses, providedTypes, onVerificationStatusesChange]);

  const handleDocumentDrop = (docType, e) => {
    e.preventDefault();
    e.stopPropagation();
    setActiveDropType(null);
    if (lockedTypes.includes(docType)) return;

    const droppedFiles = e.dataTransfer.files;
    if (!droppedFiles?.length) return;
    if (droppedFiles.length > 1) {
      setErrors((current) => ({
        ...current,
        [docType]: 'Drop one file at a time for this document.',
      }));
      return;
    }

    setErrors((current) => {
      const next = { ...current };
      delete next[docType];
      return next;
    });
    handleFiles(droppedFiles, docType);
  };

  const handleFileChange = (docType, e) => {
    if (lockedTypes.includes(docType)) return;
    const file = e.target.files?.[0];
    if (!file) return;

    handleFiles([file], docType);
    e.target.value = '';
  };

  const handleFiles = (fileList, selectedDocType = null) => {
    const newFiles = { ...files };
    const newErrors = { ...errors };

    Array.from(fileList).forEach((file) => {
      let docType = selectedDocType || findDocumentType(file.name);

      if (!docType) {
        const unassigned = requirements.find(
          (req) => !newFiles[req.type] && !existingDocuments.some(
            (d) => d.document_type === req.type && d.status !== 'Rejected'
          )
        );
        if (unassigned) {
          docType = unassigned.type;
        }
      }
      
      if (!docType) {
        newErrors[file.name] = 'File does not match any required document type. Rename the file to include the document name, or upload one file at a time.';
        return;
      }

      if (!ALLOWED_TYPES.includes(file.type)) {
        newErrors[file.name] = 'Only JPG, PNG, and PDF files are allowed';
        return;
      }

      if (file.size > MAX_SIZE) {
        newErrors[file.name] = 'File size exceeds 5MB limit';
        return;
      }

      newFiles[docType] = file;
      delete newErrors[file.name];
      if (selectedDocType) delete newErrors[selectedDocType];

    });

    setFiles(newFiles);
    setErrors(newErrors);
    onFilesChange?.(newFiles);
  };

  const findDocumentType = (filename) => {
    const lowerName = filename.toLowerCase();
    for (const req of requirements) {
      if (lowerName.includes(req.type.toLowerCase()) || 
          lowerName.includes(req.name.toLowerCase().replace(/\s+/g, '_'))) {
        return req.type;
      }
    }
    return null;
  };

  const removeFile = (docType) => {
    const newFiles = { ...files };
    const newPreviews = { ...previews };
    const newErrors = { ...errors };
    delete newFiles[docType];
    delete newPreviews[docType];
    delete newErrors[docType];
    verificationRequests.current.delete(docType);
    setFiles(newFiles);
    setPreviews(newPreviews);
    setErrors(newErrors);
    onVerificationStatusesChange?.((current) => {
      if (!current[docType]) return current;
      const next = { ...current };
      delete next[docType];
      return next;
    });
    onFilesChange?.(newFiles);
  };

  const onButtonClick = (docType) => {
    fileInputRefs.current[docType]?.click();
  };

  const getFileIcon = (mimeType) => {
    if (mimeType.startsWith('image/')) return '🖼️';
    if (mimeType === 'application/pdf') return '📄';
    return '📁';
  };

  const getDocumentStatus = (docType) => {
    const existing = existingDocuments.find(d => d.document_type === docType);
    return existing?.status || 'missing';
  };
  const getCurrentVerification = (docType, file) => {
    if (!verificationContext || !file) return null;
    const saved = verificationStatuses[docType];
    return saved?.file === file && saved.contextKey === getVerificationContextKey(docType)
      ? saved
      : { status: 'pending', message: 'Waiting for document check...' };
  };
  const verificationIsComplete = (docType, file) => {
    const verification = getCurrentVerification(docType, file);
    return ['verified', 'manual-reviewed'].includes(verification?.status);
  };
  const completedCount = requirements.filter((req) => (
    files[req.type] && (!verificationContext || verificationIsComplete(req.type, files[req.type]))
  )).length;

  const getStatusColor = (status) => {
    switch (status) {
      case 'Verified': return 'bg-emerald-50 text-emerald-700';
      case 'Rejected': return 'bg-rose-50 text-rose-700';
      case 'Pending': return 'bg-amber-50 text-amber-800';
      default: return 'bg-[#f5f4f1] text-[#68645d]';
    }
  };

  return (
    <section className="min-w-0 rounded-2xl border border-slate-200 bg-slate-50 p-3 sm:rounded-[24px] sm:p-5">
      <div className="mb-4 flex items-center justify-between gap-3">
        <h3 className="text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-500 sm:tracking-[0.18em]">{title}</h3>
        {showCompletionCount ? (
          <span className="rounded-full bg-[#f5ead0] px-2.5 py-1 text-[10px] font-semibold text-[#775b25]">
            {completionLabel
              ? `${completedCount}/${completionTotal} Requirements Completed`
              : `${completedCount}/${completionTotal}`}
          </span>
        ) : (
          <span className="rounded-full bg-[#f5ead0] px-2.5 py-1 text-[10px] font-medium text-[#775b25]">Required</span>
        )}
      </div>
      {verificationContext && (
        <p className="mb-3 text-xs leading-5 text-slate-600">
          OCR checks document wording and name consistency. It cannot authenticate an official certificate; parish staff will make the final verification.
        </p>
      )}
      <div className="space-y-3 sm:space-y-4">
        {requirements.length > 0 ? (
          <>
          {Object.keys(errors).length > 0 && (
            <div className="bg-red-50 border border-red-200 text-red-700 p-3 rounded text-sm">
              <p className="font-medium mb-1">Upload errors:</p>
              <ul className="list-disc list-inside space-y-1">
                {Object.entries(errors).map(([name, error]) => (
                <li key={name} className="break-words">{requirements.find((req) => req.type === name)?.name || name}: {error}</li>
                ))}
              </ul>
            </div>
          )}

          <div className="space-y-3 sm:space-y-4">
            {requirements.map((req) => {
              const file = files[req.type];
              const isLocked = lockedTypes.includes(req.type);
              const existing = existingDocuments.find(d => d.document_type === req.type);
              const status = getDocumentStatus(req.type);
              const uploadState = uploadStates[req.type];
              const isUploading = uploading[req.type];
              const verification = getCurrentVerification(req.type, file);
              const verificationComplete = verificationIsComplete(req.type, file);
              const statusLabel = uploadState?.status === 'uploading'
                ? 'Uploading...'
                : uploadState?.status === 'success'
                  ? uploadStatusMode ? 'Uploaded' : 'Successfully Uploaded'
                  : uploadState?.status === 'error'
                    ? 'Upload failed'
                    : file && providedTypes.includes(req.type)
                      ? 'Uploaded in information step'
                      : file ? uploadStatusMode ? 'Uploaded' : 'Ready to upload' : status === 'missing' ? 'Not uploaded' : status;

              return (
                <div
                  key={req.type}
                  className={`min-w-0 rounded-xl border p-3 shadow-sm sm:rounded-2xl sm:p-5 ${
                    status === 'Verified' && !file ? 'border-emerald-200 bg-emerald-50/60' :
                    status === 'Rejected' && !file ? 'border-rose-200 bg-rose-50/60' :
                    verificationComplete ? 'border-emerald-200 bg-emerald-50/60' :
                    verification?.status === 'ineligible' ? 'border-rose-300 bg-rose-50/70' :
                    file ? 'border-[#d8c69e] bg-[#fffcf5]' :
                    'border-[#e8e2d7] bg-white'
                  }`}
                >
                  <input
                    ref={(element) => {
                      fileInputRefs.current[req.type] = element;
                    }}
                    type="file"
                    onChange={(e) => handleFileChange(req.type, e)}
                    className="sr-only"
                    accept=".jpg,.jpeg,.png,.pdf"
                    disabled={isLocked}
                  />
                  <div className={title !== 'Documents'
                    ? 'flex min-w-0 flex-col gap-3'
                    : 'grid min-w-0 gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center sm:gap-4'}>
                    <div className="flex min-w-0 items-start gap-3 sm:items-center sm:gap-3.5">
                      <button
                        type="button"
                        onClick={() => (
                          file && managedTypes.includes(req.type) && onReplaceRequest
                            ? onReplaceRequest(req.type)
                            : onButtonClick(req.type)
                        )}
                        onDragEnter={(e) => {
                          e.preventDefault();
                          e.stopPropagation();
                          setActiveDropType(req.type);
                        }}
                        onDragOver={(e) => {
                          e.preventDefault();
                          e.stopPropagation();
                          e.dataTransfer.dropEffect = 'copy';
                          setActiveDropType(req.type);
                        }}
                        onDragLeave={(e) => {
                          e.preventDefault();
                          e.stopPropagation();
                          if (!e.currentTarget.contains(e.relatedTarget)) setActiveDropType(null);
                        }}
                        onDrop={(e) => handleDocumentDrop(req.type, e)}
                        aria-label={`Choose or drop a file for ${req.name}`}
                        title={`Click or drop a file for ${req.name}`}
                        disabled={isLocked}
                        className={`relative flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-white p-1.5 shadow-sm transition sm:h-16 sm:w-16 sm:rounded-xl ${
                          activeDropType === req.type
                            ? 'border-[#b18a45] bg-[#faf3e3] ring-2 ring-[#b18a45]/30'
                            : 'border-[#ece5d9] hover:border-[#c5ad7b] hover:bg-[#fdfbf7]'
                        }`}
                      >
                        {activeDropType === req.type ? (
                          <span className="text-center text-[10px] font-semibold leading-tight text-[#6d552b]">Drop<br />file</span>
                        ) : file && previews[req.type]?.file === file ? (
                          <img
                            src={previews[req.type].src}
                            alt={`Preview of ${file.name}`}
                            className="h-full w-full rounded-lg object-contain"
                          />
                        ) : (
                          <span className="text-2xl" aria-hidden="true">
                            {file ? getFileIcon(file.type) : getFileIcon('application/pdf')}
                          </span>
                        )}
                      </button>
                      <div className="min-w-0 flex-1 pt-0.5 sm:pt-0">
                        <p className="break-words text-sm font-semibold leading-5 text-[#302b24]">{req.name}</p>
                        <p className="mt-0.5 text-xs text-[#817663]">
                          {req.required ? 'Required' : 'Optional'}
                        </p>
                        {file && (
                          <p className="mt-1 break-all text-xs leading-4 text-[#635a4e]">{file.name}</p>
                        )}
                        {verification && (
                          <div
                            className={`mt-2 flex items-center gap-1.5 text-xs leading-5 ${
                              verificationComplete ? 'text-emerald-700' :
                              verification.status === 'checking' ? 'text-emerald-700' :
                              verification.status === 'ineligible' ? 'text-rose-800' :
                              verification.status === 'review-required' ? 'text-amber-800' :
                              'text-slate-600'
                            }`}
                            role="status"
                            aria-live="polite"
                          >
                            {verification.status === 'checking' ? (
                              <span
                                aria-hidden="true"
                                className="inline-block h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-emerald-600 border-t-transparent"
                              />
                            ) : verificationComplete ? (
                              <span aria-hidden="true" className="font-bold">✓</span>
                            ) : null}
                            <span>{verification.message}</span>
                          </div>
                        )}
                        {uploadState && (!uploadStatusMode || uploadState.status === 'error') && (
                          <div
                            className={`mt-2 flex items-center gap-1.5 text-xs leading-5 ${
                              uploadState.status === 'error' ? 'text-rose-700' : 'text-emerald-700'
                            }`}
                            role="status"
                            aria-live="polite"
                          >
                            {uploadState.status === 'uploading' ? (
                              <span
                                aria-hidden="true"
                                className="inline-block h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-emerald-600 border-t-transparent"
                              />
                            ) : uploadState.status === 'success' ? (
                              <span aria-hidden="true" className="font-bold">✓</span>
                            ) : uploadState.status === 'error' ? (
                              <span aria-hidden="true" className="font-bold">!</span>
                            ) : null}
                            <span>{uploadState.message}</span>
                          </div>
                        )}
                        {existing && !file && (
                          <p className="mt-1 text-xs text-[#817663]">
                            Uploaded {new Date(existing.uploaded_at).toLocaleDateString()}
                          </p>
                        )}
                      </div>
                    </div>
                    <div className={title !== 'Documents'
                      ? 'flex min-w-0 flex-wrap items-center gap-2 border-t border-[#eee7db] pt-3 sm:justify-end'
                      : 'flex min-w-0 flex-wrap items-center gap-2 sm:justify-end'}>
                      {isUploading ? (
                        <span className="w-full text-sm font-medium text-[#6d552b] sm:w-auto">Uploading...</span>
                      ) : (
                        <>
                          {verification?.status === 'review-required' && (
                            <>
                              {verificationContext.enabled && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    verificationRequests.current.delete(req.type);
                                    updateVerificationStatus(req.type, file, verification.contextKey, {
                                      status: 'pending',
                                      message: 'Retrying OCR check...',
                                    });
                                  }}
                                  className="min-h-10 rounded-lg border border-[#e3d9c7] bg-white px-2.5 py-2 text-xs font-semibold text-[#6d552b] hover:bg-[#fdfbf7]"
                                >
                                  Retry OCR
                                </button>
                              )}
                              <button
                                type="button"
                                onClick={() => updateVerificationStatus(req.type, file, verification.contextKey, {
                                  status: 'manual-reviewed',
                                  message: 'You marked the original document as manually reviewed.',
                                })}
                                className="min-h-10 rounded-lg border border-emerald-200 bg-white px-2.5 py-2 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                              >
                                I reviewed this document
                              </button>
                            </>
                          )}
                          <div
                            role="group"
                            aria-label={`${req.name} file selection and upload status`}
                            className="inline-flex min-w-0 flex-1 items-stretch overflow-hidden rounded-lg border border-[#e3d9c7] bg-white shadow-sm sm:flex-none"
                          >
                            <button
                              type="button"
                              onClick={() => onButtonClick(req.type)}
                              disabled={isLocked}
                              className="inline-flex min-h-10 shrink-0 items-center whitespace-nowrap bg-[#f5e8c9] px-2.5 py-2 text-[11px] font-semibold text-[#6d552b] transition hover:bg-[#eddbb3] focus-visible:z-10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#b18a45] sm:px-3.5 sm:text-xs"
                            >
                              {title !== 'Documents'
                                ? isLocked ? 'Provided earlier' : file ? 'Replace File' : 'Upload File'
                                : isLocked ? 'Provided earlier' : file ? 'Change File' : 'Select File'}
                            </button>
                            <span
                              role={uploadStatusMode ? 'status' : undefined}
                              aria-live={uploadStatusMode ? 'polite' : undefined}
                              className={`inline-flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 break-words border-l border-[#e3d9c7] px-2 py-2 text-center text-[10px] font-medium leading-4 sm:flex-none sm:whitespace-nowrap sm:px-3 sm:text-[11px] ${
                                uploadState?.status === 'success'
                                  ? 'bg-emerald-50 text-emerald-700'
                                  : uploadState?.status === 'error'
                                    ? 'bg-rose-50 text-rose-700'
                                    : uploadState?.status === 'uploading'
                                      ? 'bg-emerald-50 text-emerald-700'
                                      : file
                                        ? 'bg-[#f8f4e9] text-[#745d32]'
                                        : getStatusColor(status)
                              }`}
                            >
                              {uploadStatusMode && uploadState?.status === 'uploading' && (
                                <span
                                  aria-hidden="true"
                                  className="inline-block h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-emerald-600 border-t-transparent"
                                />
                              )}
                              {uploadStatusMode && uploadState?.status === 'success' && (
                                <span aria-hidden="true" className="font-bold">✓</span>
                              )}
                              {uploadStatusMode && uploadState?.status === 'error' && (
                                <span aria-hidden="true" className="font-bold">!</span>
                              )}
                              {statusLabel}
                            </span>
                          </div>
                          {file && !isLocked && (
                            <button
                              type="button"
                              onClick={() => (
                                managedTypes.includes(req.type) && onRemoveRequest
                                  ? onRemoveRequest(req.type)
                                  : removeFile(req.type)
                              )}
                              className={`inline-flex min-h-10 items-center justify-center rounded-lg border border-rose-200 bg-white px-2.5 text-xs font-semibold text-rose-600 transition hover:bg-rose-50 hover:text-rose-700 ${title === 'Documents' ? 'h-10 w-10 px-0' : ''}`}
                              aria-label={`Remove ${req.name}`}
                              title="Remove file"
                            >
                              {title === 'Documents' ? '✕' : 'Remove File'}
                            </button>
                          )}
                          {existing && status === 'Rejected' && onDocumentReplace && (
                            <button
                              type="button"
                              onClick={() => onDocumentReplace(req.type)}
                              className="min-h-10 rounded-lg px-2 py-2 text-xs font-semibold text-[#8b682d] underline underline-offset-2 hover:text-[#684b1e]"
                            >
                              Replace
                            </button>
                          )}
                          {file && (
                            <button
                              type="button"
                              onClick={() => {
                                const cachedPreview = previews[req.type]?.file === file
                                  ? previews[req.type].src
                                  : null;
                                const src = cachedPreview || URL.createObjectURL(file);
                                setPreview({
                                  src,
                                  alt: file.name,
                                  type: file.type,
                                  revokeUrl: cachedPreview ? null : src,
                                });
                              }}
                              className="min-h-10 rounded-lg px-2 py-2 text-xs font-semibold text-[#8b682d] underline underline-offset-2 hover:text-[#684b1e]"
                            >
                              Preview
                            </button>
                          )}
                        </>
                      )}
                    </div>
                  </div>
                  {existing && existing.remarks && status === 'Rejected' && (
                    <p className="mt-3 rounded-lg border border-rose-200 bg-white/70 px-3 py-2 text-xs italic text-rose-700">
                      Remarks: "{existing.remarks}"
                    </p>
                  )}
                </div>
              );
            })}
          </div>
          </>
        ) : (
          <p className="text-sm text-gray-500">No document requirements for this service.</p>
        )}
      </div>
      <ImagePreviewModal
        isOpen={!!preview}
        src={preview?.src}
        alt={preview?.alt}
        type={preview?.type}
        title={preview?.type === 'application/pdf' ? preview.alt : 'Image Preview'}
        onClose={() => setPreview(null)}
      />
    </section>
  );
}
