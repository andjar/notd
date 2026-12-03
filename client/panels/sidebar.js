// The core sidebar panels: favourites, recent pages, the calendar, and the save
// status. Favourites live in the notebook, as links on the page
// "notd/favourites", so every device sees the same; recent pages are per device.

import { html, render, nothing } from '../lib/html.js';
import { api } from '../lib/api.js';
import { cached, forgetCached } from '../lib/cache.js';
import { newId } from '../lib/keys.js';
import { pageLink, today, dayLabel, dayWeekday, isJournal } from '../lib/route.js';
import { rewriteLinks } from '../lib/links.js';
import { notice } from '../lib/notice.js';

export const FAVOURITES = 'notd/favourites';

const store = {
  get(key, fallback) { try { return JSON.parse(localStorage.getItem(key)) ?? fallback; } catch { return fallback; } },
  set(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* not kept; fine */ } },
};

/** Titles linked from notd/favourites, in order, with the block that holds each (read once until the notebook changes). */
export function favourites() {
  return cached('favourites', async () => {
    const { nodes } = await api.query(`page:"${FAVOURITES}" sort:created limit:1000`);
    const hasChild = new Set(nodes.map((n) => n.parent));
    return { items: nodes.filter((b) => b.parent === b.page).sort((a, b) => (a.sort < b.sort ? -1 : 1))
      .flatMap((b) => [...b.text.matchAll(/\[\[([^\]]+)\]\]/g)].map((m) => ({
        title: m[1], block: b.id, text: b.text, hasChildren: hasChild.has(b.id),
      }))) };
  });
}

/** Adds or removes a page from the favourites without deleting annotated blocks or child subtrees. */
export async function toggleFavourite(title) {
  const { items } = await favourites();
  const found = items.find((i) => i.title.toLowerCase() === title.toLowerCase());
  try {
    if (found) {
      const escaped = found.title.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      const next = found.text.replace(new RegExp(`\\[\\[${escaped}\\]\\]`, 'i'), '').replace(/\s{2,}/g, ' ').trim();
      if (next === '' && !found.hasChildren) return await api.ops([{ op: 'delete', id: found.block }]);
      return await api.ops([{ op: 'edit', id: found.block, text: next }]);
    }
    let pageId = (await api.pages()).find((p) => p.title.toLowerCase() === FAVOURITES)?.id;
    if (!pageId) {
      pageId = newId();
      await api.ops([{ op: 'create', kind: 'page', id: pageId, title: FAVOURITES }]);
    }
    return await api.ops([{ op: 'create', id: newId(), parent: pageId, text: `[[${title}]]` }]);
  } finally {
    forgetCached();                         // the sidebar shows the change now, not at the next feed
  }
}

const PAGE_ICON = html`<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 3.5h6l3 3v10h-9z"/><path d="M11.5 3.5v3h3"/></svg>`;
const DAY_ICON = html`<svg viewBox="0 0 20 20" aria-hidden="true"><rect x="3.5" y="4.5" width="13" height="12" rx="2"/><path d="M3.5 8.5h13M7 2.8v2.4M13 2.8v2.4"/></svg>`;

/** Top navigation in the left sidebar: Journals (always) — plugins (e.g. All pages, Tasks) slot right below it. */
export function navPanel() {
  return {
    id: 'nav', slot: 'app.left', order: 5,
    render(el, ctx) {
      render(html`<ul class="links">
        <li><a href="#/" aria-current=${ctx.route?.journal ? 'page' : 'false'}>${DAY_ICON}<span class="link-label">Journals</span></a></li>
      </ul>`, el);
    },
  };
}

/** "+ New page" anchored at the foot of the left sidebar above Plugins. */
export function newPagePanel({ open }) {
  return {
    id: 'new-page', slot: 'app.left', order: 85,
    render(el) {
      if (el.firstChild) return;
      render(html`<button type="button" class="new-page-btn" @click=${() => open()}>
        <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 4.5v11M4.5 10h11"/></svg>
        <span>New page</span>
      </button>`, el);
    },
  };
}

/** A list of pages to go to, the one on screen marked; compact with tiny icons. */
const pageList = (titles, current) => html`<ul class="links">${titles.map((t) => html`<li><a href=${pageLink(t)} title=${t}
  aria-current=${t.toLowerCase() === current?.toLowerCase() ? 'page' : 'false'}>${isJournal(t) ? DAY_ICON : PAGE_ICON}<span class="link-label">${dayLabel(t)}</span></a></li>`)}</ul>`;

export function favouritesPanel() {
  let seq = 0;
  let open = store.get('notd.favOpen', true);
  return {
    id: 'favourites', slot: 'app.left', order: 10,
    async render(el, ctx) {
      const token = ++seq;
      const { items } = await favourites().catch(() => ({ items: [] }));
      if (token !== seq) return;
      render(html`<details ?open=${open} @toggle=${(e) => { open = e.target.open; store.set('notd.favOpen', open); }}>
        <summary><h2>Favourites</h2></summary>
        ${items.length ? pageList(items.map((i) => i.title), ctx.route?.title)
          : html`<p class="hint">Star a page to keep it here.</p>`}
      </details>`, el);
    },
  };
}

export function recentPanel() {
  let open = store.get('notd.recOpen', true);
  document.addEventListener('notd:renamed', (e) => {
    const { from, to } = e.detail ?? {};
    if (!from || !to) return;
    const recent = store.get('notd.recent', []).map((t) => (t.toLowerCase() === from.toLowerCase() ? to : t));
    store.set('notd.recent', [...new Set(recent)].slice(0, 15));
  });
  return {
    id: 'recent', slot: 'app.left', order: 20,
    render(el, ctx) {
      let recent = store.get('notd.recent', []);
      const title = ctx.route?.title;
      if (title && !title.toLowerCase().startsWith('notd/')) {
        recent = [title, ...recent.filter((t) => t.toLowerCase() !== title.toLowerCase())].slice(0, 15);
        store.set('notd.recent', recent);
      }
      render(html`<details ?open=${open} @toggle=${(e) => { open = e.target.open; store.set('notd.recOpen', open); }}>
        <summary><h2>Recent</h2></summary>
        ${pageList(recent, title)}
      </details>`, el);
    },
  };
}

export function calendarPanel() {
  let shown = null; // first day of the month on display
  let dots = new Set();
  let host = null;
  let selected = '';
  let routeTitle = null;
  let open = store.get('notd.calOpen', false);
  const monthOf = (d) => today(d).slice(0, 7);

  async function load() {
    const month = monthOf(shown);
    let days = [];
    try { days = await cached(`journal-days:${month}`, () => api.journalDays(month)); } catch { /* no dots, then */ }
    if (month !== monthOf(shown)) return;   // moved to another month meanwhile
    dots = new Set(days);
    draw();
  }

  function move(delta) {
    shown = new Date(shown.getFullYear(), shown.getMonth() + delta, 1);
    dots = new Set();
    draw();
    load();
  }

  function draw() {
    const first = (shown.getDay() + 6) % 7; // Monday first
    const days = new Date(shown.getFullYear(), shown.getMonth() + 1, 0).getDate();
    const cells = [...Array(first).fill(null), ...Array.from({ length: days }, (_, i) => today(new Date(shown.getFullYear(), shown.getMonth(), i + 1)))];
    const now = today();
    const monthLabel = shown.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
    const weekdays = Array.from({ length: 7 }, (_, i) => new Date(2026, 10, 30 + i).toLocaleDateString(undefined, { weekday: 'narrow' }));
    render(html`<details ?open=${open} @toggle=${(e) => { open = e.target.open; store.set('notd.calOpen', open); if (open) load(); }}>
      <summary><h2>Calendar</h2></summary>
      <div class="calendar-head">
        <span>${monthLabel}</span>
        <div>
          <button class="icon" @click=${() => move(-1)} aria-label="Previous month" title="Previous month">
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m12 5-5 5 5 5"/></svg></button>
          <button class="icon" @click=${() => move(1)} aria-label="Next month" title="Next month">
            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m8 5 5 5-5 5"/></svg></button>
        </div>
      </div>
      <div class="calendar" role="group" aria-label=${monthLabel}>
        ${weekdays.map((d) => html`<span class="dow" aria-hidden="true">${d}</span>`)}
        ${cells.map((d) => d === null ? html`<span aria-hidden="true"></span>` : html`<a href=${pageLink(d)} data-day=${d}
            aria-label=${new Date(d + 'T12:00').toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}
            aria-current=${d === selected ? 'date' : 'false'}
            class=${[d === now ? 'today' : '', d === selected ? 'selected' : '', dots.has(d) ? 'dot' : ''].join(' ')}>${Number(d.slice(8))}</a>`)}
      </div>
    </details>`, host);
  }

  return {
    id: 'calendar', slot: 'app.left', order: 30,
    render(el, ctx) {
      host = el;
      const t = ctx.route?.title ?? '';
      if (t !== routeTitle) {                 // a new page: show its month; otherwise keep the month browsed to
        routeTitle = t;
        selected = /^\d{4}-\d{2}-\d{2}$/.test(t) ? t : '';
        const base = selected ? new Date(selected + 'T00:00') : new Date();
        shown = new Date(base.getFullYear(), base.getMonth(), 1);
      }
      load();
    },
  };
}

/** The save status in the status line; the outbox reports through 'notd:saving' events. */
export function statusPanel() {
  let state = { pending: 0, offline: false };
  let host = null;
  let message = null;                       // a notice (lib/notice.js) shown instead, for a while
  let timer = 0;
  document.addEventListener('notd:saving', (e) => { state = e.detail; if (host) draw(); });
  document.addEventListener('notd:notice', (e) => {
    message = e.detail;
    clearTimeout(timer);
    if (!message.sticky) timer = setTimeout(() => { message = null; if (host) draw(); }, message.error || message.action ? 8000 : 4000);
    if (host) draw();
  });
  function draw() {
    if (message) {
      const act = message.action && ((m) => () => { clearTimeout(timer); message = null; draw(); m.action.run(); })(message);
      render(html`<span class=${message.error ? 'warn' : ''} title=${message.text} role=${message.error ? 'alert' : 'status'}>${message.text}</span>${
        act ? html` <button type="button" class="notice-action" @click=${act}>${message.action.label}</button>` : ''}`, host);
      return;
    }
    const text = state.offline ? `Offline · ${state.pending} change${state.pending === 1 ? '' : 's'} waiting`
      : state.pending ? 'Saving…' : 'Saved';
    render(html`<span class=${state.offline ? 'warn' : ''} role="status">${text}</span>`, host);
  }
  return { id: 'status', slot: 'app.status', order: 10, render(el) { host = el; draw(); } };
}

/** The page title, with a star for the favourites. Clicking the title renames the page. */
export function headerPanel() {
  let fav = false;
  let error = '';
  let lastTitle = '';
  let seq = 0;
  let starring = false;
  return {
    id: 'title', slot: 'page.header', order: 10,
    async render(el, ctx) {
      const token = ++seq;
      const title = ctx.page?.title ?? ctx.route?.title ?? '';
      if (title !== lastTitle) {
        lastTitle = title;
        error = '';
        fav = false;
      }
      const page = ctx.page;
      const onStar = async () => {
        if (starring) return;
        starring = true;
        try {
          await toggleFavourite(title);
          if (token !== seq) return;
          fav = !fav;
          draw();
          document.dispatchEvent(new CustomEvent('notd:favourites'));
        } catch (e) {
          notice(`Could not update favourites: ${e.message}`, { error: true });
        } finally {
          starring = false;
        }
      };
      const wd = dayWeekday(title);
      const draw = () => el.querySelector('h1[contenteditable]') ? null : render(html`<div class="page-title">
          <h1 data-title=${title} title=${page ? 'Click or press Enter to rename' : ''} tabindex=${page ? '0' : nothing}
            @click=${(e) => page && startRename(e.target)}
            @keydown=${(e) => { if (!e.target.isContentEditable && page && (e.key === 'Enter' || e.key === 'F2')) { e.preventDefault(); startRename(e.target); return; } keys(e); }}
            @blur=${(e) => finishRename(e.target)}>${dayLabel(title)}</h1>${wd ? html`<span class="day-sub">${wd}</span>` : ''}
          <button class="icon star ${fav ? 'on' : ''}" aria-pressed=${fav} title=${fav ? 'Remove from favourites' : 'Add to favourites'}
            @click=${onStar}><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m10 2.9 2.1 4.4 4.8.6-3.5 3.3.9 4.8L10 13.7 5.7 16l.9-4.8-3.5-3.3 4.8-.6Z"/></svg></button>
        </div>${error ? html`<p class="error" role="alert">${error}</p>` : ''}`, el);
      const startRename = (h) => {
        if (h.isContentEditable) return;
        error = '';
        h.textContent = title;                // a day is shown as a date, but renamed by its title
        h.contentEditable = 'plaintext-only';
        h.focus();
        getSelection().selectAllChildren(h);
      };
      const keys = (e) => {
        if (e.isComposing) return;
        if (e.key === 'Enter') { e.preventDefault(); e.target.blur(); }
        if (e.key === 'Escape') { e.target.textContent = title; e.target.blur(); }
      };
      const finishRename = async (h) => {
        if (!h.isContentEditable) return;
        h.removeAttribute('contenteditable');
        const next = h.textContent.trim().replace(/\s+/g, ' ');
        render(nothing, el);                  // typing replaced lit-html's text in the title: draw it afresh
        draw();
        if (!next || next === title) return;
        try {
          await renamePage(page, next);
          document.dispatchEvent(new CustomEvent('notd:renamed', { detail: { from: title, to: next } }));
        } catch (e) {
          error = e.code === 'title_taken' ? `There is already a page called “${next}”.` : e.message;
          draw();
        }
      };
      draw();
      const { items } = await favourites().catch(() => ({ items: [] }));
      if (token !== seq) return;
      fav = items.some((i) => i.title.toLowerCase() === title.toLowerCase());
      draw();
    },
  };
}

/** Renames a page and rewrites every link to it (chunked for large backlink counts). */
export async function renamePage(page, title) {
  const groups = await api.backlinks(page.id);
  const ops = [{ op: 'edit', id: page.id, title }];
  for (const g of groups) {
    for (const b of g.blocks) {
      const text = rewriteLinks(b.text, page.title, title);
      if (text !== b.text) ops.push({ op: 'edit', id: b.id, text });
    }
  }
  let last = null;
  for (let i = 0; i < ops.length; i += 1000) last = await api.ops(ops.slice(i, i + 1000));
  return last;
}
