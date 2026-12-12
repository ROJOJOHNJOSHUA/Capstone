import { useState } from 'react';

export default function HolidayDate({ date, name, className = 'h-11' }) {
  const [shown, setShown] = useState(false);

  return (
    <span className="relative">
      <button
        type="button"
        aria-disabled="true"
        aria-label={`${date}: ${name}. Unavailable; activate for details.`}
        aria-expanded={shown}
        title={`${name} - unavailable`}
        className={`${className} w-full cursor-not-allowed rounded-xl border border-[#B8962E] bg-[#D4AF37] text-xs font-semibold text-[#332600]`}
        onClick={() => setShown(!shown)}
      >
        {Number(date.slice(-2))}
      </button>
      {shown && (
        <span role="status" className="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-sm rounded-xl border border-[#B8962E] bg-[#D4AF37] p-3 text-center text-sm font-semibold text-[#332600] shadow-lg">
          {name} - unavailable
          <button type="button" className="ml-3 underline" onClick={() => setShown(false)}>Close</button>
        </span>
      )}
    </span>
  );
}

export function HolidayLegend() {
  return <div className="flex items-center gap-1.5"><span className="inline-block h-3.5 w-3.5 rounded border border-[#B8962E] bg-[#D4AF37]" />Holiday</div>;
}
