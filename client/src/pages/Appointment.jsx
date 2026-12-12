import { useState, useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import DashboardLayout from '../components/layout/DashboardLayout';
import StatusBadge from '../components/cards/StatusBadge';
import LoadingSpinner from '../components/forms/LoadingSpinner';
import Modal from '../components/forms/Modal';
import HolidayDate, { HolidayLegend } from '../components/forms/HolidayDate';
import {
  getAppointments,
  createAppointment,
  checkDuplicateAppointment,
  updateAppointment,
  checkAppointmentAvailability,
  checkAppointmentMonthlyAvailability,
} from '../services/api';

const WEEKDAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

const PURPOSE_OPTIONS = [
  'Request Pre-Cana Seminar Certificate',
  'Request Correction for Church Record',
  'Request Copy of Church Record',
  'Sacramental Inquiry',
  'Other (Please Specify)',
];
const OTHER_PURPOSE = 'Other (Please Specify)';
const APPOINTMENT_STEPS = ['Personal Information', 'Purpose', 'Date & Time', 'Review & Submit'];
const APPOINTMENT_REVIEW_STEP = APPOINTMENT_STEPS.length - 1;
const APPOINTMENT_SLOT_TIMES = [
  '08:00:00', '08:30:00', '09:00:00', '09:30:00', '10:00:00', '10:30:00',
  '13:00:00', '13:30:00', '14:00:00', '14:30:00', '15:00:00', '15:30:00',
  '16:00:00', '16:30:00',
];
const SLOT_UNAVAILABLE_MESSAGE = 'The selected appointment time is no longer available. Please select another time slot.';
const DUPLICATE_MESSAGE = 'You already have an appointment with the same purpose on this date. Please select a different date or appointment purpose.';

/** Current calendar date in Asia/Manila (YYYY-MM-DD), matching backend parishToday(). */
function manilaTodayIso() {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(new Date());
}

function manilaSlotTimestamp(date, time) {
  return Date.parse(`${date}T${time.slice(0, 8)}+08:00`);
}

function toIsoMonth(dateValue) {
  const y = dateValue.getFullYear();
  const m = String(dateValue.getMonth() + 1).padStart(2, '0');
  return `${y}-${m}`;
}

function toIsoDate(dateValue) {
  const y = dateValue.getFullYear();
  const m = String(dateValue.getMonth() + 1).padStart(2, '0');
  const d = String(dateValue.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function formatMonthLabel(monthIso) {
  const [year, month] = monthIso.split('-').map(Number);
  const dateValue = new Date(year, month - 1, 1);
  return dateValue.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
}

function formatSlotTime(time) {
  const [hours, minutes] = time.slice(0, 5).split(':').map(Number);
  const period = hours >= 12 ? 'PM' : 'AM';
  const h12 = hours % 12 || 12;
  return `${h12}:${String(minutes).padStart(2, '0')} ${period}`;
}

function getCalendarDateTitle(iso, status, todayIso) {
  const isPast = iso < todayIso || status === 'past';

  if (status === 'available' && !isPast) {
    return 'Available';
  }
  if (isPast) {
    return 'Past Date';
  }
  if (status === 'full') {
    return 'Fully Booked';
  }
  const dayOfWeek = new Date(`${iso}T12:00:00`).getDay();
  if (dayOfWeek === 2) {
    return 'Closed';
  }
  if (iso === todayIso && status === 'unavailable') {
    return 'No Remaining Slots Today';
  }
  return 'Not available';
}

export default function Appointment() {
  const { user } = useAuth();
  const [appointments, setAppointments] = useState([]);
  const [loading, setLoading] = useState(true);
  const [showForm, setShowForm] = useState(false);
  const [currentStep, setCurrentStep] = useState(0);
  const [form, setForm] = useState({
    appointment_date: '',
    appointment_time: '',
    purpose: '',
    custom_purpose: '',
    fullname: '',
    email: '',
    phone: '',
    address: '',
  });
  const [slotItems, setSlotItems] = useState([]);
  const [loadingSlots, setLoadingSlots] = useState(false);
  const [calendarMonth, setCalendarMonth] = useState(() => manilaTodayIso().slice(0, 7));
  const [dateStatuses, setDateStatuses] = useState({});
  const [msg, setMsg] = useState('');
  const [successAppointment, setSuccessAppointment] = useState(null);
  const [error, setError] = useState('');
  const [viewing, setViewing] = useState(null);
  const [submitting, setSubmitting] = useState(false);
  const [duplicateCheck, setDuplicateCheck] = useState({ key: '', status: 'idle', error: '' });
  const [duplicateRetry, setDuplicateRetry] = useState(0);
  const submitInProgress = useRef(false);
  const [cancelling, setCancelling] = useState(false);
  const cancelInProgress = useRef(false);

  const [searchParams] = useSearchParams();
  const formRef = useRef(null);
  const serverTimeOffset = useRef(0);

  const updateServerTimeOffset = (data) => {
    const serverTime = Date.parse(data?.current_datetime || '');
    if (Number.isFinite(serverTime)) {
      serverTimeOffset.current = serverTime - Date.now();
    }
  };

  const refreshMonthlyStatuses = (monthIso) =>
    checkAppointmentMonthlyAvailability(monthIso)
      .then((r) => {
        updateServerTimeOffset(r.data);
        setDateStatuses(r.data.dates || {});
        return r.data.dates || {};
      })
      .catch(() => {
        setDateStatuses({});
        return {};
      });

  useEffect(() => {
    if (user) {
      setForm((prev) => ({
        ...prev,
        fullname: prev.fullname || user.fullname || '',
        email: prev.email || user.email || '',
        phone: prev.phone || user.phone || '',
        address: prev.address || user.address || '',
      }));
    }
  }, [user]);

  useEffect(() => {
    if (searchParams.get('new') === '1') {
      setShowForm(true);
      setCurrentStep(0);
      setError('');
      setMsg('');
      setSuccessAppointment(null);
      requestAnimationFrame(() => {
        formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    }
  }, [searchParams]);

  const load = (silent = false) => {
    if (!silent) setLoading(true);
    return getAppointments()
      .then((r) => setAppointments(r.data.appointments || []))
      .catch((loadError) => {
        if (!silent) setError(loadError.message || 'Unable to load appointments.');
      })
      .finally(() => {
        if (!silent) setLoading(false);
      });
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
  }, []);

  useEffect(() => {
    let cancelled = false;
    let boundaryTimer;
    const selectedDate = form.appointment_date;

    if (!selectedDate) {
      setSlotItems([]);
      setLoadingSlots(false);
      return undefined;
    }

    setLoadingSlots(true);
    const scheduleBoundaryRefresh = (slotList) => {
      window.clearTimeout(boundaryTimer);
      const now = Date.now() + serverTimeOffset.current;
      const nextBoundary = slotList
        .filter((slot) => slot.status === 'available')
        .map((slot) => manilaSlotTimestamp(selectedDate, slot.time))
        .filter((timestamp) => Number.isFinite(timestamp) && timestamp > now)
        .sort((a, b) => a - b)[0];

      if (nextBoundary === undefined) return;

      boundaryTimer = window.setTimeout(() => {
        if (cancelled) return;
        const currentTime = Date.now() + serverTimeOffset.current;
        if (currentTime < nextBoundary) {
          scheduleBoundaryRefresh(slotList);
          return;
        }

        setSlotItems((previous) => previous.map((slot) => (
          slot.status === 'available' && manilaSlotTimestamp(selectedDate, slot.time) <= currentTime
            ? { ...slot, status: 'past' }
            : slot
        )));
        refreshSlots();
      }, Math.min(nextBoundary - now, 2147483647));
    };

    const refreshSlots = () => checkAppointmentAvailability(selectedDate)
      .then((r) => {
        if (cancelled) return;
        updateServerTimeOffset(r.data);
        const available = r.data.available || [];
        const slotList = r.data.slots || available.map((time) => ({ time, status: 'available' }));
        setSlotItems(slotList);
        scheduleBoundaryRefresh(slotList);

        setDateStatuses((prev) => {
          const totalSlots = slotList.length;
          const availableCount = available.length;
          const viewableCount = slotList.filter((slot) => slot.status === 'available').length;
          let status = prev[selectedDate]?.status;
          if (totalSlots > 0) {
            const fullyBooked = slotList.every((slot) => slot.status === 'booked');
            status = viewableCount > 0 ? 'available' : fullyBooked ? 'full' : 'unavailable';
          } else if (status === 'available' || status === 'full') {
            // Day endpoint returned no slots (weekend/past) — keep monthly status
            return prev;
          }
          if (!status) return prev;
          return {
            ...prev,
            [selectedDate]: {
              ...(prev[selectedDate] || {}),
              status,
              available_count: availableCount,
              total_slots: totalSlots,
            },
          };
        });
      })
      .catch(() => {
        if (!cancelled) setSlotItems([]);
      })
      .finally(() => {
        if (!cancelled) setLoadingSlots(false);
      });

    const refreshWhenVisible = () => {
      if (document.visibilityState === 'visible') refreshSlots();
    };

    refreshSlots();
    const interval = window.setInterval(refreshSlots, 60000);
    document.addEventListener('visibilitychange', refreshWhenVisible);
    return () => {
      cancelled = true;
      window.clearInterval(interval);
      window.clearTimeout(boundaryTimer);
      document.removeEventListener('visibilitychange', refreshWhenVisible);
    };
  }, [form.appointment_date]);

  useEffect(() => {
    const { appointment_date: date, appointment_time: time } = form;
    if (!date || !time || slotItems.length === 0) return;

    const selectedSlot = slotItems.find((slot) => slot.time === time);
    if (selectedSlot?.status === 'available') return;

    setForm((prev) => (
      prev.appointment_date === date && prev.appointment_time === time
        ? { ...prev, appointment_time: '' }
        : prev
    ));
    setCurrentStep((prev) => (prev > 2 ? 2 : prev));
    setError(SLOT_UNAVAILABLE_MESSAGE);
  }, [form.appointment_date, form.appointment_time, slotItems]);

  useEffect(() => {
    let cancelled = false;

    if (!calendarMonth) {
      setDateStatuses({});
      return undefined;
    }

    checkAppointmentMonthlyAvailability(calendarMonth)
      .then((r) => {
        if (!cancelled) {
          updateServerTimeOffset(r.data);
          setDateStatuses(r.data.dates || {});
        }
      })
      .catch(() => {
        if (!cancelled) setDateStatuses({});
      });

    return () => {
      cancelled = true;
    };
  }, [calendarMonth]);

  useEffect(() => {
    const today = manilaTodayIso();
    if (
      calendarMonth !== today.slice(0, 7)
      || form.appointment_date === today
      || new Date(`${today}T12:00:00+08:00`).getUTCDay() === 2
    ) {
      return undefined;
    }

    let cancelled = false;
    let boundaryTimer;
    const refreshCalendarStatuses = () => checkAppointmentMonthlyAvailability(calendarMonth)
      .then((r) => {
        if (!cancelled) setDateStatuses(r.data.dates || {});
      })
      .catch(() => {
        if (!cancelled) setDateStatuses({});
      });

    const scheduleNextBoundary = () => {
      if (cancelled) return;
      const now = Date.now() + serverTimeOffset.current;
      const nextBoundary = APPOINTMENT_SLOT_TIMES
        .map((time) => manilaSlotTimestamp(today, time))
        .find((timestamp) => timestamp > now);
      if (nextBoundary === undefined) return;

      boundaryTimer = window.setTimeout(() => {
        if (cancelled) return;
        if (Date.now() + serverTimeOffset.current >= nextBoundary) refreshCalendarStatuses();
        scheduleNextBoundary();
      }, Math.min(nextBoundary - now, 2147483647));
    };

    const refreshWhenVisible = () => {
      if (document.visibilityState === 'visible') refreshCalendarStatuses();
    };

    scheduleNextBoundary();
    document.addEventListener('visibilitychange', refreshWhenVisible);
    return () => {
      cancelled = true;
      window.clearTimeout(boundaryTimer);
      document.removeEventListener('visibilitychange', refreshWhenVisible);
    };
  }, [calendarMonth, form.appointment_date]);

  const todayIso = manilaTodayIso();
  const minDate = todayIso;

  const monthDate = (() => {
    const [year, month] = calendarMonth.split('-').map(Number);
    return new Date(year, month - 1, 1);
  })();

  const daysInMonth = new Date(monthDate.getFullYear(), monthDate.getMonth() + 1, 0).getDate();
  const firstWeekday = monthDate.getDay();
  const dateCells = Array.from({ length: firstWeekday + daysInMonth }, (_, idx) => {
    if (idx < firstWeekday) return null;
    const day = idx - firstWeekday + 1;
    return toIsoDate(new Date(monthDate.getFullYear(), monthDate.getMonth(), day));
  });

  const handleDateSelect = (iso) => {
    if (iso !== form.appointment_date) setDuplicateCheck({ key: '', status: 'idle', error: '' });
    setForm({ ...form, appointment_date: iso, appointment_time: '' });
    if (iso.slice(0, 7) !== calendarMonth) {
      setCalendarMonth(iso.slice(0, 7));
    }
  };

  const updateField = (field, value) => {
    const nextPurpose = field === 'purpose'
      ? (value === OTHER_PURPOSE ? form.custom_purpose.trim() : value)
      : (field === 'custom_purpose' && form.purpose === OTHER_PURPOSE ? value.trim() : purposeValue);
    if (nextPurpose !== purposeValue) {
      setDuplicateCheck({ key: '', status: 'idle', error: '' });
    }
    setForm((prev) => ({ ...prev, [field]: value }));
  };

  const purposeValue = form.purpose === OTHER_PURPOSE ? form.custom_purpose.trim() : form.purpose;
  const duplicateKey = form.appointment_date && purposeValue ? JSON.stringify([form.appointment_date, purposeValue]) : '';
  const duplicateStatus = !duplicateKey ? 'idle' : duplicateCheck.key === duplicateKey ? duplicateCheck.status : 'checking';
  const duplicateChecked = duplicateStatus === 'clear' || duplicateStatus === 'duplicate';

  useEffect(() => {
    if (!duplicateKey) return undefined;
    let active = true;
    setDuplicateCheck({ key: duplicateKey, status: 'checking', error: '' });
    checkDuplicateAppointment({ appointment_date: form.appointment_date, purpose: purposeValue })
      .then((response) => {
        if (typeof response.data?.duplicate !== 'boolean') {
          throw new Error('The appointment duplicate check returned an invalid response.');
        }
        if (active) setDuplicateCheck({ key: duplicateKey, status: response.data.duplicate ? 'duplicate' : 'clear', error: '' });
      })
      .catch((checkError) => {
        if (active) setDuplicateCheck({ key: duplicateKey, status: 'error', error: checkError.message || 'Unable to check for duplicate appointments.' });
      });
    return () => { active = false; };
  }, [duplicateKey, duplicateRetry]);

  const canContinue = () => {
    if (currentStep === 0) return form.fullname.trim() && form.email.trim() && form.phone.trim() && form.address.trim();
    if (currentStep === 1) return form.purpose && (form.purpose !== OTHER_PURPOSE || form.custom_purpose.trim());
    if (currentStep === 2) {
      return form.appointment_date && form.appointment_time && duplicateChecked && slotItems.some((slot) => slot.time === form.appointment_time && slot.status === 'available');
    }
    return true;
  };

  const nextStep = () => {
    setError('');
    if (!canContinue()) {
      setError(currentStep === 0 ? 'Please complete all personal information fields.' : currentStep === 1 ? 'Please choose or specify the appointment purpose.' : 'Please select an available date and time.');
      return;
    }
    setCurrentStep((prev) => Math.min(prev + 1, APPOINTMENT_REVIEW_STEP));
  };

  const backStep = () => {
    setError('');
    setCurrentStep((prev) => Math.max(prev - 1, 0));
  };

  const refreshDaySlots = (selectedDate) => {
    if (!selectedDate) {
      setSlotItems([]);
      setLoadingSlots(false);
      return Promise.resolve();
    }
    setLoadingSlots(true);
    return checkAppointmentAvailability(selectedDate)
      .then((r) => {
        const available = r.data.available || [];
        const slotList = r.data.slots || available.map((time) => ({ time, status: 'available' }));
        setSlotItems(slotList);
        setDateStatuses((prev) => {
          const totalSlots = slotList.length;
          const availableCount = available.length;
          const viewableCount = slotList.filter((slot) => slot.status === 'available').length;
          let status = prev[selectedDate]?.status;
          if (totalSlots > 0) {
            const fullyBooked = slotList.every((slot) => slot.status === 'booked');
            status = viewableCount > 0 ? 'available' : fullyBooked ? 'full' : 'unavailable';
          }
          if (!status) return prev;
          return {
            ...prev,
            [selectedDate]: {
              ...(prev[selectedDate] || {}),
              status,
              available_count: availableCount,
              total_slots: totalSlots,
            },
          };
        });
      })
      .catch(() => setSlotItems([]))
      .finally(() => setLoadingSlots(false));
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (currentStep !== APPOINTMENT_REVIEW_STEP) return;
    // Guard against rapid double-clicks / duplicate POSTs (ref is sync; state drives UI).
    if (submitInProgress.current || submitting) return;

    setError('');
    if (!duplicateChecked) return;
    if (!form.appointment_date || !form.appointment_time) {
      setError('Please select an available time slot.');
      return;
    }
    if (!slotItems.some((slot) => slot.time === form.appointment_time && slot.status === 'available')) {
      setForm((prev) => ({ ...prev, appointment_time: '' }));
      setCurrentStep(2);
      setError(SLOT_UNAVAILABLE_MESSAGE);
      return;
    }

    submitInProgress.current = true;
    setSubmitting(true);
    try {
      const response = await createAppointment({
        appointment_date: form.appointment_date,
        appointment_time: form.appointment_time,
        purpose: form.purpose,
        custom_purpose: form.custom_purpose,
      });
      if (!['Approved', 'Rejected'].includes(response.data.status)) {
        throw new Error('The appointment was submitted, but its status could not be confirmed. Check your appointment records before trying again.');
      }
      setSuccessAppointment({
        id: response.data.id,
        appointment_date: form.appointment_date,
        appointment_time: form.appointment_time,
        purpose: purposeValue,
        status: response.data.status,
      });
      setMsg(response.data.status === 'Rejected'
        ? `Your appointment request was automatically rejected. ${DUPLICATE_MESSAGE}`
        : 'Appointment Successfully Booked! Your appointment has been automatically approved. Please arrive at your selected date and time.');
      await refreshMonthlyStatuses(calendarMonth);
      setShowForm(false);
      setCurrentStep(0);
      setForm({ appointment_date: '', appointment_time: '', purpose: '', custom_purpose: '', fullname: user?.fullname || '', email: user?.email || '', phone: user?.phone || '', address: user?.address || '' });
      await load(true);
    } catch (err) {
      if (err.message === DUPLICATE_MESSAGE) {
        setDuplicateCheck({ key: duplicateKey, status: 'duplicate', error: '' });
        setCurrentStep(2);
      } else if (err.message === SLOT_UNAVAILABLE_MESSAGE || err.status === 409) {
        setForm((prev) => ({ ...prev, appointment_time: '' }));
        setCurrentStep(2);
      }
      if (err.message !== DUPLICATE_MESSAGE) setError(err.message);
    } finally {
      setSubmitting(false);
      submitInProgress.current = false;
    }
  };

  const canCancelAppointment = (status) => ['Pending', 'Approved'].includes(status);

  const handleCancelAppointment = async (appointment) => {
    if (!canCancelAppointment(appointment.status)) return;
    // Guard against rapid double-clicks / duplicate PATCHes (ref is sync; state drives UI).
    if (cancelInProgress.current || cancelling) return;
    if (
      !window.confirm(
        `Cancel your appointment on ${appointment.appointment_date} at ${formatSlotTime(appointment.appointment_time || '')}?`
      )
    ) {
      return;
    }

    cancelInProgress.current = true;
    setCancelling(true);
    setError('');
    setMsg('');
    setSuccessAppointment(null);
    try {
      await updateAppointment({ id: appointment.id, status: 'Cancelled' });
      setMsg('Appointment cancelled successfully.');
      load();
      await refreshMonthlyStatuses(calendarMonth);
      if (form.appointment_date) {
        await refreshDaySlots(form.appointment_date);
        if (form.appointment_time === appointment.appointment_time) {
          setForm((prev) => ({ ...prev, appointment_time: '' }));
        }
      }
    } catch (err) {
      setError(err.message || 'Failed to cancel appointment.');
    } finally {
      setCancelling(false);
      cancelInProgress.current = false;
    }
  };

  if (loading) {
    return (
      <DashboardLayout>
        <LoadingSpinner />
      </DashboardLayout>
    );
  }

  return (
    <DashboardLayout>
      {msg && (
        <div className={`mb-6 rounded-2xl border px-4 py-3 text-sm font-medium ${successAppointment?.status === 'Rejected' ? 'border-red-200 bg-red-50 text-red-700' : 'border-emerald-200 bg-emerald-50 text-emerald-800'}`} role={successAppointment?.status === 'Rejected' ? 'alert' : 'status'}>
          <p>{msg}</p>
          {successAppointment && (
            <dl className="mt-3 grid gap-2 sm:grid-cols-2">
              <div><dt className="text-xs font-semibold uppercase tracking-wide">Appointment ID</dt><dd>APT-{String(successAppointment.id).padStart(5, '0')}</dd></div>
              <div><dt className="text-xs font-semibold uppercase tracking-wide">Purpose</dt><dd>{successAppointment.purpose}</dd></div>
              <div><dt className="text-xs font-semibold uppercase tracking-wide">Date</dt><dd>{successAppointment.appointment_date}</dd></div>
              <div><dt className="text-xs font-semibold uppercase tracking-wide">Time</dt><dd>{formatSlotTime(successAppointment.appointment_time)}</dd></div>
              <div><dt className="text-xs font-semibold uppercase tracking-wide">Status</dt><dd>{successAppointment.status}</dd></div>
            </dl>
          )}
        </div>
      )}

      {showForm && (
        <form ref={formRef} onSubmit={(event) => event.preventDefault()} className="reservation-request-form mb-6 overflow-hidden rounded-[30px] border border-[#e8dfd0] bg-white shadow-[0_22px_45px_rgba(15,31,45,0.08)]">
          <header className="border-b border-slate-200 bg-slate-50 px-4 py-5 sm:px-6">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
              <div>
                <p className="text-[11px] font-semibold uppercase tracking-[0.24em] text-[#b18a45]">Request appointment</p>
                <h2 className="mt-2 font-display text-2xl font-semibold text-[#0f2337]">{APPOINTMENT_STEPS[currentStep]}</h2>
              </div>
              <span className="self-start rounded-full border border-[#e8dfd0] bg-white px-3 py-1.5 text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-600 sm:self-auto">
                Step {currentStep + 1} of {APPOINTMENT_STEPS.length}
              </span>
            </div>
          </header>

          <nav aria-label="Appointment request progress" className="border-b border-slate-200 bg-white px-3 py-4 sm:px-6">
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {APPOINTMENT_STEPS.map((step, index) => (
                <button
                  key={step}
                  type="button"
                  disabled={index > currentStep}
                  onClick={() => index <= currentStep && setCurrentStep(index)}
                  className={`min-w-0 rounded-xl border px-3 py-2.5 text-left transition disabled:cursor-not-allowed ${
                    index === currentStep
                      ? 'border-[#0f2337] bg-[#0f2337] text-white shadow-sm'
                      : index < currentStep
                        ? 'border-[#e8dfd0] bg-[#faf5ea] text-[#775b25]'
                        : 'border-slate-200 bg-slate-50 text-slate-500'
                  }`}
                >
                  <span className="block text-[10px] font-semibold uppercase tracking-[0.16em] opacity-80">Step {index + 1}</span>
                  <span className="mt-1 block text-xs font-semibold leading-4 sm:text-sm">{step}</span>
                </button>
              ))}
            </div>
          </nav>

          <div className="space-y-5 p-3 sm:p-6">
            <div className="rounded-2xl border border-[#f1e5cf] bg-[#fffaf0] px-4 py-3 text-sm leading-6 text-[#5b5344] sm:px-5">
              <p><strong className="text-[#594726]">Office hours:</strong> Monday and Wednesday–Sunday</p>
              <p>Available appointment slots: 8:00–11:00 AM and 1:00–5:00 PM (30-minute intervals)</p>
              <p>The parish is closed Tuesdays. Green dates have viewable slots; red dates are fully booked.</p>
            </div>
            {error && <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{error}</div>}
            {duplicateStatus === 'checking' && <p role="status" className="text-sm text-slate-600">Checking for duplicate appointments...</p>}
            {duplicateStatus === 'duplicate' && <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{DUPLICATE_MESSAGE} If submitted, this request will be automatically rejected.</div>}
            {duplicateStatus === 'error' && (
              <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">
                {duplicateCheck.error} <button type="button" className="underline" onClick={() => setDuplicateRetry((value) => value + 1)}>Retry</button>
              </div>
            )}
          {currentStep === 0 && (
            <section className="rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
            <div className="grid gap-4 sm:grid-cols-2">
              {[
                ['fullname', 'Full Name'],
                ['email', 'Email Address'],
                ['phone', 'Contact Number'],
                ['address', 'Address'],
              ].map(([field, label]) => (
                <label key={field} className={`block text-sm font-medium text-slate-700 ${field === 'address' ? 'sm:col-span-2' : ''}`}>
                  <span className="mb-2 block">{label}</span>
                  <input className="input-field" type={field === 'email' ? 'email' : 'text'} value={form[field]} onChange={(e) => updateField(field, e.target.value)} required />
                </label>
              ))}
            </div>
            </section>
          )}
          {currentStep === 1 && (
            <section className="space-y-4 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
              <label className="block text-sm font-medium text-slate-700">
                <span className="mb-2 block">What is the purpose of your appointment?</span>
                <select className="input-field" value={form.purpose} onChange={(e) => updateField('purpose', e.target.value)} required>
                  <option value="">Choose a purpose.</option>
                  {PURPOSE_OPTIONS.map((purpose) => <option key={purpose} value={purpose}>{purpose}</option>)}
                </select>
              </label>
              {form.purpose === OTHER_PURPOSE && (
                <label className="block text-sm font-medium text-slate-700">
                  <span className="mb-2 block">Please specify your purpose</span>
                  <textarea className="input-field min-h-[100px]" rows={3} value={form.custom_purpose} onChange={(e) => updateField('custom_purpose', e.target.value)} required />
                </label>
              )}
            </section>
          )}
          {currentStep === 2 && <div className="grid min-w-0 gap-4 lg:grid-cols-2">
            <section className="min-w-0 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
              <h3 className="mb-3 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Select Date</h3>
              <div className="rounded-2xl border border-slate-200 bg-white p-3 sm:p-4">
                <div className="mb-3 flex items-center justify-between gap-2">
                  <button
                    type="button"
                    className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 sm:text-sm"
                    onClick={() => {
                      const d = new Date(monthDate.getFullYear(), monthDate.getMonth() - 1, 1);
                      setCalendarMonth(toIsoMonth(d));
                    }}
                  >
                    ← Prev
                  </button>
                  <div className="text-center text-sm font-semibold text-[#0f2337]">{formatMonthLabel(calendarMonth)}</div>
                  <button
                    type="button"
                    className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 sm:text-sm"
                    onClick={() => {
                      const d = new Date(monthDate.getFullYear(), monthDate.getMonth() + 1, 1);
                      setCalendarMonth(toIsoMonth(d));
                    }}
                  >
                    Next →
                  </button>
                </div>
                <div className="mb-1 grid grid-cols-7 gap-1 text-xs text-slate-500">
                  {WEEKDAY_LABELS.map((day) => (
                    <div key={day} className="py-1 text-center font-medium">
                      {day}
                    </div>
                  ))}
                </div>
                <div className="grid grid-cols-7 gap-1">
                  {dateCells.map((iso, idx) => {
                    if (!iso) {
                      return <div key={`empty-${idx}`} className="h-9 sm:h-10" />;
                    }
                    if (dateStatuses[iso]?.holiday_name) {
                      return <HolidayDate key={iso} date={iso} name={dateStatuses[iso].holiday_name} className="h-9 sm:h-10" />;
                    }
                    const status = dateStatuses[iso]?.status || 'unavailable';
                    const isSelected = form.appointment_date === iso;
                    const isPast = iso < minDate || status === 'past';
                    const isAvailable = status === 'available' && !isPast;
                    const isFull = status === 'full' && !isPast;
                    const isDisabled = !isAvailable;

                    let bgCls = 'border border-slate-200 bg-slate-100 text-slate-400';
                    if (isAvailable) bgCls = 'border border-emerald-300 bg-emerald-100 text-emerald-800';
                    if (isFull) bgCls = 'border border-red-300 bg-red-100 text-red-800';
                    if (isSelected) bgCls += ' ring-2 ring-[#0f2337] ring-offset-1';

                    const closureName = dateStatuses[iso]?.closure_name;
                    const title = `${getCalendarDateTitle(iso, status, todayIso)}${closureName ? `; closure: ${closureName}` : ''}`;

                    return (
                      <button
                        key={iso}
                        type="button"
                        disabled={isDisabled}
                        title={title}
                        className={`h-9 rounded-lg text-xs font-semibold transition sm:h-10 ${bgCls} ${
                          isAvailable ? 'hover:brightness-95 cursor-pointer' : 'cursor-not-allowed'
                        }`}
                        onClick={() => handleDateSelect(iso)}
                      >
                        {Number(iso.slice(8, 10))}
                      </button>
                    );
                  })}
                </div>
                <div className="mt-4 flex flex-wrap gap-4 text-xs text-slate-600">
                  <HolidayLegend />
                  <div className="flex items-center gap-1.5">
                    <span className="inline-block h-3.5 w-3.5 rounded border border-emerald-300 bg-emerald-100" />
                    Available
                  </div>
                  <div className="flex items-center gap-1.5">
                    <span className="inline-block h-3.5 w-3.5 rounded border border-red-300 bg-red-100" />
                    Fully booked
                  </div>
                  <div className="flex items-center gap-1.5">
                    <span className="inline-block h-3.5 w-3.5 rounded border border-slate-300 bg-slate-100" />
                    Not available / closed / past
                  </div>
                </div>
                {form.appointment_date && (
                  <p className="mt-3 text-sm font-medium text-[#0f2337]">
                    Selected:{' '}
                    {new Date(form.appointment_date + 'T12:00:00').toLocaleDateString(undefined, {
                      weekday: 'long',
                      month: 'long',
                      day: 'numeric',
                      year: 'numeric',
                    })}
                  </p>
                )}
              </div>
            </section>
            <section className="min-w-0 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
              <h3 className="mb-3 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Select Time Slot</h3>
              {form.appointment_date ? (
                loadingSlots ? (
                  <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-4 text-sm text-slate-600">
                    Loading available time slots...
                  </div>
                ) : slotItems.length > 0 ? (
                  <div className="space-y-4">
                    {[
                      ['Morning', slotItems.filter((slot) => slot.time < '11:00:00')],
                      ['Afternoon', slotItems.filter((slot) => slot.time >= '13:00:00')],
                    ].map(([period, periodSlots]) => periodSlots.length > 0 && (
                      <div key={period}>
                        <p className="mb-2 text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">{period}</p>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                          {periodSlots.map((slot) => {
                      const isSelected = form.appointment_time === slot.time;
                      const isAvailable = slot.status === 'available';
                      const isBooked = slot.status === 'booked';
                      const isClosed = slot.status === 'closed';
                      const isPastSlot = slot.status === 'past';
                      return (
                        <button
                          key={slot.time}
                          type="button"
                          disabled={!isAvailable}
                          title={`${formatSlotTime(slot.time)} — ${isAvailable ? 'Available' : isBooked ? 'Fully booked' : isClosed ? `Closed${slot.closure_name ? `: ${slot.closure_name}` : ''}${slot.closure_reason ? ` — ${slot.closure_reason}` : ''}` : isPastSlot ? 'Past' : 'Not available'}`}
                          className={`w-full px-4 py-3 rounded-lg border text-sm font-medium transition text-left ${
                            isAvailable
                              ? 'border-emerald-300 bg-emerald-50 text-emerald-800 hover:bg-emerald-100'
                              : isBooked
                                ? 'cursor-not-allowed bg-red-50 border-red-300 text-red-800'
                                : 'cursor-not-allowed border-slate-300 bg-slate-100 text-slate-500'
                          } ${
                            isSelected && isAvailable ? 'ring-2 ring-emerald-500' : ''
                          }`}
                          onClick={() => {
                            if (isAvailable) setForm({ ...form, appointment_time: slot.time });
                          }}
                        >
                          <div className="flex items-center justify-between gap-2">
                            <span className="text-base">{formatSlotTime(slot.time)}</span>
                            <span className={`max-w-[65%] truncate rounded-full px-2 py-0.5 text-[10px] font-semibold ${isAvailable ? 'bg-emerald-200 text-emerald-900' : isBooked ? 'bg-red-200 text-red-900' : 'bg-slate-200 text-slate-700'}`}>
                              {isAvailable ? 'Available' : isBooked ? 'Booked' : isClosed ? `Closed${slot.closure_name ? `: ${slot.closure_name}` : ''}` : isPastSlot ? 'Past' : 'Not available'}
                            </span>
                          </div>
                        </button>
                      );
                          })}
                        </div>
                      </div>
                    ))}
                  </div>
                ) : (
                  <div className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                    No open time slots remain for this date. Choose another green date on the calendar.
                  </div>
                )
              ) : (
                <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-4 text-sm text-slate-500">
                  Pick a green date on the calendar to see available time slots.
                </div>
              )}
            </section>
          </div>}
          {currentStep === APPOINTMENT_REVIEW_STEP && (
            <section className="rounded-[24px] border border-[#e8dfd0] bg-[#fffaf0] p-4 sm:p-5">
              <h3 className="mb-4 text-[11px] font-semibold uppercase tracking-[0.18em] text-[#9a8666]">Review Appointment Request</h3>
              <dl className="grid min-w-0 gap-3 sm:grid-cols-2">
                {[
                  ['Full Name', form.fullname],
                  ['Email Address', form.email],
                  ['Contact Number', form.phone],
                  ['Address', form.address],
                  ['Purpose', purposeValue],
                  ['Appointment ID', 'Generated on submission'],
                  ['Appointment Date', new Date(form.appointment_date + 'T12:00:00').toLocaleDateString()],
                  ['Appointment Time', formatSlotTime(form.appointment_time)],
                ].map(([label, value]) => (
                  <div key={label} className="min-w-0 rounded-2xl border border-[#eee2cd] bg-white p-4">
                    <dt className="text-[10px] font-semibold uppercase tracking-[0.14em] text-[#9a8666]">{label}</dt>
                    <dd className="mt-1 break-words text-sm font-medium text-[#2f2a22]">{value}</dd>
                  </div>
                ))}
              </dl>
            </section>
          )}
          <div className="flex flex-col-reverse gap-3 border-t border-slate-200 pt-4 sm:flex-row sm:justify-end">
            {currentStep > 0 && <button type="button" className="btn-outline sm:min-w-32" onClick={backStep}>Back / Edit</button>}
            {currentStep < APPOINTMENT_REVIEW_STEP ? (
              <button type="button" className="btn-primary sm:min-w-36" onClick={nextStep} disabled={currentStep === 2 && !canContinue()}>{currentStep === 2 ? 'Continue to Review' : 'Continue'}</button>
            ) : (
              <button type="button" className="btn-primary sm:min-w-36" onClick={handleSubmit} disabled={submitting || !duplicateChecked} aria-label="Submit appointment request">{submitting ? 'Submitting...' : 'Submit Request'}</button>
            )}
          </div>
          </div>
        </form>
      )}

      {error && !showForm && (
        <div className="bg-red-50 text-red-700 p-3 rounded-lg mb-4 text-sm">{error}</div>
      )}

      <div className="overflow-hidden rounded-[26px] border border-[#ece4d3] bg-[#fffdf8] shadow-[0_14px_30px_rgba(83,65,34,0.06)]">
        <div className="flex items-center justify-between px-5 pt-5">
          <h2 className="font-display text-lg font-semibold text-[#2f2a22]">Appointment record</h2>
          <span className="rounded-full border border-[#e7dfd2] bg-[#f7f3eb] px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.18em] text-[#9a8666]">
            Updated
          </span>
        </div>

        <div className="mt-4 overflow-x-auto">
          <table className="min-w-full text-sm">
            <thead>
              <tr className="border-y border-[#f1e9da] bg-[#faf5ea] text-left text-[10px] uppercase tracking-[0.16em] text-[#9a8666]">
                <th className="px-5 py-3 font-semibold">Date</th>
                <th className="px-5 py-3 font-semibold">Time</th>
                <th className="px-5 py-3 font-semibold">Purpose</th>
                <th className="px-5 py-3 font-semibold">Status</th>
                <th className="px-5 py-3 font-semibold">Documents</th>
                <th className="px-5 py-3 font-semibold">Actions</th>
              </tr>
            </thead>
            <tbody>
              {appointments.map((a) => (
                <tr key={a.id} className="border-b border-[#f5efe2] align-top transition duration-200 hover:bg-[#faf5ea]">
                  <td className="px-5 py-4 text-[#5b5344]">{a.appointment_date}</td>
                  <td className="px-5 py-4 text-[#5b5344]">{formatSlotTime(a.appointment_time || '')}</td>
                  <td className="px-5 py-4 font-medium text-[#2f2a22]">{a.purpose}</td>
                  <td className="px-5 py-4">
                    <StatusBadge status={a.status === 'Pending' ? 'Under Review' : a.status} />
                  </td>
                  <td className="px-5 py-4">
                    <span className="text-xs text-[#9a8f78]">—</span>
                  </td>
                  <td className="px-5 py-4">
                    <div className="flex items-center gap-4">
                      <button
                        type="button"
                        onClick={() => setViewing(a)}
                        className="inline-flex items-center gap-1 text-sm font-semibold text-[#a6813f] transition hover:text-[#8d6928]"
                      >
                        View <span aria-hidden="true">›</span>
                      </button>
                      {canCancelAppointment(a.status) && (
                        <button
                          type="button"
                          className="text-sm font-semibold text-red-500 transition hover:text-red-700 disabled:cursor-not-allowed disabled:opacity-50"
                          onClick={() => handleCancelAppointment(a)}
                          disabled={cancelling}
                        >
                          {cancelling ? 'Cancelling...' : 'Cancel'}
                        </button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {appointments.length === 0 && (
          <div className="px-5 py-10 text-center text-sm text-[#9a8f78]">
            No appointments yet.
          </div>
        )}
      </div>

      <Modal isOpen={Boolean(viewing)} onClose={() => setViewing(null)} title="Appointment Details" size="lg" backdropClassName="bg-[#14212b]/45">
        {viewing && (
          <div className="space-y-4 text-sm">
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="rounded-xl bg-[#faf5ea] p-3">
                <p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[#9a8666]">Purpose</p>
                <p className="mt-1 font-medium text-[#2f2a22]">{viewing.purpose}</p>
              </div>
              <div className="rounded-xl bg-[#faf5ea] p-3">
                <p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[#9a8666]">Status</p>
                <p className="mt-1"><StatusBadge status={viewing.status === 'Pending' ? 'Under Review' : viewing.status} /></p>
              </div>
              <div className="rounded-xl bg-[#faf5ea] p-3">
                <p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[#9a8666]">Date</p>
                <p className="mt-1 font-medium text-[#2f2a22]">{viewing.appointment_date}</p>
              </div>
              <div className="rounded-xl bg-[#faf5ea] p-3">
                <p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[#9a8666]">Time</p>
                <p className="mt-1 font-medium text-[#2f2a22]">{formatSlotTime(viewing.appointment_time || '')}</p>
              </div>
            </div>
            {viewing.status === 'Rejected' && viewing.remarks && (
              <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-red-700">
                <p className="text-[10px] font-semibold uppercase tracking-[0.16em]">Rejection reason</p>
                <p className="mt-1">{viewing.remarks}</p>
              </div>
            )}
            <div className="rounded-xl border border-[#f1e9da] p-3 text-[#5b5344]">
              <p className="text-[10px] font-semibold uppercase tracking-[0.16em] text-[#9a8666]">Office hours</p>
              <p className="mt-1">Monday and Wednesday–Sunday, 8:00–11:00 AM and 1:00–5:00 PM. The parish is closed Tuesdays.{viewing.status !== 'Rejected' && ' Please bring a valid ID and any supporting documents for your request.'}</p>
            </div>
          </div>
        )}
      </Modal>
    </DashboardLayout>
  );
}
