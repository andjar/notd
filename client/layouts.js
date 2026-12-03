// What pages show around their own notes: the core's kinds of page and the
// views on them. To change what a kind of page shows, change its views here; to
// add a kind, add a kind and the views it shows. Plugins do the same with
// notd.layouts (see lib/layouts.js for the shapes, ui/view.js for a view's
// options).
//
// Every page (kind "page") shows the pages under it and the notes that link to
// it (not as a day in the journal, where they would crowd the days). A journal
// day (kind "day") is a date: it shows what was written on it, then every note
// dated that day: any field whose value is that date, such as {deadline:: …},
// {published:: …} or an e-mail's {date:: …}, grouped by the field and folded
// where there are many. A page too big to load whole (kind "big", over 2,000
// notes) shows its top-level notes in order, 500 at a time; open one to edit it.

import { layouts } from './lib/layouts.js';
import { api } from './lib/api.js';
import { cached } from './lib/cache.js';
import { isJournal, pageLink, dayLabel, today } from './lib/route.js';
import { childrenOf } from './lib/namespace.js';
import { el } from './ui/view.js';

/** What a note dated by a field is, as a group's heading (plugins add theirs via notd.layouts.datedField). */
const DATED = { date: 'Dated' };

export function datedField(key, label) {
  if (key && label) DATED[String(key).toLowerCase()] = String(label);
}

/** The first field of a note whose value is on day `day`, and its value: ['deadline', '2026-11-28']. */
export function datedBy(node, day) {
  for (const [key, values] of Object.entries(node.fields ?? {})) {
    const v = values.find((x) => String(x).startsWith(day));
    if (v !== undefined) return [key, String(v)];
  }
  return [null, ''];
}

export function registerCoreLayouts() {
  layouts.kind({ id: 'page', match: () => true });
  layouts.kind({ id: 'day', match: (page) => isJournal(page.title) });
  layouts.kind({ id: 'big', match: (page, { big }) => !!big });

  layouts.view({
    id: 'big', on: 'big', place: 'body', order: 100,
    title: (count, { size }) => el('p', { className: 'query-note', textContent: `This page has ${size.toLocaleString()} notes, too many to show as one outline. Here are the ones at the top, in order: open one to see and edit what is under it.` }),
    query: ({ page }) => `parent:${page.id} sort:order`,
    pageSize: 500,
    where: false,
  });

  // Pages inside pages: "Projects/Alpha" is under "Projects" (a name, not a parent: lib/namespace.js).
  layouts.view({
    id: 'subpages', on: 'page', place: 'after', order: 5,
    when: ({ journal, zoom, page }) => !journal && !zoom && !page.title.toLowerCase().startsWith('notd/'),
    title: (count, { page }) => (count === 1 ? '1 page' : `${count} pages`) + ` under ${page.title.split('/').pop()}`,
    load: async ({ page }) => {
      const pages = await cached('pages', () => api.pages()).catch(() => []);
      return childrenOf(page.title, pages.map((p) => p.title)).map((c) => ({ id: c.title, kind: 'subpage', ...c }));
    },
    show: (box, list, { page }) => box.append(el('ul', { className: 'child-pages' }, ...list.map((c) => el('li', {},
      el('a', { href: pageLink(c.title), textContent: c.title.slice(page.title.length + 1) }),
      c.below ? el('span', { className: 'hint', textContent: ` ${c.below} under it` }) : null)))),
    empty: null,
  });

  // Linked references: every block elsewhere that links to the page or tags it (with ancestor breadcrumbs and child subtrees).
  layouts.view({
    id: 'backlinks', on: 'page', place: 'after', order: 20,
    when: ({ journal }) => !journal,
    title: (count) => (count === 1 ? '1 linked reference' : `${count} linked references`),
    filter: true,
    load: async ({ page }) => (await api.backlinks(page.id, true)).map((g) => ({
      value: dayLabel(g.page.title), href: pageLink(g.page.title),
      nodes: g.blocks.map((b) => ({ ...b, kind: 'block', pageTitle: g.page.title })),
    })),
    where: false,
    empty: null,
  });

  layouts.view({
    id: 'dated', on: 'day', place: 'after', order: 10,
    when: ({ zoom }) => !zoom,
    title: (count) => (count === 1 ? '1 note dated this day' : `${count} notes dated this day`),
    load: async ({ page }) => (await api.query(`on:${page.title} -page:${page.title} limit:500`)).nodes.filter((n) =>
      page.title !== today() || !DATED.deadline || !['todo', 'doing', 'waiting'].includes(n.fields?.status?.[0]) || !['deadline', 'scheduled'].includes(datedBy(n, page.title)[0])),
    group: (node, { page }) => {
      const [key] = datedBy(node, page.title);
      return key === null ? null : DATED[key] ?? key[0].toUpperCase() + key.slice(1);
    },
    sort: (a, b, { page }) => datedBy(b, page.title)[1].localeCompare(datedBy(a, page.title)[1]) || a.text.localeCompare(b.text),   // latest first
    strip: (node, { page }) => { const [key, value] = datedBy(node, page.title); return value === page.title ? key : null; },   // a time stays
    fold: 12,
    empty: null,
  });
}
