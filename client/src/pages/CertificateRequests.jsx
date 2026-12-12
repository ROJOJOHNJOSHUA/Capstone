import { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import DashboardLayout from '../components/layout/DashboardLayout';
import LoadingSpinner from '../components/forms/LoadingSpinner';
import Modal from '../components/forms/Modal';
import HolidayDate, { HolidayLegend } from '../components/forms/HolidayDate';
import StatusBadge from '../components/cards/StatusBadge';
import { useAuth } from '../context/AuthContext';
import {
  getCertificateRequests,
  createCertificateRequest,
  checkCertificateRequestMonthlyAvailability,
} from '../services/api';

const STEPS = ['Personal Information', 'Certificate Type', 'Claiming Date', 'Review & Submit'];
const CERTIFICATE_TYPES = [
  'Certificate of Marriage',
  'Certificate of Death/Burial',
  'Certificate of Baptism',
  'Certificate of Confirmation',
];

function manilaToday() {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(new Date());
  const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  return `${values.year}-${values.month}-${values.day}`;
}

function isoDate(date) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

function formatDate(value) {
  if (!value) return '';
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day).toLocaleDateString(undefined, {
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  });
}

export default function CertificateRequests() {
  const { user } = useAuth();
  const [searchParams] = useSearchParams();
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [showForm, setShowForm] = useState(searchParams.get('new') === '1');
  const [step, setStep] = useState(0);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [viewing, setViewing] = useState(null);
  const [month, setMonth] = useState(() => manilaToday().slice(0, 7));
  const [dateStatuses, setDateStatuses] = useState({});
  const [availabilityError, setAvailabilityError] = useState('');
  const [loadingDates, setLoadingDates] = useState(false);
  const [form, setForm] = useState({
    fullname: '',
    phone: '',
    address: '',
    certificate_type: '',
    claiming_date: '',
  });
  const submittingRef = useRef(false);

  useEffect(() => {
    if (user) {
      setForm((current) => ({
        ...current,
        fullname: current.fullname || user.fullname || '',
        phone: current.phone || user.phone || '',
        address: current.address || user.address || '',
      }));
    }
  }, [user]);

  const load = (silent = false) => {
    if (!silent) setLoading(true);
    return getCertificateRequests()
      .then((response) => setItems(response.data.requests || []))
      .catch((loadError) => {
        if (!silent) setError(loadError.message || 'Unable to load certificate requests.');
      })
      .finally(() => {
        if (!silent) setLoading(false);
      });
  };

  useEffect(() => {
    load();
    const interval = window.setInterval(() => load(true), 10000);
    return () => window.clearInterval(interval);
  }, []);

  useEffect(() => {
    let active = true;
    setDateStatuses({});
    setAvailabilityError('');
    setLoadingDates(true);
    checkCertificateRequestMonthlyAvailability(month)
      .then((response) => {
        if (active) setDateStatuses(response.data.dates || {});
      })
      .catch((loadError) => {
        if (active) setAvailabilityError(loadError.message || 'Unable to load available dates.');
      })
      .finally(() => {
        if (active) setLoadingDates(false);
      });
    return () => { active = false; };
  }, [month]);

  const monthLabel = useMemo(() => {
    const [year, monthNumber] = month.split('-').map(Number);
    return new Date(year, monthNumber - 1, 1).toLocaleDateString(undefined, {
      month: 'long',
      year: 'numeric',
    });
  }, [month]);

  const monthCells = useMemo(() => {
    const [year, monthNumber] = month.split('-').map(Number);
    const first = new Date(year, monthNumber - 1, 1);
    const leading = first.getDay();
    const days = new Date(year, monthNumber, 0).getDate();
    return [
      ...Array.from({ length: leading }, () => null),
      ...Array.from({ length: days }, (_, index) => isoDate(new Date(year, monthNumber - 1, index + 1))),
    ];
  }, [month]);

  const moveMonth = (amount) => {
    const [year, monthNumber] = month.split('-').map(Number);
    const next = new Date(year, monthNumber - 1 + amount, 1);
    setForm((current) => ({ ...current, claiming_date: '' }));
    setDateStatuses({});
    setMonth(`${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`);
  };

  const canContinue = () => {
    if (step === 0) return form.fullname.trim() && form.phone.trim() && form.address.trim();
    if (step === 1) return Boolean(form.certificate_type);
    if (step === 2) {
      const status = dateStatuses[form.claiming_date]?.status;
      return Boolean(form.claiming_date) && status === 'available';
    }
    return true;
  };

  const submit = async () => {
    if (submittingRef.current) return;
    submittingRef.current = true;
    setSubmitting(true);
    setError('');
    setSuccess('');
    try {
      const response = await createCertificateRequest(form);
      setSuccess(response.data.status === 'Approved'
        ? `${response.data.reference_number} submitted and automatically approved.`
        : `${response.data.reference_number} has status ${response.data.status}. Please contact the parish office if it remains pending.`);
      setShowForm(false);
      setStep(0);
      setForm((current) => ({ ...current, certificate_type: '', claiming_date: '' }));
      await load(true);
    } catch (submitError) {
      setError(submitError.message || 'Unable to submit the certificate request.');
    } finally {
      submittingRef.current = false;
      setSubmitting(false);
    }
  };

  if (loading) return <DashboardLayout><LoadingSpinner /></DashboardLayout>;

  return (
    <DashboardLayout>
      <div className="mx-auto w-full max-w-6xl space-y-5">
        {error && <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</div>}
        {success && <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{success}</div>}

        {showForm && (
          <form onSubmit={(event) => event.preventDefault()} className="reservation-request-form mb-6 overflow-hidden rounded-[30px] border border-[#e8dfd0] bg-white shadow-[0_22px_45px_rgba(15,31,45,0.08)]">
            <header className="border-b border-slate-200 bg-slate-50 px-4 py-5 sm:px-6">
              <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                  <p className="text-[11px] font-semibold uppercase tracking-[0.24em] text-[#b18a45]">Request certificate</p>
                  <h2 className="mt-2 font-display text-2xl font-semibold text-[#0f2337]">{STEPS[step]}</h2>
                </div>
                <span className="self-start rounded-full border border-[#e8dfd0] bg-white px-3 py-1.5 text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-600 sm:self-auto">
                  Step {step + 1} of {STEPS.length}
                </span>
              </div>
            </header>

            <nav aria-label="Certificate request progress" className="border-b border-slate-200 bg-white px-3 py-4 sm:px-6">
              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {STEPS.map((label, index) => (
                  <button
                    key={label}
                    type="button"
                    disabled={index > step}
                    onClick={() => index <= step && setStep(index)}
                    className={`min-w-0 rounded-xl border px-3 py-2.5 text-left transition disabled:cursor-not-allowed ${
                      index === step
                        ? 'border-[#0f2337] bg-[#0f2337] text-white shadow-sm'
                        : index < step
                          ? 'border-[#e8dfd0] bg-[#faf5ea] text-[#775b25]'
                          : 'border-slate-200 bg-slate-50 text-slate-500'
                    }`}
                  >
                    <span className="block text-[10px] font-semibold uppercase tracking-[0.16em] opacity-80">Step {index + 1}</span>
                    <span className="mt-1 block text-xs font-semibold leading-4 sm:text-sm">{label}</span>
                  </button>
                ))}
              </div>
            </nav>

            <div className="space-y-5 p-3 sm:p-6">
              {error && <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{error}</div>}

              {step === 0 && (
                <section className="rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
                  <div className="grid gap-4 sm:grid-cols-2">
                    {[
                      ['fullname', 'Full Name'],
                      ['phone', 'Contact Number'],
                      ['address', 'Address'],
                    ].map(([field, label]) => (
                      <label key={field} className={`block text-sm font-medium text-slate-700 ${field === 'address' ? 'sm:col-span-2' : ''}`}>
                        <span className="mb-2 block">{label}</span>
                        <input className="input-field" value={form[field]} onChange={(event) => setForm({ ...form, [field]: event.target.value })} required />
                      </label>
                    ))}
                  </div>
                </section>
              )}

              {step === 1 && (
                <section className="space-y-4 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
                  <label className="block text-sm font-medium text-slate-700">
                    <span className="mb-2 block">Which certificate do you need?</span>
                    <select className="input-field" value={form.certificate_type} onChange={(event) => setForm({ ...form, certificate_type: event.target.value })} required>
                      <option value="">Choose a certificate type.</option>
                      {CERTIFICATE_TYPES.map((type) => <option key={type} value={type}>{type}</option>)}
                    </select>
                  </label>
                </section>
              )}

              {step === 2 && (
                <section className="min-w-0 rounded-[24px] border border-slate-200 bg-[#f8fafc] p-4 sm:p-5">
                  <h3 className="mb-3 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Select Claiming Date</h3>
                  {loadingDates && <p className="mb-3 text-sm text-slate-600" role="status">Loading available dates...</p>}
                  {availabilityError && <p className="mb-3 text-sm text-red-700" role="alert">{availabilityError}</p>}
                  <div className="rounded-2xl border border-slate-200 bg-white p-3 sm:p-4">
                    <div className="mb-3 flex items-center justify-between gap-2">
                      <button type="button" className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 sm:text-sm" onClick={() => moveMonth(-1)}>← Prev</button>
                      <div className="text-center text-sm font-semibold text-[#0f2337]">{monthLabel}</div>
                      <button type="button" className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50 sm:text-sm" onClick={() => moveMonth(1)}>Next →</button>
                    </div>
                    <div className="mb-1 grid grid-cols-7 gap-1 text-xs text-slate-500">
                      {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((day) => <div key={day} className="py-1 text-center font-medium">{day}</div>)}
                    </div>
                    <div className="grid grid-cols-7 gap-1">
                      {monthCells.map((date, index) => {
                        if (!date) return <div key={`empty-${index}`} className="h-9 sm:h-10" />;
                        if (dateStatuses[date]?.holiday_name) {
                          return <HolidayDate key={date} date={date} name={dateStatuses[date].holiday_name} className="h-9 sm:h-10" />;
                        }
                        const status = dateStatuses[date]?.status;
                        const disabled = status !== 'available';
                        const reason = dateStatuses[date]?.reason;
                        const isSelected = form.claiming_date === date;
                        let background = 'border border-slate-200 bg-slate-100 text-slate-400';
                        if (status === 'available') background = 'border border-emerald-300 bg-emerald-100 text-emerald-800';
                        if (status === 'full') background = 'border border-red-300 bg-red-100 text-red-800';
                        if (status === 'closed' || status === 'past') background = 'border border-slate-200 bg-slate-100 text-slate-400';
                        if (isSelected) background += ' ring-2 ring-[#0f2337] ring-offset-1';
                        return (
                          <button
                            key={date}
                            type="button"
                            disabled={disabled}
                            title={reason || (status === 'available' ? 'Available' : '')}
                            className={`h-9 rounded-lg text-xs font-semibold transition sm:h-10 ${background} ${disabled ? 'cursor-not-allowed' : 'cursor-pointer hover:brightness-95'}`}
                            onClick={() => setForm({ ...form, claiming_date: date })}
                          >
                            {Number(date.slice(-2))}
                          </button>
                        );
                      })}
                    </div>
                    <div className="mt-4 flex flex-wrap gap-4 text-xs text-slate-600">
                      <HolidayLegend />
                      <div className="flex items-center gap-1.5"><span className="inline-block h-3.5 w-3.5 rounded border border-emerald-300 bg-emerald-100" />Available</div>
                      <div className="flex items-center gap-1.5"><span className="inline-block h-3.5 w-3.5 rounded border border-red-300 bg-red-100" />Fully booked</div>
                      <div className="flex items-center gap-1.5"><span className="inline-block h-3.5 w-3.5 rounded border border-slate-300 bg-slate-100" />Not available / closed / past</div>
                    </div>
                    {form.claiming_date && <p className="mt-3 text-sm font-medium text-[#0f2337]">Selected: {formatDate(form.claiming_date)}</p>}
                  </div>
                </section>
              )}

              {step === 3 && (
                <section className="rounded-[24px] border border-[#e8dfd0] bg-[#fffaf0] p-4 sm:p-5">
                  <h3 className="mb-4 text-[11px] font-semibold uppercase tracking-[0.18em] text-[#9a8666]">Review Certificate Request</h3>
                  <dl className="grid min-w-0 gap-3 sm:grid-cols-2">
                    {[
                      ['Full Name', form.fullname],
                      ['Contact Number', form.phone],
                      ['Address', form.address],
                      ['Certificate Type', form.certificate_type],
                      ['Claiming Date', formatDate(form.claiming_date)],
                      ['Request ID', 'Generated on submission'],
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
                {step > 0 && <button type="button" className="btn-outline sm:min-w-32" onClick={() => setStep(step - 1)}>Back / Edit</button>}
                {step === 0 && <button type="button" className="btn-outline sm:min-w-32 sm:mr-auto" onClick={() => setShowForm(false)}>Cancel</button>}
                {step < STEPS.length - 1 ? (
                  <button type="button" className="btn-primary sm:min-w-36" disabled={!canContinue()} onClick={() => setStep(step + 1)}>{step === 2 ? 'Continue to Review' : 'Continue'}</button>
                ) : (
                  <button type="button" className="btn-primary sm:min-w-36" onClick={submit} disabled={submitting}>{submitting ? 'Submitting...' : 'Submit Request'}</button>
                )}
              </div>
            </div>
          </form>
        )}

        <div className="overflow-hidden rounded-[26px] border border-[#ece4d3] bg-[#fffdf8] shadow-[0_14px_30px_rgba(83,65,34,0.06)]">
          <div className="flex items-center justify-between px-5 pt-5">
            <h2 className="font-display text-lg font-semibold text-[#2f2a22]">Certificate request record</h2>
            <span className="rounded-full border border-[#e7dfd2] bg-[#f7f3eb] px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.18em] text-[#9a8666]">Updated</span>
          </div>
          <div className="mt-4 overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead>
                <tr className="border-y border-[#f1e9da] bg-[#faf5ea] text-left text-[10px] uppercase tracking-[0.16em] text-[#9a8666]">
                  <th className="px-5 py-3 font-semibold">Reference</th>
                  <th className="px-5 py-3 font-semibold">Certificate</th>
                  <th className="px-5 py-3 font-semibold">Claiming Date</th>
                  <th className="px-5 py-3 font-semibold">Status</th>
                  <th className="px-5 py-3 font-semibold">Date Submitted</th>
                  <th className="px-5 py-3 font-semibold">Actions</th>
                </tr>
              </thead>
              <tbody>
                {items.map((item) => (
                  <tr key={item.id} className="border-b border-[#f5efe2] align-top transition duration-200 hover:bg-[#faf5ea]">
                    <td className="px-5 py-4 font-medium text-[#2f2a22]">{item.reference_number}</td>
                    <td className="px-5 py-4 font-medium text-[#2f2a22]">{item.certificate_type}</td>
                    <td className="px-5 py-4 text-[#5b5344]">{formatDate(item.claiming_date)}</td>
                    <td className="px-5 py-4"><StatusBadge status={item.status} /></td>
                    <td className="px-5 py-4 text-[#5b5344]">{formatDate(item.created_at?.slice(0, 10))}</td>
                    <td className="px-5 py-4">
                      <button type="button" onClick={() => setViewing(item)} className="inline-flex items-center gap-1 text-sm font-semibold text-[#a6813f] transition hover:text-[#8d6928]">
                        View <span aria-hidden="true">›</span>
                      </button>
                    </td>
                  </tr>
                ))}
                {!items.length && (
                  <tr><td colSpan="6" className="px-5 py-10 text-center text-[#9a8f78]">No certificate requests submitted.</td></tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <Modal isOpen={!!viewing} onClose={() => setViewing(null)} title="Certificate Request Details" size="md">
        {viewing && (
          <div className="space-y-3 text-sm text-slate-700">
            <div className="rounded-xl bg-slate-50 p-4">
              <p className="text-lg font-semibold text-[#0f2337]">{viewing.reference_number}</p>
              <StatusBadge status={viewing.status} />
            </div>
            <p><strong>Certificate:</strong> {viewing.certificate_type}</p>
            <p><strong>Claiming Date:</strong> {formatDate(viewing.claiming_date)}</p>
            <p><strong>Full Name:</strong> {viewing.fullname}</p>
            <p><strong>Contact Number:</strong> {viewing.phone}</p>
            <p><strong>Address:</strong> {viewing.address || 'Not provided'}</p>
            {viewing.remarks && <p><strong>Remarks:</strong> {viewing.remarks}</p>}
          </div>
        )}
      </Modal>
    </DashboardLayout>
  );
}
