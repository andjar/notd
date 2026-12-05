// The commands the core comes with. Plugins add theirs the same way.

import { commands } from './lib/commands.js';
import { today, pageLink } from './lib/route.js';
import { pickFiles, upload, insertIntoBlock } from './ui/attach.js';
import { saveAsTemplate } from './ui/templates.js';
import { archiveNotes } from './lib/archive.js';
import { askDate } from './ui/datepicker.js';
import { activeSelection } from './ui/selection.js';
import { isArchived } from './lib/fields.js';

export function registerCoreCommands({ palette, go }) {
  const reg = (c) => commands.register(c);
  const block = (ctx) => ctx.outline?.model.get(ctx.id) ?? null;

  reg({ id: 'palette.open', title: 'Quick switcher & search', key: 'Mod+k', run: (ctx) => palette.open(ctx) });
  reg({ id: 'palette.commands', title: 'Command palette', key: 'Mod+Shift+p', run: (ctx) => palette.open(ctx, '>') });
  reg({ id: 'search.focus', title: 'Search', key: 'Mod+/', run: (ctx) => palette.open(ctx) });
  reg({ id: 'page.new', title: 'New page', run: (ctx) => palette.open(ctx) });
  reg({ id: 'go.journal', title: 'Go to the journal', run: () => { location.hash = ''; } });
  reg({ id: 'go.today', title: "Open today's page", run: () => go(today()) });
  reg({
    id: 'theme.toggle', title: 'Switch between light and dark',
    run() {
      const dark = document.documentElement.dataset.theme
        ? document.documentElement.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
      document.documentElement.dataset.theme = dark ? 'light' : 'dark';
      try { localStorage.setItem('notd.theme', document.documentElement.dataset.theme); } catch { /* not kept */ }
    },
  });

  // Undo and redo when no block is being edited (inside one, the editor handles the keys).
  const outside = (ctx) => !!ctx.outline && !ctx.editor?.editing;
  reg({ id: 'edit.undo', title: 'Undo', key: 'Mod+z', when: outside, run: (ctx) => ctx.outline.undo() });
  reg({ id: 'edit.redo', title: 'Redo', key: 'Mod+Shift+z', when: outside, run: (ctx) => ctx.outline.redo() });

  // In a block, through the slash menu.
  for (const level of [1, 2, 3]) {
    reg({
      id: `block.heading${level}`, title: `Heading ${level}`, slash: true, slashOnly: true,
      run(ctx) {
        ctx.insert('');
        const n = block(ctx);
        if (n) ctx.editor?.replaceText(ctx.id, '#'.repeat(level) + ' ' + n.text.replace(/^#{1,3} /, ''));
      },
    });
  }
  reg({ id: 'block.today', title: "Today's date", slash: true, slashOnly: true, run: (ctx) => ctx.insert(`[[${today()}]]`) });
  reg({ id: 'block.link', title: 'Link to a page', slash: true, slashOnly: true, run: (ctx) => ctx.insert('[[', 2) });
  reg({ id: 'block.code', title: 'Code block', slash: true, slashOnly: true, run: (ctx) => ctx.insert('```\n\n```', 4) });
  // Queries: an empty one to fill in, and some ready-made (the tasks plugin adds task queries).
  const quote = (t) => (/[\s"]/.test(t) ? `"${t.replace(/"/g, ' ')}"` : t);
  reg({ id: 'query.new', title: 'Query', slash: true, slashOnly: true, run: (ctx) => ctx.insert('{{query }}', 8) });
  reg({ id: 'query.tagged', title: 'Query: tagged …', slash: true, slashOnly: true, run: (ctx) => ctx.insert('{{query tag:}}', 12) });
  reg({ id: 'query.links', title: 'Query: what links here', slash: true, slashOnly: true, when: (ctx) => !!ctx.page,
    run: (ctx) => ctx.insert(`{{query links:${quote(ctx.page.title)}}}`) });
  reg({ id: 'query.today', title: 'Query: changed today', slash: true, slashOnly: true, run: (ctx) => ctx.insert('{{query updated:today}}') });
  const attach = async (ctx) => {
    const files = await pickFiles();
    const links = files.length ? await upload(files, { block: ctx.id, page: ctx.page }) : [];
    if (links.length && ctx.editor) insertIntoBlock(ctx.editor, ctx.id, links.join(' '));
  };
  reg({ id: 'block.file', title: 'File or image', slash: true, slashOnly: true, run: (ctx) => { ctx.insert(''); return attach(ctx); } });

  // On a block, through its menu (guarded so Command Palette hides them when no outline block is active).
  const hasBlock = (ctx) => !!ctx.id && !!block(ctx);
  const inOutline = (ctx) => hasBlock(ctx) && typeof ctx.outline?.remove === 'function';
  reg({
    id: 'block.copy-ref', title: 'Copy block reference', menu: 'block', when: hasBlock,
    run: (ctx) => navigator.clipboard?.writeText(`((${ctx.id}))`),
  });
  reg({
    id: 'block.zoom', title: 'Zoom in', menu: 'block', when: (ctx) => hasBlock(ctx) && !!ctx.page,
    run: (ctx) => { const p = ctx.page; if (p) location.hash = pageLink(p.title, ctx.id); },
  });
  reg({
    id: 'block.collapse-all', title: 'Fold everything under it', menu: 'block', when: inOutline,
    run(ctx) { for (const id of ctx.outline.model.subtreeIds(ctx.id)) if (ctx.outline.model.hasChildren(id)) ctx.outline.setCollapsed(id, true); },
  });
  reg({
    id: 'block.expand-all', title: 'Unfold everything under it', menu: 'block', when: inOutline,
    run(ctx) { for (const id of ctx.outline.model.subtreeIds(ctx.id)) ctx.outline.setCollapsed(id, false); },
  });
  reg({ id: 'block.attach', title: 'Attach a file', menu: 'block', when: (ctx) => inOutline(ctx) && !!ctx.editor, run: attach });
  reg({ id: 'block.template', title: 'Save as a template', menu: 'block', when: inOutline, run: saveAsTemplate });
  reg({
    id: 'block.delete', title: 'Delete block', menu: 'block',
    when: (ctx) => inOutline(ctx) && ctx.id !== ctx.editor?.view?.zoom,
    run: (ctx) => {
      const zoom = ctx.editor?.view?.zoom ?? null;
      const targets = (ctx.tops ?? [ctx.id]).filter((id) => id !== zoom);
      const count = targets.reduce((n, id) => n + ctx.outline.model.subtreeIds(id).length, 0);
      if (count > 5 && !confirm(`Delete ${count} blocks (including children)?`)) return;
      targets.forEach((id) => ctx.outline.remove(id));
      activeSelection()?.clear();
    },
  });

  // Dates: a click on a date ({deadline:: 2026-12-04}, wherever it is shown) opens the date picker for it;
  // /date and "Date…" in the block menu set {date:: …}. Plugins open it for their fields with askDate().
  reg({ id: 'field.date', title: 'Change the date', when: (ctx) => !!ctx.element?.dataset.key && !!block(ctx), run: (ctx) => askDate(ctx, ctx.element.dataset.key) });
  reg({ id: 'block.date', title: 'Date…', slash: true, menu: 'block', when: (ctx) => !!block(ctx), run: (ctx) => { ctx.insert?.(''); return askDate(ctx, 'date'); } });

  // Archiving, in the outline or on a note in a view: the note and what is under it are no longer shown.
  const archive = (on) => (ctx) => {
    if (ctx.editor?.editing === ctx.id) ctx.editor.finish();
    const ids = ctx.tops ?? [ctx.id];
    activeSelection()?.clear();
    return archiveNotes(ids, on, ctx.outline);
  };
  reg({ id: 'block.archive', title: 'Archive', menu: 'block', key: 'Alt+Shift+a', when: (ctx) => !!block(ctx) && !isArchived(block(ctx).text), run: archive(true) });
  reg({ id: 'block.unarchive', title: 'Unarchive', menu: 'block', key: 'Alt+Shift+a', when: (ctx) => !!block(ctx) && isArchived(block(ctx).text), run: archive(false) });
}
