---
title: "Views and layouts"
weight: 10
description: "Notes are kept once, in one tree; everything else is a way of looking at them. How views and layouts work, and what they make possible."
---

In most outliners, where a note sits decides where you see it. In notd, where a note sits is only where it was written or where it came from: every note has one parent, a block or a page, and is kept once. Everything else you see is a **view**: a question asked of your notes, answered on the spot and kept up to date. A day's deadlines, a project's correspondence, a feed by the hour and a mailbox by the month are all views.

Because a view shows the notes themselves, not copies, you can work with them where they are shown. Click a note's text to edit it, tick a task, or drop an e-mail onto a note to file it under that note. The change is made to the one note, and every place that shows it follows.

## One note, many places

```text
Projects/Alpha
- Budget meeting with [[People/Kari]] #meeting {date:: 2026-12-03 10:00}
```

This note is kept once, on the page Projects/Alpha. Without being copied or moved, it also shows:

- in the journal on 3 December 2026, among the notes dated that day, with its time, because its `date` field is that day;
- on Kari's page, among the linked references;
- in every query that asks for it, such as `{{query tag:meeting sort:-date}}` on a page that lists all meetings.

Correct a typo in any of these places and it is corrected in all of them.

## Three ways to make a view

| | Where it goes | What it shows | How you make it |
| --- | --- | --- | --- |
| `{{query …}}` | in any block | any notes the query finds, from anywhere | by writing it in a note |
| `{view:: …}` | on a block | the block's own children, shown another way | by writing it in a note |
| a layout | on every page of a kind | anything, above the outline, instead of it or below it | a few lines of JavaScript in a plugin |

All three are drawn the same way and behave the same way. They come up to date a moment after notes change, here or on another device. They only do this work while they are on screen or near it, so a long journal stays quick.

**Queries** use the language described under [Queries](../../protocol/queries/): fields (`rating>=4`), tags, links, pages, dates, words, `sort:`, `group:` and `limit:`. Results can be a list, grouped under headings (`group:status`, or `group:date:month` for dates) or a table (`view:table columns:author,rating`). See also [Queries](../#queries) in the guide.

**A view on a block** is a query that only looks at the block's children. The children stay where they are, as an outline you can open: click the block's bullet to zoom in and edit them as blocks. Delete the `{view:: …}` field and the outline is back. See [Views](../#views-showing-a-blocks-children-another-way) in the guide.

**A layout** decides what every page of one kind shows: every journal day, every page under `People/`, a page called `Recipes`. notd's own pages are made this way. Every page lists the pages under it and its linked references; a journal day lists the notes dated on it; a page too big to load whole shows its notes 500 at a time. You can add your own kinds of page with a small plugin (below).

**Dates put notes on days.** A journal day is simply a date. Any note with a field whose value is that date shows on that day, wherever the note is kept, grouped by the field: `{deadline:: …}` under Due, `{date:: …}` under Dated, and a field of your own, such as `{finished:: …}`, under its own name. The journal includes every day that has a dated note, even if you never wrote on it.

## Examples

### A project's correspondence, as it arrives

```text
Projects/Alpha
- Correspondence {view:: group:from sort:-date}
```

Drop e-mails from Outlook, or files saved from Gmail, onto the block "Correspondence". Each becomes a child of it (see [Mail](../../plugins/mail/)). The block lists them under a heading per sender, newest first, and each also shows in the journal on the day it was sent. For one table of all of them, use `{view:: view:table columns:from,date sort:-date}` instead.

### A reading log that sorts itself

```text
Reading {view:: group:finished:year sort:-finished}
- Piranesi {author:: Susanna Clarke} {finished:: 2026-03-14} {rating:: 5}
- The Dispossessed {author:: Ursula K. Le Guin} {finished:: 2025-11-02} {rating:: 4}
- Middlemarch {author:: George Eliot}
```

The block lists the books by the year they were finished, newest first. Books not yet finished are under "(no date)" at the end. Each book also shows in the journal on the day it was finished, under "Finished". A query anywhere can then gather all your favourites from every reading list:

```text
{{query has:finished rating>=5 sort:-finished}}
```

### A feed, a day at a time

```text
Garden blog {feed:: https://example.com/garden.xml} {view:: group:published:hour sort:-published}
```

New items arrive as children of the block (the [RSS plugin](../../plugins/rss/)). The view sorts them under a heading per day, then per hour, and each item also shows in the journal on the day it was published.

## Layouts: what every page of a kind shows

A layout is a **kind of page** (a test on the page) and the **views** that pages of that kind show. You write them in a plugin of your own, a folder in `plugins/` with two files:

```json
{
  "name": "mine",
  "version": "1.0.0",
  "api": 1,
  "description": "My own kinds of page.",
  "browser": "main.js"
}
```

```js
export function activate(notd) {
  // the examples below go here
}
```

A kind's id gets the plugin's name in front: the kind `person` of the plugin `mine` is `mine.person`, and that is what a view's `on` names. Every option a view takes is listed under [Writing plugins](../../plugins/#layouts-what-pages-show). The examples below work as written: notd's tests turn them into exactly this plugin and check what each one shows.

### People pages that brief you

Every page under `People/` shows, above its own notes, the open tasks that mention the person and the last five meetings with them:

```js
notd.layouts.kind({ id: 'person', match: (page) => page.title.startsWith('People/') });
notd.layouts.view({
  id: 'tasks', on: 'mine.person', place: 'before', order: 1,
  title: 'Open tasks that mention them',
  query: ({ page }) => `links:"${page.title}" task:open sort:deadline`,
  empty: null,
});
notd.layouts.view({
  id: 'meetings', on: 'mine.person', place: 'before', order: 2,
  title: 'Last meetings',
  query: ({ page }) => `links:"${page.title}" tag:meeting sort:-date limit:5`,
  empty: null,
});
```

`empty: null` hides a view that finds nothing, so a new person's page stays clean. Open Kari's page before the next meeting and what you owe her is at the top:

![Kari's page: open tasks that mention her and the last meetings with her, above her own notes and the linked references](/images/views-person.png)

### The week ahead, on today

A query written in a note is fixed text, but a layout's query is worked out each time it runs. So it can say "the next seven days", which a note cannot:

```js
const pad = (n) => String(n).padStart(2, '0');
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const plus = (day, n) => {               // the date n days after day
  const d = new Date(`${day}T12:00`);
  d.setDate(d.getDate() + n);
  return iso(d);
};
notd.layouts.view({
  id: 'ahead', on: 'day', place: 'before', order: 20,
  title: 'The week ahead',
  when: ({ page, zoom }) => !zoom && page.title === iso(new Date()),
  query: ({ page }) => `task:open deadline>${page.title} deadline<${plus(page.title, 8)}`
    + ' group:deadline:day sort:deadline',
  where: false,
});
```

`on: 'day'` puts it on the core's kind of page for journal days, and `when` keeps it to today. The upper bound is the day after the week, so that a deadline with a time, such as `2026-12-06 09:00`, is included.

![Today's journal page with the week ahead at the top: tasks due on the next days, under a heading per day](/images/views-week-ahead.png)

### A page for a month

Dates are just values, so a page called `2026-11` can show the whole month: every note dated in November, under a heading per day.

```js
/** The first of a note's values that falls in the month: '2026-11-03 10:00'. */
const inMonth = (node, month) => Object.values(node.fields ?? {}).flat()
  .map(String).find((v) => v.startsWith(month)) ?? '';
const dayName = (value) => new Date(`${value.slice(0, 10)}T12:00`)
  .toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' });
notd.layouts.kind({ id: 'month', match: (page) => /^\d{4}-\d{2}$/.test(page.title) });
notd.layouts.view({
  id: 'dated', on: 'mine.month',
  title: (count) => `${count} notes dated this month`,
  query: ({ page }) => `on:${page.title} limit:1000`,
  group: (node, { page }) => dayName(inMonth(node, page.title)),
  sort: (a, b, { page }) => inMonth(a, page.title).localeCompare(inMonth(b, page.title)),
  fold: 8,
});
```

E-mails, feed items, deadlines and finished books all land on their day, wherever they are kept. Groups come in the order of their first note, so sorting the notes by date puts the days in order, and a day with more than eight notes starts folded. Link to `[[2026-11]]` and create the page; whatever you write on it stays above the month.

![The page 2026-11: a note written on it, then every note dated in November under a heading per day, from meetings and tasks to e-mails, feed items and a finished book](/images/views-month.png)

### A page shown as something other than an outline

A view placed in the `body` is shown instead of the page's outline. Here, the recipes on the page `Recipes` (its top-level notes, such as `Lemon tart {course:: dessert}`) are listed by course:

```js
notd.layouts.kind({ id: 'recipes', match: (page) => page.title === 'Recipes' });
notd.layouts.view({
  id: 'courses', on: 'mine.recipes', place: 'body',
  query: ({ page }) => `parent:${page.id} group:course sort:title`,
  strip: 'course', pageSize: 500, where: false,
});
```

`strip` leaves the course out of each recipe, since its heading says it. The recipes are still the page's notes, kept in the order you wrote them; only the view sorts them. Click a recipe's text to edit it in place. Open it with the dot before it to see and edit its ingredients and steps as an outline. **Add a note** at the end adds a recipe. The mail plugin shows the page "Mail", and each folder of an Outlook archive, by month in the same way.

### Changing what notd itself shows

notd's own kinds of page and their views are in one file, `client/layouts.js`. To have the journal's days show their linked references too, for instance, delete the `when` line of the `backlinks` view there. To have every page show something more, put a view `on: 'page'` in your plugin; to add to every journal day, `on: 'day'`.

## What a view does not do

- **It does not move or copy anything.** A view only shows notes. Where a note is kept changes only when you move it in an outline. (An e-mail dropped onto a note in a view is a new note, kept under that one.)
- **Structure is changed in the outline.** In a view you can edit a note's text, tick it and drop onto it. To indent, move, or add notes under it, open it: zoomed into a note, a page shows it as an outline.
- **Tables are for reading.** A note's text can be edited in place in a list, not yet in a table.
- **Archived notes are left out.** A note with `{archived:: …}`, and everything under it, is in no view unless the query asks for archived notes (`has:archived`); see [Archiving](../#archiving).
- **Layouts are code, not notes.** A layout is a few lines of JavaScript in a plugin, kept in one place and easy to change. Switch the plugin off and its views are gone, while the notes stay as they were.

Why notd keeps one tree and shows everything else: [decision 16](../../overview/decisions/#16-one-stored-tree-everything-else-is-how-notes-are-shown-2026-11-28).
