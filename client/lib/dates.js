// Dates as people type them, for the date picker (ui/datepicker.js): "fri",
// "tomorrow", "+3", "next mon", "12.12", "12 dec", "2026-12-12", each with an
// optional time ("fri 14:00"). Day before month in 12.12 and 12/12. A date is
// kept as notd writes it in a field: "2026-12-12" or "2026-12-12 14:00".
// No DOM; tested in Node.

const pad = (n) => String(n).padStart(2, '0');

/** A Date as "2026-12-12" in local time. */
export const isoDay = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** The local Date at noon of "2026-12-12" (noon, so adding days never trips over a clock change). */
export const dayDate = (day) => new Date(`${day.slice(0, 10)}T12:00`);

/** "2026-12-12" plus n days (or weeks, 'w', or months, 'm': 31 January plus a month is the last of February). */
export function addDays(day, n, unit = 'd') {
  const d = dayDate(day);
  if (unit === 'm') {
    const want = d.getDate();
    d.setDate(1);
    d.setMonth(d.getMonth() + n);
    d.setDate(Math.min(want, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()));
  } else d.setDate(d.getDate() + n * (unit === 'w' ? 7 : 1));
  return isoDay(d);
}

const WEEKDAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
const valid = (y, m, d) => { const t = new Date(y, m - 1, d); return t.getFullYear() === y && t.getMonth() === m - 1 && t.getDate() === d; };
const year = (y) => (y === undefined ? null : y.length === 2 ? 2000 + Number(y) : Number(y));

/**
 * What a typed date means, from the day `today` ("2026-11-29"): { day: "2026-12-04", time: "14:00" | null },
 * or null when it is not a date.
 */
export function parseDate(input, today) {
  let s = input.trim().toLowerCase().replace(/\s+/g, ' ');
  let time = null;
  const t = s.match(/(?:^| |t)(\d{1,2}):(\d{2})$/);
  if (t && Number(t[1]) < 24 && Number(t[2]) < 60) { time = `${pad(t[1])}:${t[2]}`; s = s.slice(0, t.index).trim(); }
  const day = s === '' && time ? today : dayOf(s, today);
  return day ? { day, time } : null;
}

function dayOf(s, today) {
  if (['today', 'tod', 'now'].includes(s)) return today;
  if (['tomorrow', 'tom', 'tmr'].includes(s)) return addDays(today, 1);
  if (s === 'yesterday') return addDays(today, -1);
  let m = s.match(/^(?:in )?\+?(\d{1,3}) ?(d|w|m|days?|weeks?|months?)?$/);
  if (m && (s.startsWith('+') || m[2] || s.startsWith('in '))) return addDays(today, Number(m[1]), (m[2] ?? 'd')[0]);
  m = s.match(/^(next )?([a-z]{3})[a-z]*$/);
  if (m && WEEKDAYS.includes(m[2])) {
    const ahead = (WEEKDAYS.indexOf(m[2]) - dayDate(today).getDay() + 7) % 7;
    return addDays(today, m[1] ? ahead + 7 : ahead);        // "fri": this coming Friday (today, on a Friday); "next fri": a week after
  }
  if ((m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/))) return ymd(Number(m[1]), Number(m[2]), Number(m[3]));
  if ((m = s.match(/^(\d{1,2})[./](\d{1,2})(?:[./](\d{2}|\d{4}))?\.?$/))) return ymd(year(m[3]) ?? Number(today.slice(0, 4)), Number(m[2]), Number(m[1]));
  m = s.match(/^(\d{1,2})\.? ([a-z]{3})[a-z]*\.?(?: (\d{4}))?$/) ?? s.match(/^([a-z]{3})[a-z]*\.? (\d{1,2})(?:,? (\d{4}))?$/);
  if (m) {
    const [d, mon] = /^\d/.test(m[1]) ? [m[1], m[2]] : [m[2], m[1]];
    if (MONTHS.includes(mon)) return ymd(year(m[3]) ?? Number(today.slice(0, 4)), MONTHS.indexOf(mon) + 1, Number(d));
  }
  return null;
}

const ymd = (y, m, d) => (valid(y, m, d) ? `${y}-${pad(m)}-${pad(d)}` : null);

/** The field value for a day and an optional time: "2026-12-04" or "2026-12-04 14:00". */
export const dateValue = ({ day, time }) => (time ? `${day} ${time}` : day);
