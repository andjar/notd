// Selecting several blocks and acting on them together. Escape while editing
// leaves the block selected; Shift+↑ / ↓ on the first / last line of the block
// being edited, or Shift+click on another block, selects the blocks between.
// Then:
//
//   ↑ / ↓              select the block above / below      Shift+↑ / ↓   grow or shrink the selection
//   Enter              edit the first selected block       Escape        end the selection (so does a click)
//   Backspace, Delete  delete them                         Ctrl+A        select every block (Cmd on a Mac)
//   Tab / Shift+Tab    indent / outdent them               Alt+Shift+↑/↓ move them up / down
//   Ctrl+C / Ctrl+X    copy / cut them, as an outline      Ctrl+Z        undo, all of it at once
//
// Commands see the selection as ctx.ids (and ctx.tops, the selected blocks not
// under another selected one), so archiving, ticking tasks and the block menu
// act on all of them. Copied blocks paste back as blocks, and so does a
// Markdown outline copied from elsewhere (lib/blocks-text.js).

import { BLOCKS_TYPE, blockTrees, outlineText, parseOutline } from '../lib/blocks-text.js';

let active = null;   // the selection with blocks in it, if any: one at a time, across the journal's days

/** The selection with blocks in it, or null. */
export const activeSelection = () => (active?.ids.length && active.screen.view?.root.isConnected ? active : null);

export class Selection {
  constructor(screen) {
    this.screen = screen;
    this.ids = [];
    this.anchor = null;
    this.focus = null;
  }

  get model() { return this.screen.outline.model; }

  /** Selects the visible blocks from anchor to focus (in the order they are shown), and what is shown under the last. */
  select(anchor, focus = anchor) {
    const vis = this.screen.view.visible().map((b) => b.id);
    const a = vis.indexOf(anchor);
    const f = vis.indexOf(focus);
    if (a < 0 || f < 0) return this.clear();
    if (active && active !== this) active.clear();
    active = this;
    this.anchor = anchor;
    this.focus = focus;
    let end = Math.max(a, f);
    const range = vis.slice(Math.min(a, f), end + 1);
    while (end + 1 < vis.length && range.some((r) => this.model.isInSubtree(r, vis[end + 1]))) range.push(vis[++end]);
    this.ids = range;
    this.mark();
    document.activeElement?.blur?.();
  }

  clear() {
    if (!this.ids.length) return;
    this.ids = [];
    this.anchor = this.focus = null;
    if (active === this) active = null;
    this.mark();
  }

  /** Shows which blocks are selected (again after the outline redraws them). */
  mark() {
    const set = new Set(this.ids);
    for (const el of this.screen.view?.root.querySelectorAll('.block') ?? []) {
      const on = set.has(el.dataset.id);
      el.classList.toggle('selected', on);
      el.setAttribute('aria-selected', String(on));
    }
  }

  /** The selected blocks that are not under another selected one: what moves, deletes and copies. */
  tops() {
    const set = new Set(this.ids);
    return this.ids.filter((id) => {
      for (let p = this.model.get(id)?.parent; p; p = this.model.get(p)?.parent) if (set.has(p)) return false;
      return this.model.has(id);
    });
  }

  key(e) {
    const mod = e.ctrlKey || e.metaKey;
    const o = this.screen.outline;
    const vis = () => this.screen.view.visible().map((b) => b.id);
    const done = () => { e.preventDefault(); e.stopImmediatePropagation(); };
    if (e.key === 'Escape') return done(), this.clear();
    const zoom = this.screen.view?.zoom ?? null;
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && !mod) {
      const dir = e.key === 'ArrowUp' ? -1 : 1;
      if (e.altKey && e.shiftKey) {                          // move them, keeping their order
        done();
        const tops = this.tops().filter((id) => id !== zoom);
        for (const id of dir < 0 ? tops : [...tops].reverse()) o.shift(id, dir);
        return this.#keep();
      }
      if (e.altKey) return;
      done();
      const list = vis();
      const down = list.indexOf(this.focus) >= list.indexOf(this.anchor);
      const from = !e.shiftKey ? (dir < 0 ? this.ids[0] : this.ids.at(-1)) : dir > 0 && down ? this.ids.at(-1) : this.focus;
      const next = list[list.indexOf(from) + dir];   // past what is shown under the last selected block, going down
      if (!next) return;
      return e.shiftKey ? this.select(this.anchor, next) : this.select(next);
    }
    if (e.key === 'Enter' && !mod && !e.altKey && !e.shiftKey) {
      done();
      const first = this.ids[0];
      this.clear();
      return this.screen.editor.edit(first, 'end');
    }
    if (e.key === 'Backspace' || e.key === 'Delete') {
      done();
      const tops = this.tops().filter((id) => id !== zoom);
      if (!tops.length) return;
      const list = vis();
      const before = list[list.indexOf(tops[0]) - 1];
      for (const id of tops) o.remove(id);          // one microtask: one undo step
      this.clear();
      if (before && this.model.has(before)) this.select(before);
      return;
    }
    if (e.key === 'Tab' && !mod && !e.altKey) {
      done();
      const tops = this.tops().filter((id) => id !== zoom && (!e.shiftKey || this.model.get(id)?.parent !== zoom));
      for (const id of e.shiftKey ? [...tops].reverse() : tops) e.shiftKey ? o.outdent(id) : o.indent(id);
      return this.#keep();
    }
    if (mod && (e.key === 'a' || e.key === 'A') && !e.shiftKey && !e.altKey) {
      done();
      const list = vis();
      return this.select(list[0], list.at(-1));
    }
  }

  /** After moving blocks: the same ones selected, drawn as such. */
  #keep() {
    const keep = new Set(this.ids);
    queueMicrotask(() => {
      const still = this.screen.view.visible().map((b) => b.id).filter((id) => keep.has(id));
      if (!still.length) return this.clear();
      this.ids = still;
      if (!keep.has(this.anchor)) this.anchor = still[0];
      if (!keep.has(this.focus)) this.focus = still.at(-1);
      this.mark();
    });
  }

  /** The selection for the clipboard: the blocks as an outline, and exactly, as JSON. */
  copy(e, cut) {
    const zoom = this.screen.view?.zoom ?? null;
    const tops = this.tops();
    const trees = blockTrees(this.model, tops);
    e.clipboardData.setData('text/plain', outlineText(trees));
    e.clipboardData.setData(BLOCKS_TYPE, JSON.stringify(trees));
    e.preventDefault();
    if (cut) {
      for (const id of tops.filter((x) => x !== zoom)) this.screen.outline.remove(id);
      this.clear();
    }
  }
}

/**
 * Pastes blocks (copied from notd, or a Markdown outline) at the block being edited: into it when it is
 * empty, else after it, as siblings with their children (or as children when pasting into the zoomed root).
 */
export function pasteBlocks(screen, e) {
  if (e.defaultPrevented) return false;
  const id = screen.editor?.editing;
  if (!id) return false;
  let trees = null;
  try { trees = JSON.parse(e.clipboardData.getData(BLOCKS_TYPE) || 'null'); } catch { trees = null; }
  trees ??= parseOutline(e.clipboardData.getData('text/plain'));
  if (!Array.isArray(trees) || !trees.length) return false;
  e.preventDefault();
  const o = screen.outline;
  const here = o.model.get(id);
  const zoomed = id === screen.view?.zoom;
  const empty = !zoomed && here.text === '' && !o.model.hasChildren(id);
  screen.editor.finish();
  let last = null;                                   // the last block pasted, in outline order: the caret goes there
  const put = (tree, parent, after) => {
    const nid = last = o.create({ parent, after, text: String(tree.text ?? '') });
    let prev = null;
    for (const c of tree.children ?? []) prev = put(c, nid, prev);
    return nid;
  };
  let parent = zoomed ? id : here.parent;
  let after = zoomed ? null : id;
  for (const t of trees) after = put(t, parent, after);
  if (empty) o.remove(id);
  screen.editor.edit(last, 'end');
  return true;
}

/** Shift+click on a block selects from the block being edited (or where the selection started) to it. */
export function selectWithShift(screen) {
  const root = screen.view.root;
  const target = (e) => (e.shiftKey && e.button === 0 && !e.target.closest('a, button, input, [data-command], .widget, .view, .child-view') ? e.target.closest('.block')?.dataset.id : null);
  root.addEventListener('mousedown', (e) => {
    const id = target(e);
    if (!id) return;
    e.preventDefault();
    e.stopPropagation();
    const from = screen.editor.editing ?? (active === screen.selection ? screen.selection.anchor : null) ?? id;
    screen.editor.finish();
    screen.selection.select(from, id);
  }, true);
  root.addEventListener('click', (e) => { if (target(e)) { e.preventDefault(); e.stopPropagation(); } }, true);
}

// The selection's keys, clipboard and end: one set of listeners for every page on screen.
const typing = (el) => el?.closest?.('input, textarea, select, [contenteditable], .menu, .datepicker');
document.addEventListener('keydown', (e) => { const sel = activeSelection(); if (sel && !typing(e.target)) sel.key(e); }, true);
for (const type of ['copy', 'cut']) {
  document.addEventListener(type, (e) => {
    const sel = activeSelection();
    if (sel && !typing(e.target) && !String(getSelection())) sel.copy(e, type === 'cut');
  });
}
document.addEventListener('pointerdown', (e) => {
  if (e.button === 0 && !e.shiftKey && !e.target.closest('.menu, .suggest, .datepicker')) activeSelection()?.clear();
}, true);
