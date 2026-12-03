// Addresses: #/page/<title> shows a page; an empty fragment shows today's journal.
// #/page/<title>/<block id> also scrolls to (and later zooms into) a block.

/** Today as YYYY-MM-DD in local time: the title of today's journal page. */
export function today(d = new Date()) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** The route in the address: { title, block, journal } (journal: the journal of all days, not one page). */
export function route(hash = location.hash) {
  const m = hash.match(/^#\/page\/([^/]+)(?:\/([0-9a-fA-F-]{36}))?$/);
  if (!m) return { title: today(), block: null, journal: true };
  let title;
  try { title = decodeURIComponent(m[1]); } catch { title = m[1]; }
  return { title, block: m[2] ? m[2].toLowerCase() : null, journal: false };
}

export function pageLink(title, block = null) {
  return '#/page/' + encodeURIComponent(title) + (block ? '/' + block : '');
}

export function isJournal(title) {
  const m = String(title ?? '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!m) return false;
  const y = Number(m[1]), mo = Number(m[2]), d = Number(m[3]);
  const dt = new Date(y, mo - 1, d);
  dt.setFullYear(y);
  return dt.getFullYear() === y && dt.getMonth() === mo - 1 && dt.getDate() === d;
}

/** How a page's title is shown: journal days stay compact ISO (2026-12-03), any other title as it is. */
export function dayLabel(title) {
  return String(title ?? '');
}

/** Subtle weekday subtitle for a journal date ("Thursday" or short "Thu"), empty for other pages. */
export function dayWeekday(title, { short = false } = {}) {
  if (!isJournal(title)) return '';
  const d = new Date(title + 'T12:00');
  if (Number.isNaN(d.getTime())) return '';
  return d.toLocaleDateString(undefined, { weekday: short ? 'short' : 'long' });
}
