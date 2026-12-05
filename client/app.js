// Starts the browser app: checks that the server lets us in, shows the frame,
// and follows the address (#/page/<title>, or today's journal).

import { api } from './lib/api.js';
import { panels } from './lib/panels.js';
import { gate } from './ui/gate.js';
import { route, pageLink } from './lib/route.js';
import { searchPanel } from './panels/search.js';
import { PageScreen, liveScreens, outbox } from './ui/page.js';
import { Feed } from './lib/feed.js';
import { Toolbar } from './ui/toolbar.js';
import { loadPlugins } from './lib/plugins.js';
import { commands, installKeys } from './lib/commands.js';
import { Palette, BlockMenu } from './ui/menus.js';
import { registerCoreCommands } from './core-commands.js';
import { addSyntax } from './lib/markdown.js';
import { pluginsPanel, safeModePanel } from './panels/plugins.js';
import { JournalScreen } from './ui/journal.js';
import { parentsPanel } from './panels/namespace.js';
import { forgetPages } from './ui/autocomplete.js';
import { forgetCached } from './lib/cache.js';
import { remote } from './lib/remote.js';
import { syncTemplates, PREFIX as TEMPLATES } from './ui/templates.js';
import { notice } from './lib/notice.js';
import { addFileHandler } from './ui/attach.js';
import { navPanel, newPagePanel, favouritesPanel, recentPanel, statusPanel, headerPanel } from './panels/sidebar.js';
import { layouts } from './lib/layouts.js';
import { registerCoreLayouts, datedField } from './layouts.js';
import { showView } from './ui/view.js';
import { renderText, forgetNodes } from './ui/text.js';
import { activeSelection } from './ui/selection.js';
import { getField, setField } from './lib/fields.js';
import { html, render, unsafeHTML } from './lib/html.js';
import { pickDate, askDate } from './ui/datepicker.js';

const pluginApi = Object.freeze({ ...api });

export const notd = {
  api,
  panels,
  /** The plugin API (version 1) as one plugin sees it. */
  forPlugin(name) {
    return Object.freeze({
      version: 1,
      plugin: name,
      api: pluginApi,
      sync: () => notd.feed?.poll(),
      screen: Object.freeze({ reload: () => notd.screen?.reload?.() }),
      fields: Object.freeze({ getField, setField }),
      html: Object.freeze({ html, render, unsafeHTML }),
      datepicker: Object.freeze({ pickDate, askDate }),
      remote: Object.freeze({
        remember: (nodes) => remote.remember(nodes),
        edit: (id, text, opts) => remote.edit(id, text, opts),
        editMany: (changes, opts) => remote.editMany(changes, opts),
      }),
      panels: Object.freeze({
        register: (p) => panels.register({ ...p, id: `${name}:${p.id}` }),
        refresh: (slot) => panels.refresh(panels.context, slot),
        remove: (id) => panels.unregister(id),   // the core's own too ('search', 'recent', ...): to put another in its place
      }),
      go: (title, block) => notd.go(title, block),
      syntax: Object.freeze({ register: (spec) => addSyntax({ ...spec, name: `${name}_${spec.name}` }) }),
      commands: Object.freeze({
        register: (c) => commands.register({ ...c, id: c.id.startsWith(name + '.') ? c.id : `${name}.${c.id}` }),
        run: (id, extra) => commands.run(id, extra),
      }),
      on: (event, fn) => {
        const handler = (e) => fn(e.detail);
        document.addEventListener('notd:' + event, handler);
        return () => document.removeEventListener('notd:' + event, handler);
      },
      notice: (text, options) => notice(text, options),
      files: Object.freeze({ register: (handler) => addFileHandler(handler) }),
      layouts: Object.freeze({
        kind: (k) => layouts.kind({ ...k, id: `${name}.${k.id}` }),
        view: (v) => layouts.view({ ...v, id: `${name}.${v.id}` }),
        remove: (id) => layouts.remove(`${name}.${id}`),
        show: (el, view, ctx = {}) => showView(el, view, { renderText, ...ctx }),
        datedField: (key, label) => datedField(key, label),
      }),
      outline: Object.freeze({
        mount(el, title, block = null) {
          const screen = new PageScreen(el, { announce: false });
          screen.show(title, block);
          return { dispose: () => screen.dispose(), reload: () => screen.reload() };
        },
      }),
    });
  },
};
window.notd = notd;

const app = document.getElementById('app');

const narrow = matchMedia('(max-width: 899px)');
function syncToggles() {
  for (const button of app.querySelectorAll('[data-toggle]')) {
    const side = button.dataset.toggle;
    const open = narrow.matches ? app.classList.contains('show-' + side) : !app.classList.contains('no-' + side);
    button.setAttribute('aria-expanded', String(open));
  }
}

function setupFrame() {
  for (const button of app.querySelectorAll('[data-toggle]')) {
    button.addEventListener('click', () => {
      const side = button.dataset.toggle;
      if (narrow.matches) {
        app.classList.toggle('show-' + side);
        app.classList.remove('show-' + (side === 'left' ? 'right' : 'left'));
      } else {
        app.classList.toggle('no-' + side);
      }
      syncToggles();
    });
  }
  for (const button of app.querySelectorAll('[data-nav]')) {
    button.addEventListener('click', () => (button.dataset.nav === 'back' ? history.back() : history.forward()));
  }
  const closeDrawers = () => {
    if (!app.classList.contains('show-left') && !app.classList.contains('show-right')) return false;
    app.classList.remove('show-left', 'show-right');
    syncToggles();
    return true;
  };
  app.querySelector('.main').addEventListener('click', closeDrawers);
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && closeDrawers()) e.preventDefault();
  });
  narrow.addEventListener('change', syncToggles);
  syncToggles();
  try {
    const theme = localStorage.getItem('notd.theme');
    if (theme) document.documentElement.dataset.theme = theme;
  } catch { /* storage may be unavailable; the system theme applies */ }
}

async function show() {
  const r = route();
  app.classList.remove('show-left', 'show-right');
  syncToggles();
  document.title = `${r.title} · notd`;
  panels.refresh({ ...panels.context, route: r, page: null });
  document.dispatchEvent(new CustomEvent('notd:route', { detail: r }));
}

/** Opens a page (and a block on it). */
export function go(title, block = null) {
  location.hash = pageLink(title, block);
}
notd.go = go;

async function start() {
  const status = await api.ping();
  if (!status.authenticated) await gate(status);
  setupFrame();
  registerCoreLayouts();
  app.hidden = false;
  const palette = new Palette(go);
  const openSwitcher = () => palette.open(commands.context());
  for (const p of [searchPanel({ open: openSwitcher }), headerPanel(), parentsPanel(), navPanel(), favouritesPanel(), recentPanel(),
    newPagePanel({ open: openSwitcher }), statusPanel(), pluginsPanel(), safeModePanel()]) panels.register(p);
  document.addEventListener('notd:route', (e) => {
    forgetPages();
    remote.clear();
    notd.screen?.dispose();
    const root = document.getElementById('page');
    root.replaceChildren();
    notd.screen = e.detail.journal ? new JournalScreen(root) : new PageScreen(root);
    notd.screen.show(e.detail.title, e.detail.block);
  });
  document.addEventListener('notd:page', (e) => panels.refresh({ ...panels.context, page: e.detail.page }));
  document.addEventListener('notd:renamed', (e) => { forgetPages(); forgetCached(); go(e.detail.to); });
  let reauthing = false;
  document.addEventListener('notd:auth-expired', async () => {
    if (reauthing) return;
    reauthing = true;
    try {
      const s = await api.ping();
      if (!s.authenticated) await gate(s);
      outbox.retryNow();
    } catch { /* user still offline */ } finally {
      reauthing = false;
    }
  });
  notd.feed = new Feed({
    onReset: () => { forgetCached(); forgetNodes(); for (const s of liveScreens()) s.reload(); },
    onChanges: (changes) => {
      forgetCached();                         // cached reads (favourites, calendar days) may be stale now
      forgetNodes();                          // embedded blocks and block refs may have changed
      document.dispatchEvent(new CustomEvent('notd:changes', { detail: { changes } }));   // queries on screen run again
      if (changes.some((c) => !c.node || c.node.kind === 'page')) syncTemplates();
      for (const screen of liveScreens()) {
        const event = screen.fromFeed(changes);
        if (event?.renamed && screen.announce) go(event.renamed);
        if (event?.deleted) screen.reload();
      }
      panels.refresh(panels.context, 'page.after');
      panels.refresh(panels.context, 'app.left');
    },
  });
  notd.feed.start();
  outbox.flushSoon();                         // send any edits saved to localStorage before a reload
  notd.toolbar = new Toolbar();
  notd.commands = commands;
  commands.setContext((id, element) => {
    const sel = activeSelection();
    if (sel && (!id || sel.ids.includes(id)) && !element?.closest?.('.view')) {   // the blocks selected
      const s = sel.screen;
      return { id: id ?? sel.ids[0], ids: sel.ids, tops: sel.tops(), outline: s.outline, editor: s.editor, page: s.page };
    }
    const screens = liveScreens();
    const own = id ? screens.find((x) => x.outline.model.has(id)) : screens.find((x) => x.editor?.editing);
    const inView = !!element?.closest?.('.view [data-node]');   // a note in a view: changed on the server, so the view shows it at once
    if (id && (inView || !own) && remote.model.has(id)) return { id, outline: remote, editor: null, page: null };   // in a query's results
    const s = own ?? screens.find((x) => x.announce) ?? screens[0];
    return { id: id ?? s?.editor?.editing ?? null, outline: s?.outline, editor: s?.editor, page: s?.page };
  });
  registerCoreCommands({ palette, go });
  syncTemplates();
  new BlockMenu();
  installKeys();
  await loadPlugins(notd);
  panels.refresh(panels.context, 'app.left');
  addEventListener('hashchange', show);
  document.addEventListener('notd:favourites', () => panels.refresh(panels.context, 'app.left'));
  await show();
}

start().catch((e) => {
  console.error(e);
  // A 404 that is not notd's own (which has a code) means the web server never passed the request to notd.
  const hint = e.code === 'http_404' ? ' The web server must send every request that is not a file to index.php;'
    + ' in phpdesktop, set "404_handler": "/index.php" under "web_server" in settings.json.' : '';
  const message = /[.!?]$/.test(e.message) ? e.message : `${e.message}.`;
  document.body.textContent = `notd could not start: ${message}${hint}`;
});
