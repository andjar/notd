// Blocks that are shown but are not on a page on screen: in a query's results,
// on a board. Commands that change a block (ticking a task) find it here, and
// the change goes straight to the server, which then reports it through the
// change feed like any other. It looks enough like an outline for commands:
// model.get(id), model.has(id) and edit(id, text).

import { api } from './api.js';
import { forgetCached } from './cache.js';

const nodes = new Map();
const MAX_NODES = 5000;
let opSeq = 0;
const opId = () => `rem-${Date.now().toString(36)}-${(opSeq++).toString(36)}-${Math.random().toString(36).slice(2, 6)}`;
let screenFinder = () => null;
/** An edit made through a page's outline is sent first, so views read it back (offline, it stays queued). */
const sent = (outline) => outline?.outbox.flush().catch(() => {});

export const remote = {
  /** Lets page.js register a lookup for live outlines so view edits stay unified with open outlines. */
  setScreenFinder(fn) { screenFinder = fn; },
  /** Clears cached view nodes on route change to avoid unbounded growth. */
  clear() { nodes.clear(); },
  /** Nodes now on show, so commands can find them. */
  remember(list) {
    if (nodes.size > MAX_NODES) nodes.clear();
    for (const n of list) nodes.set(n.id, { ...n });
  },
  model: {
    get: (id) => nodes.get(id) ?? null,
    has: (id) => nodes.has(id),
    hasChildren: () => false,
  },
  async edit(id, text) {
    const liveOutline = screenFinder(id);
    if (liveOutline) {
      liveOutline.edit(id, text, { undoable: true });
      const n = nodes.get(id);
      if (n) n.text = text;
      await sent(liveOutline);
      document.dispatchEvent(new CustomEvent('notd:changed-elsewhere', { detail: { ids: [id] } }));
      return;
    }
    const n = nodes.get(id);
    if (!n || n.text === text) return;
    const prev = n.text;
    n.text = text;
    try {
      await api.ops([{ op: 'edit', id, text, opId: opId() }]);
      forgetCached();
      document.dispatchEvent(new CustomEvent('notd:changed-elsewhere', { detail: { ids: [id] } }));
    } catch (e) {
      n.text = prev; // rollback on failure so retrying works
      throw e;
    }
  },
  /** Several edits, [{ id, text }], sent together (in pieces of 1,000, the most one request takes). */
  async editMany(list) {
    const valid = list.filter((c) => nodes.has(c.id));
    if (!valid.length) return;
    const prevs = valid.map((c) => [c.id, nodes.get(c.id).text]);
    const localIds = [];
    const serverOps = [];
    for (const c of valid) {
      const liveOutline = screenFinder(c.id);
      nodes.get(c.id).text = c.text;
      if (liveOutline) {
        liveOutline.edit(c.id, c.text, { undoable: true });
        localIds.push(c.id);
      } else {
        serverOps.push({ op: 'edit', id: c.id, text: c.text, opId: opId() });
      }
    }
    try {
      for (let i = 0; i < serverOps.length; i += 1000) await api.ops(serverOps.slice(i, i + 1000));
      if (localIds.length) await sent(screenFinder(localIds[0]));
      forgetCached();
      document.dispatchEvent(new CustomEvent('notd:changed-elsewhere', { detail: { ids: [...localIds, ...serverOps.map((o) => o.id)] } }));
    } catch (e) {
      for (const [id, text] of prevs) if (nodes.has(id)) nodes.get(id).text = text;
      throw e;
    }
  },
};
