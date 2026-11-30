// Attachments. A file pasted into a block, dropped onto one, or picked with
// "Attach a file" (the block's menu, or / in a block) is uploaded and linked in
// the block's text: an image as ![name](file:id), so it shows, anything else as
// [name](file:id). The server keeps one copy per content, so attaching the same
// file twice costs nothing. Dropped onto the page but not onto a block, the
// files get a new block at the end.

import { api } from '../lib/api.js';
import { newId } from '../lib/keys.js';
import { notice } from '../lib/notice.js';
import { readText, getCaret } from './editor.js';

export const MAX_BYTES = 50 * 1024 * 1024;           // the server's limit (see docs/protocol/files.md)

/**
 * Plugins can take files of their own kind instead of having them stored (the mail plugin takes
 * .eml and .msg files): { accept(file) -> bool, handle(file, { block, page }) -> Promise<string> },
 * where block is the id of the note the file was put into or dropped onto (a block of the outline,
 * or a note in a view; null when it was dropped onto the page), page is the page ({ id, title }),
 * and the string is the text to put there ('' for none). They can also take pasted text of their
 * kind (a raw e-mail): { acceptText(text) -> bool, handleText(text, { block, page }) -> Promise<string> }.
 */
const handlers = [];
export function addFileHandler(h) {
  const files = typeof h?.accept === 'function' && typeof h?.handle === 'function';
  const text = typeof h?.acceptText === 'function' && typeof h?.handleText === 'function';
  if (!files && !text) throw new Error('A file handler needs accept() and handle(), or acceptText() and handleText().');
  handlers.push(h);
}

const takes = (h, method, value) => { try { return typeof h[method] === 'function' && h[method](value); } catch { return false; } };

/** The Markdown that links an uploaded file node, under the name it was uploaded with (the same content may have come before under another). */
export function fileLink(node, name = node.title) {
  name = String(name || 'file').replace(/[[\]\r\n\\`*_<>]/g, '');
  return `${String(node.mime ?? '').startsWith('image/') ? '!' : ''}[${name}](file:${node.id})`;
}

/** A pasted screenshot arrives as "image.png"; give it a name worth keeping. */
function named(file) {
  if (!/^image\.(png|jpe?g|gif|webp)$/i.test(file.name)) return file;
  const d = new Date();
  const p = (n) => String(n).padStart(2, '0');
  const stamp = `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}.${p(d.getMinutes())}.${p(d.getSeconds())}`;
  return new File([file], `Pasted image ${stamp}.${file.name.split('.').pop().toLowerCase()}`, { type: file.type });
}

/** Uploads files one at a time; returns the links of those the server took. Says what happens in the status. */
export async function upload(files, { block = null, page = null } = {}) {
  const links = [];
  for (const raw of files) {
    const file = named(raw);
    const handler = handlers.find((h) => takes(h, 'accept', file));
    if (handler) {
      try {
        const text = await handler.handle(file, { block, page });
        if (text) links.push(text);
      } catch (e) {
        notice(`${file.name}: ${e.message}`, { error: true });
      }
      window.notd?.feed?.poll();             // whatever the plugin added shows now, not at the next poll
      continue;
    }
    if (file.size > MAX_BYTES) { notice(`${file.name} is larger than 50 MB, so it was not attached.`, { error: true }); continue; }
    notice(`Uploading ${file.name}…`, { sticky: true });
    try {
      links.push(fileLink(await api.upload(file), file.name));
    } catch (e) {
      notice(`${file.name} was not attached: ${e.message}`, { error: true });
      continue;
    }
    notice(`Attached ${file.name}`);
  }
  return links;
}

/** Puts text into a block: at the caret if the block is being edited (so the browser can undo it), otherwise at the end. */
export function insertIntoBlock(editor, id, text) {
  const content = editor.view?.contentOf(id);
  if (editor.editing === id && content) {
    content.focus({ preventScroll: true });
    const at = getCaret(content);
    const pad = at > 0 && !/\s/.test(readText(content)[at - 1]) ? ' ' : '';
    document.execCommand('insertText', false, pad + text);   // fires input, which saves it
    return;
  }
  const n = editor.outline.model.get(id);
  if (!n) return;
  editor.outline.edit(id, n.text ? `${n.text}${/\s$/.test(n.text) ? '' : ' '}${text}` : text, { undoable: true });
}

/** Asks for files (the system's file picker) and resolves with them; an empty list if none were picked. */
export function pickFiles() {
  return new Promise((resolve) => {
    const input = Object.assign(document.createElement('input'), { type: 'file', multiple: true });
    input.addEventListener('change', () => resolve([...input.files]), { once: true });
    input.addEventListener('cancel', () => resolve([]), { once: true });
    input.click();
  });
}

/**
 * Pasting and dropping files on one page screen. screen: { root, outline, editor, page }.
 * A paste with files and no text uploads them into the block being edited.
 */
export function acceptFiles(screen, signal) {
  const root = screen.root;
  const opts = signal ? { signal } : undefined;
  let over = null;
  const mark = (el) => { if (over !== el) { over?.classList.remove('drop-target'); over = el; over?.classList.add('drop-target'); } };
  const onto = (e) => e.target.closest('.block')?.dataset.id ?? e.target.closest('.view [data-node]')?.dataset.node ?? null;   // a block, or a note in a view
  const hasFiles = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');

  root.addEventListener('paste', async (e) => {
    const id = screen.editor?.editing;
    const files = [...(e.clipboardData?.files ?? [])];
    const text = e.clipboardData?.getData('text/plain') ?? '';
    const taker = !files.length && text ? handlers.find((h) => takes(h, 'acceptText', text)) : null;
    if (id && taker) {                                // pasted text a plugin takes (a raw e-mail): not typed in
      e.preventDefault();
      try {
        const put = await taker.handleText(text, { block: id, page: screen.page });
        if (put) insertIntoBlock(screen.editor, id, put);
      } catch (err) {
        notice(err.message, { error: true });
      }
      window.notd?.feed?.poll();
      return;
    }
    if (!id || !files.length || text) return;   // text wins: copying from Word gives both
    e.preventDefault();
    const links = await upload(files, { block: id, page: screen.page });
    if (links.length) insertIntoBlock(screen.editor, id, links.join(' '));
  }, opts);
  root.addEventListener('dragover', (e) => {
    if (!hasFiles(e) || !screen.page) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'copy';
    mark(e.target.closest('.block')?.querySelector(':scope > .row') ?? e.target.closest('.view [data-node]') ?? root);
  }, opts);
  root.addEventListener('dragleave', (e) => { if (!root.contains(e.relatedTarget)) mark(null); }, opts);
  root.addEventListener('drop', async (e) => {
    if (!hasFiles(e) || !screen.page) return;
    e.preventDefault();
    mark(null);
    const files = [...e.dataTransfer.files];
    const target = onto(e);
    const links = await upload(files, { block: target, page: screen.page });
    if (!links.length || !screen.page) return;
    if (target && screen.outline.model.has(target)) { insertIntoBlock(screen.editor, target, links.join(' ')); return; }
    if (screen.bodied || screen.big) {
      try {
        await api.ops([{ op: 'create', id: newId(), parent: target || screen.page.id, text: links.join(' ') }]);
        window.notd?.feed?.poll();
      } catch (err) { notice(err.message, { error: true }); }
      return;
    }
    const last = screen.outline.model.children(screen.page.id).at(-1);
    screen.outline.create({ parent: screen.page.id, after: last?.id ?? null, text: links.join(' ') });
  }, opts);
}
