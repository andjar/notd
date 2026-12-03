// All Pages plugin: adds an "All pages" item in the left sidebar and renders a
// filterable, sortable index of every page in the notebook on notd/pages.

const PAGE_TITLE = 'notd/pages';
const DAY_RE = /^\d{4}-\d{2}-\d{2}$/;

function uuid() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

function fmtDate(ms) {
  if (!ms) return '';
  const d = new Date(ms);
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

export function activate(notd) {
  const { html, render } = notd.html;

  async function openIndex() {
    const exists = (await notd.api.pages().catch(() => [])).some((p) => p.title.toLowerCase() === PAGE_TITLE);
    if (!exists) {
      try { await notd.api.ops([{ op: 'create', kind: 'page', id: uuid(), title: PAGE_TITLE }]); } catch { /* raced */ }
    }
    notd.go(PAGE_TITLE);
  }

  notd.panels.register({
    id: 'nav', slot: 'app.left', order: 6,
    render(el, ctx) {
      const cur = (ctx.route?.title ?? '').toLowerCase() === PAGE_TITLE;
      render(html`<ul class="links">
        <li><a href="#/page/notd%2Fpages" aria-current=${cur ? 'page' : 'false'}
            @click=${(e) => { if (!e.shiftKey && !e.ctrlKey && !e.metaKey) { e.preventDefault(); openIndex(); } }}>
          <svg viewBox="0 0 20 20" aria-hidden="true"><rect x="3.5" y="3.5" width="5.5" height="5.5" rx="1.2"/><rect x="11" y="3.5" width="5.5" height="5.5" rx="1.2"/><rect x="3.5" y="11" width="5.5" height="5.5" rx="1.2"/><rect x="11" y="11" width="5.5" height="5.5" rx="1.2"/></svg>
          <span class="link-label">All pages</span></a></li>
      </ul>`, el);
    },
  });

  let filter = '';
  let showJournals = false;
  let sortBy = 'updated';

  notd.layouts.kind({ id: 'index', match: (p) => p.title.toLowerCase() === PAGE_TITLE });
  notd.layouts.view({
    id: 'index', on: 'pages.index', place: 'body', order: 10,
    load: async () => (await notd.api.pages()).map((p) => ({ ...p, kind: 'page' })),
    show(box, pages) {
      const draw = () => {
        const q = filter.trim().toLowerCase();
        const words = q ? q.split(/\s+/).filter(Boolean) : [];
        let list = pages.filter((p) => {
          if (p.title.toLowerCase().startsWith('notd/')) return false;
          if (!showJournals && DAY_RE.test(p.title)) return false;
          if (!words.length) return true;
          const hay = `${p.title} ${(p.aliases ?? []).join(' ')}`.toLowerCase();
          return words.every((w) => hay.includes(w));
        });
        list = [...list].sort((a, b) => (sortBy === 'title'
          ? a.title.localeCompare(b.title)
          : (b.updated ?? 0) - (a.updated ?? 0) || a.title.localeCompare(b.title)));
        render(html`
          <div class="allpages-bar">
            <input class="allpages-filter" type="search" placeholder="Filter pages…" .value=${filter}
              @input=${(e) => { filter = e.target.value; draw(); }}>
            <label class="allpages-ctl"><input type="checkbox" .checked=${showJournals}
              @change=${(e) => { showJournals = e.target.checked; draw(); }}> Journal days</label>
            <select class="allpages-sort" aria-label="Sort pages" .value=${sortBy}
              @change=${(e) => { sortBy = e.target.value; draw(); }}>
              <option value="updated">Recently updated</option>
              <option value="title">Title (A–Z)</option>
            </select>
          </div>
          ${list.length ? html`<table class="allpages-table">
            <thead><tr><th>Page (${list.length})</th><th>Updated</th></tr></thead>
            <tbody>${list.map((p) => html`<tr>
              <td><a href=${'#/page/' + encodeURIComponent(p.title)}>${p.title}</a>${p.aliases?.length ? html`<span class="allpages-aliases">${p.aliases.join(', ')}</span>` : ''}</td>
              <td class="allpages-date">${fmtDate(p.updated)}</td>
            </tr>`)}</tbody>
          </table>` : html`<p class="query-note allpages-empty">No matching pages.</p>`}`, box);
      };
      draw();
    },
    empty: 'No pages yet.',
  });

  notd.commands.register({ id: 'open', title: 'Open All pages', run: openIndex });
}
