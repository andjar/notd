// The Zotero plugin, browser side. **/Zotero** (or "Cite from Zotero" in the
// palette) opens a search of your Zotero library; picking an item makes or
// updates its page, @citekey, and puts [[@citekey]] where you were writing.
// zotero:// links (to an item, or to a highlight in its PDF) open in Zotero, a
// {zotero:: KEY} field is shown as "Open in Zotero", a {doi::} as a link, and a
// highlight's {highlight:: yellow} as a dot of its colour.
// Opening a reference's page asks Zotero for new notes and highlights (at most
// every ten minutes), quietly when Zotero is not running.

import { getCaret } from '../../client/ui/editor.js';
import { pickItem } from './picker.js';

const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

/** Patterns for the syntax this plugin draws (exported for the tests). */
export const LINK = /\[([^\]\n]+)\]\((zotero:\/\/[^)\s]+)\)/;
export const FIELD = /\{zotero::\s*([A-Z0-9]{8})\s*\}/;
export const DOI = /\{doi::\s*(10\.\d{4,9}\/[^}\s]+)\s*\}/i;
export const MARK = /\{highlight::\s*(yellow|red|green|blue|purple|magenta|orange|gray)\s*\}/;

export const render = {
  link: (m) => `<a class="zotero-link" href="#" data-command="zotero.open" data-value="${esc(m[2])}" title="Open in Zotero">${esc(m[1])}</a>`,
  field: (m) => `<span class="field zotero-ref" data-key="zotero"><span class="field-key">zotero</span> `
    + `<a class="zotero-link" href="#" data-command="zotero.open-item" data-value="${esc(m[1])}" title="Open ${esc(m[1])} in Zotero">Open in Zotero</a></span>`,
  mark: (m) => `<span class="zotero-mark zotero-${m[1]}" data-key="highlight" title="Highlighted in ${m[1]} in Zotero" role="img" aria-label="${m[1]}"></span>`,
  doi: (m) => `<span class="field" data-key="doi"><span class="field-key">doi</span> <a href="https://doi.org/${esc(encodeURI(m[1]))}" target="_blank" rel="noopener noreferrer">${esc(m[1])}</a></span>`,
};

/** What a cite or an update did, in a sentence. */
export function said(r) {
  const parts = [];
  if (r.added) parts.push(r.added === 1 ? '1 new note' : `${r.added} new notes`);
  if (r.updated) parts.push(r.updated === 1 ? '1 changed' : `${r.updated} changed`);
  const what = r.created ? `Made ${r.title} from Zotero` : parts.length ? `${r.title}: ${parts.join(', ')} from Zotero` : `${r.title} is up to date with Zotero`;
  return r.warnings?.length ? `${what}; ${r.warnings.join(' ')}` : what;
}

/** Text with a link put in at a place, with a space before it when it would touch a word. */
export function putIn(text, at, link) {
  const before = text.slice(0, at);
  const space = before && !/[\s([]$/.test(before) ? ' ' : '';
  return { text: before + space + link + text.slice(at), caret: at + space.length + link.length };
}

export function activate(notd) {
  notd.syntax.register({ name: 'link', pattern: LINK, render: render.link });
  notd.syntax.register({ name: 'field', pattern: FIELD, render: render.field });
  notd.syntax.register({ name: 'doi', pattern: DOI, render: render.doi });
  notd.syntax.register({ name: 'mark', pattern: MARK, render: render.mark });

  const fail = (e) => notd.notice(e.message, { error: true });

  /** The caret's place on screen, for the picker to open under. */
  const caretBox = (content) => {
    const r = getSelection().rangeCount ? getSelection().getRangeAt(0).getClientRects()[0] : null;
    return r ? { getBoundingClientRect: () => r } : content;
  };

  async function cite(ctx) {
    const id = ctx.id && ctx.outline?.model.get(ctx.id) ? ctx.id : null;
    let at = null;
    let anchor = null;
    if (id) {
      ctx.insert?.('');                                  // the typed /zotero goes
      const content = ctx.editor?.editing === id ? ctx.editor.view.contentOf(id) : null;
      if (content) { at = getCaret(content); anchor = caretBox(content); }
    }
    const item = await pickItem(notd, anchor);
    const back = (caret) => { if (id && at !== null && ctx.editor?.view?.root?.isConnected) ctx.editor.edit(id, caret); };
    if (!item) { back(at); return; }
    let r;
    try {
      r = await notd.api.post('zotero.cite', { key: item.key });
    } catch (e) {
      fail(e);
      back(at);
      return;
    }
    notd.notice(said(r), { error: r.warnings.length > 0 });
    const node = id ? ctx.outline.model.get(id) : null;
    if (!node) { notd.go(r.title); return; }
    const put = putIn(node.text, at ?? node.text.length, `[[${r.title}]]`);
    try {
      if (ctx.editor?.editing === id) ctx.editor.replaceText(id, put.text);
      else await ctx.outline.edit(id, put.text, { undoable: true });
    } catch (e) {
      fail(e);
    }
    back(put.caret);
    notd.sync();
  }

  notd.commands.register({ id: 'cite', title: 'Cite from Zotero', slash: true, run: cite });

  const update = async (body) => {
    const r = await notd.api.post('zotero.refresh', body);
    const changed = r.references.filter((x) => x.added || x.updated);
    if (changed.length) notd.sync();
    return r;
  };
  notd.commands.register({
    id: 'update', title: 'Update the references on this page from Zotero', when: (ctx) => !!ctx.page?.id,
    async run(ctx) {
      try {
        const r = await update({ page: ctx.page.id, force: true });
        const ref = r.references[0];
        if (!ref) notd.notice('This page has no reference from Zotero.', { error: true });
        else if (ref.error) notd.notice(ref.error, { error: true });
        else notd.notice(r.references.length === 1 ? said(ref) : `Updated ${r.references.length} references from Zotero`);
      } catch (e) { fail(e); }
    },
  });
  notd.commands.register({
    id: 'update-all', title: 'Update all references from Zotero',
    async run() {
      let added = 0;
      let updated = 0;
      let count = 0;
      try {
        let since;
        for (let round = 0; round < 100; round++) {
          if (round) notd.notice(`Updating references from Zotero… ${count} so far`, { sticky: true });
          const r = await update({ all: true, force: true, since });
          since = r.since;
          const error = r.references.find((x) => x.error)?.error;
          count += r.references.length;
          added += r.references.reduce((n, x) => n + x.added, 0);
          updated += r.references.reduce((n, x) => n + x.updated, 0);
          if (error && error.includes('Zotero')) { notd.notice(error, { error: true }); return; }
          if (!r.left || !r.references.length) break;
        }
        notd.notice(count ? `Updated ${count === 1 ? '1 reference' : `${count} references`} from Zotero: ${added} new notes, ${updated} changed` : 'No references from Zotero yet: cite one with /Zotero.');
      } catch (e) { fail(e); }
    },
  });

  // zotero:// links: the server hands them to the system when the browser is on the same computer
  // (phpdesktop's browser cannot open them itself); otherwise the browser follows the link.
  const open = async (body, url) => {
    try {
      const r = await notd.api.post('zotero.open', body);
      if (!r.opened) location.href = r.url;
    } catch (e) {
      if (url) location.href = url; else fail(e);
    }
  };
  notd.commands.register({ id: 'open', title: 'Open in Zotero', when: (ctx) => !!ctx.element?.dataset.value, run: (ctx) => open({ url: ctx.element.dataset.value }, ctx.element.dataset.value) });
  notd.commands.register({ id: 'open-item', title: 'Open the item in Zotero', when: (ctx) => !!ctx.element?.dataset.value, run: (ctx) => open({ key: ctx.element.dataset.value }, null) });

  // A reference's page, opened: anything new in Zotero comes in (the server asks at most every ten minutes).
  const tried = new Map();
  notd.on('page', ({ page }) => {
    if (!page?.id) return;
    setTimeout(async () => {
      if (!document.querySelector('.zotero-ref') || Date.now() - (tried.get(page.id) ?? 0) < 600000) return;
      tried.set(page.id, Date.now());
      try {
        const r = await update({ page: page.id });
        const n = r.references.reduce((s, x) => s + x.added + x.updated, 0);
        if (n) notd.notice(n === 1 ? '1 note from Zotero is new or changed' : `${n} notes from Zotero are new or changed`);
      } catch { /* Zotero is not running: nothing to say when nobody asked */ }
    }, 400);
  });
}
