// Editing blocks. One block is edited at a time: clicking its text turns it
// into a plain-text editable box holding the block's raw text; leaving it draws
// the text again. Keys follow other outliners:
//
//   Enter            split the block at the caret       Shift+Enter  a new line in the block
//   Tab / Shift+Tab  indent / outdent                   Escape       stop editing, the block left selected
//   Backspace at the start: join with the block above (an empty block is removed)
//   Delete at the end: join the block below onto this one
//   Up / Down on the first / last line: the block above / below; with Shift, select both (ui/selection.js)
//   Alt+Shift+Up / Down: move the block                 Ctrl+Up / Down: fold / unfold
//   Ctrl+Z / Ctrl+Shift+Z (Cmd on a Mac): undo / redo; text typed in the block is undone by the browser first

export class Editor {
  constructor(view, outline) {
    this.view = view;
    this.outline = outline;
    this.editing = null;     // id of the block being edited
    this.startText = '';     // its text when editing began
    this.savedText = '';     // last checkpointed text on outline.undoStack
    this.undoTimer = 0;
    const root = view.root;
    root.addEventListener('click', (e) => this.#click(e));
    root.addEventListener('keydown', (e) => this.#key(e));
    root.addEventListener('input', (e) => this.#input(e));
    root.addEventListener('focusin', (e) => {
      if (!e.target?.classList?.contains('content')) return;
      for (const el of root.querySelectorAll('.content[tabindex="0"]')) if (el !== e.target) el.tabIndex = -1;
      e.target.tabIndex = 0;
    });
    root.addEventListener('focusout', (e) => this.#blur(e));
  }

  get model() { return this.outline.model; }

  /** Commits any unrecorded typing in the current block as an undo step. */
  checkpoint() {
    clearTimeout(this.undoTimer);
    this.undoTimer = 0;
    const id = this.editing;
    if (!id) return;
    const content = this.view.contentOf(id);
    const cur = content ? readText(content) : this.model.get(id)?.text;
    if (cur !== undefined && cur !== this.savedText) {
      this.outline.edit(id, cur);
      this.outline.recordTextUndo(id, this.savedText);
      this.savedText = cur;
    }
  }

  /** Starts editing a block with the caret at a position ('start', 'end' or a number). */
  edit(id, caret = 'end') {
    if (this.editing && this.editing !== id) this.finish();
    const content = this.view.contentOf(id);
    const n = this.model.get(id);
    if (!content || !n) return;
    if (this.editing !== id) {
      this.editing = id;
      this.startText = n.text;
      this.savedText = n.text;
      this.view.element(id).classList.add('editing');
      content.classList.remove('md');
      content.contentEditable = 'plaintext-only';
      content.textContent = n.text;
      content.spellcheck = true;
    }
    content.focus({ preventScroll: true });
    setCaret(content, caret === 'start' ? 0 : caret === 'end' ? readText(content).length : caret);
    content.scrollIntoView({ block: 'nearest' });
  }

  /**
   * A change from elsewhere: if it is to the block being edited and nothing has been
   * typed in it here, show the new text and keep the caret where it was.
   */
  external(change) {
    const id = this.editing;
    if (!id || change.id !== id || (change.kind !== 'merge' && change.kind !== 'edit')) return;
    const content = this.view.contentOf(id);
    const n = this.model.get(id);
    if (!content || !n || readText(content) !== this.startText || n.text === this.startText) return;
    const caret = getCaret(content);
    content.textContent = n.text;
    this.startText = n.text;
    this.savedText = n.text;
    setCaret(content, Math.min(caret, n.text.length));
  }

  /** Replaces the whole text of the block being edited (a command did it), caret at the end. */
  replaceText(id, text) {
    const content = this.view.contentOf(id);
    if (this.editing !== id || !content) return this.outline.edit(id, text, { undoable: true });
    this.checkpoint();
    content.textContent = text;
    setCaret(content, text.length);
    this.outline.edit(id, text, { undoable: true });
    this.savedText = text;
  }

  /** Stops editing and draws the block's text again. */
  finish() {
    const id = this.editing;
    if (!id) return;
    this.checkpoint();
    this.editing = null;
    const content = this.view.contentOf(id);
    if (content) {
      this.outline.edit(id, readText(content));
      content.removeAttribute('contenteditable');
    }
    this.view.element(id)?.classList.remove('editing');
    if (this.model.has(id)) this.view.update({ kind: 'edit', id });
    this.outline.outbox.flushSoon?.();
  }

  #click(e) {
    const toggle = e.target.closest('.toggle');
    if (toggle) {
      const id = toggle.closest('.block').dataset.id;
      this.outline.setCollapsed(id, !this.model.get(id).collapsed);
      return;
    }
    const content = e.target.closest('.content');
    if (!content || e.target.closest('a, button, input')) return;
    if (e.target.closest('.widget') && !e.target.closest('.widget-edit')) return;   // a query's results: their own clicks
    const id = content.closest('.block').dataset.id;
    if (this.editing === id) return;
    this.edit(id, clickOffset(e, content, this.model.get(id).text));
  }

  #input(e) {
    if (!this.editing || e.isComposing || e.target !== this.view.contentOf(this.editing)) return;
    this.outline.edit(this.editing, readText(e.target));
    clearTimeout(this.undoTimer);
    this.undoTimer = setTimeout(() => this.checkpoint(), 600);
  }

  #blur(e) {
    if (!this.editing || this.busy) return;
    const id = this.editing;
    const content = this.view.contentOf(id);
    if (e.target !== content || content.contains(e.relatedTarget)) return;
    const emptyNew = this.startText === '' && readText(content) === '' && !this.model.hasChildren(id)
      && id !== this.view.zoom && !e.relatedTarget?.closest?.('.menu, .suggest, .datepicker, .toolbar')
      && !document.querySelector('.menu:not([hidden]), .datepicker');
    this.finish();
    if (emptyNew && this.model.has(id)) this.outline.remove(id);
  }

  #key(e) {
    const id = this.editing;
    if (e.isComposing) return;
    if (!id) {
      const content = e.target?.closest?.('.content');
      const blockId = content?.closest?.('.block')?.dataset.id;
      if (!blockId || e.target !== content) return;
      if ((e.key === 'Enter' || e.key === 'F2') && !e.ctrlKey && !e.metaKey && !e.altKey && !e.shiftKey) {
        e.preventDefault();
        this.edit(blockId, 'end');
      } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && !e.ctrlKey && !e.metaKey && !e.altKey && !e.shiftKey) {
        const list = this.view.visible();
        const i = list.findIndex((n) => n.id === blockId);
        const next = list[i + (e.key === 'ArrowDown' ? 1 : -1)];
        if (next) { e.preventDefault(); this.view.contentOf(next.id)?.focus(); }
      } else if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && !e.ctrlKey && !e.metaKey && !e.altKey && !e.shiftKey) {
        const n = this.model.get(blockId);
        if (n && this.model.hasChildren(blockId)) {
          const want = e.key === 'ArrowLeft';
          if (n.collapsed !== want) { e.preventDefault(); this.outline.setCollapsed(blockId, want); }
        }
      }
      return;
    }
    const content = this.view.contentOf(id);
    const o = this.outline;
    const m = this.model;
    const caret = getCaret(content);
    const text = readText(content);
    const mod = e.ctrlKey || e.metaKey;
    const go = (fn) => {
      e.preventDefault();
      this.busy = true;            // moving a focused element blurs it; that is not leaving the block
      try { fn(); } finally { this.busy = false; }
    };

    if (e.key === 'Enter' && !e.shiftKey && !mod && !e.altKey) {
      return go(() => {
        this.checkpoint();
        if (text === '' && !m.hasChildren(id) && id !== this.view.zoom && m.get(id)?.parent !== m.pageId && m.get(id)?.parent !== this.view.zoom) {
          if (o.outdent(id)) this.#refocus(id, 0);
          return;
        }
        const created = o.split(id, caret, id === this.view.zoom);  // the zoomed block gets a child, not a sibling out of view
        if (created) { this.#settle(id); this.edit(created, 'start'); }
      });
    }
    if (mod && !e.altKey && !e.shiftKey && (e.key === 'b' || e.key === 'B' || e.key === 'i' || e.key === 'I' || e.key === 'e' || e.key === 'E')) {
      const mark = e.key.toLowerCase() === 'b' ? '**' : e.key.toLowerCase() === 'i' ? '*' : '`';
      return go(() => this.#wrap(content, id, mark, mark));
    }
    if (e.key === '[' && !mod && !e.altKey) {
      if (hasSelection()) return go(() => this.#wrap(content, id, '[', ']'));
      if (text[caret - 1] === '[' && text[caret] !== ']') return go(() => this.#splice(content, id, caret, caret, '[]]', caret + 1));
    }
    if (e.key === 'Backspace' && !hasSelection() && text.slice(caret - 2, caret + 2) === '[[]]') {
      return go(() => this.#splice(content, id, caret - 1, caret + 2, '', caret - 1));
    }
    if (e.key === 'Tab') {
      return go(() => {
        this.checkpoint();
        if (id === this.view.zoom) return;            // the zoomed block stays where it is
        if (e.shiftKey && this.model.get(id).parent === this.view.zoom) return;
        if (e.shiftKey ? o.outdent(id) : o.indent(id)) this.#refocus(id, caret);
      });
    }
    if (e.key === 'Escape') return go(() => { this.finish(); content.blur(); this.selection?.select(id); });   // left selected (ui/selection.js)
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && e.shiftKey && !mod && !e.altKey && this.selection
      && (e.key === 'ArrowUp' ? onFirstLine(content) : onLastLine(content)) && !hasSelection()) {
      const other = this.#neighbour(id, e.key === 'ArrowUp' ? -1 : 1);
      if (other) return go(() => { this.finish(); this.selection.select(id, other); });
    }
    if (e.key === 'Backspace' && caret === 0 && !hasSelection()) {
      return go(() => {
        this.checkpoint();
        if (id === this.view.zoom) return;
        if (text === '' && !m.hasChildren(id)) {
          const prev = this.#neighbour(id, -1);
          if (!prev) return;
          this.editing = null;
          o.remove(id);
          this.edit(prev, 'end');
          return;
        }
        if (!this.#neighbour(id, -1)) return;          // nothing above in view (the zoomed block itself)
        const r = o.mergeUp(id, this.view.visible());
        if (r) { this.editing = null; this.#settle(r[0]); this.edit(r[0], r[1]); }
      });
    }
    if (e.key === 'Delete' && caret === text.length && !hasSelection()) {
      const next = this.#neighbour(id, 1);
      if (!next) return;
      return go(() => {
        this.checkpoint();
        const r = o.mergeUp(next, this.view.visible());
        if (r) { this.#settle(id); this.edit(r[0], r[1]); }
      });
    }
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && e.altKey && e.shiftKey) {
      return go(() => {
        this.checkpoint();
        if (id === this.view.zoom) return;
        if (o.shift(id, e.key === 'ArrowUp' ? -1 : 1)) this.#refocus(id, caret);
      });
    }
    if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && mod && !e.shiftKey && !e.altKey) {
      return go(() => o.setCollapsed(id, e.key === 'ArrowUp'));
    }
    if (e.key === 'ArrowUp' && !e.shiftKey && !mod && !e.altKey && onFirstLine(content)) {
      const prev = this.#neighbour(id, -1);
      if (prev) go(() => this.edit(prev, 'end'));
      else if (this.onEdge) go(() => this.onEdge(-1));
      return;
    }
    if (e.key === 'ArrowDown' && !e.shiftKey && !mod && !e.altKey && onLastLine(content)) {
      const next = this.#neighbour(id, 1);
      if (next) go(() => this.edit(next, 'start'));
      else if (this.onEdge) go(() => this.onEdge(1));
      return;
    }
    if (mod && !e.altKey && (e.key === 'z' || e.key === 'Z' || e.key === 'y' || e.key === 'Y')) {
      const redo = e.key === 'y' || e.key === 'Y' || e.shiftKey;
      return go(() => {
        this.finish();
        const touched = redo ? o.redo() : o.undo();
        if (typeof touched === 'string') this.edit(touched, 'end');
      });
    }
  }

  /** The visible block before (-1) or after (+1). */
  #neighbour(id, dir) {
    const vis = this.view.visible();
    const i = vis.findIndex((b) => b.id === id);
    return vis[i + dir]?.id ?? null;
  }

  /** After a move the element was re-inserted; focus is lost, so put the caret back. */
  #refocus(id, caret) {
    const content = this.view.contentOf(id);
    if (document.activeElement !== content) content.focus({ preventScroll: true });
    setCaret(content, caret);
  }

  #splice(content, id, from, to, insert, caret) {
    this.checkpoint();
    const text = readText(content);
    const next = text.slice(0, from) + insert + text.slice(to);
    content.textContent = next;
    setCaret(content, caret);
    this.outline.edit(id, next, { undoable: true });
    this.savedText = next;
    content.dispatchEvent(new Event('input', { bubbles: true }));
  }

  /** Wraps the current selection (or inserts open+close at caret) in raw text; toggles off if already wrapped. */
  #wrap(content, id, open, close) {
    const text = readText(content);
    const [a, b] = getSelectionOffsets(content);
    const from = Math.min(a, b), to = Math.max(a, b);
    const unwrap = from !== to && text.slice(from - open.length, from) === open && text.slice(to, to + close.length) === close;
    const sFrom = unwrap ? from - open.length : from + open.length;
    const sTo = unwrap ? to - open.length : to + open.length;
    this.#splice(content, id, unwrap ? from - open.length : from, unwrap ? to + close.length : to,
      unwrap ? text.slice(from, to) : open + text.slice(from, to) + close, sTo);
    if (sFrom !== sTo) setSelectionRange(content, sFrom, sTo);
  }

  /** Draws a block that has just been edited by a key, before editing moves on. */
  #settle(id) {
    const content = this.view.contentOf(id);
    if (this.editing === id) { this.editing = null; content?.removeAttribute('contenteditable'); }
    this.view.element(id)?.classList.remove('editing');
    this.view.update({ kind: 'edit', id });
  }
}

/** The text of an editable box (plaintext-only gives text nodes and, in some browsers, <br>s). */
export function readText(el) {
  let out = '';
  for (const node of el.childNodes) out += node.nodeName === 'BR' ? '\n' : node.textContent;
  return el.lastChild?.nodeName === 'BR' ? out.slice(0, -1) : out;
}

function offsetOf(el, target, targetOff) {
  let offset = 0;
  if (target === el) {
    const kids = el.childNodes;
    const limit = Math.min(targetOff, kids.length);
    for (let i = 0; i < limit; i++) {
      const n = kids[i];
      if (n.nodeName === 'BR') { if (n !== el.lastChild) offset += 1; }
      else offset += n.textContent.length;
    }
    return offset;
  }
  const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
  let node;
  while ((node = walker.nextNode())) {
    if (node === target) return offset + targetOff;
    if (node.nodeType === Node.TEXT_NODE) offset += node.length;
    else if (node.nodeName === 'BR' && node !== el.lastChild) offset += 1;
  }
  return offset;
}

/** Caret offset in readText(el) coordinates, counting <br> nodes as '\n'. */
export function getCaret(el) {
  const sel = getSelection();
  if (!sel.rangeCount || !el.contains(sel.focusNode)) return 0;
  return offsetOf(el, sel.focusNode, sel.focusOffset);
}

function getSelectionOffsets(el) {
  const sel = getSelection();
  if (!sel.rangeCount || !el.contains(sel.focusNode)) return [0, 0];
  return [offsetOf(el, sel.anchorNode, sel.anchorOffset), offsetOf(el, sel.focusNode, sel.focusOffset)];
}

function setSelectionRange(el, start, end) {
  const node = el.firstChild;
  if (!node || node.nodeType !== Node.TEXT_NODE) return setCaret(el, end);
  const r = document.createRange();
  r.setStart(node, Math.max(0, Math.min(start, node.length)));
  r.setEnd(node, Math.max(0, Math.min(end, node.length)));
  const sel = getSelection();
  sel.removeAllRanges();
  sel.addRange(r);
}

export function setCaret(el, offset) {
  const total = readText(el).length;
  offset = Math.max(0, Math.min(offset, total));
  const r = document.createRange();
  let left = offset;
  const kids = [...el.childNodes];
  for (let i = 0; i < kids.length; i++) {
    const node = kids[i];
    if (node.nodeType === Node.TEXT_NODE) {
      if (left <= node.length) {
        r.setStart(node, left);
        r.collapse(true);
        const sel = getSelection();
        sel.removeAllRanges();
        sel.addRange(r);
        return;
      }
      left -= node.length;
    } else if (node.nodeName === 'BR') {
      if (left === 0) {
        r.setStart(el, i);
        r.collapse(true);
        const sel = getSelection();
        sel.removeAllRanges();
        sel.addRange(r);
        return;
      }
      if (node !== el.lastChild) left -= 1;
    } else {
      const len = node.textContent.length;
      if (left <= len) {
        const tw = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
        let t;
        while ((t = tw.nextNode())) {
          if (left <= t.length) {
            r.setStart(t, left);
            r.collapse(true);
            const sel = getSelection();
            sel.removeAllRanges();
            sel.addRange(r);
            return;
          }
          left -= t.length;
        }
      }
      left -= len;
    }
  }
  r.setStart(el, kids.length);
  r.collapse(true);
  const sel = getSelection();
  sel.removeAllRanges();
  sel.addRange(r);
}

function hasSelection() {
  const s = getSelection();
  return s.rangeCount > 0 && !s.isCollapsed;
}

function caretRect(el) {
  const sel = getSelection();
  if (!sel.rangeCount) return null;
  const r = sel.getRangeAt(0).cloneRange();
  r.collapse(true);
  const rect = r.getClientRects()[0];
  if (rect) return rect;
  return el.textContent === '' ? el.getBoundingClientRect() : null;
}

function onFirstLine(el) {
  const c = caretRect(el);
  if (!c) return true;
  const lh = parseFloat(getComputedStyle(el).lineHeight) || 20;
  return c.top - el.getBoundingClientRect().top < lh * 0.8;
}

function onLastLine(el) {
  const c = caretRect(el);
  if (!c) return true;
  const lh = parseFloat(getComputedStyle(el).lineHeight) || 20;
  return el.getBoundingClientRect().bottom - c.bottom < lh * 0.8;
}

/** Where in the raw text a click landed, estimated from the drawn text. */
export function clickOffset(e, content, raw) {
  let node = null;
  let offset = 0;
  if (document.caretPositionFromPoint) {
    const p = document.caretPositionFromPoint(e.clientX, e.clientY);
    if (p) { node = p.offsetNode; offset = p.offset; }
  } else if (document.caretRangeFromPoint) {
    const r = document.caretRangeFromPoint(e.clientX, e.clientY);
    if (r) { node = r.startContainer; offset = r.startOffset; }
  }
  if (!node || !content.contains(node)) return 'end';
  const r = document.createRange();
  const startEl = [...content.querySelectorAll(':scope > p:first-child > :is(button, input)')].at(-1);
  if (startEl && (startEl.compareDocumentPosition(node) & Node.DOCUMENT_POSITION_FOLLOWING)) r.setStartAfter(startEl);
  else r.selectNodeContents(content);
  r.setEnd(node, offset);
  const drawn = startEl ? r.toString().replace(/^ /, '') : r.toString();
  const lead = raw.match(/^(?:#{1,3} )?(?:(?:TODO|DOING|WAITING|DONE|CANCELLED) )?/)?.[0].length ?? 0;
  // The drawn text leaves out markup and start-syntax; find where the text before the click ends in raw.
  const tail = drawn.slice(-12);
  if (!tail) return lead;
  const at = raw.indexOf(tail, Math.max(lead, drawn.length + lead - tail.length - 4));
  return at >= 0 ? at + tail.length : Math.min(raw.length, lead + drawn.length);
}
