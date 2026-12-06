import { useEffect, useMemo, useState } from 'react';
import { Camera, ChevronLeft, ChevronRight, Eye, Pencil, Plus, Search, Trash2, UsersRound } from 'lucide-react';
import Modal from '../../components/forms/Modal';
import OrganizationTree from '../../components/OrganizationTree';
import {
  deleteOrganizationalMember,
  getOrganizationalMemberAvatarUrl,
  getOrganizationalMembers,
  saveOrganizationalMember,
} from '../../services/api';
import ParishManagementLayout, { FormError, FormMessage } from './ParishManagementLayout';

const EMPTY_FORM = {
  full_name: '',
  position: '',
  department: 'Parish Pastoral Council',
  parent_id: '',
  display_order: 0,
  status: 'Active',
  remove_avatar: false,
};
const DEFAULT_GROUPS = ['Parish Priest', 'Parish Pastoral Council', 'Parish Office', 'Parish Members', 'Parish Finance Council'];
const PAGE_SIZE = 10;

export default function OrganizationalStructure() {
  const [members, setMembers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [page, setPage] = useState(1);
  const [formOpen, setFormOpen] = useState(false);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [viewTarget, setViewTarget] = useState(null);
  const [form, setForm] = useState(EMPTY_FORM);
  const [photo, setPhoto] = useState(null);
  const [photoPreview, setPhotoPreview] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const load = async () => {
    setLoading(true);
    setError('');
    try {
      const response = await getOrganizationalMembers();
      setMembers(response.data.members || []);
    } catch (loadError) {
      setError(loadError.message || 'Unable to load organizational members.');
    } finally {
      setLoading(false);
    }
  };
  useEffect(() => { load(); }, []);
  useEffect(() => {
    if (!photo) return undefined;
    const url = URL.createObjectURL(photo);
    setPhotoPreview(url);
    return () => URL.revokeObjectURL(url);
  }, [photo]);

  const groups = useMemo(() => [...new Set([...DEFAULT_GROUPS, ...members.map((member) => member.department)])], [members]);
  const filtered = useMemo(() => {
    const query = search.trim().toLowerCase();
    return members.filter((member) => (!statusFilter || member.status === statusFilter)
      && (!query || `${member.full_name} ${member.position} ${member.department} ${member.parent_name || ''}`.toLowerCase().includes(query)));
  }, [members, search, statusFilter]);
  const activeMembers = useMemo(() => members.filter((member) => member.status === 'Active'), [members]);
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const pageMembers = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const beginCreate = () => {
    setForm({ ...EMPTY_FORM });
    setPhoto(null);
    setPhotoPreview('');
    setError('');
    setFormOpen(true);
  };
  const beginEdit = (member) => {
    setForm({
      id: member.id,
      full_name: member.full_name,
      position: member.position,
      department: member.department,
      parent_id: member.parent_id || '',
      display_order: member.display_order || 0,
      status: member.status,
      remove_avatar: false,
    });
    setPhoto(null);
    setPhotoPreview(getOrganizationalMemberAvatarUrl(member));
    setError('');
    setFormOpen(true);
  };
  const updateField = (field, value) => setForm((current) => ({ ...current, [field]: value }));

  const submit = async (event) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    const payload = new FormData();
    Object.entries(form).forEach(([key, value]) => {
      if (value !== undefined && value !== null) payload.append(key, String(value));
    });
    if (photo) payload.append('avatar', photo);
    try {
      await saveOrganizationalMember(payload);
      setMessage(form.id ? 'Organizational member updated.' : 'Organizational member added.');
      setFormOpen(false);
      setPhoto(null);
      await load();
    } catch (saveError) {
      const errors = saveError?.errors;
      setError(errors && typeof errors === 'object'
        ? Object.values(errors).filter(Boolean).join(' ')
        : saveError.message || 'Unable to save the organizational member.');
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    if (!deleteTarget) return;
    setSaving(true);
    setError('');
    try {
      await deleteOrganizationalMember(deleteTarget.id);
      setMessage('Organizational member deleted.');
      setDeleteTarget(null);
      await load();
    } catch (removeError) {
      setError(removeError.message || 'Unable to delete the organizational member.');
      setDeleteTarget(null);
    } finally {
      setSaving(false);
    }
  };

  return (
    <ParishManagementLayout hideHeader>
      {message && <FormMessage>{message}</FormMessage>}
      {error && <FormError>{error}</FormError>}
      <div className="overflow-hidden rounded-xl border border-[#e6ddcf] bg-white p-3 shadow-sm sm:p-5">
        <OrganizationTree members={activeMembers} loading={loading} onEdit={beginEdit} />
      </div>
      <div className="flex flex-col gap-3 rounded-xl border border-[#e6ddcf] bg-white p-4 shadow-sm sm:flex-row sm:items-center">
        <label className="relative min-w-0 flex-1"><Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" /><input value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} placeholder="Search members" className="w-full rounded-lg border border-slate-200 py-2 pl-9 pr-3 text-sm" /></label>
        <select value={statusFilter} onChange={(event) => { setStatusFilter(event.target.value); setPage(1); }} className="rounded-lg border border-slate-200 px-3 py-2 text-sm"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select>
        <button type="button" onClick={beginCreate} className="inline-flex items-center justify-center gap-2 rounded-lg bg-[#b18a45] px-4 py-2.5 text-sm font-semibold text-white"><Plus className="h-4 w-4" /> Add Member</button>
      </div>
      <div className="overflow-hidden rounded-xl border border-[#e6ddcf] bg-white shadow-sm">
        {loading ? <div className="p-8 text-center text-sm text-slate-500">Loading organizational members…</div> : filtered.length === 0 ? (
          <div className="p-10 text-center"><UsersRound className="mx-auto h-8 w-8 text-[#b18a45]" /><p className="mt-3 font-semibold text-[#273746]">No members found</p><p className="mt-1 text-sm text-slate-500">Add a member to the parish organizational structure.</p></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="bg-[#f7f3eb] text-xs uppercase tracking-wide text-[#6e7274]"><tr>{['Member', 'Position', 'Group', 'Supervises / Reports To', 'Order', 'Status', 'Actions'].map((label) => <th key={label} className="px-4 py-3 font-semibold">{label}</th>)}</tr></thead>
              <tbody className="divide-y divide-slate-100">
                {pageMembers.map((member) => (
                  <tr key={member.id}>
                    <td className="min-w-52 px-4 py-3"><div className="flex items-center gap-3"><img src={getOrganizationalMemberAvatarUrl(member)} alt="" className="h-10 w-10 rounded-full border border-slate-200 bg-slate-50 object-cover" /><div><p className="font-semibold text-[#273746]">{member.full_name}</p></div></div></td>
                    <td className="px-4 py-3">{member.position}</td>
                    <td className="px-4 py-3">{member.department}</td>
                    <td className="px-4 py-3">{member.parent_name || '—'}</td>
                    <td className="px-4 py-3">{member.display_order}</td>
                    <td className="px-4 py-3"><span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${member.status === 'Active' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{member.status}</span></td>
                    <td className="whitespace-nowrap px-4 py-3"><div className="flex gap-2"><button type="button" title="View member" onClick={() => setViewTarget(member)} className="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50"><Eye className="h-4 w-4" /></button><button type="button" title="Edit member" onClick={() => beginEdit(member)} className="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50"><Pencil className="h-4 w-4" /></button><button type="button" onClick={() => beginEdit({ ...member, status: member.status === 'Active' ? 'Inactive' : 'Active' })} className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-medium hover:bg-slate-50">{member.status === 'Active' ? 'Deactivate' : 'Activate'}</button><button type="button" disabled={member.department === 'Parish Priest'} title={member.department === 'Parish Priest' ? 'The parish priest is required as the organization root' : 'Delete member'} onClick={() => setDeleteTarget(member)} className="rounded-lg border border-red-100 p-2 text-red-600 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40"><Trash2 className="h-4 w-4" /></button></div></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {!loading && filtered.length > PAGE_SIZE && <div className="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-sm"><span className="text-slate-500">Page {page} of {pageCount} · {filtered.length} members</span><div className="flex gap-2"><button type="button" disabled={page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))} className="rounded-lg border border-slate-200 p-2 disabled:opacity-40"><ChevronLeft className="h-4 w-4" /></button><button type="button" disabled={page >= pageCount} onClick={() => setPage((value) => Math.min(pageCount, value + 1))} className="rounded-lg border border-slate-200 p-2 disabled:opacity-40"><ChevronRight className="h-4 w-4" /></button></div></div>}
      </div>

      <Modal isOpen={Boolean(viewTarget)} onClose={() => setViewTarget(null)} title="Organizational Member" size="sm">
        {viewTarget && <div className="flex flex-col items-center text-center"><img src={getOrganizationalMemberAvatarUrl(viewTarget)} alt="" className="h-20 w-20 rounded-xl border border-slate-200 object-cover" /><h3 className="mt-3 font-semibold text-[#273746]">{viewTarget.full_name}</h3><p className="text-sm text-slate-600">{viewTarget.position}</p><p className="mt-2 text-xs font-semibold uppercase tracking-wide text-[#b18a45]">{viewTarget.department}</p><p className="mt-2 text-sm text-slate-500">{viewTarget.parent_name ? `Reports to ${viewTarget.parent_name}` : 'No supervising member'}</p><p className="mt-2 text-xs text-slate-500">Display order: {viewTarget.display_order} · {viewTarget.status}</p></div>}
      </Modal>

      <Modal isOpen={formOpen} onClose={() => !saving && setFormOpen(false)} title={form.id ? 'Edit Organizational Member' : 'Add Organizational Member'} size="lg">
        <form onSubmit={submit} className="space-y-4">
          {error && <FormError>{error}</FormError>}
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-medium text-slate-700 sm:col-span-2">Full Name<input required maxLength={150} value={form.full_name} onChange={(event) => updateField('full_name', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Position or Designation<input required maxLength={150} readOnly={Boolean(form.id)} value={form.position} onChange={(event) => updateField('position', event.target.value)} className={`mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 ${form.id ? 'bg-slate-50 text-slate-500' : ''}`} />{form.id && <span className="mt-1 block text-xs text-slate-500">Existing positions are preserved.</span>}</label>
            <label className="text-sm font-medium text-slate-700">Group or Department<input list="parish-member-groups" required maxLength={100} value={form.department} onChange={(event) => updateField('department', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /><datalist id="parish-member-groups">{groups.filter((group) => group !== 'Parish Priest').map((group) => <option key={group} value={group} />)}</datalist></label>
            <label className="text-sm font-medium text-slate-700">Parent / Supervising Member<select value={form.parent_id} onChange={(event) => updateField('parent_id', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"><option value="">No parent</option>{members.filter((member) => member.status === 'Active' && String(member.id) !== String(form.id || '')).map((member) => <option key={member.id} value={member.id}>{member.full_name} — {member.position}</option>)}</select></label>
            <label className="text-sm font-medium text-slate-700">Display Order<input type="number" value={form.display_order} onChange={(event) => updateField('display_order', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2" /></label>
            <label className="text-sm font-medium text-slate-700">Status<select value={form.status} onChange={(event) => updateField('status', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"><option>Active</option><option>Inactive</option></select></label>
            <div className="sm:col-span-2">
              <span className="block text-sm font-medium text-slate-700">Avatar Photo (JPG, PNG, or WebP; up to 5 MB)</span>
              <div className="mt-2 flex flex-wrap items-center gap-4">
                <img src={form.remove_avatar ? '/person.png' : photoPreview || (form.id ? getOrganizationalMemberAvatarUrl(members.find((item) => item.id === form.id)) : '/person.png')} alt="Avatar preview" className="h-20 w-20 rounded-xl border border-slate-200 bg-slate-50 object-cover" />
                <label className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"><Camera className="h-4 w-4" /> Choose Photo<input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={(event) => { setPhoto(event.target.files?.[0] || null); updateField('remove_avatar', false); }} /></label>
                {form.id && <label className="flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" checked={form.remove_avatar} onChange={(event) => { updateField('remove_avatar', event.target.checked); if (event.target.checked) setPhoto(null); }} className="accent-[#b18a45]" />Remove current photo</label>}
              </div>
            </div>
          </div>
          <div className="flex justify-end gap-2 border-t border-slate-100 pt-4"><button type="button" disabled={saving} onClick={() => setFormOpen(false)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button><button type="submit" disabled={saving} className="rounded-lg bg-[#b18a45] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{saving ? 'Saving…' : 'Save Member'}</button></div>
        </form>
      </Modal>

      <Modal isOpen={Boolean(deleteTarget)} onClose={() => !saving && setDeleteTarget(null)} title="Delete Organizational Member" size="sm">
        <div className="space-y-4"><p className="text-sm text-slate-600">Delete “{deleteTarget?.full_name}”? This will not affect any parishioner accounts or bookings.</p>{error && <FormError>{error}</FormError>}<div className="flex justify-end gap-2"><button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm">Cancel</button><button type="button" disabled={saving} onClick={remove} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{saving ? 'Deleting…' : 'Delete Member'}</button></div></div>
      </Modal>
    </ParishManagementLayout>
  );
}
