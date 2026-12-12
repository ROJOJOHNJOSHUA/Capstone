import { useEffect, useState } from 'react';
import DashboardLayout from '../../components/layout/DashboardLayout';
import LoadingSpinner from '../../components/forms/LoadingSpinner';
import Modal from '../../components/forms/Modal';
import StatusBadge from '../../components/cards/StatusBadge';
import { getCertificateRequests, updateCertificateRequest } from '../../services/api';

const FILTERS = ['All', 'Pending', 'Approved', 'Completed', 'Cancelled'];

function formatDate(value) {
  if (!value) return '';
  const [year, month, day] = String(value).slice(0, 10).split('-').map(Number);
  return new Date(year, month - 1, day).toLocaleDateString(undefined, {
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  });
}

export default function AdminCertificateRequests() {
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [filter, setFilter] = useState('All');
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState(null);
  const [remarks, setRemarks] = useState('');
  const [actionLoading, setActionLoading] = useState(false);

  const load = (silent = false) => {
    if (!silent) setLoading(true);
    return getCertificateRequests()
      .then((response) => setItems(response.data.requests || []))
      .catch((loadError) => {
        setError(loadError.message || 'Unable to load certificate requests.');
        if (!silent) setItems([]);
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

  const filtered = items
    .filter((item) => filter === 'All' || item.status === filter)
    .filter((item) => {
      const query = search.trim().toLowerCase();
      if (!query) return true;
      return [item.reference_number, item.fullname, item.account_fullname, item.email, item.phone, item.certificate_type, item.claiming_date]
        .map((value) => String(value || '').toLowerCase())
        .join(' ')
        .includes(query);
    });

  const updateStatus = async (status) => {
    if (!selected) return;
    if (status === 'Cancelled' && !remarks.trim()) {
      setError('Please provide a cancellation reason.');
      return;
    }
    setActionLoading(true);
    setError('');
    try {
      await updateCertificateRequest({ id: selected.id, status, remarks });
      setSelected(null);
      setRemarks('');
      await load(true);
    } catch (updateError) {
      setError(updateError.message || 'Unable to update certificate request.');
    } finally {
      setActionLoading(false);
    }
  };

  if (loading) return <DashboardLayout><LoadingSpinner /></DashboardLayout>;

  return (
    <DashboardLayout>
      <div className="space-y-5">
        {error && <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</div>}
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-[11px] font-semibold uppercase tracking-[0.22em] text-[#b18a45]">Administration</p>
            <h1 className="mt-1 font-display text-2xl text-[#273746]">Certificate Requests</h1>
          </div>
          <input
            className="input-field sm:w-72"
            placeholder="Search requests..."
            value={search}
            onChange={(event) => setSearch(event.target.value)}
          />
        </div>
        <div className="flex flex-wrap gap-2">
          {FILTERS.map((item) => (
            <button key={item} type="button" onClick={() => setFilter(item)} className={`rounded-full px-4 py-2 text-xs font-semibold ${filter === item ? 'bg-[#b18a45] text-white' : 'border border-[#e7dfd2] bg-white text-[#58616a] hover:bg-[#faf5e9]'}`}>
              {item}
            </button>
          ))}
        </div>

        <section className="overflow-hidden rounded-2xl border border-[#e7dfd2] bg-[#fffdf8] shadow-sm">
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="bg-[#f8f4ec] text-[10px] uppercase tracking-[0.12em] text-[#7a7d7f]">
                <tr>
                  <th className="px-4 py-3">Reference</th>
                  <th className="px-4 py-3">Parishioner</th>
                  <th className="px-4 py-3">Certificate</th>
                  <th className="px-4 py-3">Claiming Date</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3"></th>
                </tr>
              </thead>
              <tbody>
                {filtered.map((item) => (
                  <tr key={item.id} className="border-t border-[#eee7db]">
                    <td className="px-4 py-3 font-semibold text-[#273746]">{item.reference_number}</td>
                    <td className="px-4 py-3"><strong className="block">{item.fullname || item.account_fullname}</strong><span className="text-xs text-[#7a7d7f]">{item.email}</span></td>
                    <td className="px-4 py-3">{item.certificate_type}</td>
                    <td className="px-4 py-3">{formatDate(item.claiming_date)}</td>
                    <td className="px-4 py-3"><StatusBadge status={item.status} /></td>
                    <td className="px-4 py-3"><button type="button" onClick={() => { setSelected(item); setRemarks(item.remarks || ''); }} className="rounded-full border border-[#d8ccb9] px-3 py-1.5 text-xs font-semibold">View</button></td>
                  </tr>
                ))}
                {!filtered.length && <tr><td colSpan="6" className="px-4 py-10 text-center text-[#7a7d7f]">No certificate requests found.</td></tr>}
              </tbody>
            </table>
          </div>
        </section>
      </div>

      <Modal isOpen={!!selected} onClose={() => setSelected(null)} title="Certificate Request" size="md">
        {selected && (
          <div className="space-y-4 text-sm text-slate-700">
            <div className="rounded-xl bg-slate-50 p-4">
              <p className="text-lg font-semibold text-[#0f2337]">{selected.reference_number}</p>
              <StatusBadge status={selected.status} />
            </div>
            <p><strong>Parishioner:</strong> {selected.fullname || selected.account_fullname}</p>
            <p><strong>Email:</strong> {selected.email}</p>
            <p><strong>Contact Number:</strong> {selected.phone || selected.account_phone}</p>
            <p><strong>Address:</strong> {selected.address || 'Not provided'}</p>
            <p><strong>Certificate Type:</strong> {selected.certificate_type}</p>
            <p><strong>Claiming Date:</strong> {formatDate(selected.claiming_date)}</p>
            <p><strong>Date Submitted:</strong> {formatDate(selected.created_at)}</p>
            {selected.status === 'Approved' && (
              <>
                <button type="button" disabled={actionLoading} onClick={() => updateStatus('Completed')} className="mr-2 rounded-full bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">Mark Completed</button>
                <label className="mt-4 block text-xs font-semibold uppercase text-slate-600">Cancellation Reason
                  <textarea className="input-field mt-1 min-h-24" value={remarks} onChange={(event) => setRemarks(event.target.value)} />
                </label>
                <button type="button" disabled={actionLoading} onClick={() => updateStatus('Cancelled')} className="mt-2 rounded-full bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">Cancel Request</button>
              </>
            )}
            {selected.remarks && <p><strong>Remarks:</strong> {selected.remarks}</p>}
          </div>
        )}
      </Modal>
    </DashboardLayout>
  );
}
