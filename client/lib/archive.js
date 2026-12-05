// Archiving: a note gets {archived:: <today>} and is no longer shown. It stays
// where it is, with everything under it; views and queries leave the branch
// out (the server indexes the blocks under it as archived too), and its outline
// folds archived notes into one line per parent. Unarchiving takes the field
// away again. A query that mentions "archived" sees them: has:archived.

import { setField, isArchived } from './fields.js';
import { remote } from './remote.js';
import { today } from './route.js';
import { notice } from './notice.js';

/** The text archived (on) or unarchived (off). */
export function archived(text, on) {
  return setField(text, 'archived', on ? today() : null);
}

/**
 * Archives notes (on) or takes them out of the archive, through `outline` (a page's outline, undoable
 * there) or, for notes shown in views, straight on the server in one go. The bar says how many, with Undo.
 */
export async function archiveNotes(ids, on, outline = remote) {
  const changes = ids.map((id) => outline.model.get(id)).filter((n) => n && isArchived(n.text) !== on)
    .map((n) => ({ id: n.id, before: n.text, text: archived(n.text, on) }));
  if (!changes.length) return 0;
  const apply = (list) => (outline === remote ? remote.editMany(list) : list.forEach((c) => outline.edit(c.id, c.text, { undoable: true })));
  try {
    await apply(changes);
  } catch (e) {
    notice(`Could not ${on ? 'archive' : 'unarchive'}: ${e.message}`, { error: true });
    return 0;
  }
  const what = changes.length === 1 ? `“${firstWords(changes[0].before)}”` : `${changes.length} notes`;
  notice(`${on ? 'Archived' : 'Unarchived'} ${what}`, {
    action: {
      label: 'Undo',
      run: async () => {
        // Toggle only the archived field on the latest text so subsequent edits are never clobbered.
        const revert = changes.map((c) => {
          const cur = outline.model.get(c.id);
          return cur ? { id: c.id, text: archived(cur.text, !on) } : null;
        }).filter(Boolean);
        try { await apply(revert); } catch (e) { notice(`Could not undo: ${e.message}`, { error: true }); }
      },
    },
  });
  return changes.length;
}

function firstWords(text) {
  const line = text.split('\n')[0].replace(/\{[^}]*\}/g, '').trim();
  return line.length > 40 ? line.slice(0, 39) + '…' : line;
}
