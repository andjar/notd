// Fields as text: {key:: value} in a note's text is the field; the server reads
// them into an index for queries (server/indexer.php). Every change made here
// is a change to the text, so it is undoable, synced and exported like any
// other edit. No DOM; tested in Node.

const escRe = (s) => String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const CODE_RE = /^(```|~~~)[^\n]*\n[\s\S]*?(?:^\1[ \t]*\r?$|$)|(`+)(?!`)[\s\S]*?(?<!`)\2(?!`)/gm;

/** Replaces fenced code blocks and inline code spans with spaces of equal length (matching server/indexer.php). */
export function stripCode(text) {
  return String(text ?? '').replace(CODE_RE, (m) => ' '.repeat(m.length));
}

/** Applies fn only to parts of text outside fenced code blocks and inline code spans. */
export function mapOutsideCode(text, fn) {
  let out = '';
  let pos = 0;
  for (const m of String(text ?? '').matchAll(CODE_RE)) {
    if (m.index > pos) out += fn(text.slice(pos, m.index));
    out += m[0];
    pos = m.index + m[0].length;
  }
  return out + (pos < text.length ? fn(text.slice(pos)) : '');
}

/** A field's value (outside code), or null when the note has none (or it is empty). */
export function getField(text, key) {
  const m = stripCode(text).match(new RegExp(`\\{${escRe(key)}::\\s*([^}\\n]*)\\}`, 'i'));
  const v = m?.[1].trim() ?? '';
  return v === '' ? null : v;
}

/** Sets a field outside code: replaces it where it is, or adds it at the end of the first line. null removes it. */
export function setField(text, key, value) {
  const re = new RegExp(` ?\\{${escRe(key)}::[^}\\n]*\\}`, 'i');
  if (value === null) {
    let removed = false;
    const out = mapOutsideCode(text, (seg) => {
      if (removed || !re.test(seg)) return seg;
      removed = true;
      return seg.replace(re, '');
    });
    return out.replace(/^ (?=\S)/, '');
  }
  let replaced = false;
  const out = mapOutsideCode(text, (seg) => {
    if (replaced || !re.test(seg)) return seg;
    replaced = true;
    return seg.replace(re, (m) => `${m.startsWith(' ') ? ' ' : ''}{${key}:: ${value}}`);
  });
  if (replaced) return out;
  const nl = text.indexOf('\n');
  const first = (nl < 0 ? text : text.slice(0, nl)).replace(/\s+$/, '');
  return (first ? `${first} {${key}:: ${value}}` : `{${key}:: ${value}}`) + (nl < 0 ? '' : text.slice(nl));
}

/** A value that is a date, or a date and a time: "2026-12-02", "2026-12-02 14:00". */
export const DATE_VALUE = /^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2})?$/;

/** An archived note: one with a non-empty {archived:: <day>} outside code (matches server/indexer.php). */
export function isArchived(text) {
  return getField(text ?? '', 'archived') !== null;
}

/**
 * The field being typed just before the caret, if any: { part: 'key', start, query } after `{` (start is
 * the offset of `{`), or { part: 'value', key, start, query } after `{key::` (start is where the value
 * begins). `{{` (queries, embeds) is not a field.
 */
export function typedField(text, caret) {
  const before = text.slice(0, caret);
  let m = before.match(/(^|[^{])\{([A-Za-z0-9_.-]*)$/);
  if (m) return { part: 'key', start: caret - m[2].length - 1, query: m[2] };
  m = before.match(/(^|[^{])\{([A-Za-z0-9_.-]+)::( ?)([^}\n]*)$/);
  if (m) return { part: 'value', key: m[2].toLowerCase(), start: caret - m[4].length, query: m[4] };
  return null;
}

/** How many letters to add, drop or change to turn a into b (stops counting past 3). */
function distance(a, b) {
  if (Math.abs(a.length - b.length) > 3) return 4;
  let row = [...Array(b.length + 1).keys()];
  for (let i = 1; i <= a.length; i++) {
    const next = [i];
    for (let j = 1; j <= b.length; j++) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    row = next;
  }
  return row[b.length];
}

/**
 * Keys for what is typed after `{`, from the fields in use ([{ key, count, kind }], most used first): those
 * starting with it, then containing it, then near misses ({ ..., near: true }: "deadlnie" → deadline).
 */
export function suggestKeys(fields, query, limit = 8) {
  const q = query.toLowerCase();
  const starts = fields.filter((f) => f.key.startsWith(q));
  const contains = q ? fields.filter((f) => !f.key.startsWith(q) && f.key.includes(q)) : [];
  const near = q.length >= 4 ? fields.filter((f) => !f.key.includes(q) && distance(q, f.key) <= (q.length >= 7 ? 2 : 1)).map((f) => ({ ...f, near: true })) : [];
  return [...starts, ...contains, ...near].slice(0, limit);
}

/** Values for what is typed after `{key::`, from the values in use ([{ value, count }], most used first). */
export function suggestValues(values, query, limit = 8) {
  const q = query.trim().toLowerCase();
  const starts = values.filter((v) => v.value.toLowerCase().startsWith(q) && v.value.toLowerCase() !== q);
  const contains = q ? values.filter((v) => !v.value.toLowerCase().startsWith(q) && v.value.toLowerCase().includes(q)) : [];
  return [...starts, ...contains].slice(0, limit);
}
