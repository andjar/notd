// The capture plugin, browser side. The bookmarklet opens notd at #/capture?url=…&title=…&text=…;
// this asks where the page should go (the inbox or today) and for a note, saves it with one
// request, and closes the small window again (or goes back to the page, on a phone).
// "Capture bookmarklet" in the command palette shows the bookmarklet to drag to the bookmarks bar.

import { html, render, nothing } from '../../client/lib/html.js';
import { readCapture, localDay, bookmarklet, captureUrl } from './lib/capture.js';

const POPUP = 'notd-capture';
const STORE = 'notd.capture.to';

const remembered = () => { try { return localStorage.getItem(STORE) === 'today' ? 'today' : 'inbox'; } catch { return 'inbox'; } };
const remember = (to) => { try { localStorage.setItem(STORE, to); } catch { /* storage may be off */ } };
const base = () => location.href.split(/[?#]/)[0];
const newKey = () => (crypto.randomUUID ? crypto.randomUUID() : String(Math.random()).slice(2) + Date.now());

/** A modal box on the page; resolves when it is closed. */
function modal(draw) {
  const box = document.createElement('dialog');
  box.className = 'capture-dialog';
  box.dataset.ownKeys = '';                          // notd's own keys are off while it is open
  document.body.append(box);
  const redraw = () => render(draw(redraw, close), box);
  function close(value) {
    if (box.open) box.close();
    box.remove();
    done(value);
  }
  let done;
  const closed = new Promise((resolve) => { done = resolve; });
  box.addEventListener('cancel', (e) => { e.preventDefault(); close(null); });
  redraw();
  box.showModal();
  box.querySelector('[autofocus]')?.focus();
  return closed;
}

/** Asks about one capture and saves it. Resolves with the saved note ({ id, page }) or null. */
function ask(notd, c) {
  const key = newKey();
  let to = c.to ?? remembered();
  let busy = false;
  let error = '';
  let host = '';
  try { host = c.url ? new URL(c.url).host.replace(/^www\./, '') : ''; } catch { host = c.url; }
  return modal((redraw, close) => {
    async function save(e) {
      e?.preventDefault();
      if (busy) return;
      const form = e?.target?.closest?.('form') ?? document.querySelector('.capture-dialog form');
      const data = new FormData(form);
      busy = true;
      error = '';
      redraw();
      try {
        const r = await notd.api.post('capture.add', {
          url: c.url, title: String(data.get('title') ?? ''), text: String(data.get('text') ?? ''),
          note: String(data.get('note') ?? ''), to, day: localDay(), key,
        });
        remember(to);
        close(r);
      } catch (err) {
        busy = false;
        error = err.message;
        redraw();
      }
    }
    const keys = (e) => {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) save(e);
    };
    const choice = (value, label) => html`<label class=${to === value ? 'on' : ''}>
      <input type="radio" name="to" value=${value} .checked=${to === value} @change=${() => { to = value; redraw(); }}>${label}</label>`;
    return html`<form @submit=${save} @keydown=${keys} aria-label="Save to notd">
      <h2>Save to notd</h2>
      <label class="capture-field">Title
        <input name="title" .value=${c.title} placeholder=${c.url ? 'The page’s title' : 'A title'} autocomplete="off">
      </label>
      ${host ? html`<p class="capture-url" title=${c.url}>${host}</p>` : nothing}
      ${c.text ? html`<label class="capture-field">Selected text
        <textarea name="text" rows="4" .value=${c.text}></textarea></label>` : nothing}
      <label class="capture-field">Note
        <textarea name="note" rows="2" placeholder="Why it matters, #tags, or TODO read" autofocus></textarea>
      </label>
      <div class="capture-to" role="radiogroup" aria-label="Save to">${choice('inbox', 'Inbox')}${choice('today', 'Today')}</div>
      ${error ? html`<p class="capture-error" role="alert">${error}</p>` : nothing}
      <div class="capture-buttons">
        <span class="capture-hint">Ctrl+Enter saves</span>
        <button type="button" @click=${() => close(null)}>Cancel</button>
        <button type="submit" class="primary" ?disabled=${busy}>${busy ? 'Saving…' : 'Save'}</button>
      </div>
    </form>`;
  });
}

/** Shows the bookmarklet, to drag to the bookmarks bar, and the address for a phone. */
function showBookmarklet(notd) {
  const href = bookmarklet(base());
  const phone = captureUrl(base(), { url: 'URL', title: 'TITLE', text: 'TEXT', back: true });
  let copied = '';
  return modal((redraw, close) => {
    const copy = async (what, text) => {
      try { await navigator.clipboard.writeText(text); copied = what; } catch { copied = 'none'; }
      redraw();
    };
    return html`<div class="capture-help">
      <h2>Capture from anywhere</h2>
      <p>Drag this button to your browser’s bookmarks bar (Ctrl+Shift+B shows the bar):</p>
      <p class="capture-drag"><a class="capture-bookmarklet" href=${href} draggable="true"
        @click=${(e) => { e.preventDefault(); notd.notice('Drag “Save to notd” to the bookmarks bar, then click it on any page.'); }}>Save to notd</a></p>
      <p>On any page, select some text if you like and click it: a small window asks for a note and whether the page goes to your inbox or to today, then closes.</p>
      <p>On a phone, or where dragging is not possible, add a bookmark by hand and paste this as its address:</p>
      <p><button type="button" @click=${() => copy('code', href)}>${copied === 'code' ? 'Copied' : 'Copy the bookmarklet'}</button></p>
      <p>A phone shortcut (iOS Shortcuts, Android’s HTTP Shortcuts) can open this address, with URL, TITLE and TEXT filled in:</p>
      <p><code class="capture-code">${phone}</code></p>
      <p><button type="button" @click=${() => copy('phone', phone)}>${copied === 'phone' ? 'Copied' : 'Copy the address'}</button></p>
      ${copied === 'none' ? html`<p class="capture-error" role="alert">Could not copy; select the text and copy it yourself.</p>` : nothing}
      <div class="capture-buttons"><button type="button" class="primary" autofocus @click=${() => close(null)}>Done</button></div>
    </div>`;
  });
}

/** Takes a capture out of the address (so a reload does not ask again) and asks about it. */
async function handle(notd) {
  const c = readCapture(location.hash);
  if (!c) return false;
  history.replaceState(history.state, '', location.pathname + location.search);
  const popup = window.name === POPUP;
  const r = await ask(notd, c);
  if (r) {
    notd.notice(r.added === false ? `Already saved to ${r.page}` : `Saved to ${r.page}`, r.added === false ? {} : {
      action: popup || c.back ? null : { label: 'Open', run: () => notd.go(r.page, r.id) },
    });
    notd.sync();
  }
  if (popup) setTimeout(() => window.close(), r ? 700 : 0);
  else if (c.back && history.length > 1) setTimeout(() => history.back(), r ? 700 : 0);
  return true;
}

export function activate(notd) {
  notd.commands.register({ id: 'bookmarklet', title: 'Capture bookmarklet', run: () => showBookmarklet(notd) });
  // A capture into a notd window that is already open (the bookmarklet's small window, used again) only changes the fragment.
  addEventListener('hashchange', () => { if (readCapture(location.hash)) handle(notd); });
  handle(notd);
}
