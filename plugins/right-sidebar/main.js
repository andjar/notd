// Right sidebar plugin: Shift+Click any page link ([[Page]], #tag, sidebar item,
// block bullet) or Shift+Enter in Ctrl+K to open stacked, collapsible, live-editable
// pages side-by-side with the main pane.

const KEY = 'notd.rightSidebar';
const PAGE_RE = /^#\/page\/([^/]+)(?:\/([0-9a-fA-F-]{36}))?$/;

function loadItems() {
  try {
    const raw = JSON.parse(localStorage.getItem(KEY) ?? '[]');
    return Array.isArray(raw) ? raw.filter((x) => x && typeof x.title === 'string') : [];
  } catch { return []; }
}

function saveItems(items) {
  try { localStorage.setItem(KEY, JSON.stringify(items)); } catch { /* ignore */ }
}

export function activate(notd) {
  let items = loadItems();
  const mounted = new Map();       // key -> { el, handle, item }
  let listHost = null;

  const itemKey = (it) => `${it.title.toLowerCase()}::${it.block ?? ''}`;

  function ensureVisible() {
    const app = document.getElementById('app');
    if (!app) return;
    if (matchMedia('(max-width: 899px)').matches) app.classList.add('show-right');
    else app.classList.remove('no-right');
  }

  function syncCards() {
    if (!listHost) return;
    const wanted = new Set(items.map(itemKey));
    for (const [k, m] of mounted) {
      if (!wanted.has(k)) {
        m.handle?.dispose?.();
        m.el.remove();
        mounted.delete(k);
      }
    }
    for (const it of items) {
      const k = itemKey(it);
      let entry = mounted.get(k);
      if (!entry) {
        const card = document.createElement('article');
        card.className = 'rs-card' + (it.collapsed ? ' collapsed' : '');
        const bar = document.createElement('div');
        bar.className = 'rs-card-bar';

        const fold = document.createElement('button');
        fold.type = 'button';
        fold.className = 'rs-btn rs-fold';
        fold.title = 'Fold or unfold';
        fold.setAttribute('aria-label', 'Fold or unfold');
        fold.innerHTML = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 8 4 4 4-4"/></svg>';
        fold.addEventListener('click', () => {
          it.collapsed = !it.collapsed;
          card.classList.toggle('collapsed', it.collapsed);
          saveItems(items);
        });

        const a = document.createElement('a');
        a.className = 'rs-card-title';
        a.href = '#/page/' + encodeURIComponent(it.title) + (it.block ? '/' + it.block : '');
        a.textContent = it.title;
        a.title = `Open ${it.title} in main pane`;

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'rs-btn rs-close';
        close.title = 'Close';
        close.setAttribute('aria-label', `Close ${it.title}`);
        close.innerHTML = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="m6 6 8 8M14 6l-8 8"/></svg>';
        close.addEventListener('click', () => remove(k));

        bar.append(fold, a, close);
        const body = document.createElement('div');
        body.className = 'rs-card-body';
        card.append(bar, body);

        const handle = notd.outline.mount(body, it.title, it.block ?? null);
        entry = { el: card, handle, item: it };
        mounted.set(k, entry);
      }
      listHost.append(entry.el);
    }
  }

  function open(title, block = null) {
    if (!title) return;
    const it = { title, block: block ? block.toLowerCase() : null, collapsed: false };
    const k = itemKey(it);
    const existing = items.find((x) => itemKey(x) === k);
    if (existing) {
      existing.collapsed = false;
      items = [existing, ...items.filter((x) => x !== existing)];
    } else {
      items = [it, ...items];
    }
    saveItems(items);
    ensureVisible();
    notd.panels.refresh('app.right');
  }

  function remove(key) {
    items = items.filter((x) => itemKey(x) !== key);
    saveItems(items);
    const entry = mounted.get(key);
    if (entry) { entry.handle?.dispose?.(); entry.el.remove(); mounted.delete(key); }
    notd.panels.refresh('app.right');
  }

  function clearAll() {
    for (const m of mounted.values()) { m.handle?.dispose?.(); m.el.remove(); }
    mounted.clear();
    items = [];
    saveItems(items);
    notd.panels.refresh('app.right');
  }

  notd.panels.register({
    id: 'stack', slot: 'app.right', order: 10,
    when: () => items.length > 0,
    render(el) {
      if (!el.querySelector('.rs-list')) {
        el.replaceChildren();
        const head = document.createElement('div');
        head.className = 'rs-head';
        const h2 = document.createElement('h2');
        h2.textContent = 'Right sidebar';
        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'rs-clear';
        clear.textContent = 'Clear all';
        clear.addEventListener('click', clearAll);
        head.append(h2, clear);
        listHost = document.createElement('div');
        listHost.className = 'rs-list';
        el.append(head, listHost);
      }
      syncCards();
    },
  });

  // Shift+Click on any internal page or block link opens it in the right sidebar.
  document.addEventListener('click', (e) => {
    if (!e.shiftKey || e.button !== 0 || e.ctrlKey || e.metaKey || e.altKey) return;
    const a = e.target?.closest?.('a[href^="#/page/"]');
    if (!a) return;
    const m = (a.getAttribute('href') ?? '').match(PAGE_RE);
    if (!m) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    let title;
    try { title = decodeURIComponent(m[1]); } catch { title = m[1]; }
    open(title, m[2] ?? null);
  }, true);

  document.addEventListener('notd:open-right', (e) => {
    if (e.detail?.title) open(e.detail.title, e.detail.block ?? null);
  });

  notd.commands.register({
    id: 'open-current', title: 'Open current page in right sidebar',
    when: (ctx) => !!ctx.page?.title,
    run: (ctx) => open(ctx.page.title),
  });
}
