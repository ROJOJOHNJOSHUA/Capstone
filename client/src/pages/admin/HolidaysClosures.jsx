import { useEffect, useMemo, useState } from 'react';
import { CalendarOff, ChevronLeft, ChevronRight, Eye, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import Modal from '../../components/forms/Modal';
import {
  deleteParishClosure,
  getParishClosures,
  previewParishClosure,
  saveParishClosure,
} from '../../services/api';
import ParishManagementLayout, { AffectedBookings, FormError, FormMessage } from './ParishManagementLayout';

const EMPTY_FORM = {
  closure_name: '',
  start_date: '',
  end_date: '',
  closure_period: 'whole_day',
  start_time: '',
  end_time: '',
  service_types: [],
  reason: '',
  status: 'Active',
};
const PAGE_SIZE = 10;
const PERIOD_LABELS = { whole_day: 'Whole Day', morning: 'Morning Only', afternoon: 'Afternoon Only', custom: 'Custom Time Range' };

function timeText(value) {
  if (!value) return '';
  const [hour, minute] = value.slice(0, 5).split(':').map(Number);
  return `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour >= 12 ? 'PM' : 'AM'}`;
}

export default function HolidaysClosures() {
  const [closures, setClosures] = useState([]);
  const [services, setServices] = useState([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [form, setForm] = useState(EMPTY_FORM);
  const [viewTarget, setViewTarget] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [serviceFilter, setServiceFilter] = useState('');
  const [page, setPage] = useState(1);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [conflicts, setConflicts] = useState([]);
  const [acknowledgedKeys, setAcknowledgedKeys] = useState([]);

  const load = async () => {
    setLoading(true);
    setError('');
    try {
      const response = await getParishClosures();
      setClosures(response.data.closures || []);
      setServices(response.data.service_types || []);
    } catch (loadError) {
      setError(loadError.message || 'Unable to load holidays and closures.');
    } finally {
      setLoading(false);
    }
  };
  useEffect(() => { load(); }, []);

  const filtered = useMemo(() => {
    const query = search.trim().toLowerCase();
    return closures.filter((item) => (!statusFilter || item.status === statusFilter)
      && (!serviceFilter || item.service_types?.includes(serviceFilter))
      && (!query || `${item.closure_name} ${item.reason || ''} ${(item.service_types || []).join(' ')}`.toLowerCase().includes(query)));
  }, [closures, search, statusFilter, serviceFilter]);
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const pageItems = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const beginCreate = () => {
    setForm({ ...EMPTY_FORM, service_types: services.length ? [...services] : [] });
    setConflicts([]);
    setAcknowledgedKeys([]);
    setError('');
    setFormOpen(true);
  };
  const beginEdit = (closure) => {
    setForm({
      ...closure,
      service_types: [...(closure.service_types || [])],
      start_time: closure.start_time?.slice(0, 5) || '',
      end_time: closure.end_time?.slice(0, 5) || '',
      reason: closure.reason || '',
    });
    setConflicts([]);
    setAcknowledgedKeys([]);
    setError('');
    setFormOpen(true);
  };
  const updateField = (field, value) => {
    setForm((current) => ({ ...current, [field]: value }));
    setAcknowledgedKeys([]);
  };
  const toggleService = (service) => {
    updateField('service_types', form.service_types.includes(service)
      ? form.service_types.filter((item) => item !== service)
      : [...form.service_types, service]);
  };
  const toggleAllServices = () => {
    updateField('service_types', form.service_types.length === services.length ? [] : [...services]);
  };

  const submit = async (event) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    try {
      const payload = { ...form, ...(form.id ? { id: form.id } : {}) };
      const preview = await previewParishClosure(payload);
      const affected = preview.data.affected_bookings || [];
      const freshKeys = affected.map((booking) => booking.booking_key);
      if (freshKeys.some((key) => !acknowledgedKeys.includes(key))) {
        setConflicts(affected);
        setAcknowledgedKeys([]);
        setSaving(false);
        return;
      }
      await saveParishClosure({ ...payload, acknowledged_conflicts: freshKeys });
      setMessage(form.id ? 'Holiday or closure updated.' : 'Holiday or closure added.');
      setFormOpen(false);
      setConflicts([]);
      await load();
    } catch (saveError) {
      const affected = saveError?.errors?.affected_bookings;
      if (Array.isArray(affected)) {
        setConflicts(affected);
        setAcknowledgedKeys([]);
      } else {
        setError(saveError.message || 'Unable to save the holiday or closure.');
      }
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    setError('');
    try {
      await deleteParishClosure(deleteTarget.id);
      setMessage('Holiday or closure deleted. Normal availability has been recalculated.');
      setDeleteTarget(null);
      await load();
    } catch (removeError) {
      setError(removeError.message || 'Unable to delete the holiday or closure.');
      setDeleteTarget(null);
    } finally {
      setDeleting(false);
    }
  };

  return (
    <ParishManagementLayout hideHeader>
      {message && <FormMessage>{message}</FormMessage>}
      {error && <FormError>{error}</FormError>}
      <div className="space-y-3 rounded-xl border border-[#e6ddcf] bg-white p-4 shadow-sm">
        <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_auto_auto_auto]">
          <label className="relative min-w-0">
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} placeholder="Search closures" className="w-full rounded-lg border border-slate-200 py-2 pl-9 pr-3 text-sm" />
          </label>
          <select value={statusFilter} onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select>
          <select value={serviceFilter} onChange={(event) => { setServiceFilter(event.target.value); setPage(1); }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm"><option value="">All services</option>{services.map((service) => <option key={service}>{service}</option>)}</select>
          <button type="button" onClick={beginCreate} className="inline-flex items-center justify-center gap-2 rounded-lg bg-[#b18a45] px-4 py-2.5 text-sm font-semibold text-white"><Plus className="h-4 w-4" /> Add Closure</button>
        </div>
      </div>
      <div className="overflow-hidden rounded-xl border border-[#e6ddcf] bg-white shadow-sm">
        {loading ? <div className="p-8 text-center text-sm text-slate-500">Loading closures…</div> : pageItems.length === 0 ? (
          <div className="p-10 text-center"><CalendarOff className="mx-auto h-8 w-8 text-[#b18a45]" /><p className="mt-3 font-semibold text-[#273746]">No closures found</p><p className="mt-1 text-sm text-slate-500">Add a holiday, temporary closure, or maintenance period.</p></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="bg-[#f7f3eb] text-xs uppercase tracking-wide text-[#6e7274]"><tr>{['Name', 'Start', 'End', 'Closure Period', 'Affected Services', 'Reason', 'Status', 'Actions'].map((label) => <th key={label} className="px-4 py-3 font-semibold">{label}</th>)}</tr></thead>
              <tbody className="divide-y divide-slate-100">
                {pageItems.map((item) => (
                  <tr key={item.id}>
                    <td className="min-w-40 px-4 py-3 font-semibold text-[#273746]">{item.closure_name}</td>
                    <td className="whitespace-nowrap px-4 py-3">{item.start_date}</td>
                    <td className="whitespace-nowrap px-4 py-3">{item.end_date}</td>
                    <td className="whitespace-nowrap px-4 py-3">{PERIOD_LABELS[item.closure_period]}{item.closure_period === 'custom' && <span className="block text-xs text-slate-500">{timeText(item.start_time)}–{timeText(item.end_time)}</span>}</td>
                    <td className="min-w-44 px-4 py-3">{(item.service_types || []).join(', ')}</td>
                    <td className="min-w-44 px-4 py-3 text-slate-600">{item.reason || '—'}</td>
                    <td className="px-4 py-3"><span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${item.status === 'Active' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{item.status}</span></td>
                    <td className="whitespace-nowrap px-4 py-3">
                      <div className="flex gap-2">
                        <button type="button" title="View closure" onClick={() => setViewTarget(item)} className="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50"><Eye className="h-4 w-4" /></button>
                        <button type="button" title="Edit closure" onClick={() => beginEdit(item)} className="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50"><Pencil className="h-4 w-4" /></button>
                        <button type="button" onClick={() => beginEdit({ ...item, status: item.status === 'Active' ? 'Inactive' : 'Active' })} className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-medium hover:bg-slate-50">{item.status === 'Active' ? 'Deactivate' : 'Activate'}</button>
                        <button type="button" title="Delete closure" onClick={() => setDeleteTarget(item)} className="rounded-lg border border-red-100 p-2 text-red-600 hover:bg-red-50"><Trash2 className="h-4 w-4" /></button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {!loading && filtered.length > PAGE_SIZE && (
          <div className="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-sm">
            <span className="text-slate-500">Page {page} of {pageCount} · {filtered.length} closures</span>
            <div className="flex gap-2">
              <button type="button" disabled={page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))} className="rounded-lg border border-slate-200 p-2 disabled:opacity-40"><ChevronLeft className="h-4 w-4" /></button>
              <button type="button" disabled={page >= pageCount} onClick={() => setPage((value) => Math.min(pageCount, value + 1))} className="rounded-lg border border-slate-200 p-2 disabled:opacity-40"><ChevronRight className="h-4 w-4" /></button>
            </div>
          </div>
        )}
      </div>

      <Modal isOpen={formOpen} onClose={() => !saving && setFormOpen(false)} title={form.id ? 'Edit Holiday or Closure' : 'Add Holiday or Closure'} size="xl">
        <form onSubmit={submit} className="space-y-4">
          {error && <FormError>{error}</FormError>}
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-medium text-slate-700 sm:col-span-2">Holiday or Closure Name<input required maxLength={150} value={form.closure_name} onChange={(event) => updateField('closure_name', event.target.value)} placeholder="e.g. Parish Activity" className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Start Date<input type="date" required value={form.start_date} onChange={(event) => updateField('start_date', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">End Date<input type="date" required min={form.start_date || undefined} value={form.end_date} onChange={(event) => updateField('end_date', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Closure Period<select value={form.closure_period} onChange={(event) => updateField('closure_period', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2">{Object.entries(PERIOD_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
            <label className="text-sm font-medium text-slate-700">Status<select value={form.status} onChange={(event) => updateField('status', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"><option>Active</option><option>Inactive</option></select></label>
            {form.closure_period === 'custom' && <>
              <label className="text-sm font-medium text-slate-700">Start Time<input type="time" required value={form.start_time} onChange={(event) => updateField('start_time', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
              <label className="text-sm font-medium text-slate-700">End Time<input type="time" required value={form.end_time} onChange={(event) => updateField('end_time', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            </>}
            <fieldset className="sm:col-span-2">
              <legend className="mb-2 text-sm font-medium text-slate-700">Affected Services</legend>
              <label className="mb-3 inline-flex items-center gap-2 rounded-md bg-[#f7f3eb] px-3 py-2 text-sm font-semibold text-[#273746]"><input type="checkbox" checked={services.length > 0 && form.service_types.length === services.length} onChange={toggleAllServices} className="accent-[#b18a45]" />Select All Services</label>
              <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {services.map((service) => <label key={service} className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm"><input type="checkbox" checked={form.service_types.includes(service)} onChange={() => toggleService(service)} className="accent-[#b18a45]" />{service}</label>)}
              </div>
            </fieldset>
            <label className="text-sm font-medium text-slate-700 sm:col-span-2">Reason or Remarks<textarea rows={3} value={form.reason} onChange={(event) => updateField('reason', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
          </div>
          <AffectedBookings
            bookings={conflicts}
            acknowledged={conflicts.length > 0 && conflicts.every((booking) => acknowledgedKeys.includes(booking.booking_key))}
            onAcknowledge={(checked) => setAcknowledgedKeys(checked ? conflicts.map((booking) => booking.booking_key) : [])}
          />
          <div className="flex flex-col-reverse justify-end gap-2 border-t border-slate-100 pt-4 sm:flex-row">
            <button type="button" disabled={saving} onClick={() => setFormOpen(false)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
            <button type="submit" disabled={saving || (conflicts.length > 0 && !conflicts.every((booking) => acknowledgedKeys.includes(booking.booking_key)))} className="rounded-lg bg-[#b18a45] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{saving ? 'Checking…' : form.id ? 'Save Closure' : 'Save Closure'}</button>
          </div>
        </form>
      </Modal>

      <Modal isOpen={Boolean(viewTarget)} onClose={() => setViewTarget(null)} title="Closure Details" size="md">
        {viewTarget && <dl className="grid gap-3 text-sm sm:grid-cols-2">
          <div><dt className="text-xs font-semibold uppercase text-slate-500">Name</dt><dd className="mt-1 font-semibold">{viewTarget.closure_name}</dd></div>
          <div><dt className="text-xs font-semibold uppercase text-slate-500">Status</dt><dd className="mt-1">{viewTarget.status}</dd></div>
          <div><dt className="text-xs font-semibold uppercase text-slate-500">Dates</dt><dd className="mt-1">{viewTarget.start_date} to {viewTarget.end_date}</dd></div>
          <div><dt className="text-xs font-semibold uppercase text-slate-500">Period</dt><dd className="mt-1">{PERIOD_LABELS[viewTarget.closure_period]}{viewTarget.closure_period === 'custom' ? ` (${timeText(viewTarget.start_time)}–${timeText(viewTarget.end_time)})` : ''}</dd></div>
          <div className="sm:col-span-2"><dt className="text-xs font-semibold uppercase text-slate-500">Affected Services</dt><dd className="mt-1">{(viewTarget.service_types || []).join(', ')}</dd></div>
          <div className="sm:col-span-2"><dt className="text-xs font-semibold uppercase text-slate-500">Reason</dt><dd className="mt-1">{viewTarget.reason || '—'}</dd></div>
        </dl>}
      </Modal>

      <Modal isOpen={Boolean(deleteTarget)} onClose={() => !deleting && setDeleteTarget(null)} title="Delete Closure" size="sm">
        <div className="space-y-4"><p className="text-sm text-slate-600">Delete “{deleteTarget?.closure_name}”? The closure will be removed and availability will be recalculated without changing existing bookings.</p><div className="flex justify-end gap-2"><button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button><button type="button" disabled={deleting} onClick={remove} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{deleting ? 'Deleting…' : 'Delete'}</button></div></div>
      </Modal>
    </ParishManagementLayout>
  );
}
