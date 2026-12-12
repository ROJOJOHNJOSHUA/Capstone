import axios from 'axios';
import { API_BASE } from '../utils/constants';
import {
  createOcrSubmissionId,
  parseAzureBirthCertificateAnalysis,
  prepareBirthCertificateForAzure,
} from '../utils/birthCertificateOcr';

const api = axios.create({
  baseURL: API_BASE,
  headers: { 'Content-Type': 'application/json' },
  withCredentials: true,
});

const isDevelopment = import.meta.env.DEV;

function safeDebugData(data) {
  if (!data || typeof data !== 'object') return data;
  const copy = { ...data };
  ['password', 'confirm_password', 'confirm', 'token', 'access_token'].forEach((key) => {
    if (key in copy) copy[key] = '[REDACTED]';
  });
  return copy;
}

api.interceptors.request.use((config) => {
  if (isDevelopment) {
    console.log('[API REQUEST]', {
      method: config.method?.toUpperCase(),
      url: `${config.baseURL || ''}${config.url || ''}`,
      data: safeDebugData(config.data),
    });
  }
  return config;
});

// Endpoints where a 401 is an *expected* outcome (bad credentials on login,
// or the initial "am I logged in?" probe) rather than evidence that a
// previously-valid session just died mid-use. These must not trigger the
// global session-expired handler below, or a normal failed login / the
// first unauthenticated page load would look like a forced logout.
const AUTH_PROBE_PATHS = ['/auth/login.php', '/auth/check.php', '/auth/me.php'];

/**
 * Registered by AuthProvider so this plain module can tell React "the
 * session is gone" without importing AuthContext (which would create a
 * circular dependency and duplicate state). Any 401 from any other endpoint
 * means the session expired/was invalidated server-side — AuthProvider
 * reacts by clearing user state, and ProtectedRoute/GuestRoute redirect
 * accordingly on the next render. This is the single place that reacts to
 * 401s; do not add ad-hoc logout-on-401 logic inside individual pages.
 */
let unauthorizedHandler = null;
export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = handler;
}

api.interceptors.response.use(
  (res) => {
    if (isDevelopment) {
      console.log('[API SUCCESS]', {
        status: res.status,
        url: `${res.config?.baseURL || ''}${res.config?.url || ''}`,
        response: res.data,
      });
    }
    const body = res.data;
    if (body && body.success === true && Object.prototype.hasOwnProperty.call(body, 'data')) {
      res.data = body.data;
    }
    return res;
  },
  (err) => {
    if (isDevelopment) {
      console.error('[API ERROR]', {
        status: err.response?.status,
        url: `${err.config?.baseURL || ''}${err.config?.url || ''}`,
        response: err.response?.data,
        network: err.message,
      });
    }
    const status = err.response?.status;
    const requestUrl = err.config?.url || '';
    const isAuthProbe = AUTH_PROBE_PATHS.some((path) => requestUrl.includes(path));

    if (status === 401 && !isAuthProbe && unauthorizedHandler) {
      unauthorizedHandler();
    }

    const responseData = err.response?.data;
    const message = responseData?.message
      || (status >= 500 ? 'The server is temporarily unavailable. Please try again later.' : '')
      || 'An error occurred.';
    return Promise.reject({
      message,
      errors: responseData?.errors,
      status,
    });
  }
);

export const register = (data) => api.post('/auth/register.php', data);
export const testConnection = () => api.get('/health.php');
export const login = (data) => api.post('/auth/login.php', data);
export const logout = () => api.post('/auth/logout.php');
export const requestPasswordReset = (data) => api.post('/auth/requestPasswordReset.php', data);
export const resetPasswordWithOtp = (data) => api.post('/auth/resetPasswordWithOtp.php', data);
export const getMe = () => api.get('/auth/me.php');
export const updateProfile = (data) => api.patch('/auth/profile.php', data);
export const changePassword = (data) => api.patch('/auth/profile.php', data);
export const checkSession = () => api.get('/auth/check.php');
export const getProfilePicture = () => api.get('/auth/profile-picture.php', { responseType: 'blob' });
export const uploadProfilePicture = (file) => {
  const formData = new FormData();
  formData.append('profile_picture', file);
  return api.post('/auth/profile-picture.php', formData, {
    headers: { 'Content-Type': false },
  });
};
export const getUsers = (params) => api.get('/auth/users.php', { params });
export const createUser = (data) => api.post('/auth/users.php', data);
export const updateUser = (data) => api.put('/auth/users.php', data);
export const deleteUser = (id) => api.delete(`/auth/users.php?id=${id}`);

export const getReservations = (status) =>
  api.get('/reservations/index.php', { params: status ? { status } : {} });
export const createReservation = (data) => data instanceof FormData
  ? api.post('/reservations/index.php', data, { headers: { 'Content-Type': false } })
  : api.post('/reservations/index.php', JSON.stringify(data), {
      headers: { 'Content-Type': 'application/json' },
    });

const OCR_ENDPOINT = `${API_BASE.replace(/\/+$/, '')}/ocr/birth-certificate.php`;
const OCR_TIMEOUT_MS = 135_000;

function isLocalDevelopment() {
  return import.meta.env.DEV
    && typeof window !== 'undefined'
    && ['localhost', '127.0.0.1'].includes(window.location.hostname);
}

function wait(milliseconds) {
  return new Promise((resolve) => window.setTimeout(resolve, milliseconds));
}

function extractionError(error) {
  const message = error.response?.data?.message
    || error.message
    || 'Could not extract information. Retry or enter it manually.';
  const wrapped = new Error(message);
  wrapped.status = error.response?.status;
  wrapped.retryAfter = Number(error.response?.data?.errors?.retryAfter)
    || Number(error.response?.headers?.['retry-after'])
    || 1;
  throw wrapped;
}

async function requestAzureDocumentAnalysis(
  file,
  {
    submissionId,
    documentPurpose,
    documentType = '',
    validationStageId = '',
    validationReservationId = 0,
    validationReservationDocumentId = 0,
    brideName = null,
    groomName = null,
    debugRequested = false,
    onProgress = () => {},
  },
) {
  if (!submissionId) throw new Error('The extraction request could not be verified. Select the file again.');
  const formData = new FormData();
  formData.append('document', file);
  formData.append('azure_ocr_consent', '1');
  formData.append('submission_id', submissionId);
  formData.append('document_purpose', documentPurpose);
  if (documentType) formData.append('document_type', documentType);
  if (validationStageId && documentPurpose === 'marriage_requirement') {
    formData.append('validation_stage_id', validationStageId);
    formData.append('bride_name', JSON.stringify(brideName || {}));
    formData.append('groom_name', JSON.stringify(groomName || {}));
  } else if (validationStageId) {
    formData.append('validation_stage_id', validationStageId);
  }
  if (validationReservationId && validationReservationDocumentId) {
    formData.append('validation_reservation_id', String(validationReservationId));
    formData.append('validation_reservation_document_id', String(validationReservationDocumentId));
  }
  formData.append('debug_requested', debugRequested ? '1' : '0');
  const requestConfig = {
    withCredentials: true,
    timeout: OCR_TIMEOUT_MS,
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  };
  let operationId;
  let retryAfter = 1;
  const deadline = Date.now() + OCR_TIMEOUT_MS;

  try {
    onProgress('Submitting Document to Azure...');
    const submission = await axios.post(OCR_ENDPOINT, formData, requestConfig);
    const responseBody = submission.data;
    if (responseBody?.success === false) {
      throw new Error(
        responseBody.message
          || 'Azure could not start document analysis. Retry or enter the information manually.'
      );
    }
    const operation = responseBody?.success === true ? responseBody.data : responseBody;
    if (
      !operation
      || typeof operation !== 'object'
      || Array.isArray(operation)
      || operation.status !== 'running'
      || typeof operation.operationId !== 'string'
      || operation.operationId === ''
    ) {
      throw new Error(
        `The OCR service returned an unexpected response (HTTP ${submission.status}). Retry or enter the information manually.`
      );
    }
    operationId = operation.operationId;
    retryAfter = Number(operation.retryAfter) || 1;

    while (Date.now() < deadline) {
      onProgress('Analyzing Document...');
      const delay = Math.max(1000, retryAfter * 1000);
      if (Date.now() + delay >= deadline) break;
      await wait(delay);
      onProgress('Retrieving OCR Results...');
      let poll;
      try {
        poll = await axios.get(OCR_ENDPOINT, {
          ...requestConfig,
          params: { operation_id: operationId },
        });
      } catch (pollError) {
        const status = pollError.response?.status;
        if (status === 401) throw new Error('Your session expired. Sign in again before retrying OCR.');
        if (status === 403 && /verified|CSRF/i.test(pollError.response?.data?.message || '')) {
          throw new Error('The OCR request could not be verified. Reload the page and retry.');
        }
        if (status && status < 500 && status !== 429) extractionError(pollError);
        retryAfter = Number(pollError.response?.data?.errors?.retryAfter)
          || Number(pollError.response?.headers?.['retry-after'])
          || 2;
        continue;
      }

      const responseBody = poll.data;
      if (responseBody?.success === false) {
        throw new Error(
          responseBody.message
            || 'Azure could not retrieve the analysis status. Retry or enter the information manually.'
        );
      }
      const data = responseBody?.success === true ? responseBody.data : responseBody;
      if (!data || typeof data !== 'object' || Array.isArray(data)) {
        throw new Error(
          `The OCR status check returned an unexpected response (HTTP ${poll.status}). Retry or enter the information manually.`
        );
      }
      if (data.status === 'running') {
        retryAfter = Number(data.retryAfter) || 1;
        continue;
      }
      const hasResult = documentPurpose === 'mass_intention_receipt'
        ? Boolean(data.receiptValidation)
        : documentPurpose === 'private_mass_id'
          ? Boolean(data.privateMassIdValidation)
        : Boolean(data.analysis);
      if (data.status !== 'succeeded' || !hasResult) {
        throw new Error('Azure returned no analysis result. Retry or enter the information manually.');
      }
      return data;
    }
    throw new Error('Azure Document Intelligence analysis timed out. Retry once or enter the information manually.');
  } catch (requestError) {
    if (requestError.isAxiosError) {
      const status = requestError.response?.status;
      if (status === 401) {
        throw new Error('Your session expired. Sign in again before retrying OCR.');
      }
      if (status === 403 && /verified|CSRF/i.test(requestError.response?.data?.message || '')) {
        throw new Error('The OCR request could not be verified. Reload the page and retry.');
      }
      extractionError(requestError);
    }
    if (requestError.message && requestError.status === undefined) throw requestError;
    extractionError(requestError);
  }
  throw new Error('Could not extract information. Retry or enter it manually.');
}

export async function extractBirthCertificate(
  file,
  {
    submissionId,
    useOriginal = false,
    variant = 'auto',
    rotation = null,
    cropMode = 'auto',
    prepared = null,
    autoOrient = true,
    onPrepared = () => {},
    onProgress = () => {},
  } = {},
) {
  if (!submissionId) throw new Error('The extraction request could not be verified. Select the file again.');
  const debugRequested = isLocalDevelopment();
  let preparation = { file, previews: null, metadata: null };
  if (!useOriginal && prepared?.file) {
    // The enhanced image the parishioner previewed is exactly the file submitted.
    preparation = prepared;
  } else if (!useOriginal) {
    onProgress('Preparing document...');
    preparation = await prepareBirthCertificateForAzure(file, {
      includeDebug: debugRequested,
      rotation,
      variant,
      cropMode,
    });
    onPrepared(preparation);
  }

  const data = await requestAzureDocumentAnalysis(preparation.file, {
    submissionId,
    documentPurpose: 'birth_certificate',
    debugRequested,
    onProgress,
  });
  onProgress('Validating Extracted Information...');
  const parsed = parseAzureBirthCertificateAnalysis(data.analysis, { inkAt: preparation.inkAt || null });
  const pageAngle = Number(data.analysis?.pages?.[0]?.angle);
  const orientationUncertain = Number.isFinite(pageAngle) && Math.abs(pageAngle) > 20;
  if (
    autoOrient
    && rotation === null
    && preparation.metadata
    && Number.isFinite(pageAngle)
    && Math.abs(pageAngle) > 45
  ) {
    // Azure measured the text direction of the submitted image, so correct it once and resubmit.
    const corrected = (preparation.metadata.rotation + Math.round(-pageAngle / 90) * 90 + 360) % 360;
    onProgress('Correcting image orientation...');
    const retried = await extractBirthCertificate(file, {
      submissionId: createOcrSubmissionId(),
      variant,
      rotation: corrected,
      cropMode,
      autoOrient: false,
      onPrepared,
      onProgress,
    });
    return { ...retried, autoRotated: true };
  }
  return {
    fields: parsed.fields,
    fieldConfidence: parsed.fieldConfidence,
    structuredFields: parsed.structuredFields,
    regions: parsed.regions,
    retentionDeleteFailed: data.deleteRequested === false,
    preprocessing: preparation.metadata
      ? { ...preparation.metadata, sha256: undefined, pageAngle: Number.isFinite(pageAngle) ? pageAngle : null, orientationUncertain }
      : null,
    debug: data.debugAllowed
      ? {
        analysis: data.analysis,
        fieldConfidence: parsed.fieldConfidence,
        processingDurationMs: data.processingDurationMs,
        httpStatus: data.httpStatus,
        submissionHttpStatus: data.submissionHttpStatus,
        deleteRequested: data.deleteRequested,
        previews: preparation.previews,
        preprocessing: preparation.metadata,
        usedOriginal: useOriginal,
      }
      : null,
  };
}

export async function verifyMarriageRequirementFile(
  file,
  {
    documentType,
    brideName,
    groomName,
    validationStageId,
    validationReservationId,
    validationReservationDocumentId,
    onProgress = () => {},
  },
) {
  const data = await requestAzureDocumentAnalysis(file, {
    submissionId: createOcrSubmissionId(),
    documentPurpose: 'marriage_requirement',
    documentType,
    validationStageId,
    validationReservationId,
    validationReservationDocumentId,
    brideName,
    groomName,
    onProgress,
  });
  const validation = data.marriageValidation;
  return {
    ...(validation && ['verified', 'review-required', 'ineligible'].includes(validation.status)
      ? validation
      : {
        status: 'review-required',
        message: 'The server did not return a marriage validation result. Review this document manually.',
      }),
    retentionDeleteFailed: data.deleteRequested === false,
  };
}

export async function analyzeMassIntentionReceipt(
  file,
  { validationStageId, onProgress = () => {} },
) {
  const data = await requestAzureDocumentAnalysis(file, {
    submissionId: createOcrSubmissionId(),
    documentPurpose: 'mass_intention_receipt',
    documentType: 'payment_receipt',
    validationStageId,
    onProgress,
  });
  const validation = data.receiptValidation;
  if (!validation || !['Passed', 'Failed', 'Requires Review'].includes(validation.status)) {
    throw new Error('The server did not return a valid payment receipt validation result. Replace the receipt or request parish review.');
  }
  return {
    ...validation,
    retentionDeleteFailed: data.deleteRequested === false,
  };
}

export async function verifyPrivateMassId(
  file,
  { validationStageId, onProgress = () => {} },
) {
  const data = await requestAzureDocumentAnalysis(file, {
    submissionId: createOcrSubmissionId(),
    documentPurpose: 'private_mass_id',
    documentType: 'valid_id',
    validationStageId,
    onProgress,
  });
  const validation = data.privateMassIdValidation;
  if (!validation || !['PASS', 'FAILED', 'REUPLOAD REQUIRED'].includes(validation.status)) {
    throw new Error('The server did not return a valid ID verification result. Please retry ID verification.');
  }
  return validation;
}
export const updateReservation = (data) => api.patch('/reservations/index.php', data);
export const checkAvailability = (date, service_type) =>
  api.get('/reservations/availability.php', { params: { date, service_type } });
export const checkMonthlyAvailability = (month, service_type) =>
  api.get('/reservations/availability.php', { params: { month, service_type } });
export const getReservationDocuments = (reservationId) =>
  api.get('/reservations/documents.php', { params: { reservation_id: reservationId } });
export const uploadReservationDocument = (formData) =>
  api.post('/reservations/documents.php', formData, {
    // Override instance default application/json so FormData is sent as
    // multipart (not JSON-stringified). false clears the header so the
    // browser sets multipart/form-data with the correct boundary.
    headers: { 'Content-Type': false },
  });
export const updateReservationDocument = (data) =>
  api.patch('/reservations/documents.php', data);
export const renameReservationDocument = (data) =>
  api.patch('/reservations/documents.php', { ...data, action: 'rename' });
export const deleteReservationDocument = (documentId) =>
  api.delete(`/reservations/documents.php?id=${documentId}`);
export const downloadReservationDocument = (documentId) =>
  api.get(`/reservations/download.php?id=${documentId}`, { responseType: 'blob' });
export const getDocumentRequirements = () =>
  api.get('/reservations/requirements.php');

export const getAppointments = (status) =>
  api.get('/appointments/index.php', { params: status ? { status } : {} });
export const getParishCalendar = () => api.get('/calendar/index.php');
export const createAppointment = (data) => api.post('/appointments/index.php', data);
export const checkDuplicateAppointment = (data) => api.post('/appointments/duplicate.php', data);
export const updateAppointment = (data) => api.patch('/appointments/index.php', data);
export const getCertificateRequests = (status) =>
  api.get('/certificate-requests/index.php', { params: status ? { status } : {} });
export const createCertificateRequest = (data) =>
  api.post('/certificate-requests/index.php', data);
export const updateCertificateRequest = (data) =>
  api.patch('/certificate-requests/index.php', data);
export const checkCertificateRequestMonthlyAvailability = (month) =>
  api.get('/certificate-requests/availability.php', { params: { month } });
export const checkAppointmentAvailability = (date) =>
  api.get('/appointments/availability.php', { params: { date } });
export const checkAppointmentMonthlyAvailability = (month) =>
  api.get('/appointments/availability.php', { params: { month } });

export const getParishSchedules = () => api.get('/parish-management/schedules.php');
export const previewParishSchedule = (data) => data.id
  ? api.put('/parish-management/schedules.php', { ...data, action: 'preview_conflicts' })
  : api.post('/parish-management/schedules.php', { ...data, action: 'preview_conflicts' });
export const saveParishSchedule = (data) => data.id
  ? api.put('/parish-management/schedules.php', data)
  : api.post('/parish-management/schedules.php', data);
export const deleteParishSchedule = (id, acknowledgedConflicts = []) =>
  api.delete('/parish-management/schedules.php', {
    params: { id },
    data: { acknowledged_conflicts: acknowledgedConflicts },
  });

export const getParishClosures = (params = {}) => api.get('/parish-management/closures.php', { params });
export const previewParishClosure = (data) => data.id
  ? api.put('/parish-management/closures.php', { ...data, action: 'preview_conflicts' })
  : api.post('/parish-management/closures.php', { ...data, action: 'preview_conflicts' });
export const saveParishClosure = (data) => data.id
  ? api.put('/parish-management/closures.php', data)
  : api.post('/parish-management/closures.php', data);
export const deleteParishClosure = (id) =>
  api.delete('/parish-management/closures.php', { params: { id } });

export const getOrganizationalMembers = () => api.get('/parish-management/members.php');
export const saveOrganizationalMember = (data) => data instanceof FormData
  ? api.post('/parish-management/members.php', data, { headers: { 'Content-Type': false } })
  : data.id
    ? api.put('/parish-management/members.php', data)
    : api.post('/parish-management/members.php', data);
export const deleteOrganizationalMember = (id) =>
  api.delete('/parish-management/members.php', { params: { id } });
export const getPriestContact = () => api.get('/parish-management/priest-contact.php');
export const savePriestContact = (data) => data instanceof FormData
  ? api.post('/parish-management/priest-contact.php', data, { headers: { 'Content-Type': false } })
  : api.put('/parish-management/priest-contact.php', data);
export const getPublicParishInfo = () => api.get('/parish-management/public.php');
export const getOrganizationalMemberAvatarUrl = (member) => {
  if (!member?.image_path) return '/person.png';
  return member.image_path.startsWith('uploads/parish-management/')
    ? `${API_BASE}/parish-management/avatar.php?member_id=${member.id}&v=${encodeURIComponent(member.updated_at || '')}`
    : member.image_path;
};

export const getRecords = (params) => api.get('/records/index.php', { params });
export const createRecord = (data) => api.post('/records/index.php', data);
export const updateRecord = (data) => api.put('/records/index.php', data);
export const deleteRecord = (id) => api.delete(`/records/index.php?id=${id}`);
export const getRecordArchive = (params) => api.get('/records/archive.php', { params });
export const getRecordFolders = (params) => api.get('/records/folders.php', { params });
export const createRecordFolder = (data) => api.post('/records/folders.php', data);
export const deleteRecordFolder = (id) => api.delete(`/records/folders.php?id=${id}`);
export const getRecordFiles = (params) => api.get('/records/files.php', { params });
export const uploadRecordFile = (formData) =>
  api.post('/records/files.php', formData, { headers: { 'Content-Type': false } });
export const deleteRecordFile = (id) => api.delete(`/records/files.php?id=${id}`);
export async function fetchRecordFile(fileId, inline = false) {
  const params = new URLSearchParams({ id: String(fileId) });
  if (inline) params.set('disposition', 'inline');
  const response = await fetch(`${API_BASE}/records/files.php?${params}`, { credentials: 'include' });
  if (!response.ok) {
    let message = 'Failed to load file.';
    try {
      const payload = await response.json();
      if (payload?.message) message = payload.message;
    } catch {
      // The server may return a non-JSON error response.
    }
    throw new Error(message);
  }
  return response.blob();
}
export const getRecordArchiveDetail = (userId) =>
  api.get('/records/archive.php', { params: { user_id: userId } });
export const getReservationRecordDetail = (reservationId) =>
  api.get('/records/archive.php', { params: { reservation_id: reservationId } });
export const getUnlinkedRecordDetail = (parishRecordId) =>
  api.get('/records/archive.php', { params: { parish_record_id: parishRecordId } });
export const deleteReservationRecord = (reservationId) =>
  api.delete('/records/archive.php', { params: { reservation_id: reservationId } });
export const deleteUnlinkedRecord = (parishRecordId) =>
  api.delete('/records/archive.php', { params: { parish_record_id: parishRecordId } });
export const downloadParishionerFiles = (userId) =>
  api.get('/records/download.php', { params: { user_id: userId }, responseType: 'blob' });

/** Fetch a single reservation document as a blob (binary; bypasses axios JSON interceptor). */
export async function fetchReservationDocument(documentId, options = {}) {
  const params = new URLSearchParams({ id: String(documentId) });
  if (options.disposition === 'inline') {
    params.set('disposition', 'inline');
  }

  const response = await fetch(`${API_BASE}/reservations/download.php?${params}`, {
    credentials: 'include',
    cache: 'no-store',
  });

  if (!response.ok) {
    let message = 'Failed to load document';
    try {
      const payload = await response.json();
      if (payload?.message) message = payload.message;
    } catch {
      // Non-JSON error body.
    }
    throw new Error(message);
  }

  const contentType = (response.headers.get('content-type') || 'application/octet-stream')
    .split(';')[0]
    .trim();
  const rawBlob = await response.blob();
  const blob = rawBlob.type
    ? rawBlob
    : new Blob([rawBlob], { type: contentType });

  return {
    blob,
    contentType: blob.type || contentType,
  };
}

export const getDashboardStats = () => api.get('/dashboard/stats.php');

export const getReportsSummary = (params) => api.get('/reports/summary.php', { params });
export const getReportsReservations = (params) => api.get('/reports/reservations.php', { params });
export const getReportsAppointments = (params) => api.get('/reports/appointments.php', { params });
export const getReportsUsers = (params) => api.get('/reports/users.php', { params });
export const getReportsRecords = (params) => api.get('/reports/records.php', { params });
export const getReportsNotifications = (params) => api.get('/reports/notifications.php', { params });
export const getReportsDashboard = (params) => api.get('/reports/dashboard.php', { params });
export const exportReports = (params) => api.get('/reports/export.php', { params, responseType: 'blob' });

export const getNotifications = (params) => api.get('/notifications/index.php', { params });
export const markNotificationRead = (id, isRead = true) =>
  api.patch('/notifications/index.php', { id, is_read: isRead });
export const markAllNotificationsRead = () =>
  api.patch('/notifications/index.php', { mark_all_read: true });
export const deleteNotification = (id) =>
  api.delete(`/notifications/index.php?id=${id}`);
export const deleteAllNotifications = (filter) =>
  api.delete('/notifications/index.php', { params: { filter } });

export const getSettings = () => api.get('/settings/index.php');
export const updateSettings = (data) => api.patch('/settings/index.php', data);

export const getSMSLogs = (params) => api.get('/sms/index.php', { params });
export const getSystemLogs = (params) => api.get('/system-logs/index.php', { params });

export default api;
