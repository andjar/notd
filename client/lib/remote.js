// Blocks that are shown but are not on a page on screen: in a query's results,
// on a board. Commands that change a block (ticking a task) find it here, and
// the change goes straight to the server, which then reports it through the
// change feed like any other. It looks enough like an outline for commands:
// model.get(id), model.has(id) and edit(id, text).

import { api } from './api.js';

const nodes = new Map();

export const remote = {
  /** Nodes now on show, so commands can find them. */
  remember(list) { for (const n of list) nodes.set(n.id, { ...n }); },
  model: {
    get: (id) => nodes.get(id) ?? null,
    has: (id) => nodes.has(id),
    hasChildren: () => false,
  },
  async edit(id, text) {
    const n = nodes.get(id);
    if (!n || n.text === text) return;
    n.text = text;
    await api.ops([{ op: 'edit', id, text }]);
    document.dispatchEvent(new CustomEvent('notd:changed-elsewhere', { detail: { ids: [id] } }));
  },
  /** Several edits, [{ id, text }], sent together (in pieces of 1,000, the most one request takes). */
  async editMany(list) {
    const ops = list.filter((c) => nodes.has(c.id)).map((c) => { nodes.get(c.id).text = c.text; return { op: 'edit', id: c.id, text: c.text }; });
    for (let i = 0; i < ops.length; i += 1000) await api.ops(ops.slice(i, i + 1000));
    document.dispatchEvent(new CustomEvent('notd:changed-elsewhere', { detail: { ids: ops.map((o) => o.id) } }));
  },
};
