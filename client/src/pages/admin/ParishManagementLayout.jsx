import DashboardLayout from '../../components/layout/DashboardLayout';

export default function ParishManagementLayout({ title, description, children, hideHeader = false }) {
  return (
    <DashboardLayout>
      <section className="space-y-5">
        {!hideHeader && (
          <header className="rounded-2xl border border-[#e6ddcf] bg-white px-5 py-5 shadow-sm sm:px-7">
            <p className="text-[10px] font-semibold uppercase tracking-[0.24em] text-[#b18a45]">Parish Management</p>
            <h1 className="mt-1 font-display text-2xl font-semibold text-[#273746] sm:text-3xl">{title}</h1>
            <p className="mt-2 max-w-3xl text-sm leading-6 text-[#6e7274]">{description}</p>
          </header>
        )}
        {children}
      </section>
    </DashboardLayout>
  );
}

export function AffectedBookings({ bookings, acknowledged, onAcknowledge }) {
  if (!bookings?.length) return null;
  return (
    <section className="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950" role="alert">
      <div>
        <h3 className="font-semibold">Existing bookings may be affected</h3>
        <p className="mt-1 text-sm">Review the listed reservations, appointments and certificate requests. They will not be cancelled or changed automatically.</p>
      </div>
      <div className="max-h-64 overflow-auto rounded-lg border border-amber-200 bg-white">
        <table className="min-w-full text-left text-xs">
          <thead className="sticky top-0 bg-amber-100 text-amber-950">
            <tr>
              {['ID', 'Parishioner', 'Service / Purpose', 'Date & Time', 'Status'].map((label) => <th key={label} className="px-3 py-2 font-semibold">{label}</th>)}
            </tr>
          </thead>
          <tbody>
            {bookings.map((booking) => (
              <tr key={booking.booking_key} className="border-t border-amber-100">
                <td className="whitespace-nowrap px-3 py-2 font-semibold">{booking.display_id}</td>
                <td className="px-3 py-2">{booking.parishioner_name}</td>
                <td className="px-3 py-2">{booking.purpose || booking.service_type}</td>
                <td className="whitespace-nowrap px-3 py-2">{booking.date} {booking.time?.slice(0, 5)}</td>
                <td className="whitespace-nowrap px-3 py-2">{booking.status}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <label className="flex items-start gap-2 text-sm font-medium">
        <input type="checkbox" checked={acknowledged} onChange={(event) => onAcknowledge(event.target.checked)} className="mt-1 accent-[#b18a45]" />
        <span>I have reviewed these bookings and acknowledge that the parish schedule change may affect them.</span>
      </label>
    </section>
  );
}

export function FormError({ children }) {
  if (!children) return null;
  return <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{children}</div>;
}

export function FormMessage({ children }) {
  if (!children) return null;
  return <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{children}</div>;
}
