// Meeting notes from an event: what an event note says (lib/calendar.php writes
// them; any note with {event:: …} is one), the template's placeholders filled
// in from it, and which of a day's meetings is "now". No DOM; tested in Node.
//
// The template is the page notd/templates/Meeting notes (made from DEFAULT the
// first time). Besides the usual placeholders ({{date}}, {{weekday}}, {{time}},
// {{cursor}} …, here on the meeting's day and time), it can hold:
//
//   {{event}}           a reference to the event's note: ((id)), shown as its title, linking back
//   {{event.title}}     Budget review, Q1
//   {{event.time}}      10:00–11:00 (or "all day")
//   {{event.date}}      2026-12-07
//   {{event.location}}  Room 2
//   {{event.with}}      Kari Nordmann, Ola Nordmann (and the organiser)
//   {{event.link}}      the address to join it online
//
// A template block whose {{event.…}} placeholders are all empty is left out
// ("With {{event.with}}" for a meeting with nobody else in it), with what is under it.

import { getField } from '../../../client/lib/fields.js';
import { fill, CURSOR } from '../../../client/lib/placeholders.js';

export const TEMPLATE = 'notd/templates/Meeting notes';

/** What the template starts as: a tree of { text, children }. */
export const DEFAULT = [
  { text: 'Meeting notes: {{event}}', children: [
    { text: 'With {{event.with}}', children: [] },
    { text: '{{cursor}}', children: [] },
  ] },
];

const UUID = /\(\(([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\)\)/gi;

/** The ids of the notes a text refers to with ((id)). */
export const refsIn = (text) => [...String(text ?? '').matchAll(UUID)].map((m) => m[1].toLowerCase());

/** What an event note says, or null when it has no {event:: date}. */
export function eventOf(text) {
  const when = getField(text, 'event')?.match(/^(\d{4}-\d{2}-\d{2})(?: (\d{2}:\d{2}))?/);
  if (!when) return null;
  const lines = String(text).split('\n');
  const title = lines[0].replace(/\{[A-Za-z0-9_.-]+::[^}\n]*\}/g, '').replace(/^(Cancelled|Event): /, '').trim();
  const ends = getField(text, 'ends') ?? '';
  const endTime = /^\d{2}:\d{2}$/.test(ends) ? ends : '';        // ends the same day; a date means a later one
  const people = lines.map((l) => l.match(/^(?:With (.+?)(?: and \d+ more)?(?: \(organiser: (.+?)\))?|Organiser: (.+?))(?: · \[Join online\]\(.*\))?$/)).find(Boolean);
  const join = lines.map((l) => l.match(/\[Join online\]\((https?:[^)\s]+)\)/)?.[1]).find(Boolean) ?? '';
  return {
    title,
    date: when[1],
    time: when[2] ?? '',
    end: endTime,
    location: getField(text, 'location') ?? '',
    with: people ? [people[1], people[2] ?? people[3]].filter(Boolean).join(', ') : '',
    link: join,
  };
}

/** A template block's text with the event's placeholders, then the usual ones, filled in. */
export function fillEvent(text, ev, id, page = ev.date) {
  const values = {
    '': `((${id}))`, title: ev.title, date: ev.date, location: ev.location, with: ev.with, link: ev.link,
    time: ev.time ? (ev.end ? `${ev.time}–${ev.end}` : ev.time) : 'all day',
  };
  const [y, m, d] = ev.date.split('-').map(Number);
  const [h, mi] = (ev.time || '00:00').split(':').map(Number);
  return fill(String(text).replace(/\{\{event(?:\.(title|time|date|location|with|link))?\}\}/g, (_, k) => values[k ?? '']), { page, now: new Date(y, m - 1, d, h, mi) });
}

/** Whether a template block is left out: it has event placeholders, and every one of them is empty. */
function empty(text, ev) {
  const used = [...String(text).matchAll(/\{\{event\.(location|with|link)\}\}/g)].map((m) => m[1]);
  return used.length > 0 && used.every((k) => !ev[k]) && !/\{\{event(?:\.(?:title|time|date))?\}\}/.test(text);
}

/**
 * The template, filled in for an event: a tree of { text, collapsed, children }, and where the caret goes
 * (the path of indexes to its block and the place in its text), or null.
 */
export function meetingNotes(template, ev, id, page) {
  let caret = null;
  const walk = (blocks, path) => blocks.filter((b) => !empty(b.text, ev)).map((b, i) => {
    const t = fillEvent(b.text, ev, id, page);
    const at = t.indexOf(CURSOR);
    if (at >= 0 && !caret) caret = { path: [...path, i], at };
    return { text: t.split(CURSOR).join(''), collapsed: !!b.collapsed, children: walk(b.children ?? [], [...path, i]) };
  });
  return { blocks: walk(template, []), caret };
}

/** A page's blocks (as GET /page gives them: flat, with parent) as a tree of { text, collapsed, children }. */
export function treeOf(page, blocks) {
  const kids = new Map();
  for (const b of blocks) {
    if (!kids.has(b.parent)) kids.set(b.parent, []);
    kids.get(b.parent).push(b);
  }
  const walk = (parent) => (kids.get(parent) ?? []).map((b) => ({ text: b.text, collapsed: b.collapsed, children: walk(b.id) }));
  return walk(page.id);
}

/**
 * Which of a day's events (notes, sorted by time) meeting notes are for: on today, the one going on at `now`
 * (the latest to have started, if two overlap), else the next to start, else the last; on another day, the first.
 */
export function pickEvent(nodes, now = new Date(), today = isoDay(now)) {
  const timed = nodes.map((n) => ({ n, ev: eventOf(n.text) })).filter((x) => x.ev && x.ev.time && !/^Cancelled: /.test(x.n.text));
  if (!timed.length) return null;
  if (timed[0].ev.date !== today) return timed[0].n;
  const clock = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
  const going = timed.filter((x) => x.ev.time <= clock && clock < (x.ev.end || x.ev.time));
  if (going.length) return going[going.length - 1].n;
  return (timed.find((x) => x.ev.time > clock) ?? timed[timed.length - 1]).n;
}

export function isoDay(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** The day after an ISO day. */
export function nextDay(day) {
  const [y, m, d] = day.split('-').map(Number);
  return isoDay(new Date(y, m - 1, d + 1));
}
