// The tasks plugin in the browser: draws the keyword as a checkbox and a word,
// adds commands and an agenda on journal pages.

import { LEAD, toggle, cycle, nextState, setKeyword, keyword } from './lib/tasks.js';

const esc = (s) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);

export function activate(notd) {
  notd.layouts.datedField('deadline', 'Due');
  notd.layouts.datedField('scheduled', 'Scheduled');
  notd.layouts.datedField('start', 'Started');
  notd.layouts.datedField('done', 'Done');

  notd.syntax.register({
    name: 'keyword', at: 'start', pattern: LEAD,
    render: (m) => {
      const k = m[1];
      const done = k === 'DONE' || k === 'CANCELLED';
      return `<input type="checkbox" class="task-box" data-command="tasks.toggle" aria-label="Done"${done ? ' checked' : ''}${k === 'CANCELLED' ? ' disabled' : ''}>`
        + `<button type="button" class="task-keyword task-${k.toLowerCase()}" data-command="tasks.next" title="Change state">${esc(k)}</button> `;
    },
  });

  /** Changes a block's text through the editor when it is open, else through the outline (both undoable). */
  const change = (ctx, fn) => {
    const n = ctx.outline?.model.get(ctx.id);
    if (!n) return;
    const text = fn(n.text);
    if (text === n.text) return;
    if (ctx.editor?.editing === ctx.id) ctx.editor.replaceText(ctx.id, text);
    else ctx.outline.edit(ctx.id, text, { undoable: true });
  };

  notd.commands.register({ id: 'toggle', title: 'Tick or untick the task', menu: 'block', each: true, run: (ctx) => change(ctx, (t) => toggle(t)) });
  notd.commands.register({ id: 'next', title: 'Next task state (TODO, DOING, WAITING)', run: (ctx) => change(ctx, (t) => nextState(t)) });
  notd.commands.register({ id: 'cycle', title: 'Make a task, tick it, or make it a block again', key: 'Mod+Enter', each: true, when: (ctx) => !!ctx.id, run: (ctx) => change(ctx, (t) => cycle(t)) });
  for (const k of ['TODO', 'DOING', 'WAITING', 'DONE', 'CANCELLED']) {
    notd.commands.register({ id: k.toLowerCase(), title: k, slash: true, slashOnly: true, run: (ctx) => { ctx.insert(''); change(ctx, (t) => setKeyword(t, k)); } });
  }
  // A deadline or a scheduled day, from the date picker; a block that is not a task yet becomes one.
  const dated = (key) => (ctx) => {
    ctx.insert?.('');
    return notd.datepicker.askDate(ctx, key, { also: (t) => (keyword(t) ? t : `TODO ${t}`) });
  };
  const isBlock = (ctx) => !!ctx.outline?.model.get(ctx.id);
  notd.commands.register({ id: 'deadline', title: 'Deadline…', slash: true, menu: 'block', key: 'Alt+Shift+d', when: isBlock, run: dated('deadline') });
  notd.commands.register({ id: 'scheduled', title: 'Scheduled…', slash: true, menu: 'block', when: isBlock, run: dated('scheduled') });

  // Ready-made task queries for the slash menu (using relative dates so saved queries stay current).
  const todayStr = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };
  const quote = (t) => (/[\s"]/.test(t) ? `"${t.replace(/"/g, '')}"` : t);
  const queries = [
    ['open', 'Query: open tasks', () => 'task:open sort:-updated'],
    ['open-here', 'Query: open tasks on this page', (ctx) => `task:open page:${quote(ctx.page?.title ?? '')}`],
    ['due', 'Query: due within a week', () => 'task:open deadline<=today+7d sort:deadline'],
    ['done', 'Query: done this week', () => 'task:done done>=today-7d sort:-done'],
  ];
  for (const [id, title, q] of queries) {
    notd.commands.register({ id: `query-${id}`, title, slash: true, slashOnly: true, run: (ctx) => ctx.insert(`{{query ${q(ctx)}}}`) });
  }

  // On today's journal, above the day's notes: what is late and what is in progress.
  notd.layouts.view({
    id: 'agenda', on: 'day', place: 'before', order: 10,
    when: ({ page, zoom }) => !zoom && page.title === todayStr(),
    title: 'To do',
    load: async ({ page }) => {
      const day = page.title;
      const q = (s) => notd.api.query(s).then((r) => r.nodes).catch(() => []);
      const [due, scheduled, doing] = await Promise.all([
        q(`task:open deadline<${day} sort:deadline limit:50`), q(`task:open scheduled<${day} sort:scheduled limit:50`), q('task:doing sort:start limit:50')]);
      const seen = new Set();
      const shownInDated = (n) => n.pageTitle !== day
        && ['deadline', 'scheduled'].some((k) => (n.fields?.[k] ?? []).some((v) => String(v).startsWith(day)));
      const uniq = (list, checkDated) => list.filter((n) => (!checkDated || !shownInDated(n)) && !seen.has(n.id) && seen.add(n.id));
      return [{ value: 'Late', nodes: uniq([...due, ...scheduled], true) }, { value: 'In progress', nodes: uniq(doing, false) }].filter((g) => g.nodes.length);
    },
    fold: 10,
    empty: null,
  });
}
