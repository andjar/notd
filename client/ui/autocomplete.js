// Suggestions while typing, at the caret. After [[ or #: matching page titles
// (aliases count); picking a title that does not exist yet is fine, the page
// appears when it is first opened. After `{`: the fields in use, most used
// first, with a near miss for a typo ("deadlnie": did you mean deadline?) and
// a new field; picking one writes `{key:: }` and goes on to its value. After
// `{key::`: the values that field has had, or, for a field that holds dates,
// what the typed date means ("fri" is 2026-12-04), Today, Tomorrow and the
// date picker. Arrow keys move, Enter or Tab picks, Escape closes.

import { api } from '../lib/api.js';
import { cached } from '../lib/cache.js';
import { typedLink, suggest, completion } from '../lib/links.js';
import { typedField, suggestKeys, suggestValues } from '../lib/fields.js';
import { parseDate, dateValue, addDays } from '../lib/dates.js';
import { today, dayLabel } from '../lib/route.js';
import { readText, getCaret, setCaret } from './editor.js';
import { askDate } from './datepicker.js';

let pages = null;
export function forgetPages() { pages = null; }
async function allPages() {
  if (!pages) {
    pages = api.pages().catch(() => { pages = null; return []; }); // do not pin transient network failure
  }
  return pages;
}
const fieldsInUse = () => cached('fields', () => api.fields()).catch(() => []);
const valuesOf = (key) => cached(`fields:${key}`, () => api.fields(key)).catch(() => []);

/** Fields that hold dates even in a notebook where none has been written yet. */
const DATE_KEYS = new Set(['date', 'deadline', 'scheduled', 'start', 'done', 'published', 'finished', 'review', 'archived']);

export class Autocomplete {
  constructor(editor) {
    this.editor = editor;
    this.box = document.createElement('ul');
    this.box.className = 'suggest';
    this.box.setAttribute('role', 'listbox');
    this.box.hidden = true;
    document.body.append(this.box);
    this.items = [];
    this.active = 0;
    this.at = null;            // { id, caret } where the suggestions were made
    const root = editor.view.root;
    root.addEventListener('input', () => this.#update());
    root.addEventListener('keydown', (e) => this.#key(e), true); // before the editor's keys
    root.addEventListener('focusout', () => setTimeout(() => {
      if (!document.activeElement?.matches?.('.content[contenteditable]')) this.close(); // only when editing really ended
    }, 150));
    this.box.addEventListener('mousedown', (e) => {
      if (e.button !== 0) return;
      const li = e.target.closest('li');
      if (li) { e.preventDefault(); this.#pick(Number(li.dataset.i)); }
    });
  }

  get open() { return !this.box.hidden; }

  async #update() {
    const id = this.editor.editing;
    const content = id && this.editor.view.contentOf(id);
    if (!content) return this.close();
    const text = readText(content);
    const caret = getCaret(content);
    const link = typedLink(text, caret);
    const field = !link && typedField(text, caret);
    const items = link
      ? (link.kind === '#' && link.query === '' ? [] : link.kind === '((' ? await this.#refItems(link) : await this.#linkItems(link))
      : field ? await this.#fieldItems(field) : [];
    if (this.editor.editing !== id || getCaret(content) !== caret) return;   // typed on meanwhile: the next input event answers
    if (!items.length) return this.close();
    this.items = items;
    this.at = { id, caret };
    this.active = 0;
    this.#draw(content);
  }

  async #linkItems(link) {
    const list = suggest(await allPages(), link.query);
    const q = link.query.trim();
    const put = (title) => () => this.#replace(link.start, completion(link.kind, title), { skip: link.kind === '[[' ? ']]' : '' });
    return [...list.map((t) => ({ label: t, pick: put(t) })),
      ...(q && !list.some((t) => t.toLowerCase() === q.toLowerCase()) ? [{ label: `New page: ${q}`, pick: () => { put(q)(); forgetPages(); } }] : [])];
  }

  /** Block-reference suggestions after `((`: searches blocks via /api/v1/search once 2+ chars are typed. */
  async #refItems(link) {
    const q = link.query.trim();
    if (q.length < 2) return [];
    const hits = await api.search(q, 10).catch(() => []);
    return hits.filter((r) => r.node.kind === 'block').slice(0, 8).map((r) => {
      const line = r.node.text.replace(/^#{1,3} /, '').split('\n')[0].trim();
      return {
        label: line.length > 52 ? line.slice(0, 51) + '…' : line || '(empty)',
        note: r.pageTitle ?? '',
        pick: () => this.#replace(link.start, `((${r.node.id}))`, { skip: '))' }),
      };
    });
  }

  async #fieldItems(f) {
    const inUse = await fieldsInUse();
    if (f.part === 'key') {
      const q = f.query.trim();
      const key = (k) => () => {                    // in the middle of a field's key, its value stays
        const rest = this.#after().match(/^[A-Za-z0-9_.-]*:: ?/);
        this.#replace(f.start, `{${k}:: `, rest ? { through: rest[0].length } : { close: '}' });
        this.#update();
      };
      const note = (k) => (k.near ? 'did you mean this?' : `${k.kind && k.kind !== 'text' ? `${k.kind}, ` : ''}${k.count} ${k.count === 1 ? 'note' : 'notes'}`);
      const list = suggestKeys(inUse, q);
      return [...list.map((k) => ({ label: k.key, note: note(k), pick: key(k.key) })),
        ...(q && !inUse.some((k) => k.key === q.toLowerCase()) ? [{ label: `New field: ${q}`, pick: key(q) }] : [])];
    }
    const value = (v) => () => this.#replace(f.start, v, { close: '}', past: true, through: this.#after().match(/^[^}{\n]*(?=\})/)?.[0].length ?? 0 });
    if (DATE_KEYS.has(f.key) || inUse.find((k) => k.key === f.key)?.kind === 'date') {
      const now = today();
      const typed = f.query.trim() ? parseDate(f.query, now) : null;
      const day = (d, label) => ({ label: label ?? dateValue(d), note: dayLabel(d.day) + (d.time ? ` ${d.time}` : ''), pick: value(dateValue(d)) });
      const calendar = { label: 'Pick on a calendar…', pick: () => this.#calendar(f) };
      if (f.query.trim()) return typed ? [day(typed), calendar] : [calendar];
      return [day({ day: now, time: null }, 'Today'), day({ day: addDays(now, 1), time: null }, 'Tomorrow'), calendar];
    }
    return suggestValues(await valuesOf(f.key), f.query).map((v) => ({ label: v.value, note: String(v.count), pick: value(v.value) }));
  }

  #draw(content) {
    this.box.replaceChildren(...this.items.map((it, i) => {
      const li = document.createElement('li');
      li.dataset.i = i;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', String(i === this.active));
      li.className = i === this.active ? 'active' : '';
      li.textContent = it.label;
      if (it.note) li.append(Object.assign(document.createElement('span'), { className: 'suggest-note', textContent: it.note }));
      return li;
    }));
    const sel = getSelection();
    const r = sel.rangeCount ? sel.getRangeAt(0).getClientRects()[0] : null;
    const at = r ?? content.getBoundingClientRect();
    this.box.hidden = false;
    const h = this.box.offsetHeight;
    const top = at.bottom + 4 + h > innerHeight && at.top - h - 4 > 8 ? at.top - h - 4 : Math.max(8, Math.min(at.bottom + 4, innerHeight - h - 8));
    this.box.style.left = `${Math.max(8, Math.min(at.left, innerWidth - Math.max(260, this.box.offsetWidth + 8)))}px`;
    this.box.style.top = `${top}px`;
    this.box.querySelector('.active')?.scrollIntoView({ block: 'nearest' });
  }

  #key(e) {
    if (!this.open || e.isComposing) return;
    const stop = () => { e.preventDefault(); e.stopImmediatePropagation(); };
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      stop();
      this.active = (this.active + (e.key === 'ArrowDown' ? 1 : -1) + this.items.length) % this.items.length;
      this.#draw(this.editor.view.contentOf(this.at.id));
    } else if (e.key === 'Enter' || e.key === 'Tab') {
      stop();
      this.#pick(this.active);
    } else if (e.key === 'Escape') {
      stop();
      this.close();
    } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
      queueMicrotask(() => this.#update());
    }
  }

  #pick(i) {
    const item = this.items[i];
    const at = this.at;
    this.close();
    this.at = at;
    item?.pick();
    this.at = null;
  }

  /** The text after the caret where the suggestions were made. */
  #after() {
    const content = this.at && this.editor.view.contentOf(this.at.id);
    return content ? readText(content).slice(this.at.caret) : '';
  }

  /**
   * Puts insert in place of what was typed from start to the caret, and `through` more characters after
   * it (the rest of a value being changed). skip: text right after that the insert already ends with (a
   * typed ]]); close: text to add after it unless it is there already (the } of a field), with the caret
   * before it, or past it with past.
   */
  #replace(start, insert, { skip = '', close = '', past = false, through = 0 } = {}) {
    const { id, caret } = this.at ?? {};
    const content = id && this.editor.view.contentOf(id);
    if (!content) return;
    const text = readText(content);
    let end = caret + through;
    if (skip && text.slice(end, end + skip.length) === skip) end += skip.length;
    this.editor.checkpoint?.();
    const closed = close && text.startsWith(close, end);
    const next = text.slice(0, start) + insert + (close && !closed ? close : '') + text.slice(end);
    content.textContent = next;
    setCaret(content, start + insert.length + (past ? close.length : 0));
    this.editor.outline.edit(id, next, { undoable: true });
    this.editor.savedText = next;
    this.at = { id, caret: start + insert.length };
  }

  /** The date picker for the field being typed: the field is closed first, so the picker's answer goes into it. */
  #calendar(f) {
    this.#replace(f.start, f.query, { close: '}' });
    askDate({ id: this.at.id, outline: this.editor.outline, editor: this.editor }, f.key);
  }

  close() {
    this.box.hidden = true;
    this.at = null;
  }
}
