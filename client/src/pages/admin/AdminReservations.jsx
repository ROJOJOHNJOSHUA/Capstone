import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useNavigate } from 'react-router-dom';
import { BadgeCheck, Search, SquarePen, X } from 'lucide-react';
import DashboardLayout from '../../components/layout/DashboardLayout';
import StatusBadge from '../../components/cards/StatusBadge';
import Modal from '../../components/forms/Modal';
import ImagePreviewModal from '../../components/forms/ImagePreviewModal';
import { API_BASE, STATUSES } from '../../utils/constants';
import {
  getReservations,
  updateReservation,
  getReservationDocuments,
  updateReservationDocument,
  verifyMarriageRequirementFile,
} from '../../services/api';
import { createOcrSubmissionId } from '../../utils/birthCertificateOcr';

const DOCUMENT_STATUS_COLORS = {
  Pending: 'bg-gray-100 text-gray-800',
  Verified: 'bg-green-100 text-green-800',
  Rejected: 'bg-red-100 text-red-800',
};
const ITEMS_PER_PAGE = 10;

function parseServiceDetails(value) {
  try {
    const parsed = JSON.parse(value || '{}');
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

function parseMassReceiptValidation(remarks) {
  try {
    const parsed = JSON.parse(remarks || '');
    return parsed?.validation === 'mass_intention_receipt_ocr_v1' ? parsed : null;
  } catch {
    return null;
  }
}

function getMassReceiptAmountStatus(validation) {
  if (validation?.amount_status) return validation.amount_status;
  return validation?.ocr_status === 'Passed' && validation.amount_cents === 10000
    ? 'Passed'
    : 'Requires Review';
}

const MARRIAGE_LABELS = [
  'fullname',
  'email',
  'phone',
  'address',
  "Bride's Full Name",
  "Bride's Age",
  "Bride's Address",
  "Bride's Contact Number",
  "Bride's Father Full Name",
  "Bride's Mother Full Name",
  "Groom's Full Name",
  "Groom's Age",
  "Groom's Address",
  "Groom's Contact Number",
  "Groom's Father Full Name",
  "Groom's Mother Full Name",
];

function decodeDisplayText(value) {
  const text = String(value ?? '');
  if (typeof document === 'undefined' || !text.includes('&')) return text;
  const textarea = document.createElement('textarea');
  textarea.innerHTML = text;
  return textarea.value;
}

function extractLegacyMarriageDetails(value) {
  const source = decodeDisplayText(value).replace(/\r/g, ' ').replace(/\n/g, ' ');
  const details = {};
  MARRIAGE_LABELS.forEach((label) => {
    const escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const nextLabels = MARRIAGE_LABELS
      .filter((candidate) => candidate !== label)
      .map((candidate) => candidate.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
      .join('|');
    const match = source.match(new RegExp(`${escaped}\\s*:\\s*(.*?)(?=\\s+(?:${nextLabels})\\s*:|$)`, 'i'));
    if (match?.[1]?.trim()) details[label] = match[1].trim();
  });
  return details;
}

function extractLegacyDetails(value, labels) {
  const source = decodeDisplayText(value).replace(/\r/g, ' ').replace(/\n/g, ' ');
  const details = {};
  labels.forEach((label) => {
    const escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const nextLabels = labels
      .filter((candidate) => candidate !== label)
      .map((candidate) => candidate.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
      .join('|');
    const match = source.match(new RegExp(`${escaped}\\s*:\\s*(.*?)(?=\\s+(?:${nextLabels})\\s*:|$)`, 'i'));
    if (match?.[1]?.trim()) details[label] = match[1].trim();
  });
  return details;
}

const BAPTISM_LABELS = [
  'First Name', 'Middle Name', 'Last Name', 'Date of Birth', 'Place of Birth', 'Sex',
  'House / Street', 'Barangay', 'Municipality', 'Province', "Father's Full Name",
  "Mother's Full Name", 'Name of Ninong / Ninang', 'Ninong / Ninang Contact Number',
];

const FUNERAL_LABELS = [
  'Full Name of Deceased', 'Date of Death', 'Age', 'Sex', 'Civil Status',
  'Residence / Address', 'Date of Inquiry', 'Spouse / Maiden Name', 'No. of Children',
  'Cemetery Type', 'Funeral Service', 'Lot / Location', 'Kalot / Pancheon',
  'New Burial Lot', 'Existing Niche Information', 'Previous Occupant',
  'Previous Niche Occupant', 'Book', 'Page', 'Ossuary Chamber', 'Rental',
  'Maintenance Fee', 'Labor', 'Niche Information',
];

function servicePresentation(reservation, labels) {
  const jsonDetails = parseServiceDetails(reservation.service_details);
  const legacyDetails = extractLegacyDetails(reservation.requirements, labels);
  const details = { ...legacyDetails, ...jsonDetails };
  return {
    details,
    legacyNotes: Object.keys(jsonDetails).length === 0 ? decodeDisplayText(reservation.requirements || '') : '',
  };
}

function baptismPresentation(reservation) {
  const { details, legacyNotes } = servicePresentation(reservation, BAPTISM_LABELS);
  return {
    child: {
      firstName: valueFrom(details, ['child_first_name', 'First Name']),
      middleName: valueFrom(details, ['child_middle_name', 'Middle Name']),
      lastName: valueFrom(details, ['child_last_name', 'Last Name']),
      sex: valueFrom(details, ['child_sex', 'Sex']),
      birthDate: valueFrom(details, ['child_birthdate', 'Date of Birth']),
      birthPlace: valueFrom(details, ['child_birth_place', 'Place of Birth']),
    },
    address: {
      street: valueFrom(details, ['child_address_street', 'House / Street']),
      barangay: valueFrom(details, ['child_address_barangay', 'Barangay']),
      municipality: valueFrom(details, ['child_address_municipality', 'Municipality']),
      province: valueFrom(details, ['child_address_province', 'Province']),
    },
    parents: {
      father: valueFrom(details, ['father_full_name', "Father's Full Name"]),
      mother: valueFrom(details, ['mother_full_name', "Mother's Full Name"]),
    },
    sponsor: {
      name: valueFrom(details, ['sponsor_name', 'Name of Ninong / Ninang']),
      contact: valueFrom(details, ['sponsor_contact_number', 'Ninong / Ninang Contact Number']),
    },
    legacyNotes,
  };
}

function funeralPresentation(reservation) {
  const { details, legacyNotes } = servicePresentation(reservation, FUNERAL_LABELS);
  return {
    requester: {
      fullname: valueFrom(reservation, ['fullname']),
      email: valueFrom(reservation, ['email']),
      phone: valueFrom(reservation, ['phone']),
      address: valueFrom(reservation, ['address']),
    },
    deceased: {
      name: valueFrom(details, ['deceased_name', 'Full Name of Deceased']),
      age: valueFrom(details, ['age', 'Age']),
      sex: valueFrom(details, ['sex', 'Sex']),
      dateOfDeath: valueFrom(details, ['date_of_death', 'Date of Death']),
      residence: valueFrom(details, ['residence', 'Residence / Address']),
      inquiryDate: valueFrom(details, ['date_of_inquiry', 'Date of Inquiry']),
      spouse: valueFrom(details, ['spouse_maiden_name', 'Spouse / Maiden Name']),
      children: valueFrom(details, ['children_count', 'No. of Children']),
    },
    service: {
      civilStatus: valueFrom(details, ['civil_status', 'Civil Status']),
      cemetery: valueFrom(details, ['cemetery_type', 'Cemetery Type']),
      funeralService: valueFrom(details, ['funeral_service', 'Funeral Service']),
      lot: valueFrom(details, ['lot_location', 'Lot / Location']),
      niche: valueFrom(details, ['niche_information', 'Niche Information']),
      chamber: valueFrom(details, ['ossuary_chamber', 'Ossuary Chamber']),
    },
    legacyNotes,
  };
}

function valueFrom(details, keys) {
  const value = keys.map((key) => details[key]).find((item) => item !== undefined && item !== null && String(item).trim() !== '');
  return value ? decodeDisplayText(value) : '—';
}

function marriagePresentation(reservation) {
  const jsonDetails = parseServiceDetails(reservation.service_details);
  const legacyDetails = extractLegacyMarriageDetails(reservation.requirements);
  const details = { ...legacyDetails, ...jsonDetails };
  return {
    requester: {
      fullname: valueFrom(details, ['fullname', 'full_name']),
      email: valueFrom(details, ['email']),
      phone: valueFrom(details, ['phone', 'contact_number']),
      address: valueFrom(details, ['address']),
    },
    bride: {
      fullName: valueFrom(details, ['bride_full_name', "Bride's Full Name"]),
      age: valueFrom(details, ['bride_age', "Bride's Age"]),
      birthdate: valueFrom(details, ['bride_birthdate', "Bride's Date of Birth"]),
      birthPlace: valueFrom(details, ['bride_birth_place', "Bride's Place of Birth"]),
      address: valueFrom(details, ['bride_address', "Bride's Address"]),
      contact: valueFrom(details, ['bride_contact_number', "Bride's Contact Number"]),
      father: valueFrom(details, ['bride_father_name', "Bride's Father Full Name"]),
      mother: valueFrom(details, ['bride_mother_name', "Bride's Mother Full Name"]),
    },
    groom: {
      fullName: valueFrom(details, ['groom_full_name', "Groom's Full Name"]),
      age: valueFrom(details, ['groom_age', "Groom's Age"]),
      birthdate: valueFrom(details, ['groom_birthdate', "Groom's Date of Birth"]),
      birthPlace: valueFrom(details, ['groom_birth_place', "Groom's Place of Birth"]),
      address: valueFrom(details, ['groom_address', "Groom's Address"]),
      contact: valueFrom(details, ['groom_contact_number', "Groom's Contact Number"]),
      father: valueFrom(details, ['groom_father_name', "Groom's Father Full Name"]),
      mother: valueFrom(details, ['groom_mother_name', "Groom's Mother Full Name"]),
    },
    legacyNotes: jsonDetails && Object.keys(jsonDetails).length === 0 ? decodeDisplayText(reservation.requirements || '') : '',
  };
}

function DetailField({ label, value }) {
  return (
    <div className="min-w-0">
      <dt className="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-500">{label}</dt>
      <dd className="mt-1 break-words text-sm leading-6 text-[#1f3342]">{value || '—'}</dd>
    </div>
  );
}

function DetailCard({ title, fields }) {
  return (
    <section className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
      <h4 className="mb-4 text-xs font-semibold uppercase tracking-[0.18em] text-[#0f2337]">{title}</h4>
      <dl className="grid gap-x-5 gap-y-4 sm:grid-cols-2">
        {fields.map(([label, value]) => <DetailField key={label} label={label} value={value} />)}
      </dl>
    </section>
  );
}

async function fetchReservationDocument(documentId) {
  const response = await fetch(`${API_BASE}/reservations/download.php?id=${documentId}`, {
    credentials: 'include',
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

  const blob = await response.blob();
  return {
    blob,
    contentType: response.headers.get('content-type') || blob.type || 'application/octet-stream',
  };
}

export default function AdminReservations() {
  const navigate = useNavigate();
  const [items, setItems] = useState([]);
  const [filter, setFilter] = useState('Under Review');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [modal, setModal] = useState(null);
  const [remarks, setRemarks] = useState('');
  const [documents, setDocuments] = useState([]);
  const [documentSummary, setDocumentSummary] = useState(null);
  const [loadingDocs, setLoadingDocs] = useState(false);
  const [loading, setLoading] = useState(true);
  const [actionLoading, setActionLoading] = useState(false);
  const [revalidationProgress, setRevalidationProgress] = useState('');
  const [openActionMenu, setOpenActionMenu] = useState(null);
  const [previewDoc, setPreviewDoc] = useState(null);
  const [previewUrl, setPreviewUrl] = useState(null);
  const actionTriggerRef = useRef(null);
  const actionMenuRef = useRef(null);

  const load = (silent = false) => {
    if (!silent) setLoading(true);
    getReservations()
      .then((r) => setItems(r.data.reservations || []))
      .catch(() => {
        if (!silent) setItems([]);
      })
      .finally(() => {
        if (!silent) setLoading(false);
      });
  };

  const loadDocuments = async (reservationId) => {
    setLoadingDocs(true);
    try {
      const response = await getReservationDocuments(reservationId);
      setDocuments(response.data.documents || []);
      setDocumentSummary(response.data.document_summary || null);
    } catch (err) {
      console.error('Failed to load documents:', err);
      setDocuments([]);
      setDocumentSummary(null);
    } finally {
      setLoadingDocs(false);
    }
  };

  useEffect(() => {
    load();
    const refreshWhenVisible = () => {
      if (document.visibilityState === 'visible') load(true);
    };
    const interval = window.setInterval(refreshWhenVisible, 10000);
    document.addEventListener('visibilitychange', refreshWhenVisible);
    window.addEventListener('focus', refreshWhenVisible);
    return () => {
      window.clearInterval(interval);
      document.removeEventListener('visibilitychange', refreshWhenVisible);
      window.removeEventListener('focus', refreshWhenVisible);
    };
  }, [filter]);

  useEffect(() => {
    if (!openActionMenu) return undefined;
    const closeOnOutsideClick = (event) => {
      if (actionMenuRef.current?.contains(event.target) || actionTriggerRef.current?.contains(event.target)) return;
      setOpenActionMenu(null);
    };
    const closeOnEscape = (event) => {
      if (event.key === 'Escape') setOpenActionMenu(null);
    };
    const closeOnViewportChange = () => setOpenActionMenu(null);
    document.addEventListener('pointerdown', closeOnOutsideClick);
    document.addEventListener('keydown', closeOnEscape);
    window.addEventListener('scroll', closeOnViewportChange, true);
    window.addEventListener('resize', closeOnViewportChange);
    return () => {
      document.removeEventListener('pointerdown', closeOnOutsideClick);
      document.removeEventListener('keydown', closeOnEscape);
      window.removeEventListener('scroll', closeOnViewportChange, true);
      window.removeEventListener('resize', closeOnViewportChange);
    };
  }, [openActionMenu]);

  const normalizedSearch = search.trim().toLowerCase();
  const normalizedPhoneSearch = normalizedSearch.replace(/\D/g, '');
  const filteredItems = items.filter((reservation) => {
    const matchesFilter = filter === 'All'
      || (filter === 'Under Review' && ['Pending', 'Under Review'].includes(reservation.status))
      || reservation.status === filter;
    const matchesSearch = !normalizedSearch
      || [reservation.fullname, reservation.email].some((value) =>
        String(value || '').toLowerCase().includes(normalizedSearch)
      )
      || (normalizedPhoneSearch && String(reservation.phone || '').replace(/\D/g, '').includes(normalizedPhoneSearch));

    return matchesFilter && matchesSearch;
  });
  const pageCount = Math.max(1, Math.ceil(filteredItems.length / ITEMS_PER_PAGE));
  const currentPage = Math.min(page, pageCount);
  const paginatedItems = filteredItems.slice(
    (currentPage - 1) * ITEMS_PER_PAGE,
    currentPage * ITEMS_PER_PAGE
  );

  const handleAction = async (status) => {
    setActionLoading(true);
    try {
      let decisionRemarks = remarks;
      if (status === 'Cancelled') {
        decisionRemarks = window.prompt('Enter the cancellation reason:') || '';
        if (!decisionRemarks.trim()) return;
      }
      if (status === 'Rejected' && !decisionRemarks.trim()) {
        decisionRemarks = window.prompt('Enter the rejection reason:') || '';
        if (!decisionRemarks.trim()) return;
      }
      if (['Marriage', 'Mass Intention'].includes(modal?.service_type)) {
        const actionLabels = {
          Approved: 'approve this reservation',
          Paid: 'confirm that payment has been received',
          Completed: 'complete this reservation',
          Cancelled: 'cancel this reservation',
          Rejected: 'reject this reservation',
        };
        if (!window.confirm(`Are you sure you want to ${actionLabels[status]}?`)) return;
      }
      await updateReservation({ id: modal.id, status, remarks: decisionRemarks });
      setModal(null);
      setRemarks('');
      load();
    } catch (err) {
      alert(err.message || 'Failed to update reservation');
    } finally {
      setActionLoading(false);
    }
  };

  const handleQuickStatus = async (reservation, status) => {
    let decisionRemarks = '';
    if (status === 'Cancelled') {
      if (['Marriage', 'Mass Intention'].includes(reservation.service_type)) {
        decisionRemarks = window.prompt('Enter the cancellation reason:') || '';
        if (!decisionRemarks.trim()) return;
      }
    }
    const marriageConfirmation = status === 'Paid'
      ? 'Confirm that payment has been received?'
      : status === 'Completed'
        ? 'Mark this reservation as completed?'
        : `Cancel this ${reservation.service_type} reservation for ${reservation.fullname}?`;
    const needsConfirmation = ['Marriage', 'Mass Intention'].includes(reservation.service_type) || status === 'Cancelled';
    if (needsConfirmation && !window.confirm(marriageConfirmation)) {
      return;
    }

    setActionLoading(true);
    try {
      await updateReservation({ id: reservation.id, status, remarks: decisionRemarks });
      load(true);
    } catch (err) {
      alert(err.message || 'Failed to update reservation');
    } finally {
      setActionLoading(false);
    }
  };

  const toggleQuickActions = (event, reservation) => {
    if (openActionMenu?.reservation.id === reservation.id) {
      setOpenActionMenu(null);
      return;
    }

    const rect = event.currentTarget.getBoundingClientRect();
    const menuWidth = 208;
    const menuHeight = 104;
    const top = rect.bottom + menuHeight + 8 <= window.innerHeight
      ? rect.bottom + 8
      : Math.max(8, rect.top - menuHeight - 8);
    const left = Math.max(8, Math.min(rect.right - menuWidth, window.innerWidth - menuWidth - 8));

    setOpenActionMenu({ reservation, position: { top, left } });
  };

  const handleDocumentAction = async (documentId, status, remarksText = '') => {
    try {
      await updateReservationDocument({ document_id: documentId, status, remarks: remarksText });
      if (modal) {
        await loadDocuments(modal.id);
      }
    } catch (err) {
      alert(err.message || 'Failed to update document');
    }
  };

  const handleMarriageRevalidation = async () => {
    if (!modal || modal.service_type !== 'Marriage') return;
    if (!window.confirm('Re-run server-side OCR validation for the saved Marriage documents? Booking approval will follow the configured parish policy; OCR approval does not mean official authenticity is verified.')) {
      return;
    }

    const stageId = createOcrSubmissionId();
    const serviceDetails = typeof modal.service_details === 'string'
      ? parseServiceDetails(modal.service_details)
      : (modal.service_details || {});
    const brideName = {
      firstName: serviceDetails.bride_first_name || '',
      middleName: serviceDetails.bride_middle_name || '',
      lastName: serviceDetails.bride_last_name || '',
      suffix: serviceDetails.bride_suffix || '',
      dateOfBirth: serviceDetails.bride_birthdate || '',
    };
    const groomName = {
      firstName: serviceDetails.groom_first_name || '',
      middleName: serviceDetails.groom_middle_name || '',
      lastName: serviceDetails.groom_last_name || '',
      suffix: serviceDetails.groom_suffix || '',
      dateOfBirth: serviceDetails.groom_birthdate || '',
    };
    const requiredTypes = documentSummary?.required_types || [];
    const requirementDocuments = documents.filter((doc) => requiredTypes.includes(doc.document_type));
    if (
      !documentSummary?.automatic_revalidation_supported
      || requiredTypes.length === 0
      || requirementDocuments.length !== requiredTypes.length
      || documentSummary.missing > 0
    ) {
      alert('All required Marriage documents must be present before revalidation.');
      return;
    }

    setActionLoading(true);
    try {
      for (let index = 0; index < requirementDocuments.length; index += 1) {
        const doc = requirementDocuments[index];
        setRevalidationProgress(`Validating document ${index + 1} of ${requirementDocuments.length}...`);
        const { blob, contentType } = await fetchReservationDocument(doc.id);
        const file = new File([blob], doc.original_filename || `${doc.document_type}.upload`, {
          type: doc.mime_type || contentType,
        });
        await verifyMarriageRequirementFile(file, {
          documentType: doc.document_type,
          brideName,
          groomName,
          validationStageId: stageId,
          validationReservationId: modal.id,
          validationReservationDocumentId: doc.id,
        });
      }

      const response = await updateReservation({
        id: modal.id,
        action: 'revalidate_marriage',
        validation_stage_id: stageId,
      });
      const result = response.data?.data || response.data || {};
      await loadDocuments(modal.id);
      load(true);
      setModal((current) => current && current.id === modal.id
        ? { ...current, status: result.status || current.status, remarks: result.validation_reason || current.remarks }
        : current);
      alert(result.validation_reason || response.data?.message || 'Revalidation completed.');
    } catch (err) {
      alert(err.message || 'Marriage document revalidation failed.');
    } finally {
      setRevalidationProgress('');
      setActionLoading(false);
    }
  };

  const handleDownload = async (documentId, originalFilename) => {
    try {
      const { blob } = await fetchReservationDocument(documentId);
      const url = window.URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = originalFilename;
      document.body.appendChild(a);
      a.click();
      window.URL.revokeObjectURL(url);
      document.body.removeChild(a);
    } catch (err) {
      alert(err.message || 'Failed to download document');
    }
  };

  const isImageMime = (mimeType) => mimeType && mimeType.startsWith('image/');

  const closePreview = () => {
    if (previewUrl) {
      window.URL.revokeObjectURL(previewUrl);
    }
    setPreviewDoc(null);
    setPreviewUrl(null);
  };

  const handlePreview = async (doc) => {
    if (isImageMime(doc.mime_type)) {
      try {
        const { blob } = await fetchReservationDocument(doc.id);
        if (previewUrl) {
          window.URL.revokeObjectURL(previewUrl);
        }
        setPreviewUrl(window.URL.createObjectURL(blob));
        setPreviewDoc(doc);
      } catch (err) {
        alert(err.message || 'Failed to load preview');
      }
    } else {
      handleDownload(doc.id, doc.original_filename);
    }
  };

  const openModal = (reservation) => {
    setModal(reservation);
    setRemarks(reservation.remarks || '');
    loadDocuments(reservation.id);
  };

  const closeModal = () => {
    closePreview();
    setModal(null);
    setRemarks('');
    setDocuments([]);
    setDocumentSummary(null);
  };

  const funeralRequirementsWaived = modal && modal.service_type === 'Funeral' && Boolean(parseServiceDetails(modal.service_details).requirements_to_be_followed);
  const canApproveReservation = !modal || (
    modal.service_type !== 'Private Mass'
    && (modal.service_type === 'Funeral' || !documentSummary || documentSummary.complete || funeralRequirementsWaived)
  );

  const canConfirmPayment = modal
    && modal.service_type !== 'Mass Intention'
    && ['Approved', 'Paid'].includes(modal.status);

  return (
    <DashboardLayout>
      <div className="mb-6 grid gap-4 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-6">
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Total Reservations</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-[#f5ead5] px-2.5 py-1 text-[10px] font-medium leading-none text-[#a6813f]">All time</span>
          </div>
        </div>
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Under Review</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.filter((item) => ['Pending', 'Under Review'].includes(item.status)).length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-[#f5ead0] px-2.5 py-1 text-[10px] font-medium leading-none text-[#775b25]">Review</span>
          </div>
        </div>
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Approved</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.filter((item) => ['Approved', 'Paid'].includes(item.status)).length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-emerald-100 px-2.5 py-1 text-[10px] font-medium leading-none text-emerald-700">Active</span>
          </div>
        </div>
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Rejected</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.filter((item) => item.status === 'Rejected').length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-red-100 px-2.5 py-1 text-[10px] font-medium leading-none text-red-700">Needs</span>
          </div>
        </div>
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Completed</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.filter((item) => item.status === 'Completed').length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-blue-100 px-2.5 py-1 text-[10px] font-medium leading-none text-blue-700">Done</span>
          </div>
        </div>
        <div className="flex min-h-[120px] flex-col rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-5 shadow-[0_8px_22px_rgba(83,65,34,0.06)]">
          <p className="min-h-8 text-[10px] font-semibold uppercase leading-4 tracking-[0.16em] text-[#7a7d7f]">Cancelled</p>
          <div className="mt-auto flex min-h-10 items-center justify-between gap-2">
            <span className="font-display text-3xl leading-none text-[#1f3342]">{items.filter((item) => item.status === 'Cancelled').length}</span>
            <span className="shrink-0 whitespace-nowrap rounded-full bg-[#efede8] px-2.5 py-1 text-[10px] font-medium leading-none text-[#69665d]">Closed</span>
          </div>
        </div>
      </div>
      <div className="mb-5 grid gap-4 rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-4 shadow-sm sm:grid-cols-[minmax(12rem,0.8fr)_minmax(16rem,1.2fr)] sm:items-end">
        <div>
          <label htmlFor="reservation-status-filter" className="mb-2 block text-[10px] font-semibold uppercase tracking-[0.18em] text-[#7a7d7f]">Filter status</label>
          <select id="reservation-status-filter" className="h-11 w-full rounded-md border border-[#e7dfd2] bg-white px-4 text-sm text-[#58616a] outline-none focus:border-[#b18a45] focus:ring-2 focus:ring-[#d7b57a]/20" value={filter} onChange={(e) => { setFilter(e.target.value); setPage(1); }}>
            <option value="All">All Status</option>
            {STATUSES.filter((status) => status !== 'Pending').map((s) => (
              <option key={s} value={s}>
                {s}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="reservation-search" className="mb-2 block text-[10px] font-semibold uppercase tracking-[0.18em] text-[#7a7d7f]">Search reservations</label>
          <div className="relative">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[#92999d]" aria-hidden="true" />
            <input
              id="reservation-search"
              type="search"
              value={search}
              onChange={(event) => { setSearch(event.target.value); setPage(1); }}
              placeholder="Name, Gmail, or phone number"
              className="h-11 w-full rounded-md border border-[#e7dfd2] bg-white pl-10 pr-4 text-sm text-[#1f3342] outline-none placeholder:text-[#92999d] focus:border-[#b18a45] focus:ring-2 focus:ring-[#d7b57a]/20"
            />
          </div>
        </div>
      </div>

      <div className="overflow-hidden rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-0 shadow-sm">
        {loading ? (
          <p className="px-5 py-6 text-sm text-gray-500">Loading reservations...</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[900px] text-sm">
              <thead className="bg-[#f8f4ec]">
                <tr className="border-b border-[#e7dfd2] text-left text-[10px] font-semibold uppercase tracking-[0.18em] text-[#7a7d7f]">
                  <th className="px-5 py-3">Parishioner</th>
                  <th className="px-5 py-3">Service</th>
                  <th className="px-5 py-3">Date / Time</th>
                  <th className="px-5 py-3">Status</th>
                  <th className="px-5 py-3 text-right">Action</th>
                </tr>
              </thead>
              <tbody>
                {paginatedItems.map((r) => (
                  <tr key={r.id} className="border-b border-[#eee7db] transition hover:bg-[#faf5e9]">
                    <td className="px-5 py-4">
                      <div className="font-medium text-[#273746]">{r.fullname}</div>
                      <div className="text-xs text-[#7a7d7f]">{r.email}</div>
                    </td>
                    <td className="px-5 py-4 text-[#58616a]">{r.service_type}</td>
                    <td className="px-5 py-4 text-[#58616a]">
                      {r.reservation_date} {r.reservation_time?.slice(0, 5)}
                    </td>
                    <td className="px-5 py-4">
                      <StatusBadge status={r.status === 'Pending' ? 'Under Review' : r.status} />
                    </td>
                    <td className="px-5 py-4">
                      <div className="flex flex-wrap items-center justify-end gap-2">
                        {['Pending', 'Under Review'].includes(r.status) && (
                          <button
                            type="button"
                            className="rounded-lg border border-[#0f2337] px-3 py-1.5 text-xs font-semibold text-[#0f2337] transition hover:bg-[#0f2337] hover:text-white"
                            onClick={() => openModal(r)}
                          >
                            Review
                          </button>
                        )}
                        {['Marriage', 'Funeral', 'Baptism', 'Private Mass', 'Mass Intention'].includes(r.service_type)
                          && !['Pending', 'Under Review'].includes(r.status)
                          && !(['Marriage', 'Mass Intention'].includes(r.service_type) && ['Completed', 'Cancelled'].includes(r.status)) && (
                            <button
                              type="button"
                              className="rounded-lg border border-[#0f2337] px-3 py-1.5 text-xs font-semibold text-[#0f2337] transition hover:bg-[#0f2337] hover:text-white"
                              onClick={() => openModal(r)}
                            >
                              View Details
                            </button>
                        )}
                        {(r.status === 'Approved' || (r.status === 'Paid' && ['Marriage', 'Mass Intention'].includes(r.service_type))) && (
                          <button
                            ref={openActionMenu?.reservation.id === r.id ? actionTriggerRef : null}
                            type="button"
                            aria-label={`Reservation actions for ${r.service_type} from ${r.fullname}`}
                            aria-haspopup="menu"
                            aria-expanded={openActionMenu?.reservation.id === r.id}
                            aria-controls={`reservation-actions-${r.id}`}
                            title="Reservation actions"
                            disabled={actionLoading}
                            onClick={(event) => toggleQuickActions(event, r)}
                            className="rounded-md p-2 text-[#7a7d7f] transition hover:bg-[#f1e7d1] hover:text-[#8a6b34] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#b18a45]/50 disabled:cursor-not-allowed disabled:opacity-50"
                          >
                            <SquarePen className="h-4 w-4" aria-hidden="true" />
                          </button>
                        )}
                        {r.service_type === 'Marriage' && ['Completed', 'Cancelled'].includes(r.status) && (
                          <div className="flex gap-2">
                            <button
                              type="button"
                              className="rounded-lg border border-[#0f2337] px-3 py-1.5 text-xs font-semibold text-[#0f2337] transition hover:bg-[#0f2337] hover:text-white"
                              onClick={() => openModal(r)}
                            >
                              View Details
                            </button>
                            {r.status === 'Completed' ? (
                              <button
                                type="button"
                                className="rounded-lg border border-emerald-200 px-3 py-1.5 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white"
                                onClick={() => navigate('/admin/records')}
                              >
                                View Records
                              </button>
                            ) : (
                              <button
                                type="button"
                                className="rounded-lg border border-amber-200 px-3 py-1.5 text-xs font-semibold text-amber-800 transition hover:bg-amber-100"
                                onClick={() => openModal(r)}
                              >
                                View Cancellation Reason
                              </button>
                            )}
                          </div>
                        )}
                        {r.service_type === 'Mass Intention' && ['Completed', 'Cancelled'].includes(r.status) ? (
                          <div className="flex gap-2">
                            <button
                              type="button"
                              className="rounded-lg border border-[#0f2337] px-3 py-1.5 text-xs font-semibold text-[#0f2337] transition hover:bg-[#0f2337] hover:text-white"
                              onClick={() => openModal(r)}
                            >
                              View Details
                            </button>
                            {r.status === 'Completed' && (
                              <button
                                type="button"
                                className="rounded-lg border border-emerald-200 px-3 py-1.5 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white"
                                onClick={() => navigate('/admin/records')}
                              >
                                View Records
                              </button>
                            )}
                            {r.status === 'Cancelled' && (
                              <button
                                type="button"
                                className="rounded-lg border border-amber-200 px-3 py-1.5 text-xs font-semibold text-amber-800 transition hover:bg-amber-100"
                                onClick={() => openModal(r)}
                              >
                                View Cancellation Reason
                              </button>
                            )}
                          </div>
                        ) : (r.status === 'Paid' && r.service_type !== 'Marriage' && r.service_type !== 'Mass Intention') ? (
                          <button
                            type="button"
                            className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-600 hover:text-white"
                            onClick={() => handleQuickStatus(r, 'Completed')}
                          >
                            Complete
                          </button>
                        ) : null}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {!loading && filteredItems.length === 0 && <p className="px-5 py-6 text-sm text-gray-500">{normalizedSearch ? 'No reservations match your search.' : 'No reservations found.'}</p>}
      </div>
      {!loading && filteredItems.length > 0 && (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
          <p className="text-sm text-[#6e7274]">
            Showing {(currentPage - 1) * ITEMS_PER_PAGE + 1}-{Math.min(currentPage * ITEMS_PER_PAGE, filteredItems.length)} of {filteredItems.length} reservations
          </p>
          <div className="flex items-center gap-2">
            <button type="button" onClick={() => setPage(currentPage - 1)} disabled={currentPage === 1} className="rounded-lg border border-[#e7dfd2] bg-white px-4 py-2 text-sm font-medium text-[#58616a] transition hover:bg-[#faf5e9] disabled:cursor-not-allowed disabled:opacity-50">Previous</button>
            <span className="text-sm text-[#6e7274]">Page {currentPage} of {pageCount}</span>
            <button type="button" onClick={() => setPage(currentPage + 1)} disabled={currentPage === pageCount} className="rounded-lg border border-[#e7dfd2] bg-white px-4 py-2 text-sm font-medium text-[#58616a] transition hover:bg-[#faf5e9] disabled:cursor-not-allowed disabled:opacity-50">Next</button>
          </div>
        </div>
      )}

      <Modal
        isOpen={!!modal}
        onClose={closeModal}
        title={modal && !['Pending', 'Under Review'].includes(modal.status) ? 'Reservation Details' : 'Review Reservation'}
        size="xl"
      >
        {modal && (
          <div className="space-y-5">
            <div className="rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:p-5">
              <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-slate-500">Reservation Overview</p>
              <div className="mt-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                  <p className="text-xl font-semibold text-[#0f2337]">{modal.service_type}</p>
                  <p className="mt-1 text-sm text-slate-600">
                    {modal.reservation_date || 'Date not provided'}{modal.reservation_time ? ` • ${modal.reservation_time.slice(0, 5)}` : ''}
                  </p>
                </div>
                <StatusBadge status={modal.status === 'Pending' ? 'Under Review' : modal.status} />
              </div>
              {modal.service_type === 'Marriage' ? (() => {
                const presentation = marriagePresentation(modal);
                return (
                  <div className="mt-6 space-y-5">
                    <section>
                      <h4 className="mb-3 text-xs font-semibold uppercase tracking-[0.18em] text-slate-600">Requester Information</h4>
                      <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                        <dl className="grid gap-x-6 gap-y-4 sm:grid-cols-2">
                          <DetailField label="Full Name" value={presentation.requester.fullname} />
                          <DetailField label="Email Address" value={presentation.requester.email} />
                          <DetailField label="Phone Number" value={presentation.requester.phone} />
                          <DetailField label="Address" value={presentation.requester.address} />
                        </dl>
                      </div>
                    </section>
                    <section>
                      <h4 className="mb-3 text-xs font-semibold uppercase tracking-[0.18em] text-slate-600">Marriage Details</h4>
                      <div className="grid gap-4 lg:grid-cols-2">
                        <DetailCard
                          title="Bride Information"
                          fields={[
                            ['Full Name', presentation.bride.fullName],
                            ['Age', presentation.bride.age],
                            ['Date of Birth', presentation.bride.birthdate],
                            ['Place of Birth', presentation.bride.birthPlace],
                            ['Address', presentation.bride.address],
                            ['Contact Number', presentation.bride.contact],
                            ["Father's Full Name", presentation.bride.father],
                            ["Mother's Full Name", presentation.bride.mother],
                          ]}
                        />
                        <DetailCard
                          title="Groom Information"
                          fields={[
                            ['Full Name', presentation.groom.fullName],
                            ['Age', presentation.groom.age],
                            ['Date of Birth', presentation.groom.birthdate],
                            ['Place of Birth', presentation.groom.birthPlace],
                            ['Address', presentation.groom.address],
                            ['Contact Number', presentation.groom.contact],
                            ["Father's Full Name", presentation.groom.father],
                            ["Mother's Full Name", presentation.groom.mother],
                          ]}
                        />
                      </div>
                    </section>
                    {presentation.legacyNotes && (
                      <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm leading-6 text-amber-900">{presentation.legacyNotes}</p>
                    )}
                  </div>
                );
              })() : modal.service_type === 'Baptism' ? (() => {
                const presentation = baptismPresentation(modal);
                return (
                  <div className="mt-6 space-y-5">
                    <DetailCard
                      title="Child Information"
                      fields={[
                        ['First Name', presentation.child.firstName],
                        ['Middle Name', presentation.child.middleName],
                        ['Last Name', presentation.child.lastName],
                        ['Sex', presentation.child.sex],
                        ['Date of Birth', presentation.child.birthDate],
                        ['Place of Birth', presentation.child.birthPlace],
                      ]}
                    />
                    <DetailCard
                      title="Address Information"
                      fields={[
                        ['House / Street', presentation.address.street],
                        ['Barangay', presentation.address.barangay],
                        ['Municipality', presentation.address.municipality],
                        ['Province', presentation.address.province],
                      ]}
                    />
                    <div className="grid gap-4 sm:grid-cols-2">
                      <DetailCard title="Father Information" fields={[["Father's Full Name", presentation.parents.father]]} />
                      <DetailCard title="Mother Information" fields={[["Mother's Full Name", presentation.parents.mother]]} />
                    </div>
                    <DetailCard
                      title="Sponsor / Godparent Information"
                      fields={[
                        ['Name of Ninong / Ninang', presentation.sponsor.name],
                        ['Contact Number', presentation.sponsor.contact],
                      ]}
                    />
                    {presentation.legacyNotes && (
                      <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm leading-6 text-amber-900">{presentation.legacyNotes}</p>
                    )}
                  </div>
                );
              })() : modal.service_type === 'Funeral' ? (() => {
                const presentation = funeralPresentation(modal);
                return (
                  <div className="mt-6 space-y-5">
                    <section>
                      <h4 className="mb-3 text-xs font-semibold uppercase tracking-[0.18em] text-slate-600">Requester Information</h4>
                      <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                        <dl className="grid gap-x-6 gap-y-4 sm:grid-cols-2">
                          <DetailField label="Full Name" value={presentation.requester.fullname} />
                          <DetailField label="Contact Number" value={presentation.requester.phone} />
                          <DetailField label="Email Address" value={presentation.requester.email} />
                          <DetailField label="Address" value={presentation.requester.address} />
                        </dl>
                      </div>
                    </section>
                    <DetailCard
                      title="Deceased Information"
                      fields={[
                        ['Full Name', presentation.deceased.name],
                        ['Age', presentation.deceased.age],
                        ['Sex', presentation.deceased.sex],
                        ['Date of Death', presentation.deceased.dateOfDeath],
                        ['Residence / Address', presentation.deceased.residence],
                        ['Date of Inquiry', presentation.deceased.inquiryDate],
                        ['Spouse / Maiden Name', presentation.deceased.spouse],
                        ['No. of Children', presentation.deceased.children],
                      ]}
                    />
                    <DetailCard
                      title="Funeral / Service Details"
                      fields={[
                        ['Civil Status', presentation.service.civilStatus],
                        ['Cemetery', presentation.service.cemetery],
                        ['Funeral Service', presentation.service.funeralService],
                        ['Lot / Location', presentation.service.lot],
                        ['Niche Information', presentation.service.niche],
                        ['Ossuary Chamber', presentation.service.chamber],
                      ]}
                    />
                    {presentation.legacyNotes && (
                      <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm leading-6 text-amber-900">{presentation.legacyNotes}</p>
                    )}
                  </div>
                );
              })() : (
                <p className="mt-3 break-words text-sm leading-6 text-slate-600">{decodeDisplayText(modal.requirements) || 'No additional notes.'}</p>
              )}
              {modal.service_type === 'Mass Intention' && (
                <div className="mt-3 rounded-xl border border-[#f2e4bb] bg-[#fffaf0] p-3 text-sm text-slate-700">
                  <p><strong>Requested For:</strong> {modal.intention_name || 'Not provided'}</p>
                  <p className="mt-1"><strong>Prayer Intention:</strong> {modal.prayer_intention || 'Not provided'}</p>
                  <p className="mt-1"><strong>Fee:</strong> ₱{Number(modal.payment_amount || 100).toFixed(2)}</p>
                  <p className="mt-1"><strong>Contact:</strong> {modal.phone || 'Not available'}</p>
                </div>
              )}
              {modal.service_type === 'Private Mass' && (() => {
                const details = parseServiceDetails(modal.service_details);
                return (
                  <div className="mt-3 rounded-xl border border-slate-200 bg-white p-3 text-sm text-slate-700">
                    <p><strong>Purpose:</strong> {details.purpose || 'Not provided'}</p>
                    <p className="mt-1"><strong>Location:</strong> {details.location_type || 'Not provided'}</p>
                    <p className="mt-1"><strong>Address:</strong> {[details.house_block_lot, details.barangay, details.municipality, details.province].filter(Boolean).join(', ') || 'Not provided'}</p>
                    <p className="mt-1"><strong>Location Contact:</strong> {details.location_contact_name || 'Not provided'} {details.location_contact_number ? `(${details.location_contact_number})` : ''}</p>
                  </div>
                );
              })()}
            </div>

            <div className="rounded-2xl border border-slate-200 bg-white p-4">
              <h4 className="mb-3 text-sm font-semibold uppercase tracking-[0.18em] text-slate-600">Documents</h4>

              {loadingDocs ? (
                <div className="text-sm text-gray-500">Loading documents...</div>
              ) : documentSummary ? (
                <>
                  <div className="mb-4">
                    <div className="mb-1 flex items-center justify-between text-sm text-slate-600">
                      <span>Document Progress</span>
                      <span>{modal.service_type === 'Baptism'
                        ? `${documentSummary.uploaded}/${documentSummary.total_required} Uploaded`
                        : `${documentSummary.verified}/${documentSummary.total_required} Verified`}</span>
                    </div>
                    <div className="h-2.5 w-full rounded-full bg-slate-200">
                      <div
                        className="h-2.5 rounded-full bg-emerald-500 transition-all"
                        style={{
                          width: `${(
                            (modal.service_type === 'Baptism' ? documentSummary.uploaded : documentSummary.verified)
                            / Math.max(documentSummary.total_required, 1)
                          ) * 100}%`,
                        }}
                      />
                    </div>
                    <div className="mt-2 flex flex-wrap gap-3 text-xs text-slate-600">
                      {modal.service_type === 'Baptism' ? (
                        <span className="text-emerald-600">Uploaded: {documentSummary.uploaded}</span>
                      ) : (
                        <>
                          <span className="text-emerald-600">Verified: {documentSummary.verified}</span>
                          <span className="text-slate-500">Pending: {documentSummary.pending}</span>
                        </>
                      )}
                      <span className="text-red-600">Rejected: {documentSummary.rejected}</span>
                      {documentSummary.missing > 0 && <span className="text-amber-600">Missing: {documentSummary.missing}</span>}
                    </div>
                  </div>

                  {documents.length > 0 ? (
                    <div className="max-h-64 space-y-2 overflow-y-auto pr-1">
                      {documents.map((doc) => (
                        <div key={doc.id} className="rounded-xl border border-slate-200 bg-slate-50 p-3">
                          {(() => {
                            const receiptValidation = modal.service_type === 'Mass Intention'
                              && doc.document_type === 'payment_receipt'
                              ? parseMassReceiptValidation(doc.remarks)
                              : null;
                            return receiptValidation ? (
                              <div className="mb-2 space-y-1 rounded-lg border border-amber-200 bg-amber-50 p-2 text-[11px] text-amber-950">
                                <p><strong>Receipt Validation:</strong> {receiptValidation.receipt_status || 'Requires Review'}</p>
                                <p><strong>Amount Validation:</strong> {getMassReceiptAmountStatus(receiptValidation)}</p>
                                <p><strong>Amount:</strong> {receiptValidation.amount_cents == null ? 'Not readable' : `PHP ${(receiptValidation.amount_cents / 100).toFixed(2)}`}</p>
                                <p><strong>Official Authenticity:</strong> Not verified by OCR.</p>
                                <p><strong>Payment Settlement:</strong> {receiptValidation.funds_received_verified ? 'Verified' : 'Not verified; confirm actual payment before marking Paid.'}</p>
                              </div>
                            ) : null;
                          })()}
                          <div className="mb-2 flex items-start justify-between gap-3">
                            <div className="min-w-0 flex-1">
                              <p className="truncate font-medium text-slate-800">{doc.document_name}</p>
                              <p className="text-xs text-slate-500">{doc.original_filename}</p>
                              <p className="mt-1 text-[11px] text-slate-400">{new Date(doc.uploaded_at).toLocaleDateString()}</p>
                            </div>
                            <span className={`rounded-full px-2 py-1 text-[10px] font-semibold ${
                              modal.service_type === 'Baptism' && doc.status === 'Pending'
                                ? 'bg-emerald-100 text-emerald-800'
                                : DOCUMENT_STATUS_COLORS[doc.status]
                            }`}>
                              {modal.service_type === 'Marriage' && doc.status === 'Verified'
                                ? 'Automated OCR Passed'
                                : modal.service_type === 'Baptism' && doc.status === 'Pending'
                                  ? 'Uploaded'
                                : doc.status}
                            </span>
                          </div>

                          {doc.remarks && !(modal.service_type === 'Mass Intention'
                            && doc.document_type === 'payment_receipt'
                            && parseMassReceiptValidation(doc.remarks)) && (
                            <p className="mb-2 text-xs italic text-slate-600">"{doc.remarks}"</p>
                          )}
                          {modal.service_type === 'Marriage' && (
                            <div className="mb-2 space-y-1 text-[11px] text-slate-600">
                              <p>
                                OCR Validation:{' '}
                                <span className="font-semibold">
                                  {doc.status === 'Verified' ? 'Passed' : doc.status === 'Rejected' ? 'Failed' : 'Requires Review'}
                                </span>
                              </p>
                              <p>
                                Official Authenticity:{' '}
                                <span className="font-semibold">
                                  {doc.remarks?.toLowerCase().includes('official authenticity verification passed')
                                    ? 'Verified'
                                    : 'Not Verified'}
                                </span>
                              </p>
                            </div>
                          )}

                          <div className="flex flex-wrap gap-2">
                            <button type="button" className="text-xs font-medium text-[#0f2337] underline" onClick={() => handlePreview(doc)}>
                              {isImageMime(doc.mime_type) ? 'Preview' : 'Download'}
                            </button>
                            {!['Marriage', 'Baptism', 'Mass Intention'].includes(modal.service_type) && doc.status === 'Pending' && ['Pending', 'Under Review'].includes(modal.status) && (
                              <>
                                <button type="button" className="text-xs font-medium text-emerald-600 underline" onClick={() => handleDocumentAction(doc.id, 'Verified')}>
                                  Verify
                                </button>
                                <button
                                  type="button"
                                  className="text-xs font-medium text-red-600 underline"
                                  onClick={() => {
                                    const remarks = prompt('Enter rejection reason:');
                                    if (remarks?.trim()) {
                                      handleDocumentAction(doc.id, 'Rejected', remarks.trim());
                                    }
                                  }}
                                >
                                  Reject
                                </button>
                              </>
                            )}
                            {!['Marriage', 'Baptism', 'Mass Intention'].includes(modal.service_type) && doc.status === 'Rejected' && ['Pending', 'Under Review'].includes(modal.status) && (
                              <button type="button" className="text-xs font-medium text-emerald-600 underline" onClick={() => handleDocumentAction(doc.id, 'Verified')}>
                                Re-verify
                              </button>
                            )}
                          </div>
                        </div>
                      ))}
                    </div>
                  ) : (
                    <p className="text-sm text-gray-500">No documents uploaded.</p>
                  )}
                </>
              ) : (
                <p className="text-sm text-gray-500">No documents available.</p>
              )}
            </div>

            {documentSummary && !documentSummary.complete && !funeralRequirementsWaived && modal.service_type !== 'Funeral' && !['Marriage', 'Mass Intention'].includes(modal.service_type) && ['Pending', 'Under Review'].includes(modal.status) && (
              <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                ⚠️ Reservation cannot be approved until all required documents are verified.
              </div>
            )}
            {modal.service_type === 'Marriage' && ['Pending', 'Under Review'].includes(modal.status) && (
              <div className="space-y-3 rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">
                <p>Automated OCR and identity checks are separate from official authenticity verification. {modal.remarks || 'Exceptional parish review is required before a decision.'}</p>
                <button
                  type="button"
                  className="rounded-lg border border-blue-800 px-3 py-2 text-xs font-semibold text-blue-900 hover:bg-blue-100 disabled:opacity-50"
                  onClick={handleMarriageRevalidation}
                  disabled={
                    actionLoading
                    || loadingDocs
                    || !documentSummary?.automatic_revalidation_supported
                    || (documentSummary?.missing ?? 1) > 0
                  }
                >
                  {actionLoading ? (revalidationProgress || 'Revalidating...') : 'Revalidate Marriage Documents'}
                </button>
                {!documentSummary?.automatic_revalidation_supported && (
                  <p className="text-xs text-blue-800">This reservation uses an earlier Marriage requirements version and needs exceptional parish review.</p>
                )}
              </div>
            )}
            {modal.service_type === 'Mass Intention' && ['Pending', 'Under Review'].includes(modal.status) && (
              <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                {modal.remarks || 'This request is awaiting parish review because the automatic booking policy did not approve it.'} OCR results do not confirm that payment was received.
              </p>
            )}

            {funeralRequirementsWaived && ['Pending', 'Under Review'].includes(modal.status) && (
              <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">
                ✅ Funeral requirements were waived by the parishioner via the “Requirements to be followed” checkbox.
              </div>
            )}

            <div>
              <label className="mb-1.5 block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-600">
                {modal.status === 'Cancelled' ? 'Cancellation Reason' : 'Reservation Remarks'}
              </label>
              {['Pending', 'Under Review'].includes(modal.status) ? (
                <textarea
                  className="input-field min-h-[100px]"
                  placeholder="Remarks (optional)"
                  value={remarks}
                  onChange={(e) => setRemarks(e.target.value)}
                />
              ) : (
                <p className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">
                  {modal.remarks || (modal.status === 'Cancelled' ? 'No cancellation reason recorded.' : 'No remarks.')}
                </p>
              )}
            </div>

            {['Pending', 'Under Review'].includes(modal.status) && !['Marriage', 'Mass Intention'].includes(modal.service_type) && (
              <div className="flex gap-2 pt-2">
                {!['Funeral', 'Baptism', 'Private Mass'].includes(modal.service_type) && (
                  <button
                    type="button"
                    className="btn-primary flex-1"
                    onClick={() => handleAction('Approved')}
                    disabled={actionLoading || loadingDocs || !canApproveReservation}
                  >
                    {actionLoading ? 'Processing...' : 'Approve'}
                  </button>
                )}
                <button
                  type="button"
                  className="rounded-xl bg-red-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-red-700"
                  onClick={() => handleAction('Rejected')}
                  disabled={actionLoading}
                >
                  {actionLoading ? 'Processing...' : 'Reject'}
                </button>
              </div>
            )}
            {modal.service_type === 'Mass Intention' && modal.status === 'Approved' && (
              <div className="flex gap-2 pt-2">
                <button type="button" className="btn-primary flex-1" onClick={() => handleAction('Completed')} disabled={actionLoading}>
                  {actionLoading ? 'Processing...' : 'Complete Reservation'}
                </button>
                <button type="button" className="rounded-xl bg-red-600 px-4 py-2.5 text-sm font-semibold text-white" onClick={() => handleAction('Cancelled')} disabled={actionLoading}>
                  Cancel Reservation
                </button>
              </div>
            )}
            {modal.service_type !== 'Mass Intention' && modal.status === 'Approved' && canConfirmPayment && (
              <div className="flex gap-2 pt-2">
                <button type="button" className="btn-primary flex-1" onClick={() => handleAction('Paid')} disabled={actionLoading}>
                  {actionLoading ? 'Processing...' : 'Mark as Paid'}
                </button>
                {['Marriage', 'Mass Intention'].includes(modal.service_type) && (
                  <button type="button" className="rounded-xl bg-red-600 px-4 py-2.5 text-sm font-semibold text-white" onClick={() => handleAction('Cancelled')} disabled={actionLoading}>
                    Cancel Reservation
                  </button>
                )}
              </div>
            )}
            {modal.status === 'Paid' && ['Marriage', 'Mass Intention'].includes(modal.service_type) && (
              <div className="flex gap-2 pt-2">
                <button type="button" className="btn-primary flex-1" onClick={() => handleAction('Completed')} disabled={actionLoading}>
                  {actionLoading ? 'Processing...' : 'Complete Reservation'}
                </button>
                <button type="button" className="rounded-xl bg-red-600 px-4 py-2.5 text-sm font-semibold text-white" onClick={() => handleAction('Cancelled')} disabled={actionLoading}>
                  Cancel Reservation
                </button>
              </div>
            )}
          </div>
        )}
      </Modal>

      <ImagePreviewModal
        isOpen={!!previewDoc && !!previewUrl}
        src={previewUrl}
        alt={previewDoc?.document_name}
        title={previewDoc?.document_name || 'Image Preview'}
        onClose={closePreview}
      />
      {openActionMenu && createPortal(
        <div
          id={`reservation-actions-${openActionMenu.reservation.id}`}
          ref={actionMenuRef}
          role="menu"
          aria-label="Reservation actions"
          className="fixed z-[1000] w-52 rounded-xl border border-[#e7dfd2] bg-[#fffdf8] p-1.5 text-left shadow-[0_14px_32px_rgba(39,55,70,0.18)] ring-1 ring-black/5"
          style={openActionMenu.position}
        >
          {openActionMenu.reservation.service_type === 'Mass Intention'
            && ['Approved', 'Paid'].includes(openActionMenu.reservation.status) && (
              <button
                type="button"
                role="menuitem"
                disabled={actionLoading}
                onClick={() => {
                  const reservation = openActionMenu.reservation;
                  setOpenActionMenu(null);
                  handleQuickStatus(reservation, 'Completed');
                }}
                className="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium text-[#477c58] transition hover:bg-[#e8f2eb] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#5e9b70]/40 disabled:opacity-50"
              >
                <BadgeCheck className="h-4 w-4 shrink-0" aria-hidden="true" />
                <span>Complete reservation</span>
              </button>
          )}
          {openActionMenu.reservation.service_type !== 'Mass Intention'
            && (openActionMenu.reservation.service_type !== 'Funeral' || ['Approved', 'Paid'].includes(openActionMenu.reservation.status)) && (
            <button
              type="button"
              role="menuitem"
              disabled={actionLoading}
              onClick={() => {
                const reservation = openActionMenu.reservation;
                setOpenActionMenu(null);
                handleQuickStatus(reservation, reservation.status === 'Paid' ? 'Completed' : 'Paid');
              }}
              className="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium text-[#477c58] transition hover:bg-[#e8f2eb] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#5e9b70]/40 disabled:opacity-50"
            >
              <BadgeCheck className="h-4 w-4 shrink-0" aria-hidden="true" />
              <span>{openActionMenu.reservation.status === 'Paid' ? 'Complete reservation' : 'Mark as Paid'}</span>
            </button>
          )}
          {(openActionMenu.reservation.service_type === 'Mass Intention'
            || (openActionMenu.reservation.service_type !== 'Mass Intention'
              && (openActionMenu.reservation.service_type !== 'Funeral' || ['Approved', 'Paid'].includes(openActionMenu.reservation.status)))) && <div className="my-1 border-t border-[#eee7db]" />}
          {(openActionMenu.reservation.service_type !== 'Mass Intention'
            || ['Approved', 'Paid'].includes(openActionMenu.reservation.status)) && (
            <button
              type="button"
              role="menuitem"
              disabled={actionLoading}
              onClick={() => {
                const reservation = openActionMenu.reservation;
                setOpenActionMenu(null);
                handleQuickStatus(reservation, 'Cancelled');
              }}
              className="flex min-h-10 w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium text-[#b6534b] transition hover:bg-[#fff3f1] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#c97868]/40 disabled:opacity-50"
            >
              <X className="h-4 w-4 shrink-0" aria-hidden="true" />
              <span>Cancel reservation</span>
            </button>
          )}
        </div>,
        document.body,
      )}
    </DashboardLayout>
  );
}
