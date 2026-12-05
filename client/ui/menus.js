// The three ways to pick a command with a list: the palette (Ctrl/Cmd+K), the
// slash menu (type / in a block) and a block's menu (right-click or long-press
// its bullet). They share one small list component.

import { commands, keyLabel } from '../lib/commands.js';
import { api } from '../lib/api.js';
import { cached, forgetCached } from '../lib/cache.js';
import { suggest } from '../lib/links.js';
import { newId } from '../lib/keys.js';
import { dayLabel } from '../lib/route.js';
import { notice } from '../lib/notice.js';
import { readText, getCaret, setCaret } from './editor.js';

const fold = (s) => s.toLocaleLowerCase();

class List {
  constructor(className) {
    this.el = document.createElement('div');
    this.el.className = 'menu ' + className;
    this.el.setAttribute('role', 'listbox');
    this.el.hidden = true;
    this.items = [];
    this.active = 0;
    this.onPick = null;
    this.el.addEventListener('mousedown', (e) => {
      if (e.button !== 0) return;
      const li = e.target.closest('[data-i]');
      if (li) { e.preventDefault(); this.pick(Number(li.dataset.i)); }
    });
    document.body.append(this.el);
  }

  show(items, onPick, at) {
    this.items = items;
    this.onPick = onPick;
    this.active = 0;
    this.draw();
    this.el.hidden = !items.length;
    if (at && items.length) {
      const h = this.el.offsetHeight;
      const w = Math.max(260, this.el.offsetWidth);
      const top = at.top + h > innerHeight - 8 && at.top - h - 24 > 8 ? at.top - h - 24 : Math.max(8, Math.min(at.top, innerHeight - h - 8));
      this.el.style.left = `${Math.max(4, Math.min(at.left, innerWidth - w - 8))}px`;
      this.el.style.top = `${top}px`;
    }
  }

  draw() {
    const list = this.el.querySelector('ul') ?? this.el.appendChild(document.createElement('ul'));
    list.replaceChildren(...this.items.map((c, i) => {
      const li = document.createElement('li');
      li.dataset.i = i;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', String(i === this.active));
      li.className = i === this.active ? 'active' : '';
      const t = Object.assign(document.createElement('span'), { className: 'menu-main' });
      t.append(Object.assign(document.createElement('span'), { className: 'menu-title', textContent: c.title }));
      if (c.snippet) t.append(Object.assign(document.createElement('span'), { className: 'menu-snippet', innerHTML: c.snippet }));
      li.append(t);
      if (c.key) li.append(Object.assign(document.createElement('kbd'), { textContent: keyLabel(c.key) }));
      else if (c.badge) li.append(Object.assign(document.createElement('span'), { className: 'menu-badge', textContent: c.badge }));
      return li;
    }));
    list.querySelector('.active')?.scrollIntoView({ block: 'nearest' });
  }

  /** Arrow keys, Enter, Tab and Escape while the list is open. True when the key was used. */
  key(e) {
    if (this.el.hidden || e.isComposing) return false;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (!this.items.length) return false;
      this.active = (this.active + (e.key === 'ArrowDown' ? 1 : -1) + this.items.length) % this.items.length;
      this.draw();
    } else if (e.key === 'Enter' || e.key === 'Tab') {
      if (!this.items.length) return false;
      this.pick(this.active, e.shiftKey);
    } else if (e.key === 'Escape') {
      this.hide();
    } else {
      return false;
    }
    e.preventDefault();
    e.stopImmediatePropagation();
    return true;
  }

  pick(i, shift = false) {
    const item = this.items[i];
    const fn = this.onPick;
    this.hide();
    if (item && fn) fn(item, shift);
  }

  hide() { this.el.hidden = true; }
  get open() { return !this.el.hidden; }
}

/** Every word typed is somewhere in the command's title (or id): "query open" finds "Query: open tasks". */
const match = (q) => {
  const words = fold(q ?? '').split(/\s+/).filter(Boolean);
  return (c) => { const t = fold(c.title) + ' ' + fold(c.id); return words.every((w) => t.includes(w)); };
};

/**
 * Unified Quick Switcher, Full-Text Search & Command Palette (Ctrl/Cmd+K).
 * Empty: recent pages; typing: instant fuzzy page titles + debounced full-text block search;
 * starting with ">": commands (or Ctrl+Shift+P). Shift+Enter opens a page in the right sidebar.
 */
export class Palette {
  constructor(go) {
    this.go = go;
    this.list = new List('palette');
    this.input = document.createElement('input');
    this.input.type = 'text';
    this.input.placeholder = 'Jump to page, search notes, or type > for commands…';
    this.input.setAttribute('aria-label', 'Search or command');
    this.list.el.prepend(this.input);
    this.timer = 0;
    this.hits = [];
    this.seq = 0;
    this.input.addEventListener('input', () => this.#onInput());
    this.input.addEventListener('keydown', (e) => this.list.key(e));
    this.input.addEventListener('blur', (e) => {
      if (this.list.el.contains(e.relatedTarget)) return;
      setTimeout(() => { if (!this.list.el.contains(document.activeElement)) this.list.hide(); }, 150);
    });
  }

  open(ctx, initial = '') {
    this.ctx = ctx;
    this.hits = [];
    this.input.value = initial;
    this.list.el.hidden = false;
    this.input.focus(); // focus first so any active editor finishes and updates context
    this.#render();
  }

  #onInput() {
    clearTimeout(this.timer);
    const v = this.input.value;
    if (v.startsWith('>') || !v.trim()) { this.hits = []; this.#render(); return; }
    this.#render();
    const ask = v.trim();
    const token = ++this.seq;
    this.timer = setTimeout(async () => {
      const res = await api.search(ask, 12).catch(() => null);
      if (res && token === this.seq && this.list.open && this.input.value.trim() === ask) { this.hits = res; this.#render(); }
    }, 140);
  }

  async #render() {
    const raw = this.input.value;
    if (raw.startsWith('>')) {
      const items = commands.available(this.ctx, (c) => !c.slashOnly && c.id !== 'palette.open').filter(match(raw.slice(1)));
      this.list.show(items, (c) => commands.run(c.id, this.ctx));
      this.list.el.hidden = false;
      return;
    }
    const q = raw.trim();
    let items = [];
    if (!q) {
      let recent = [];
      try { recent = JSON.parse(localStorage.getItem('notd.recent') ?? '[]') ?? []; } catch { recent = []; }
      items = [...recent.slice(0, 10).map((t) => ({ kind: 'page', title: dayLabel(t), rawTitle: t, badge: 'Recent' })),
        { kind: 'commands', title: 'Run a command…', badge: '>' }];
    } else {
      const pages = await cached('pages', () => api.pages()).catch(() => []);
      if (!this.list.open || this.input.value.trim() !== q) return;
      const titles = suggest(pages, q, 8);
      const seen = new Set(titles.map((t) => t.toLowerCase()));
      items = titles.map((t) => ({ kind: 'page', title: dayLabel(t), rawTitle: t, badge: 'Page' }));
      for (const r of this.hits) {
        if (r.node.kind === 'page' && !seen.has((r.node.title ?? '').toLowerCase())) {
          items.push({ kind: 'page', title: dayLabel(r.node.title), rawTitle: r.node.title, badge: 'Page' });
        } else if (r.node.kind !== 'page') {
          items.push({ kind: 'block', title: dayLabel(r.pageTitle ?? ''), rawTitle: r.pageTitle, block: r.node.id, snippet: r.snippet });
        }
      }
      if (!pages.some((p) => p.title.toLowerCase() === q.toLowerCase())) {
        items.push({ kind: 'create', title: `Create page “${q}”`, rawTitle: q, badge: 'New' });
      }
    }
    this.list.show(items, (it, shift) => this.#choose(it, shift));
    this.list.el.hidden = false;
  }

  async #choose(it, shift) {
    if (it.kind === 'commands') return this.open(this.ctx, '>');
    if (it.kind === 'create') {
      try { await api.ops([{ op: 'create', kind: 'page', id: newId(), title: it.rawTitle }]); forgetCached(); }
      catch (e) { if (e.code !== 'title_taken') return notice(`Could not create page: ${e.message}`, { error: true }); }
    }
    if (shift) document.dispatchEvent(new CustomEvent('notd:open-right', { detail: { title: it.rawTitle, block: it.block ?? null } }));
    else this.go?.(it.rawTitle, it.block ?? null);
  }
}

/** The slash menu in a block: "/" then a few letters lists matching commands. */
export class SlashMenu {
  constructor(editor) {
    this.editor = editor;
    this.list = new List('slash');
    const root = editor.view.root;
    root.addEventListener('input', () => this.#update());
    root.addEventListener('keydown', (e) => {
      if (this.list.key(e)) return;
      if (this.list.open && (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End')) {
        queueMicrotask(() => this.#update());
      }
    }, true);
    root.addEventListener('focusout', () => setTimeout(() => {
      if (!document.activeElement?.matches?.('.content[contenteditable]')) this.list.hide();
    }, 150));
  }

  #update() {
    const id = this.editor.editing;
    const content = id && this.editor.view.contentOf(id);
    if (!content) return this.list.hide();
    const text = readText(content);
    const caret = getCaret(content);
    if (document.querySelector('.suggest:not([hidden])')) return this.list.hide(); // do not overlap Autocomplete
    const m = text.slice(0, caret).match(/(^|\s)\/([\p{L}\p{N} -]{0,20})$/u);
    if (!m || m[2].endsWith('  ')) return this.list.hide();
    const start = caret - m[2].length - 1;
    const ctx = { ...commands.context(id), ...this.#ctx(id, content, start, caret) };
    const items = commands.available(ctx, (c) => c.slash).filter(match(m[2].trim()));
    const r = getSelection().rangeCount ? getSelection().getRangeAt(0).getClientRects()[0] : null;
    const at = r ?? content.getBoundingClientRect();
    this.list.show(items, (c) => commands.run(c.id, this.#ctx(id, content, start, Math.max(start, getCaret(content)))), { left: at.left, top: at.bottom + 4 });
  }

  /** The context a slash command runs in: insert(text) replaces the typed /word with text. */
  #ctx(id, content, start, end) {  // eslint-disable-line no-param-reassign: start moves if a space goes
    return {
      id,
      insert: (insert, caretAt = insert.length) => {
        const text = readText(content);
        const safeEnd = Math.max(start, end);
        this.editor.checkpoint?.();
        // Taking the /word out entirely also takes the space typed before it.
        const from = insert === '' && start > 0 && text[start - 1] === ' ' && (safeEnd === text.length || text[safeEnd] === ' ') ? start - 1 : start;
        const next = text.slice(0, from) + insert + text.slice(safeEnd);
        start = from;
        content.textContent = next;
        setCaret(content, start + caretAt);
        this.editor.outline.edit(id, next, { undoable: true });
        this.editor.savedText = next;
      },
    };
  }
}

/** A block's menu: right-click (or long-press) its bullet, or Shift+F10 / ContextMenu on a block. */
export class BlockMenu {
  constructor() {
    this.list = new List('block-menu');
    const openFor = (id, at) => {
      const items = commands.available(commands.context(id), (c) => c.menu === 'block');
      this.list.show(items, (c) => commands.run(c.id, { id }), at);
    };
    document.addEventListener('contextmenu', (e) => {
      const bullet = e.target.closest('.block > .row > .bullet');
      if (!bullet) return;
      e.preventDefault();
      openFor(bullet.closest('.block').dataset.id, { left: e.clientX, top: e.clientY });
    });
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'ContextMenu' && !(e.key === 'F10' && e.shiftKey)) return;
      const block = document.activeElement?.closest?.('.block');
      if (!block?.dataset.id) return;
      e.preventDefault();
      const r = (block.querySelector(':scope > .row > .bullet') ?? block).getBoundingClientRect();
      openFor(block.dataset.id, { left: r.left, top: r.bottom + 4 });
    });
    document.addEventListener('pointerdown', (e) => { if (!this.list.el.contains(e.target)) this.list.hide(); });
    addEventListener('keydown', (e) => this.list.key(e), true);
  }
}
