import { useEffect, useState } from 'react';
import { getPublicParishInfo } from '../services/api';

const DAY_ORDER = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

function parseDays(value) {
  try {
    const days = Array.isArray(value) ? value : JSON.parse(value || '[]');
    return Array.isArray(days) ? days : [];
  } catch {
    return [];
  }
}

function formatTime(value) {
  if (!value) return '';
  const [hours, minutes] = value.slice(0, 5).split(':').map(Number);
  return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours >= 12 ? 'PM' : 'AM'}`;
}

function formatScheduleRow(schedule) {
  const start = formatTime(schedule.start_time);
  const end = formatTime(schedule.end_time);
  if (start === end) return start;
  const interval = Number(schedule.slot_interval_minutes);
  return `${start}–${end}${interval > 0 ? `, every ${interval} minutes` : ''}`;
}

export function formatParishScheduleText(schedules, serviceType) {
  const serviceSchedules = schedules.filter((item) => item.service_type === serviceType);
  if (!serviceSchedules.length) return 'No schedule is currently configured.';
  const lines = [];
  serviceSchedules.forEach((item) => {
    const time = formatScheduleRow(item);
    if (item.schedule_type === 'specific_date') {
      lines.push(`${item.specific_date}: ${time}`);
      return;
    }
    const days = parseDays(item.days_of_week);
    const dayLabel = DAY_ORDER.filter((day) => days.includes(day)).join(', ');
    if (dayLabel) lines.push(`${dayLabel}: ${time}`);
  });
  return lines.join('\n') || 'No schedule is currently configured.';
}

export default function useParishSchedules() {
  const [schedules, setSchedules] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    getPublicParishInfo()
      .then((response) => setSchedules(response.data.schedules || []))
      .catch((loadError) => setError(loadError.message || 'Parish schedule information could not be loaded.'))
      .finally(() => setLoading(false));
  }, []);

  const getScheduleText = (serviceType) => {
    return formatParishScheduleText(schedules, serviceType);
  };

  return { getScheduleText, loading, error };
}
