// Layouts: what a page shows around its own notes. A kind of page is a test on
// the page (every page; journal days; pages with something under them); views
// are attached to kinds and drawn before or after the page's tree by the shared
// renderer (ui/view.js), wherever the page is shown: on its own or as a day in
// the journal. The core's kinds and views are in client/layouts.js, the one
// place to change what pages show; plugins add theirs with notd.layouts.
//
//   layouts.kind({ id: 'day', match: (page) => isJournal(page.title) });
//   layouts.view({ id: 'dated', on: 'day', place: 'after', order: 10,
//                  title: 'Dated this day', query: ({ page }) => `on:${page.title}` });
//
// A view's on is a kind's id, or a list of them; place is 'before' or 'after'
// the tree (after by default), or 'body': in place of the tree, the page's notes
// shown some other way (the first such view, by order, wins; zoomed into a block,
// the tree is back); order sorts views in a place (low first); when (ctx) can
// leave a view out. ctx is { page, journal, zoom, big, size }: big is true for a
// page too big to load whole (size is how many notes it has). The rest is what
// ui/view.js takes.

const kinds = new Map();
const views = new Map();

/** Tells pages on screen to draw their views again (a plugin added one after they were drawn). */
const changed = () => document.dispatchEvent(new CustomEvent('notd:layouts'));

export const layouts = {
  kind(kind) {
    if (!kind?.id || typeof kind.match !== 'function') throw new Error('A kind of page needs id and match(page).');
    kinds.set(kind.id, kind);
    changed();
  },

  view(view) {
    if (!view?.id || !view.on || (!view.query && !view.load)) throw new Error('A view needs id, on (a kind of page), and query or load.');
    views.set(view.id, { place: 'after', order: 100, ...view });
    changed();
  },

  remove(id) {
    views.delete(id);
    changed();
  },

  /** The kinds a page is, by id. */
  kindsOf(page, ctx = {}) {
    return [...kinds.values()].filter((k) => { try { return k.match(page, ctx); } catch { return false; } }).map((k) => k.id);
  },

  /** The views a page shows, in order: [view, ...], each with place and order. */
  for(page, ctx = {}) {
    const mine = new Set(this.kindsOf(page, ctx));
    return [...views.values()]
      .filter((v) => [v.on].flat().some((k) => mine.has(k)))
      .filter((v) => { try { return v.when ? v.when({ page, ...ctx }) !== false : true; } catch { return false; } })
      .sort((a, b) => a.order - b.order || a.id.localeCompare(b.id));
  },
};
