// {{query ...}} in a block: the notes the query finds, drawn in place and kept
// up to date by the shared view renderer (ui/view.js). The language is the
// server's (docs/protocol/queries.md): view:table and columns:a,b give a table,
// group:field groups under headings, group:field:day (or :hour, :month, :year)
// by the day or hour of a date. The block holding the query is never in its own
// results. A block's {view:: …} is drawn here too (asView): its children,
// without the query line or the page each note is on. Tasks in the results can
// be ticked: the change goes to the server (lib/remote.js) and views run again.

import { showView, el } from './view.js';

/** Fills a widget element with the results of query q, and returns a function that runs it again. ctx: { block, depth, renderText, asView }. */
export function mountQuery(host, [, q], { block, depth = 0, renderText, asView = false }) {
  host.classList.add('query');
  if (depth > 1) { host.textContent = '(a query inside a query is not run)'; return; }
  if (!q) { host.append(el('span', { className: 'query-note', textContent: 'Write a query after {{query, such as tag:project or has:date.' })); return; }
  host.classList.toggle('as-view', asView);
  const [, field, by] = /(?:^|\s)group:([^\s:]+)(?::(day|month|year|hour))?/i.exec(q) ?? [];
  return showView(host, {
    query: q,
    skip: block?.id,
    title: asView ? undefined : (count) => el('div', { className: 'query-head widget-edit', title: 'Click to change the query' },
      el('code', { textContent: q }), ` · ${count === 1 ? '1 note' : `${count} notes`}`),
    where: !asView,
    strip: asView ? (n) => (by && by !== 'hour' && String(n.fields?.[field.toLowerCase()]?.[0] ?? '').length > { day: 10, month: 7, year: 4 }[by.toLowerCase()] ? null : field) : undefined,   // the heading says it, unless it has more (a time under a day)
    empty: asView ? 'Nothing here yet.' : 'Nothing matches.',
    more: asView ? '; open the block to see them all' : '',
  }, { renderText, depth });
}
