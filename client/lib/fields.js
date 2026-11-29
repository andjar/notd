// Fields as text: {key:: value} in a note's text is the field; the server reads
// them into an index for queries (server/indexer.php). Every change made here
// is a change to the text, so it is undoable, synced and exported like any
// other edit. No DOM; tested in Node.

/** A field's value, or null when the note has none. */
export function getField(text, key) {
  return text.match(new RegExp(`\\{${key}::\\s*([^}\\n]*)\\}`, 'i'))?.[1].trim() ?? null;
}

/** Sets a field: replaces it where it is, or adds it at the end of the first line. null removes it. */
export function setField(text, key, value) {
  const re = new RegExp(` ?\\{${key}::[^}\\n]*\\}`, 'i');
  if (value === null) return text.replace(re, '');
  if (re.test(text)) return text.replace(re, (m) => `${m.startsWith(' ') ? ' ' : ''}{${key}:: ${value}}`);
  const nl = text.indexOf('\n');
  const first = nl < 0 ? text : text.slice(0, nl);
  return `${first.replace(/\s+$/, '')} {${key}:: ${value}}` + (nl < 0 ? '' : text.slice(nl));
}

/** A value that is a date, or a date and a time: "2026-12-02", "2026-12-02 14:00". */
export const DATE_VALUE = /^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2})?$/;

/** An archived note: one with {archived:: <the day it was archived>}. It stays where it is, and is not shown. */
export function isArchived(text) {
  return /\{archived::[^}\n]*\}/i.test(text ?? '');
}
