import { useEffect, useState } from 'react';
import { getPriestContact, savePriestContact } from '../../services/api';
import ParishManagementLayout, { FormError, FormMessage } from './ParishManagementLayout';

export default function PriestContact() {
  const [contactNumber, setContactNumber] = useState('');
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const load = async () => {
    setLoading(true);
    setError('');
    try {
      const response = await getPriestContact();
      setContactNumber(response.data.contact?.contact_number || '');
    } catch (loadError) {
      setError(loadError.message || 'Unable to load the priest contact number.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { load(); }, []);

  const submit = async (event) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    setMessage('');
    try {
      const response = await savePriestContact({ contact_number: contactNumber.trim() });
      setContactNumber(response.data.contact?.contact_number || '');
      setMessage('Priest contact number updated.');
    } catch (saveError) {
      const errors = saveError?.errors;
      setError(errors && typeof errors === 'object'
        ? Object.values(errors).filter(Boolean).join(' ')
        : saveError.message || 'Unable to save the priest contact number.');
    } finally {
      setSaving(false);
    }
  };

  return (
    <ParishManagementLayout hideHeader>
      {message && <FormMessage>{message}</FormMessage>}
      {error && <FormError>{error}</FormError>}
      {loading ? (
        <div className="rounded-xl border border-[#e6ddcf] bg-white p-8 text-center text-sm text-slate-500">Loading priest contact number…</div>
      ) : (
        <form onSubmit={submit} className="space-y-5 rounded-xl border border-[#e6ddcf] bg-white p-5 shadow-sm sm:p-7">
          <section>
            <h2 className="font-display text-lg font-semibold text-[#273746]">Priest Contact Number</h2>
            <label className="mt-4 block max-w-lg">
              <input
                type="tel"
                maxLength={20}
                value={contactNumber}
                onChange={(event) => setContactNumber(event.target.value)}
                placeholder="09XXXXXXXXX"
                autoComplete="tel"
                aria-label="Priest contact number"
                className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
              />
            </label>
          </section>
          <div className="flex justify-end border-t border-slate-100 pt-4">
            <button type="submit" disabled={saving} className="rounded-lg bg-[#b18a45] px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">
              {saving ? 'Saving…' : 'Save Contact Number'}
            </button>
          </div>
        </form>
      )}
    </ParishManagementLayout>
  );
}
