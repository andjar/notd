// What a task is, as text: a block that starts with a keyword. Every change a
// click or a key makes is a change to the block's text, so it is undoable,
// synced and exported like any other edit. No DOM; tested in Node.

import { getField, setField } from '../../../client/lib/fields.js';

export { getField, setField } from '../../../client/lib/fields.js';   // core's, kept here for the plugins that import them from tasks

export const KEYWORDS = ['TODO', 'DOING', 'WAITING', 'DONE', 'CANCELLED'];
export const OPEN = ['TODO', 'DOING', 'WAITING'];
export const LEAD = /^(TODO|DOING|WAITING|DONE|CANCELLED) /;
const HEAD = /^(#{1,3} )/;

export function keyword(text) {
  return text.replace(HEAD, '').match(LEAD)?.[1] ?? null;
}

/** "2026-11-25 14:05" in local time. */
export function stamp(d = new Date()) {
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** The text with a new keyword (null: no keyword), keeping the times right: DOING sets start, DONE sets done. */
export function setKeyword(text, next, now = new Date()) {
  const head = text.match(HEAD)?.[1] ?? '';
  let body = text.slice(head.length).replace(LEAD, '');
  if (next === 'DOING' && !getField(body, 'start')) body = setField(body, 'start', stamp(now));
  if (next === 'DONE') body = setField(body, 'done', stamp(now));
  else body = setField(body, 'done', null);
  return head + (next ? (body ? `${next} ${body}` : `${next} `) : body);
}

/** The checkbox: open tasks become DONE; DONE and CANCELLED become TODO again. */
export function toggle(text, now) {
  const k = keyword(text);
  return setKeyword(text, OPEN.includes(k) ? 'DONE' : 'TODO', now);
}

/** Ctrl/Cmd+Enter: no keyword → TODO → DONE → no keyword. */
export function cycle(text, now) {
  const k = keyword(text);
  return setKeyword(text, k === null ? 'TODO' : OPEN.includes(k) ? 'DONE' : null, now);
}

/** Clicking the keyword: TODO → DOING → WAITING → TODO (DONE and CANCELLED stay). */
export function nextState(text, now) {
  const k = keyword(text);
  const order = { TODO: 'DOING', DOING: 'WAITING', WAITING: 'TODO' };
  return order[k] ? setKeyword(text, order[k], now) : text;
}
