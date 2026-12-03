// Views: notes found by a query (or loaded some other way), shown in place and
// run again when notes change. One renderer for everything that shows notes
// besides the tree: {{query}} (ui/query.js), a block's {view:: …}, and the
// views layouts put on pages (lib/layouts.js, client/layouts.js).
//
// A view is plain data, with functions where it needs them; each function gets
// the context ({ page, journal, zoom } on a page) as its last argument:
//
//   query: 'tag:mail sort:-date' or (ctx) => …   where the notes come from: a query,
//   load: async (ctx) => nodes or groups          or anything that gives notes; a group is { value, nodes },
//                                                 and may have href, making its heading a link
//   group: (node, ctx) => 'Due'                   groups worked out here, in the order they first come
//                                                 (after sort, so the group with the first note leads)
//                                                 (else the query's own group:, if it has one)
//   sort: (a, b, ctx) => number                   within a group
//   fold: 12                                      a group with more notes than this starts folded
//   show: 'notes' | 'table' | (el, nodes, ctx) => void
//   columns: 'rating,year'                        for a table
//   title: 'Linked references' or (count, ctx) => string or a Node; none if left out
//   empty: 'Nothing matches.'                     null: the view hides itself when it finds nothing
//   where: false                                  leave out the page each note is on (a dot before the
//                                                 note opens it instead)
//   strip: 'published' or (node, ctx) => key      leave this field out of each note (a heading says it)
//   skip: id                                      leave this note out (the block a query is in)
//   more: '; open the block to see them all'      added to "The first 100" when the limit is reached
//   pageSize: 500                                 a query's notes this many at a time, with Previous and
//                                                 Next (the query gets limit: and offset:)
//
// Views run again when notes change, a moment later and once for a batch, and
// only when they are on screen or near it: one far down a long journal runs when
// it is scrolled to. The notes shown are the notes themselves: a click on one's
// text edits it in place (ui/view-edit.js), and its archive button, or "Archive
// all" on a heading, archives it (lib/archive.js): archived notes are left out.

import { api } from '../lib/api.js';
import { remote } from '../lib/remote.js';
import { pageLink, dayLabel } from '../lib/route.js';
import { editableNotes } from './view-edit.js';
import { archiveNotes } from '../lib/archive.js';

const live = new Set();
let again = 0;
const near = new IntersectionObserver((entries) => {
  for (const e of entries) {
    e.target.notdNear = e.isIntersecting;
    if (e.isIntersecting && e.target.notdStale) e.target.notdRun?.();
  }
}, { rootMargin: '800px' });

function pruneDisconnected() {
  for (const host of live) {
    if (!host.isConnected) { live.delete(host); near.unobserve(host); }
  }
}

function refreshAll() {
  clearTimeout(again);
  again = setTimeout(() => {
    for (const host of live) {
      if (!host.isConnected) { live.delete(host); near.unobserve(host); continue; }
      if (host.notdNear === false) host.notdStale = true;      // runs when it comes into view
      else host.notdRun();
    }
  }, 250);
}
document.addEventListener('notd:changes', refreshAll);
document.addEventListener('notd:changed-elsewhere', refreshAll);
document.addEventListener('notd:route', () => queueMicrotask(pruneDisconnected));

export const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children.filter((c) => c !== null && c !== undefined && c !== false));
  return e;
};

const call = (v, ...args) => (typeof v === 'function' ? v(...args) : v);

/**
 * Draws a view into host and keeps it up to date. ctx: { renderText, depth, page, journal, zoom }.
 * Returns a function that runs it again now.
 */
export function showView(host, view, ctx) {
  host.classList.add('view');
  if (!host.notdEditable) { host.notdEditable = true; editableNotes(host); }
  let asked = 0;
  host.notdRun = async () => {
    if (host.notdEditing) { host.notdStale = true; return; }   // runs when the note being edited is left
    host.notdStale = false;
    const mine = ++asked;
    let groups;
    let options = {};
    let more = false;
    const base = call(view.query, ctx);
    const q = base && view.pageSize ? `${base} limit:${view.pageSize} offset:${host.notdOffset ?? 0}` : base;
    try {
      if (q) {
        const r = await api.query(q);
        groups = r.groups ?? [{ value: undefined, nodes: r.nodes }];
        options = r.options ?? {};
        more = !!r.more;
      } else {
        const got = (await view.load?.(ctx)) ?? [];
        groups = got.length && got[0].nodes ? got : [{ value: undefined, nodes: got }];
      }
    } catch (e) {
      if (mine === asked) host.replaceChildren(el('p', { className: 'query-note error', textContent: `${q ?? view.title ?? ''}: ${e.message}` }));
      return;
    }
    if (mine !== asked || !host.isConnected || host.notdEditing) return;   // a newer run, gone, or a note is being edited
    draw(host, view, ctx, groups, options, q ?? '', more);
  };
  live.add(host);
  near.observe(host);
  host.notdRun();
  return host.notdRun;
}

function draw(host, view, ctx, groups, options, q, more) {
  for (const g of groups) g.nodes = g.nodes.filter((n) => n.id !== view.skip);
  let all = groups.flatMap((g) => g.nodes);
  remote.remember(all.flatMap((n) => (n.kind === 'block' ? [n, ...(n.descendants ?? [])] : [])));
  if (view.group) {                                          // groups worked out here, in the order of the sort
    if (view.sort) all = [...all].sort((a, b) => view.sort(a, b, ctx));
    const by = new Map();
    for (const n of all) {
      const key = view.group(n, ctx) ?? null;
      if (!by.has(key)) by.set(key, []);
      by.get(key).push(n);
    }
    groups = [...by].map(([value, nodes]) => ({ value, nodes, label: value ?? '' }));
  }
  if (view.sort) for (const g of groups) g.nodes.sort((a, b) => view.sort(a, b, ctx));
  all = groups.flatMap((g) => g.nodes);
  host.hidden = !all.length && view.empty === null;
  const title = view.title === undefined ? null : call(view.title, all.length, ctx);
  let head = title === null || title === '' ? null : typeof title === 'string' ? el('h2', { className: 'view-title', textContent: title }) : title;
  if (head && view.filter && all.length > 0) {
    const inp = el('input', { type: 'search', className: 'ref-filter', placeholder: 'Filter…', ariaLabel: 'Filter references', value: host.notdFilter ?? '' });
    inp.addEventListener('input', () => { host.notdFilter = inp.value; applyFilter(host, inp.value); });
    head = el('div', { className: 'view-head' }, head, inp);
  }

  const [, field, by] = /(?:^|\s)group:([^\s:]+)(?::(day|hour|month|year))?(?=\s|$)/i.exec(q)?.map((x) => x?.toLowerCase()) ?? [];
  const strip = view.strip ?? null;
  const show = (nodes) => typeof view.show === 'function' ? showWith(view.show, nodes, ctx)
    : (view.show === 'table' || options.view === 'table') ? table(nodes, view.columns ?? options.columns, ctx, view.where !== false)
    : items(nodes, ctx, view.where !== false, strip);
  let day = null;
  const body = groups.flatMap((g) => {
    if (g.value === undefined) return [show(g.nodes)];
    if (!view.group && by === 'hour' && g.value !== null) {   // a heading per day, then the hours
      const out = g.value.slice(0, 10) === day ? [] : [el('h4', { className: 'query-day', textContent: dayLabel(g.value.slice(0, 10)) })];
      day = g.value.slice(0, 10);
      return [...out, section(`${g.value.slice(11, 13)}:00`, g.nodes, show, view.fold, 'h5')];
    }
    return [section(view.group ? g.label || '(none)' : heading(g.value, by, field), g.nodes, show, view.fold, 'h4', g.href)];
  });
  const count = new Set(all.map((n) => n.id)).size;
  const tail = view.pageSize ? pager(host, view.pageSize, count, more) : more ? el('p', { className: 'query-note', textContent: `The first ${count}${view.more ?? ''}.` }) : null;
  const empty = el('p', { className: 'query-note', textContent: view.empty ?? 'Nothing matches.' });
  host.replaceChildren(...[head, ...(all.length ? body : view.empty === null ? [] : [empty]), tail].filter(Boolean));
  if (host.notdFilter) applyFilter(host, host.notdFilter);
}

/** Filters top-level reference items (including their ancestor/descendant text) and hides empty groups. */
function applyFilter(host, raw) {
  const words = raw.trim().toLowerCase().split(/\s+/).filter(Boolean);
  for (const sec of host.querySelectorAll(':scope > section, :scope > details')) {
    let shown = 0;
    for (const li of sec.querySelectorAll(':scope > ul.query-items > li.query-item')) {
      const ok = !words.length || words.every((w) => li.textContent.toLowerCase().includes(w));
      li.hidden = !ok;
      if (ok) shown++;
    }
    sec.hidden = !!words.length && shown === 0;
  }
}

/** Previous and Next for a view shown pageSize notes at a time; null when they all fit. */
function pager(host, size, count, more) {
  const at = host.notdOffset ?? 0;
  if (!at && !more) return null;
  const go = (offset) => { host.notdOffset = Math.max(0, offset); host.notdRun(); host.scrollIntoView({ block: 'start' }); };
  return el('p', { className: 'view-pager' },
    el('button', { type: 'button', textContent: `Previous ${size}`, disabled: !at, onclick: () => go(at - size) }),
    el('span', { textContent: count ? `${at + 1}–${at + count}` : 'No more' }),
    el('button', { type: 'button', textContent: `Next ${size}`, disabled: !more, onclick: () => go(at + size) }));
}

/** A group: a heading (a link with href) and its notes; folded (a <details>) when it has more than `fold`. */
function section(label, nodes, show, fold, tag, href) {
  const notes = nodes.filter((n) => n.kind !== 'page');
  const all = notes.length > 1 && el('button', {
    type: 'button', className: 'view-archive-all', textContent: `Archive all ${notes.length}`,
    onclick: (e) => {
      e.preventDefault();
      e.stopPropagation();
      if (notes.length > 10 && !confirm(`Archive all ${notes.length} notes in “${label}”?`)) return;
      archiveNotes(notes.map((n) => n.id), true);
    },
  });
  const h = el(tag, {}, href ? el('a', { href, textContent: label }) : label);
  if (fold !== undefined && nodes.length > fold) {
    return el('details', { className: 'view-group' }, el('summary', {}, el(tag, {}, label), el('span', { className: 'view-count', textContent: String(nodes.length) })),
      href ? el('p', { className: 'view-open-group' }, el('a', { href, textContent: `Open ${label}` })) : null, all, show(nodes));
  }
  return el('section', {}, all, h, show(nodes));          // the button floats on the heading's line, outside the heading
}

function showWith(fn, nodes, ctx) {
  const box = el('div', { className: 'view-custom' });
  try {
    fn(box, nodes, ctx);
  } catch (e) {
    console.error('view.show:', e);
    box.append(el('p', { className: 'query-note error', textContent: `View failed: ${e.message}` }));
  }
  return box;
}

/** A group's heading: a day as a date in the reader's language, a month as "November 2026". */
function heading(value, by) {
  if (value === null) return by ? '(no date)' : '(none)';
  if (by === 'day') return dayLabel(value);
  if (by === 'month' && /^\d{4}-\d{2}$/.test(value)) return new Date(`${value}-01T00:00`).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
  return value;
}

/** A note's archive button (block.archive in core-commands.js), shown when the row is pointed at or focused. */
function archiveButton() {
  const b = el('button', { type: 'button', className: 'query-archive', title: 'Archive', ariaLabel: 'Archive' });
  b.dataset.command = 'block.archive';
  b.innerHTML = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 4.5h14v3H3zM4.5 7.5v8h11v-8M8 10.5h4"/></svg>';
  return b;
}

const whereLink = (n) => n.kind === 'page' ? pageLink(n.title) : pageLink(n.pageTitle ?? '', n.id);

const fieldPattern = (key) => new RegExp(` ?\\{${key.replace(/[^a-z0-9_-]/gi, '\\$&')}::[^}\\n]*\\}`, 'gi');

function items(nodes, ctx, where, field) {
  const fixed = typeof field === 'string' ? fieldPattern(field) : null;
  const makeRow = (n, pageTitle, kidsByParent) => {
    const key = typeof field === 'function' ? field(n, ctx) : null;
    const strip = fixed ?? (key ? fieldPattern(key) : null);
    const li = el('li', { className: 'query-item' });
    li.dataset.node = n.id;
    if (n.kind === 'page') {
      li.append(el('a', { className: 'query-page', href: pageLink(n.title), textContent: dayLabel(n.title) }));
      return li;
    }
    if (n.ancestors?.length) {
      const crumbs = el('div', { className: 'ref-crumbs' });
      n.ancestors.forEach((a, i) => {
        if (i) crumbs.append(' › ');
        const label = a.text.replace(/^#{1,3} /, '').split('\n')[0].trim();
        crumbs.append(el('a', { href: pageLink(pageTitle, a.id), textContent: label.length > 48 ? label.slice(0, 47) + '…' : label || '(empty)' }));
      });
      li.append(crumbs);
    }
    const kids = kidsByParent?.get(n.id) ?? [];
    if (kids.length) {
      li.classList.add('has-kids');
      if (n.collapsed) li.classList.add('ref-collapsed');
      const tog = el('button', { type: 'button', className: 'ref-toggle', ariaLabel: n.collapsed ? 'Show children' : 'Hide children' });
      tog.addEventListener('click', () => {
        const folded = li.classList.toggle('ref-collapsed');
        tog.setAttribute('aria-label', folded ? 'Show children' : 'Hide children');
      });
      li.append(tog);
    }
    const text = el('div', { className: 'query-text' });
    ctx.renderText(text, strip ? n.text.replace(strip, '') : n.text, n, (ctx.depth ?? 0) + 1);
    if (!where) li.append(el('a', { className: 'query-open', href: pageLink(pageTitle, n.id), ariaLabel: 'Open this note' }));
    li.append(text);
    if (where) li.append(el('a', { className: 'query-where', href: whereLink(n), textContent: dayLabel(pageTitle) }));
    li.append(archiveButton());
    if (kids.length) {
      li.append(el('ul', { className: 'ref-tree' }, ...kids.map((c) => makeRow(c, pageTitle, kidsByParent))));
    }
    return li;
  };
  return el('ul', { className: 'query-items' }, ...nodes.map((n) => {
    const pageTitle = n.pageTitle ?? '';
    let kidsByParent = null;
    if (n.descendants?.length) {
      kidsByParent = new Map();
      for (const d of n.descendants) {
        if (!kidsByParent.has(d.parent)) kidsByParent.set(d.parent, []);
        kidsByParent.get(d.parent).push({ ...d, pageTitle });
      }
    }
    return makeRow(n, pageTitle, kidsByParent);
  }));
}

function table(nodes, columns, ctx, where) {
  const keys = columns ? String(columns).split(',').map((c) => c.trim()).filter(Boolean)
    : [...new Set(nodes.flatMap((n) => Object.keys(n.fields ?? {})))].slice(0, 6);
  const head = el('tr', {}, el('th', { textContent: 'Note' }), ...keys.map((k) => el('th', { textContent: k })), where ? el('th', { textContent: 'Page' }) : null);
  const rows = nodes.map((n) => {
    const first = el('td');
    if (n.kind === 'page') first.append(el('a', { href: pageLink(n.title), textContent: dayLabel(n.title) }));
    else ctx.renderText(first, n.text.split('\n')[0].replace(/\{[A-Za-z0-9_.-]+::[^}\n]*\}/g, '').trim(), n, (ctx.depth ?? 0) + 1);
    const tr = el('tr', {}, first, ...keys.map((k) => el('td', { textContent: (n.fields?.[k.toLowerCase()] ?? []).join(', ') })),
      where ? el('td', {}, n.kind === 'page' ? null : el('a', { href: whereLink(n), textContent: dayLabel(n.pageTitle ?? '') })) : null);
    tr.dataset.node = n.id;
    return tr;
  });
  return el('div', { className: 'query-table' }, el('table', {}, el('thead', {}, head), el('tbody', {}, ...rows)));
}
