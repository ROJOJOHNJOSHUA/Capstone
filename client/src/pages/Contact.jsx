import { useEffect, useState } from 'react';
import Footer from '../components/footer/Footer';
import LoginModal from '../components/forms/LoginModal';
import Navbar from '../components/navbar/Navbar';
import { getPublicParishInfo } from '../services/api';
import { PARISH_LOCATION } from '../utils/constants';

const MAPS_URL = 'https://www.google.com/maps?q=Holy%20Family%20Parish%20Putiao%20Pilar%20Sorsogon';
const MANILA_TIME_ZONE = 'Asia/Manila';

function getManilaNow(date = new Date()) {
  const dateParts = new Intl.DateTimeFormat('en-CA', {
    timeZone: MANILA_TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(date);
  const dateValues = Object.fromEntries(dateParts.map(({ type, value }) => [type, value]));
  const timeParts = new Intl.DateTimeFormat('en-GB', {
    timeZone: MANILA_TIME_ZONE,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(date);
  const timeValues = Object.fromEntries(timeParts.map(({ type, value }) => [type, value]));
  const hour = Number(timeValues.hour);
  const minute = Number(timeValues.minute);

  return {
    date: `${dateValues.year}-${dateValues.month}-${dateValues.day}`,
    day: new Intl.DateTimeFormat('en-US', { timeZone: MANILA_TIME_ZONE, weekday: 'long' }).format(date),
    dateLabel: new Intl.DateTimeFormat('en-US', {
      timeZone: MANILA_TIME_ZONE,
      weekday: 'long',
      month: 'long',
      day: 'numeric',
      year: 'numeric',
    }).format(date),
    timeLabel: new Intl.DateTimeFormat('en-US', {
      timeZone: MANILA_TIME_ZONE,
      hour: 'numeric',
      minute: '2-digit',
    }).format(date),
    minutes: hour * 60 + minute,
  };
}

function parseScheduleDays(value) {
  try {
    const days = Array.isArray(value) ? value : JSON.parse(value || '[]');
    return Array.isArray(days) ? days : [];
  } catch {
    return [];
  }
}

function formatScheduleTime(value) {
  if (!value) return '';
  const [hours, minutes] = value.slice(0, 5).split(':').map(Number);
  return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours >= 12 ? 'PM' : 'AM'}`;
}

function getTodayOfficeSchedule(schedules, now) {
  const todaySchedules = schedules.filter((schedule) => (
    schedule.service_type === 'Office Hours'
    && (schedule.schedule_type === 'specific_date'
      ? schedule.specific_date === now.date
      : parseScheduleDays(schedule.days_of_week).includes(now.day))
  ));
  if (!todaySchedules.length) {
    return { hours: 'No office hours are scheduled today.', status: 'Closed today' };
  }

  const segments = todaySchedules
    .map((schedule) => {
      const [startHour, startMinute] = String(schedule.start_time || '').slice(0, 5).split(':').map(Number);
      const [endHour, endMinute] = String(schedule.end_time || '').slice(0, 5).split(':').map(Number);
      return {
        start: startHour * 60 + startMinute,
        end: endHour * 60 + endMinute,
      };
    })
    .filter(({ start, end }) => Number.isFinite(start) && Number.isFinite(end));
  const hours = todaySchedules.map((schedule) => {
    const start = formatScheduleTime(schedule.start_time);
    const end = formatScheduleTime(schedule.end_time);
    const interval = Number(schedule.slot_interval_minutes);
    if (start === end) return start;
    return `${start}–${end}${interval > 0 ? `, every ${interval} minutes` : ''}`;
  }).join('\n');

  const activeSegments = segments.filter(({ start, end }) => start < end && now.minutes >= start && now.minutes < end);
  if (activeSegments.length) {
    const closeMinute = Math.max(...activeSegments.map(({ end }) => end));
    const closeTime = `${String(Math.floor(closeMinute / 60)).padStart(2, '0')}:${String(closeMinute % 60).padStart(2, '0')}`;
    return { hours, status: `Open now · closes at ${formatScheduleTime(closeTime)}` };
  }

  const scheduledEvents = segments.filter(({ start, end }) => start === end);
  if (scheduledEvents.length && scheduledEvents.length === segments.length) {
    return { hours, status: `Scheduled today at ${todaySchedules.map((schedule) => formatScheduleTime(schedule.start_time)).join(', ')}` };
  }

  const upcoming = segments
    .filter(({ start, end }) => start < end && start > now.minutes)
    .sort((left, right) => left.start - right.start)[0];
  if (upcoming) {
    const openedEarlier = segments.some(({ start, end }) => start < end && end <= now.minutes);
    const openingTime = formatScheduleTime(`${String(Math.floor(upcoming.start / 60)).padStart(2, '0')}:${String(upcoming.start % 60).padStart(2, '0')}`);
    return { hours, status: `${openedEarlier ? 'Opens again' : 'Opens'} at ${openingTime}` };
  }

  return { hours, status: 'Closed for today' };
}

export default function Contact() {
  const [loginOpen, setLoginOpen] = useState(false);
  const [officeSchedules, setOfficeSchedules] = useState([]);
  const [officeScheduleLoading, setOfficeScheduleLoading] = useState(true);
  const [manilaNow, setManilaNow] = useState(() => getManilaNow());
  const [contactError, setContactError] = useState('');

  useEffect(() => {
    getPublicParishInfo()
      .then((response) => {
        setOfficeSchedules(response.data.schedules || []);
      })
      .catch((error) => setContactError(error.message || 'Parish office schedule information could not be loaded.'))
      .finally(() => setOfficeScheduleLoading(false));
  }, []);

  useEffect(() => {
    let timer;
    const updateAtNextMinute = () => {
      setManilaNow(getManilaNow());
      timer = window.setTimeout(updateAtNextMinute, 60_000 - (Date.now() % 60_000));
    };
    timer = window.setTimeout(updateAtNextMinute, 60_000 - (Date.now() % 60_000));
    return () => window.clearTimeout(timer);
  }, []);

  const todayOfficeSchedule = getTodayOfficeSchedule(officeSchedules, manilaNow);

  return (
    <div className="min-h-screen bg-[#faf8f1] text-[#4e555a]">
      <Navbar />
      <main>

        <section className="site-container px-4 py-7 sm:px-6 md:py-10 lg:px-8">
          <div className="grid items-stretch gap-5 lg:grid-cols-[0.95fr_1.05fr]">
            <article className="flex min-h-[390px] flex-col justify-center rounded-xl border border-[#e6ddcf] bg-white px-5 py-4 shadow-sm sm:px-6">
                <div className="divide-y divide-[#eee5d6]"><div className="flex gap-3 pb-4"><span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-[#d7b57a] text-xs text-[#b18a45]">@</span><div><h2 className="font-display text-base text-[#273746]">Parish Contact</h2><p className="mt-1 text-[11px] leading-relaxed text-[#6e7274]"><a href="https://www.facebook.com/holyfamilyparishputiao" target="_blank" rel="noopener noreferrer" className="hover:text-[#a6813f]">FB Pages: Holy Family Parish</a><br /><span>Email: hfpputiao1916@gmail.com</span><br /><a href="tel:09194567890" className="hover:text-[#a6813f]">Contact No. : 09194567890</a></p></div></div><div className="flex gap-3 py-4"><span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-[#d7b57a] text-xs text-[#b18a45]">⌖</span>
                <div><h2 className="font-display text-base text-[#273746]">Parish Office</h2><p className="mt-1 text-[11px] leading-relaxed text-[#6e7274]">{PARISH_LOCATION.name}<br />{PARISH_LOCATION.address}</p><a href={MAPS_URL} target="_blank" rel="noopener noreferrer" className="mt-1 inline-flex text-[10px] font-semibold text-[#a6813f]">Get directions →</a></div></div>
                <div className="flex gap-3 py-4"><span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-[#d7b57a] text-xs text-[#b18a45]">◷</span>
                <div><h2 className="font-display text-base text-[#273746]">Church Schedule</h2><p className="mt-1 text-[11px] leading-relaxed text-[#6e7274]">{manilaNow.dateLabel}<br />Current time: {manilaNow.timeLabel} PHT</p><p className="mt-1 whitespace-pre-line text-[11px] leading-relaxed text-[#6e7274]">{officeScheduleLoading ? 'Loading today’s schedule…' : todayOfficeSchedule.hours}</p>{!officeScheduleLoading && <p className="mt-1 text-[11px] font-semibold text-[#a6813f]" aria-live="polite">{todayOfficeSchedule.status}</p>}</div></div>
                <div className="flex gap-3 pt-4"><span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-[#d7b57a] text-xs text-[#b18a45]">▣</span><div><h2 className="font-display text-base text-[#273746]">Online Services</h2><p className="mt-1 text-[11px] leading-relaxed text-[#6e7274]">Baptism, wedding, funeral, and Mass reservations.</p><button type="button" onClick={() => setLoginOpen(true)} className="mt-1 inline-flex text-[10px] font-semibold text-[#a6813f]">Book or manage online →</button></div></div></div></article>
            <div className="flex min-h-[390px] flex-col overflow-hidden rounded-xl border border-[#e6ddcf] bg-white shadow-sm"><div className="min-h-56 flex-1 bg-[#e9dfcd] sm:min-h-64"><iframe title="Holy Family Parish Location Map" src={`${MAPS_URL}&output=embed`} className="h-full min-h-56 w-full border-0 grayscale-[10%] sm:min-h-64" loading="lazy" referrerPolicy="no-referrer-when-downgrade" allowFullScreen /></div></div>
          </div>
          {contactError && <p role="alert" className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{contactError}</p>}
        </section>
      </main>
      <Footer />
      <LoginModal isOpen={loginOpen} onClose={() => setLoginOpen(false)} from="/reservations" />
    </div>
  );
}
