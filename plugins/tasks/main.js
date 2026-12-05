// The tasks plugin in the browser: draws the keyword as a checkbox and a word,
// adds commands and an agenda on journal pages.

import { LEAD, toggle, cycle, nextState, setKeyword, keyword } from './lib/tasks.js';
import { cached } from '../../client/lib/cache.js';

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
        + `<button type="button" class="task-keyword task-${k.toLowerCase()}" data-command="tasks.next" title="Change state">${esc(k)} </button>`;   // the space inside: hidden with the word when done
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
  notd.commands.register({ id: 'next', title: 'Next task state (TODO, DOING, WAITING)', menu: 'block', each: true, when: (ctx) => !!keyword(ctx.outline?.model.get(ctx.id)?.text ?? ''), run: (ctx) => change(ctx, (t) => nextState(t)) });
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

  // On today's journal, above the day's notes: late, due/scheduled today, and in progress.
  notd.layouts.view({
    id: 'agenda', on: 'day', place: 'before', order: 10,
    when: ({ page, zoom }) => !zoom && page.title === todayStr(),
    title: 'To do',
    load: async ({ page }) => {
      const day = page.title;
      const q = (s) => notd.api.query(s).then((r) => r.nodes).catch(() => []);
      const [dueLate, schedLate, dueToday, schedToday, doing] = await Promise.all([
        q(`task:open deadline<${day} sort:deadline limit:50`),
        q(`task:open scheduled<${day} sort:scheduled limit:50`),
        q(`task:open deadline:${day} sort:deadline limit:50`),
        q(`task:open scheduled:${day} sort:scheduled limit:50`),
        q('task:doing sort:start limit:50'),
      ]);
      const seen = new Set();
      const uniq = (list) => list.filter((n) => !seen.has(n.id) && seen.add(n.id));
      return [
        { value: 'Late', nodes: uniq([...dueLate, ...schedLate]) },
        { value: 'Due today', nodes: uniq([...dueToday, ...schedToday]) },
        { value: 'In progress', nodes: uniq(doing) },
      ].filter((g) => g.nodes.length);
    },
    strip: (n, { page }) => ['deadline', 'scheduled'].find((k) => (n.fields?.[k] ?? []).includes(page.title)) ?? null,
    fold: 10,
    empty: null,
  });

  // Virtual task pages (notd/tasks/todo, notd/tasks/waiting) + compact sidebar quick-views.
  const { html, render } = notd.html;
  const openTaskView = async (title) => {
    const exists = (await notd.api.pages().catch(() => [])).some((p) => p.title.toLowerCase() === title.toLowerCase());
    if (!exists) {
      try { await notd.api.ops([{ op: 'create', kind: 'page', id: crypto.randomUUID(), title }]); } catch { /* raced */ }
    }
    notd.go(title);
  };
  notd.layouts.kind({ id: 'todo-page', match: (p) => p.title.toLowerCase() === 'notd/tasks/todo' });
  notd.layouts.kind({ id: 'waiting-page', match: (p) => p.title.toLowerCase() === 'notd/tasks/waiting' });
  notd.layouts.view({
    id: 'todo-list', on: 'tasks.todo-page', place: 'body', order: 10,
    title: (n) => (n === 1 ? '1 open task' : `${n} open tasks`),
    query: 'task:open -task:waiting sort:deadline sort:-updated limit:200',
    filter: true,
    empty: 'No open tasks.',
  });
  notd.layouts.view({
    id: 'waiting-list', on: 'tasks.waiting-page', place: 'body', order: 10,
    title: (n) => (n === 1 ? '1 waiting task' : `${n} waiting tasks`),
    query: 'task:waiting sort:-updated limit:200',
    filter: true,
    empty: 'Nothing waiting.',
  });
  let seq = 0;
  let open = (() => { try { return JSON.parse(localStorage.getItem('notd.tasksOpen')) ?? true; } catch { return true; } })();
  const keepOpen = (e) => { open = e.target.open; try { localStorage.setItem('notd.tasksOpen', JSON.stringify(open)); } catch { /* not kept */ } };
  notd.panels.register({
    id: 'views', slot: 'app.left', order: 9,   // under the calendar, a section with a heading like Favourites and Recent
    async render(el, ctx) {
      const token = ++seq;
      const cur = (ctx.route?.title ?? '').toLowerCase();
      const count = (q) => cached(`tasks:${q}`, () => notd.api.query(`${q} limit:200`)).then((r) => r.nodes.length).catch(() => null);   // once until the notebook changes
      const draw = (todoN, waitN) => render(html`<details ?open=${open} @toggle=${keepOpen}><summary><h2>Tasks</h2></summary><ul class="links">
        <li><a href="#/page/notd%2Ftasks%2Ftodo" aria-current=${cur === 'notd/tasks/todo' ? 'page' : 'false'}
            @click=${(e) => { if (!e.shiftKey && !e.ctrlKey && !e.metaKey) { e.preventDefault(); openTaskView('notd/tasks/todo'); } }}>
          <svg viewBox="0 0 20 20" aria-hidden="true"><rect x="3.5" y="3.5" width="13" height="13" rx="2.5"/><path d="m7 10 2.2 2.2L13.5 7.5"/></svg>
          <span class="link-label">To do</span>${todoN ? html`<span class="link-count">${todoN}</span>` : ''}</a></li>
        <li><a href="#/page/notd%2Ftasks%2Fwaiting" aria-current=${cur === 'notd/tasks/waiting' ? 'page' : 'false'}
            @click=${(e) => { if (!e.shiftKey && !e.ctrlKey && !e.metaKey) { e.preventDefault(); openTaskView('notd/tasks/waiting'); } }}>
          <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="6.5"/><path d="M10 6.5V10l2.5 1.5"/></svg>
          <span class="link-label">Waiting</span>${waitN ? html`<span class="link-count">${waitN}</span>` : ''}</a></li>
      </ul></details>`, el);
      draw(null, null);
      const [todoN, waitN] = await Promise.all([count('task:open -task:waiting'), count('task:waiting')]);
      if (token === seq) draw(todoN, waitN);
    },
  });
}
