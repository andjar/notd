// The capture plugin's plain parts: reading a capture from the address, and the bookmarklet.
//
// A capture arrives as an address on this notd (the fragment, so it never reaches the
// server's log): #/capture?url=…&title=…&text=…  plus &back=1 to go back to the page after
// saving, and &to=inbox|today to choose where it goes without asking.

/** The capture in a fragment, or null: { url, title, text, back, to }. */
export function readCapture(hash) {
  const m = String(hash ?? '').match(/^#\/capture(?:\?(.*))?$/s);
  if (!m) return null;
  const q = new URLSearchParams(m[1] ?? '');
  let url = (q.get('url') ?? '').trim();
  let text = (q.get('text') ?? '').trim();
  const title = (q.get('title') ?? '').trim();
  if (!url) {                       // a phone's share sheet often puts the address in the text
    const found = firstUrl(text);
    if (found) {
      url = found;
      text = text.replace(found, '').trim();
    }
  }
  if (text && text === title) text = '';
  const to = ['inbox', 'today'].includes(q.get('to')) ? q.get('to') : null;
  return { url, title, text, back: q.get('back') === '1', to };
}

/** The first http(s) address in a text, without trailing punctuation. */
export function firstUrl(text) {
  const m = String(text ?? '').match(/https?:\/\/[^\s<>"]+/i);
  return m ? m[0].replace(/[.,;:!?)\]]+$/, '') : '';
}

/** Today as YYYY-MM-DD on this device's clock, the title of today's journal page. */
export function localDay(d = new Date()) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** The address a capture is sent to, for a phone shortcut or a test: base is this notd's address. */
export function captureUrl(base, { url = '', title = '', text = '', back = false, to = null } = {}) {
  const q = new URLSearchParams({ url, title, text });
  if (back) q.set('back', '1');
  if (to) q.set('to', to);
  return `${base}#/capture?${q}`;
}

/**
 * The bookmarklet's code, for this notd at `base`. It takes the page's address, its title and the
 * selected text (up to 5,000 characters) and opens the capture in a small window; on a narrow
 * screen, or when windows are blocked, in the same tab, coming back after saving.
 */
export function bookmarkletCode(base) {
  return `(()=>{var w=window,d=document,s=String(w.getSelection()||'').trim().slice(0,5000),`
    + `n=w.innerWidth<700,u=${JSON.stringify(base)}+'#/capture?'+new URLSearchParams({url:location.href,title:d.title,text:s})+(n?'&back=1':'');`
    + `if(n||!w.open(u,'notd-capture','popup,width=560,height=660'))location.href=u})()`;
}

/** The bookmarklet as a link address: javascript: and the code, percent-encoded so a browser reads it back unchanged. */
export function bookmarklet(base) {
  return 'javascript:' + encodeURIComponent(bookmarkletCode(base));
}
