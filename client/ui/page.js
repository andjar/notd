// The page on screen: loads it, draws its outline and the views its kind of
// page shows around it (client/layouts.js), and keeps one outbox for the whole
// app so unsent changes survive moving between pages. A view placed in the body
// takes the outline's place (unless a block is zoomed into); a page too big to
// load whole (the server sends no blocks) always has one, the core's "big" view.

import { html, render } from '../lib/html.js';
import { api, ApiError } from '../lib/api.js';
import { Outbox } from '../lib/outbox.js';
import { Outline } from '../lib/outline.js';
import { newId } from '../lib/keys.js';
import { pageLink, isJournal } from '../lib/route.js';
import { OutlineView } from './outline-view.js';
import { Editor } from './editor.js';
import { Selection, pasteBlocks, selectWithShift } from './selection.js';
import { renderText, forgetNodes } from './text.js';
import { Autocomplete } from './autocomplete.js';
import { Drag } from './drag.js';
import { SlashMenu } from './menus.js';
import { acceptFiles } from './attach.js';
import { mountQuery } from './query.js';
import { showView } from './view.js';
import { layouts } from '../lib/layouts.js';
import { notice } from '../lib/notice.js';
import { forgetCached } from '../lib/cache.js';
import { remote } from '../lib/remote.js';

export const outbox = new Outbox({
  send: (ops) => api.ops(ops),
  onStatus: (status, size) => document.dispatchEvent(new CustomEvent('notd:saving', {
    detail: { pending: size, offline: status === 'offline' || status === 'error' },
  })),
  onApplied: (data, sent) => {
    forgetCached();
    for (const s of live) {                      // each node its own clock: one batch stamps each with another
      for (const op of sent) { const n = s.outline.model.get(op.id); if (n && data?.clocks?.[op.id]) n.clock = data.clocks[op.id]; }
    }
  },
  onAuthExpired: () => document.dispatchEvent(new CustomEvent('notd:auth-expired')),
  onRejected: async (e, sent) => {
    const conflict = e?.code === 'conflict' && sent?.length === 1 && sent[0]?.op === 'edit';
    if (conflict) {
      const op = sent[0];
      const screen = [...live].find((s) => s.outline.model.has(op.id));
      const parent = screen?.outline.model.get(op.id)?.parent ?? null;
      for (const s of live) await s.reload();
      if (screen && parent && (parent === screen.page?.id || screen.outline.model.has(parent))) {
        screen.outline.create({ parent, after: screen.outline.model.has(op.id) ? op.id : null, text: `Conflict copy: ${op.text}` });
        notice('That note changed on another device — your edit was saved as a conflict copy.', { error: true });
        return;
      }
    }
    console.error('The server refused changes:', e.message);   // not for a conflict kept as a copy above
    notice(`Changes could not be saved: ${e.message}`, { error: true });
    for (const s of live) s.reload();
  },
});
addEventListener('online', () => outbox.retryNow());

const live = new Set();
remote.setScreenFinder((id) => [...live].find((s) => s.outline.model.has(id))?.outline ?? null);

/** The page screens on show (one page, or the days of the journal). */
export function liveScreens() { return [...live]; }

let relayout = 0;
document.addEventListener('notd:layouts', () => {          // a view was added or taken away
  cancelAnimationFrame(relayout);
  relayout = requestAnimationFrame(() => { for (const s of live) s.drawViews(); });
});

/** One page: its outline, editor and link suggestions. announce: tell the app which page is shown; journal: a day in the journal. */
export class PageScreen {
  constructor(root, { announce = true, journal = false, onEdge = null } = {}) {
    this.root = root;
    this.announce = announce;
    this.journal = journal;
    this.onEdge = onEdge;
    this.outline = new Outline({ outbox, onChange: (c) => { this.view?.update(c); this.editor?.external(c); this.selection.mark(); } });
    this.view = null;
    this.selection = new Selection(this);  // blocks selected to act on together
    this.page = null;
    this.title = null;
    this.zoom = null;
    this.abort = new AbortController();
    live.add(this);
    acceptFiles(this, this.abort.signal);                      // files pasted into, or dropped onto, this page
    root.addEventListener('paste', (e) => pasteBlocks(this, e), { signal: this.abort.signal });   // blocks, or a Markdown outline, as blocks
  }

  /** Stops using this screen (another page or the journal took its place). */
  dispose() {
    if (this.editor?.editing) this.editor.finish();
    this.abort.abort();
    this.autocomplete?.close();
    this.autocomplete?.box.remove();
    this.slash?.list.el.remove();
    live.delete(this);
    this.page = null;
    this.title = null;
    this.zoom = null;
  }

  /** Shows the page with this title; with a block id, zoomed into that block. */
  async show(title, block = null) {
    this.title = title;
    this.zoom = block;
    let data;
    try {
      data = await api.page(title, block ?? undefined);
    } catch (e) {
      if (this.title !== title || this.zoom !== block) return;
      if (e instanceof ApiError && e.code === 'not_found') return this.#missing(title);
      render(html`<p class="missing">The page could not be loaded: ${e.message}</p>`, this.root);
      return;
    }
    if (this.title !== title || this.zoom !== block) return; // another page or zoom was asked for meanwhile
    this.#draw(data);
  }

  reload() { if (this.title) this.show(this.title, this.zoom); }

  /** Changes from the feed: blocks of this page are merged (parents before children); is this page itself renamed or deleted? */
  fromFeed(changes) {
    if (!this.page) return null;
    let event = null;
    const blocks = [];
    for (const c of changes) {
      if (c.id === this.page.id) {
        if (!c.node) event = { deleted: true };
        else if (c.node.title !== this.page.title) event = { renamed: c.node.title };
        continue;
      }
      if (!c.node) { this.outline.fromServer({ id: c.id }, true); continue; }
      if (c.node.kind === 'block') blocks.push(c.node);
    }
    // Topological passes so a child arriving before its parent in a deduplicated feed is never orphaned.
    let pending = blocks;
    for (let pass = 0; pass < 6 && pending.length; pass++) {
      const next = [];
      let progress = false;
      for (const node of pending) {
        const partial = this.bodied || this.big || !!this.zoom;
        const parentKnown = node.parent === this.page.id ? !partial : this.outline.model.has(node.parent);
        const already = this.outline.model.has(node.id);
        if (parentKnown || already) {
          const here = partial ? parentKnown : node.page === this.page.id;
          if (here || already) { this.outline.fromServer(node); progress = true; }
        } else if (node.page === this.page.id && !partial) {
          next.push(node);
        }
      }
      if (!progress) {
        for (const node of next) this.outline.fromServer(node);
        break;
      }
      pending = next;
    }
    return event;
  }

  #draw({ page, blocks, size }) {
    this.page = page;
    this.view = null;
    this.big = blocks === null;
    this.size = size;
    this.bodied = this.#body();
    this.outline.load(page, this.bodied ? [] : blocks ?? []);   // shown as a view: no tree to keep
    this.root.replaceChildren();
    const host = document.createElement('div');
    this.root.append(host);
    if (this.announce) forgetNodes();
    const zoom = this.zoom && this.outline.model.has(this.zoom) ? this.zoom : null;
    if (zoom) this.root.prepend(this.#crumbs(page, zoom));
    else if (this.zoom) this.root.prepend(Object.assign(document.createElement('p'), { className: 'missing', textContent: 'That block is not on this page any more.' }));
    const view = (el, n, q) => mountQuery(el.appendChild(document.createElement('div')), [null, `parent:${n.id} ${q}`], { block: n, renderText, asView: true });
    this.view = new OutlineView(host, this.outline, { link: (id) => pageLink(page.title, id), renderText, zoom, view });
    this.view.render();
    this.editor = new Editor(this.view, this.outline);
    this.editor.onEdge = this.onEdge;
    this.editor.selection = this.selection;
    this.selection.clear();
    selectWithShift(this);
    this.autocomplete?.close();
    this.autocomplete?.box.remove();
    this.autocomplete = new Autocomplete(this.editor);
    new Drag(this.view, this.outline, this.abort.signal);
    this.slash?.list.el.remove();
    this.slash = new SlashMenu(this.editor);
    const opened = zoom && this.outline.model.get(zoom);
    if (this.announce && opened && !opened.text && !this.outline.model.hasChildren(zoom)) this.editor.edit(zoom, 'end');   // a new note, to write in
    const add = document.createElement('button');
    add.className = 'add-block' + (!this.bodied && !blocks?.length && !zoom ? ' empty-ready' : '');
    add.textContent = this.bodied ? 'Add a note' : blocks?.length ? '' : 'Write a note…';
    add.hidden = !!zoom;
    host.hidden = !!this.bodied;
    add.setAttribute('aria-label', 'Add a block');
    add.addEventListener('click', () => (this.bodied ? this.#addAndOpen() : this.#addAtEnd()));
    this.root.append(add);
    this.before = Object.assign(document.createElement('div'), { className: 'page-views before' });
    this.body = Object.assign(document.createElement('div'), { className: 'page-views body' });
    this.after = Object.assign(document.createElement('div'), { className: 'page-views after' });
    host.before(this.before);
    host.after(this.body);
    this.root.append(this.after);
    this.drawn = null;
    this.drawViews();
    if (this.announce) this.root.dispatchEvent(new CustomEvent('notd:page', { bubbles: true, detail: { page } }));
  }

  /** What views get to know: { page, journal, zoom, big, size, renderText }. */
  #ctx() {
    return { page: this.page, journal: this.journal, zoom: this.view?.zoom ?? this.zoom ?? null, big: this.big, size: this.size, renderText };
  }

  /** The view shown in place of the outline, if any: the first placed in the body (none when zoomed). */
  #body() {
    return this.zoom ? null : layouts.for(this.page, this.#ctx()).find((v) => v.place === 'body') ?? null;
  }

  /** The views this kind of page shows before, instead of and after its tree; again only if they changed. */
  drawViews() {
    if (!this.page || !this.before) return;
    const body = this.#body();
    if (!!body !== !!this.bodied) return this.reload();   // a plugin's view now takes the outline's place, or no longer does
    const ctx = this.#ctx();
    const views = layouts.for(this.page, ctx).filter((v) => v.place !== 'body' || v === body);
    if (this.drawn?.length === views.length && views.every((v, i) => v === this.drawn[i])) return;   // another page's kind was added
    this.drawn = views;
    this.before.replaceChildren();
    this.body.replaceChildren();
    this.after.replaceChildren();
    for (const v of views) {
      const box = Object.assign(document.createElement('section'), { className: `page-view view-${v.id.replace(/[^\w-]/g, '-')}` });
      box.dataset.view = v.id;
      ({ before: this.before, body: this.body }[v.place] ?? this.after).append(box);
      showView(box, v, ctx);
    }
  }

  /** Page › ancestor › ... links above a zoomed block. */
  #crumbs(page, id) {
    const nav = document.createElement('nav');
    nav.className = 'crumbs';
    nav.setAttribute('aria-label', 'Where this block is');
    const link = (text, href) => Object.assign(document.createElement('a'), { textContent: text, href });
    const parts = [link(page.title, pageLink(page.title))];
    const chain = [];
    for (let n = this.outline.model.get(this.outline.model.get(id).parent); n; n = this.outline.model.get(n.parent)) chain.unshift(n);
    for (const n of chain) parts.push(link(shortText(n.text), pageLink(page.title, n.id)));
    for (const [i, a] of parts.entries()) { if (i) nav.append(' › '); nav.append(a); }
    return nav;
  }

  /** A new block at the end of the page, unless the last one is still empty. */
  #addAtEnd() {
    const top = this.outline.model.children(this.page.id);
    const last = top.at(-1);
    const id = last && last.text === '' && !this.outline.model.hasChildren(last.id) ? last.id
      : this.outline.create({ parent: this.page.id, after: last?.id ?? null });
    const add = this.root.querySelector('.add-block');
    if (add) { add.textContent = ''; add.classList.remove('empty-ready'); }
    this.editor.edit(id, 'end');
  }

  /** A new note at the end of a page shown as a view, opened on its own to write in. */
  async #addAndOpen() {
    const id = newId();
    try {
      await api.ops([{ op: 'create', id, parent: this.page.id, text: '' }]);
    } catch (e) {
      return notice(`The note was not added: ${e.message}`, { error: true });
    }
    location.hash = pageLink(this.page.title, id);
  }

  /** A page that does not exist yet: ready to type immediately, created lazily on first input. */
  #missing(title) {
    this.page = null;
    this.view = null;
    const commit = async (el) => {
      if (this.#creating) return;
      const first = el.textContent ?? '';
      this.#creating = true;
      const pageId = newId();
      const blockId = newId();
      try {
        await api.ops([
          { op: 'create', kind: 'page', id: pageId, title },
          { op: 'create', id: blockId, parent: pageId, text: first },
        ]);
        const latest = el.isConnected ? (el.textContent ?? first) : first;
        forgetCached();
        await this.show(title);
        if (this.outline.model.has(blockId)) {
          if (latest !== first) this.outline.edit(blockId, latest);
          this.editor?.edit(blockId, latest.length);
        }
      } catch (e) {
        notice(`Could not create page: ${e.message}`, { error: true });
      } finally {
        this.#creating = false;
      }
    };
    render(html`<div class="outline"><div class="block ghost"><div class="row">
      <button class="toggle" hidden tabindex="-1"></button>
      <span class="bullet"></span>
      <div class="content" contenteditable="plaintext-only" data-placeholder="Start writing to create this page…"
        @input=${(e) => { if (e.target.textContent) commit(e.target); }}
        @keydown=${(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); commit(e.target); } }}></div>
    </div></div></div>`, this.root);
    if (this.announce) this.root.querySelector('.ghost .content')?.focus({ preventScroll: true });
  }
  #creating = false;
}

export { isJournal };

function shortText(text) {
  const line = text.replace(/^#{1,3} /, '').split('\n')[0];
  return line.length > 40 ? line.slice(0, 39) + '…' : line || '(empty)';
}
