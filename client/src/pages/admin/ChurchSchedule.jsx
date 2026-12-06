import { useEffect, useMemo, useState } from 'react';
import { CalendarClock, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import Modal from '../../components/forms/Modal';
import {
  deleteParishSchedule,
  getParishSchedules,
  previewParishSchedule,
  saveParishSchedule,
} from '../../services/api';
import ParishManagementLayout, { AffectedBookings, FormError, FormMessage } from './ParishManagementLayout';

const EMPTY_FORM = {
  schedule_name: '',
  service_type: 'Marriage',
  schedule_type: 'weekly',
  days_of_week: ['Monday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
  specific_date: '',
  start_time: '09:00',
  end_time: '09:00',
  slot_interval_minutes: 0,
  duration_minutes: 0,
  description: '',
  status: 'Active',
  display_order: 0,
};
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const LABELS = { Appointment: 'Appointment', 'Mass Intention': 'Mass Intention', 'Private Mass': 'Private Mass' };

function scheduleDays(schedule) {
  try {
    return Array.isArray(schedule.days_of_week) ? schedule.days_of_week : JSON.parse(schedule.days_of_week || '[]');
  } catch {
    return [];
  }
}

function scheduleTimeLabel(schedule) {
  const start = timeText(schedule.start_time);
  const end = timeText(schedule.end_time);
  const range = start === end ? start : `${start} - ${end}`;
  const interval = Number(schedule.slot_interval_minutes || 0);
  return interval > 0 ? `${range} (every ${interval} min)` : range;
}

function timeText(value) {
  if (!value) return '';
  const [hour, minute] = value.slice(0, 5).split(':').map(Number);
  const period = hour >= 12 ? 'PM' : 'AM';
  return `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${period}`;
}

function formatApiError(error) {
  const affected = error?.errors?.affected_bookings;
  return affected ? error.message : error?.message || 'Unable to complete the schedule action.';
}

export default function ChurchSchedule() {
  const [schedules, setSchedules] = useState([]);
  const [services, setServices] = useState([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [search, setSearch] = useState('');
  const [serviceFilter, setServiceFilter] = useState('');
  const [formOpen, setFormOpen] = useState(false);
  const [form, setForm] = useState(EMPTY_FORM);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [conflicts, setConflicts] = useState([]);
  const [acknowledgedKeys, setAcknowledgedKeys] = useState([]);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleteConflicts, setDeleteConflicts] = useState([]);
  const [deleteAcknowledged, setDeleteAcknowledged] = useState(false);
  const [deleting, setDeleting] = useState(false);

  const load = async () => {
    setLoading(true);
    setError('');
    try {
      const response = await getParishSchedules();
      setSchedules(response.data.schedules || []);
      setServices(response.data.services || []);
    } catch (loadError) {
      setError(loadError.message || 'Unable to load church schedules.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { load(); }, []);

  const filtered = useMemo(() => {
    const query = search.trim().toLowerCase();
    return schedules.filter((item) => (!serviceFilter || item.service_type === serviceFilter)
      && (!query || `${item.schedule_name} ${item.service_type} ${item.description || ''}`.toLowerCase().includes(query)));
  }, [schedules, search, serviceFilter]);

  const scheduleGroups = useMemo(() => {
    const groups = new Map();
    filtered.forEach((schedule) => {
      const days = scheduleDays(schedule).slice().sort((left, right) => DAYS.indexOf(left) - DAYS.indexOf(right));
      const dateKey = schedule.schedule_type === 'specific_date' ? schedule.specific_date : days.join(',');
      const key = `${schedule.service_type}|${schedule.schedule_type}|${dateKey}`;
      if (!groups.has(key)) {
        groups.set(key, {
          key,
          service_type: schedule.service_type,
          schedule_type: schedule.schedule_type,
          days,
          specific_date: schedule.specific_date,
          schedules: [],
        });
      }
      groups.get(key).schedules.push(schedule);
    });
    return [...groups.values()];
  }, [filtered]);

  const beginCreate = () => {
    setForm({ ...EMPTY_FORM });
    setConflicts([]);
    setAcknowledgedKeys([]);
    setError('');
    setFormOpen(true);
  };

  const beginEdit = (schedule) => {
    setForm({
      ...schedule,
      days_of_week: scheduleDays(schedule),
      start_time: schedule.start_time?.slice(0, 5) || '',
      end_time: schedule.end_time?.slice(0, 5) || '',
      specific_date: schedule.specific_date || '',
      slot_interval_minutes: Number(schedule.slot_interval_minutes || 0),
      duration_minutes: Number(schedule.duration_minutes || 0),
      display_order: Number(schedule.display_order || 0),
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

  const toggleDay = (day) => {
    const nextDays = form.days_of_week.includes(day)
      ? form.days_of_week.filter((value) => value !== day)
      : [...form.days_of_week, day];
    updateField('days_of_week', nextDays);
  };

  const submit = async (event) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    try {
      const payload = {
        ...form,
        ...(form.id ? { id: form.id } : {}),
      };
      const preview = await previewParishSchedule(payload);
      const affected = preview.data.affected_bookings || [];
      const freshKeys = affected.map((booking) => booking.booking_key);
      if (freshKeys.some((key) => !acknowledgedKeys.includes(key))) {
        setConflicts(affected);
        setAcknowledgedKeys([]);
        setSaving(false);
        return;
      }
      await saveParishSchedule({ ...payload, acknowledged_conflicts: freshKeys });
      setMessage(form.id ? 'Church schedule updated.' : 'Church schedule added.');
      setFormOpen(false);
      setConflicts([]);
      await load();
    } catch (saveError) {
      const affected = saveError?.errors?.affected_bookings;
      if (Array.isArray(affected)) {
        setConflicts(affected);
        setAcknowledgedKeys([]);
      } else {
        setError(formatApiError(saveError));
      }
    } finally {
      setSaving(false);
    }
  };

  const requestDelete = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    setError('');
    try {
      await deleteParishSchedule(deleteTarget.id);
      setMessage('Church schedule deleted.');
      setDeleteTarget(null);
      setDeleteConflicts([]);
      await load();
    } catch (deleteError) {
      const affected = deleteError?.errors?.affected_bookings;
      if (Array.isArray(affected)) {
        setDeleteConflicts(affected);
        setDeleteAcknowledged(false);
      } else {
        setError(formatApiError(deleteError));
        setDeleteTarget(null);
      }
    } finally {
      setDeleting(false);
    }
  };

  const confirmDelete = async () => {
    if (!deleteTarget || !deleteAcknowledged) return;
    setDeleting(true);
    setError('');
    try {
      await deleteParishSchedule(deleteTarget.id, deleteConflicts.map((item) => item.booking_key));
      setMessage('Church schedule deleted. Existing bookings were retained.');
      setDeleteTarget(null);
      setDeleteConflicts([]);
      setDeleteAcknowledged(false);
      await load();
    } catch (deleteError) {
      const affected = deleteError?.errors?.affected_bookings;
      if (Array.isArray(affected)) {
        setDeleteConflicts(affected);
        setDeleteAcknowledged(false);
      } else {
        setError(formatApiError(deleteError));
      }
    } finally {
      setDeleting(false);
    }
  };

  return (
    <ParishManagementLayout hideHeader>
      {message && <FormMessage>{message}</FormMessage>}
      {error && <FormError>{error}</FormError>}
      <div className="flex flex-col gap-3 rounded-xl border border-[#e6ddcf] bg-white p-4 shadow-sm sm:flex-row sm:items-center">
        <label className="relative min-w-0 flex-1">
          <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search schedules" className="w-full rounded-lg border border-slate-200 py-2 pl-9 pr-3 text-sm" />
        </label>
        <select value={serviceFilter} onChange={(event) => setServiceFilter(event.target.value)} className="rounded-lg border border-slate-200 px-3 py-2 text-sm">
          <option value="">All services</option>
          {services.map((service) => <option key={service} value={service}>{LABELS[service] || service}</option>)}
        </select>
        <button type="button" onClick={beginCreate} className="inline-flex items-center justify-center gap-2 rounded-lg bg-[#b18a45] px-4 py-2.5 text-sm font-semibold text-white hover:bg-[#9d783a]">
          <Plus className="h-4 w-4" /> Add Schedule
        </button>
      </div>

      <div className="overflow-hidden rounded-xl border border-[#e6ddcf] bg-white shadow-sm">
        {loading ? <div className="p-8 text-center text-sm text-slate-500">Loading schedules…</div> : scheduleGroups.length === 0 ? (
          <div className="p-10 text-center">
            <CalendarClock className="mx-auto h-8 w-8 text-[#b18a45]" />
            <p className="mt-3 font-semibold text-[#273746]">No schedule rules found</p>
            <p className="mt-1 text-sm text-slate-500">Add a schedule or run the Parish Management migration to load the existing weekly defaults.</p>
          </div>
        ) : (
          <div className="grid gap-3 p-4 md:grid-cols-2 xl:grid-cols-3">
            {scheduleGroups.map((group) => (
              <article key={group.key} className="min-w-0 rounded-xl border border-slate-200 p-4">
                <div className="border-b border-slate-100 pb-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="font-semibold text-[#273746]">{LABELS[group.service_type] || group.service_type}</h2>
                    <span className="rounded-full bg-[#f7f3eb] px-2.5 py-1 text-xs font-medium capitalize text-[#6e7274]">
                      {group.schedule_type === 'specific_date' ? 'Specific date' : 'Weekly'}
                    </span>
                  </div>
                  <p className="mt-2 text-sm text-slate-600">
                    <span className="font-medium text-slate-700">{group.schedule_type === 'specific_date' ? 'Date: ' : 'Days: '}</span>
                    {group.schedule_type === 'specific_date' ? group.specific_date : group.days.join(', ')}
                  </p>
                </div>
                <div className="mt-3 space-y-2">
                  {group.schedules.map((schedule) => (
                    <div key={schedule.id} className="flex min-w-0 items-center justify-between gap-2 rounded-lg bg-slate-50 p-2">
                      <div className="min-w-0">
                        <p className="truncate text-sm font-medium text-[#273746]" title={schedule.schedule_name}>
                          {scheduleTimeLabel(schedule)}
                        </p>
                        <span className={`mt-1 inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ${schedule.status === 'Active' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600'}`}>
                          {schedule.status}
                        </span>
                      </div>
                      <div className="flex shrink-0 gap-1.5">
                        <button type="button" title="Edit schedule" onClick={() => beginEdit(schedule)} className="rounded-lg border border-slate-200 bg-white p-2 text-[#6e7274] hover:bg-slate-50"><Pencil className="h-4 w-4" /></button>
                        <button type="button" onClick={() => beginEdit({ ...schedule, status: schedule.status === 'Active' ? 'Inactive' : 'Active' })} className="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs font-medium hover:bg-slate-50">{schedule.status === 'Active' ? 'Disable' : 'Enable'}</button>
                        <button type="button" title="Delete schedule" onClick={() => { setDeleteTarget(schedule); setDeleteConflicts([]); setDeleteAcknowledged(false); }} className="rounded-lg border border-red-100 bg-white p-2 text-red-600 hover:bg-red-50"><Trash2 className="h-4 w-4" /></button>
                      </div>
                    </div>
                  ))}
                </div>
              </article>
            ))}
          </div>
        )}
      </div>

      <Modal isOpen={formOpen} onClose={() => !saving && setFormOpen(false)} title={form.id ? 'Edit Church Schedule' : 'Add Church Schedule'} size="xl">
        <form onSubmit={submit} className="space-y-4">
          {error && <FormError>{error}</FormError>}
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-medium text-slate-700">Schedule Name<input required maxLength={150} value={form.schedule_name} onChange={(event) => updateField('schedule_name', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Service Type<select value={form.service_type} onChange={(event) => updateField('service_type', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2">{services.map((service) => <option key={service} value={service}>{LABELS[service] || service}</option>)}</select></label>
            <label className="text-sm font-medium text-slate-700">Schedule Type<select value={form.schedule_type} onChange={(event) => updateField('schedule_type', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"><option value="weekly">Recurring weekly</option><option value="specific_date">Specific date</option></select></label>
            {form.schedule_type === 'specific_date' ? (
              <label className="text-sm font-medium text-slate-700">Available Date<input type="date" required value={form.specific_date} onChange={(event) => updateField('specific_date', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            ) : (
              <fieldset className="sm:col-span-2">
                <legend className="mb-2 text-sm font-medium text-slate-700">Available Days</legend>
                <div className="flex flex-wrap gap-3">
                  {DAYS.map((day) => <label key={day} className="flex items-center gap-1.5 text-sm"><input type="checkbox" checked={form.days_of_week.includes(day)} onChange={() => toggleDay(day)} className="accent-[#b18a45]" />{day}</label>)}
                </div>
              </fieldset>
            )}
            <label className="text-sm font-medium text-slate-700">Start Time<input type="time" required value={form.start_time} onChange={(event) => updateField('start_time', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">End Time<input type="time" required value={form.end_time} onChange={(event) => updateField('end_time', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Slot Interval (minutes)<input type="number" min="0" max="720" value={form.slot_interval_minutes} onChange={(event) => updateField('slot_interval_minutes', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /><span className="mt-1 block text-xs text-slate-500">Set 0 for one fixed appointment time.</span></label>
            <label className="text-sm font-medium text-slate-700">Service Duration (minutes)<input type="number" min="0" max="1440" value={form.duration_minutes} onChange={(event) => updateField('duration_minutes', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /><span className="mt-1 block text-xs text-slate-500">Used when checking custom closure overlap. Use 0 if no duration is defined.</span></label>
            <label className="text-sm font-medium text-slate-700">Status<select value={form.status} onChange={(event) => updateField('status', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"><option>Active</option><option>Inactive</option></select></label>
            <label className="text-sm font-medium text-slate-700">Display Order<input type="number" value={form.display_order} onChange={(event) => updateField('display_order', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700 sm:col-span-2">Description or Remarks<textarea rows={3} value={form.description || ''} onChange={(event) => updateField('description', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
          </div>
          <AffectedBookings
            bookings={conflicts}
            acknowledged={conflicts.length > 0 && conflicts.every((booking) => acknowledgedKeys.includes(booking.booking_key))}
            onAcknowledge={(checked) => setAcknowledgedKeys(checked ? conflicts.map((booking) => booking.booking_key) : [])}
          />
          <div className="flex flex-col-reverse justify-end gap-2 border-t border-slate-100 pt-4 sm:flex-row">
            <button type="button" disabled={saving} onClick={() => setFormOpen(false)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700">Cancel</button>
            <button type="submit" disabled={saving || (conflicts.length > 0 && !conflicts.every((booking) => acknowledgedKeys.includes(booking.booking_key)))} className="rounded-lg bg-[#b18a45] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{saving ? 'Checking…' : form.id ? 'Save Schedule' : 'Add Schedule'}</button>
          </div>
        </form>
      </Modal>

      <Modal isOpen={Boolean(deleteTarget)} onClose={() => !deleting && setDeleteTarget(null)} title="Delete Church Schedule" size="lg">
        <div className="space-y-4">
          <p className="text-sm text-slate-600">Delete “{deleteTarget?.schedule_name}”? Existing bookings will remain unchanged.</p>
          <AffectedBookings bookings={deleteConflicts} acknowledged={deleteAcknowledged} onAcknowledge={setDeleteAcknowledged} />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button>
            {deleteConflicts.length === 0 ? (
              <button type="button" onClick={requestDelete} disabled={deleting} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{deleting ? 'Checking…' : 'Delete'}</button>
            ) : (
              <button type="button" onClick={confirmDelete} disabled={deleting || !deleteAcknowledged} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{deleting ? 'Deleting…' : 'Acknowledge & Delete'}</button>
            )}
          </div>
        </div>
      </Modal>
    </ParishManagementLayout>
  );
}
