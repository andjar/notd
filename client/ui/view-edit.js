// Editing a note where a view shows it. The notes in a view are the notes
// themselves, wherever they are kept, so a click on one's text (not on a link,
// a button, a task's box or a widget) shows its raw text to edit in place, as
// in the outline. Enter or Escape, or clicking elsewhere, saves it; Shift+Enter
// starts a new line. The change goes straight to the server (lib/remote.js) and
// comes back to every view and outline that shows the note. While a note is
// being edited its view does not run again, so nothing typed is lost.

import { remote } from '../lib/remote.js';
import { notice } from '../lib/notice.js';
import { readText, setCaret, clickOffset } from './editor.js';

/** Lets the notes a view host shows be edited in place. */
export function editableNotes(host) {
  host.addEventListener('click', (e) => {
    const text = e.target.closest('.query-item > .query-text');
    if (!text || text.closest('.view') !== host || host.notdEditing) return;              // a view inside a note has its own
    if (e.target.closest('a, button, input, [data-command]')) return;
    const widget = e.target.closest('.widget');
    if (widget && text.contains(widget) && !e.target.closest('.widget-edit')) return;      // a query inside the note: its own clicks
    const note = remote.model.get(text.parentElement.dataset.node);
    if (note) edit(host, text, note, clickOffset(e, text, note.text));
  });
}

function edit(host, text, note, caret) {
  host.notdEditing = true;
  text.parentElement.classList.add('editing');
  text.dataset.ownKeys = '';                     // notd's keys (undo, moving blocks) are not for this box
  text.contentEditable = 'plaintext-only';
  text.spellcheck = true;
  text.textContent = note.text;
  text.focus({ preventScroll: true });
  setCaret(text, caret === 'end' ? note.text.length : caret);

  let cancelled = false;
  const keys = (e) => {
    if (e.isComposing) return;
    if (e.key === 'Escape') {
      e.preventDefault();
      cancelled = true;
      text.textContent = note.text;
      text.blur();
    } else if (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey && !e.altKey) {
      e.preventDefault();
      text.blur();
    }
  };
  text.addEventListener('keydown', keys);
  text.addEventListener('blur', async () => {
    text.removeEventListener('keydown', keys);
    const value = readText(text);
    text.removeAttribute('contenteditable');
    delete text.dataset.ownKeys;
    text.parentElement?.classList.remove('editing');
    let saved = true;
    if (!cancelled && value !== note.text) {
      try {
        await remote.edit(note.id, value);
      } catch (err) {
        saved = false;
        notice(`The change was not saved: ${err.message}`, { error: true });
      }
    }
    host.notdEditing = false;
    if (saved) host.notdRun();                   // drawn again, with what the server has; keep text visible if save failed
  }, { once: true });
}
