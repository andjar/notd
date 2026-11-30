// Whether pasted text is a raw e-mail message (the source Gmail shows under
// "Show original"), and not ordinary text that happens to start with "From:":
// it must open with a block of headers that has a sender and something only a
// sent message has (a Message-ID, Received or Date header), then a blank line.
// No DOM; tested in Node.

export function looksLikeMail(text) {
  const t = String(text ?? '').replace(/^\uFEFF/, '');
  const end = t.search(/\r?\n\r?\n/);
  if (end < 0) return false;
  const lines = t.slice(0, end).split(/\r?\n/);
  if (!/^[A-Za-z0-9-]+:/.test(lines[0])) return false;
  const headers = new Map();
  let last = null;
  for (const line of lines) {
    if (/^[ \t]/.test(line)) {                               // a folded header's next line
      if (last) headers.set(last, headers.get(last) + ' ' + line.trim());
      continue;
    }
    const m = /^([A-Za-z0-9-]+):[ \t]*(.*)$/.exec(line);
    if (!m) return false;                                    // not a header block after all
    last = m[1].toLowerCase();
    headers.set(last, m[2]);
  }
  if (headers.size < 3 || !headers.has('from')) return false;
  const from = headers.get('from');
  if (!/@|<[^>]+>/.test(from)) return false;                 // From: must look like an address, not "From: Alice"
  if (headers.has('message-id') || headers.has('received')) return true;
  return headers.has('date') && /\b\d{4}\b/.test(headers.get('date'));
}
