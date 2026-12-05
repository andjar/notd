---
title: "Writing plugins"
weight: 25
description: "How a plugin is made, what it can use (plugin API 1), and safe mode."
---

Everything beyond notes, links, search, queries, files and export is a plugin, including the ones that ship with notd. A plugin uses only the API on this page, the same one the core's own panels use, so it can be switched off without breaking anything: your notes stay as they are, as plain text.

## Plugins that come with notd

| Plugin | Does |
| --- | --- |
| `calendar` | Meetings on their days: a block with `{calendar:: https://…}` (Google, Outlook, iCloud) or a dropped `.ics` file makes each event a note with `{event:: …}`, so it shows on its journal day. Events follow the calendar until you edit them. **Meeting notes** by a meeting's time writes notes for it on its day from a template. Outlook calendars come in with the `pst` plugin. Needs `rss`. See [Calendar](calendar/). |
| `capture` | Capture from anywhere: a **Save to notd** bookmarklet (from **Capture bookmarklet** in the palette) sends the page you are on, its title and the text you selected, with a note of your own, to the end of the page "Inbox" (`capture_page`) or of today. A small window opens and closes again; on a phone, the tab goes back to the page. A phone shortcut can open the same address. See [Capture](capture/). |
| `excalidraw` | Drawings: **/Drawing** opens [Excalidraw](https://excalidraw.com) over the page; the drawing is saved as an SVG picture with the drawing inside it, so it shows in notes and the export like any image, and a click opens it again. Logseq drawings (`.excalidraw` files) open the same way. See [Excalidraw](excalidraw/). |
| `git` | Version history: a minute after you stop typing (`git_delay`), the Markdown export is committed to a git repository (`git_dir`, default `history/` in the data folder). A History section under each page lists its versions; look at one and restore it. Needs the `git` program on the server. |
| `journal-calendar` | The month calendar in the left sidebar: a click on a day opens its journal page, a dot marks the days that have notes, and **Today** goes back to today. Switch it off to do without, or copy it under another name to make a calendar of your own. |
| `kanban` | Boards: `{{kanban}}` in a block shows tasks as cards in columns by state, or any notes a query finds by a field (`group:stage`). Drag a card to another column to change its keyword or field. Needs `tasks` for boards of tasks. See [Kanban](kanban/). |
| `mail` | E-mail into notes: a message dragged from Outlook (`.msg`), an `.eml` file (Gmail, the new Outlook, Thunderbird…), a raw message pasted from Gmail's "Show original", or one piped in by a mail server becomes a folded note, with its attachments stored: under the note it was dropped onto, or on the page "Mail", which shows e-mails by month. Each shows on the day it was sent, too. See [Mail](mail/). |
| `pst` | Outlook archives: **Import an Outlook archive (.pst)** makes each folder of a `.pst` file a page, `Outlook archive/Inbox`, that shows its e-mails by month, with their attachments and attached e-mails; each e-mail shows on the day it was sent, too. Big archives go in a few seconds at a time. Also a command-line tool. See [Outlook archive](pst/). |
| `rss` | Feeds in notes: a block with `{feed:: https://…}` gets the feed's new items under it, each once, shown by day or by hour through the block's view. Feeds are read every hour (`rss_every`, in minutes) and straight away when the address is written. See [RSS](rss/). |
| `tasks` | TODO/DOING/WAITING/DONE/CANCELLED with a checkbox, start, scheduled, deadline and done times, the `task:` query filter and an agenda on journal pages. Read `plugins/tasks/` as an example: it uses syntax, commands, a panel, an indexer and a filter. |
| `zotero` | References from Zotero on this computer: **/Zotero** searches your library and cites an item as `[[@citekey]]`, with a page of its own holding its fields, abstract, Zotero notes and PDF highlights, each highlight linking to its place in the PDF. Brought up to date when you open it, without overwriting what you edited. Needs Zotero 7 or later, open, with other applications allowed. See [Zotero](zotero/). |

## A plugin is a folder

```text
plugins/hello/
  plugin.json     what it is
  main.js         browser code (optional)
  server.php      server code (optional)
  hello.css       styles (optional)
```

`plugin.json`:

```json
{
  "name": "hello",
  "version": "1.0.0",
  "api": 1,
  "description": "Says hello in the right sidebar.",
  "browser": "main.js",
  "server": "server.php",
  "styles": ["hello.css"]
}
```

`name` must be the folder's name, and `api` the plugin API it was written for; notd runs only plugins for the API it offers (1). Plugins are found in `plugins/` and in any other folder listed in `plugin_dirs` (separated by `:`, or `;` on Windows) in `config.local.php`. Every plugin found is on until it is switched off in the **Plugins** panel at the bottom of the left sidebar; that choice is kept in the notebook. A plugin whose code fails is reported there, and the others carry on.

## Browser code

`main.js` is an ES module, served as written, with an `activate` function. It imports by relative path only: its own files, and lit-html as `import { html, render } from '../../client/lib/html.js'` (that module also has `nothing`, `svg`, `unsafeHTML`, `repeat`, `classMap` and `live`). The path is relative to the file doing the import, and a plugin's files are always served under `/plugins/<name>/`, wherever its folder is. There is no import map, so a bare name such as `'lit-html'` does not resolve. A prebuilt library that is not an ES module goes in the plugin's `vendor/` folder and is loaded with a `<script>` element when it is needed, as the excalidraw plugin does with Excalidraw and React; the module tests leave `vendor/` folders out.

```js
export function activate(notd) {
  notd.panels.register({
    id: 'greeting', slot: 'app.right',
    render(el, ctx) { el.textContent = `Hello! You are on ${ctx.route.title}.`; },
  });
}
```

| `notd.` | What it is |
| --- | --- |
| `version` | `1`, the plugin API. |
| `plugin` | This plugin's name. |
| `api` | One function per endpoint of the [protocol](../protocol/), for example `api.query('tag:idea')` or `api.ops([...])`. |
| `panels.register({ id, slot, order, render(el, ctx), when(ctx) })` | Puts a panel in a slot: `app.top`, `app.left`, `app.right`, `page.header`, `page.before`, `page.after`, `app.status`. Ids are prefixed with the plugin's name. `ctx` has `route` (`title`, `block`, `journal`) and `page` (the page on screen, once loaded). |
| `panels.refresh(slot)` | Draws the panels again. |
| `panels.remove(id)` | Takes a panel away, the core's own included: `search` (the search bar), `nav` (Journals), `favourites`, `recent`, `new-page`, `title`, `status`, `plugins`; another plugin's by `<plugin>:<id>`. To put a search bar of your own in its place, remove `search` and register a panel in `app.top` that runs `commands.run('palette.open')`. |
| `commands.register({ id, title, run(ctx), key, slash, menu, when(ctx), each })` | Adds a command (the id is prefixed with the plugin's name unless it already is). `key` like `"Mod+Enter"` (Ctrl, or Cmd on a Mac); `slash: true` puts it in the slash menu; `menu: 'block'` in a block's menu. `ctx` has `id` (the block), `outline`, `editor`, `page`, and in the slash menu `insert(text)`. While an element with the attribute `data-own-keys` is on the page (a plugin's full-screen editor), notd's keys are off, so that element's keys are its own. With blocks selected, `ctx.ids` has them all and `ctx.tops` those not under another selected one; `each: true` runs the command once for every selected block (one undo step), as the tasks plugin's Ctrl+Enter does. |
| `commands.run(id, extra)` | Runs a command. Any element with `data-command="id"` runs it when clicked, with `ctx.id` set to the block it is in. |
| `syntax.register({ name, pattern, mount(el, match, ctx) })` | Shows something live for text that matches `pattern`, as the core does for `{{query}}`: `mount` gets an empty element in the block and fills it, and runs again whenever the block is drawn. `ctx` has `block` (the node), `depth` (how deep in embeds and queries) and `renderText(el, text, node, depth)`. Listen for `notd:changes` on `document` to show the latest. Clicks inside the element do not start editing the block, except on an element with the class `widget-edit`; give elements that stand for another block `data-node="<id>"`, so a `data-command` inside them acts on that block. |
| `syntax.register({ name, pattern, at, render(match) })` | Draws text that matches `pattern`. With `at: 'start'` it must open the block (a task's `TODO `) and is drawn in front of the rest; otherwise it may appear anywhere, but never inside code. `render` returns HTML, which is sanitised like everything else; give interactive parts a `data-command` so a click runs a command for that block. The text itself is never changed by drawing. |
| `go(title, block)` | Opens a page. |
| `on(event, fn)` | Listens for `route`, `page`, `saving` and `renamed`. |
| `notice(text, { error, sticky, action })` | Shows a short message in the bar above the page for a few seconds (an error a little longer, a sticky one until the next message). With `action: { label, run }` a button beside it runs `run` (archiving uses this for **Undo**). |
| `files.register({ accept(file), handle(file, { block, page }) })` | Takes files of a kind of its own when they are pasted, dropped or picked, instead of having them stored: `block` is the id of the note the file went into or was dropped onto (a block, or a note in a view; null when it was dropped onto the page), `page` the page (`{ id, title }`), and `handle` returns the text to put in the block, or `''`. With `acceptText(text)` and `handleText(text, { block, page })` it takes pasted text of its kind too, instead of having it typed in. The mail plugin takes `.eml` and `.msg` files, and pasted raw messages, this way, and adds each as a note under `block` (or at the end of `page`). |
| `layouts.kind({ id, match(page, ctx) })` | Adds a kind of page (registered as `<plugin>.<id>`), for views to be shown on. See [Layouts](#layouts-what-pages-show). |
| `layouts.view({ id, on, place, order, when, ... })` | Adds a view on a kind of page; `layouts.remove(id)` takes it away. |
| `layouts.show(el, view)` | Draws a view anywhere (a panel, a widget) with the same renderer, kept up to date. |

Beyond `notd`, a plugin can import a few of the core's own modules by relative path, as the bundled plugins do:

- `client/lib/fields.js`: `getField(text, key)` and `setField(text, key, value)` (null takes the field away), so every change to a field is a change to the text.
- `client/ui/datepicker.js`: `askDate(ctx, key, { title, also })` opens the date picker for the field `key` of the note `ctx.id` and writes the answer into it (`also(text)` changes the text too when a date is picked); `pickDate(anchor, { value, title })` only asks. The tasks plugin's **Deadline…** is `askDate(ctx, 'deadline', { also: makeTask })`.
- `client/lib/archive.js`: `archiveNotes(ids, on)` archives notes shown in views, or takes them out of the archive, with **Undo** in the bar.
- `client/lib/remote.js`: `remote.edit(id, text)` and `remote.editMany([{ id, text }])` change notes shown in views straight on the server.



## Layouts: what pages show

What a page shows around its own notes is a list of **views**, chosen by the **kinds of page** it is. (For the idea and worked examples, see [Views and layouts](../guide/views/) in the guide; this section is the reference.) A kind is a test on the page; a view is where notes come from (a query, or a loader) and how they are shown. The core's kinds and views are in `client/layouts.js`: `page` (every page: the pages under it, linked references), `day` (a journal date: the notes dated on it) and `big` (a page of more than 2,000 notes, too big to load whole: its top-level notes, 500 at a time). The tasks plugin adds **To do** to today the same way:

```js
notd.layouts.view({
  id: 'agenda', on: 'day', place: 'before', order: 10,       // above the day's notes
  when: ({ page, zoom }) => !zoom && page.title === today,   // ctx: { page, journal, zoom }
  title: 'To do',
  load: async ({ page }) => [{ value: 'Late', nodes: [...] }, { value: 'In progress', nodes: [...] }],
  empty: null,                                                 // hidden when there is nothing
});
```

A plugin can add a kind of page of its own and put views on it:

```js
notd.layouts.kind({ id: 'project', match: (page) => page.title.startsWith('Projects/') });
notd.layouts.view({ id: 'open', on: 'myplugin.project', title: 'Open tasks',
  query: ({ page }) => `task:open page:"${page.title}" sort:deadline`, where: false });
```

A view placed in the `body` is shown instead of the page's outline: the page's own notes, shown another way. The pst plugin shows each folder of an Outlook archive by month like this (the e-mails are the notes at the top of the folder's page):

```js
notd.layouts.kind({ id: 'folder', match: (page) => page.title.startsWith('Outlook archive/') });
notd.layouts.view({ id: 'folder', on: 'pst.folder', place: 'body', order: 10,
  query: ({ page }) => `parent:${page.id} group:date:month sort:-date`, pageSize: 500, where: false });
```

The first body view, by order, is shown; zoomed into a block, the page shows the block as an outline again. A page too big to load whole always has one, the core's `big` view, unless a plugin's comes first.

A view takes:

| Option | What it does |
|---|---|
| `on` | The kind of page, or a list of kinds: `page`, `day`, or `<plugin>.<id>`. |
| `place`, `order` | `before` or `after` the page's own notes (after by default), or `body`: instead of them; and the order among the views there (low first). |
| `when(ctx)` | Leaves the view out when it returns false. `ctx` is `{ page, journal, zoom, big, size }`: `journal` is true for a day shown in the journal, `zoom` is the block zoomed into, `big` is true for a page too big to load whole, which has `size` notes. A kind's `match(page, ctx)` gets the same. |
| `query` | A query string, or `(ctx) => string`. |
| `load(ctx)` | Instead of a query: a promise of nodes, or of groups `{ value, nodes, href }` (a group with `href` has a link as its heading). |
| `group(node, ctx)`, `sort(a, b, ctx)` | Groups worked out in the browser, in the order they first come, and the order within each. |
| `fold` | A group with more notes than this starts folded. |
| `show` | `notes` (the default), `table` (with `columns`), or `(el, nodes, ctx) => void` to draw them yourself. |
| `title` | A heading: a string, or `(count, ctx) => string`. |
| `empty` | What to say when nothing is found; `null` hides the view then. |
| `where` | `false` leaves out the page each note is on (a dot before the note opens it instead). |
| `strip` | A field to leave out of each note, or `(node, ctx) => key`, when a heading says it already. |
| `pageSize` | Shows a query's notes this many at a time, with **Previous** and **Next** (the query gets `limit:` and `offset:`). |

Views run again a moment after notes change, and only while they are on screen or near it, so a long journal stays quick. The notes a view shows can be edited in place: a click on a note's text (not on a link, a button, an element with `data-command`, or a widget) shows its raw text to edit, and the change goes to the server like any other; the view does not run again while a note in it is being edited.

## Server code

`server.php` returns a function that gets a `PluginApi`:

```php
<?php
return function (PluginApi $notd): void {
    $notd->onChange(function (PDO $pdo, string $op, string $nodeId): void {
        // runs inside the transaction of every change
    });
};
```

`PluginApi` also has:

| Method | Does |
| --- | --- |
| `onChange(fn(PDO $pdo, string $op, string $nodeId))` | Runs inside the transaction of every change. |
| `endpoint('name', ['GET' => fn(Request $r): array, 'POST' => ...])` | Adds an endpoint at `/api/v1/<plugin>.<name>`; the browser calls it with `notd.api.get('<plugin>.<name>', query)` or `notd.api.post(...)`. |
| `indexer(fn(string $text): array)` | Reads fields out of a block's text: return `[[key, value], ...]`, indexed like `{key::value}`, so they can be queried. Rebuilt for every block by `php tools/reindex.php`. |
| `filter(string $key, fn(string $operator, string $value): array)` | Adds a query filter such as `task:open`: return `[sql, params]`, a condition on the nodes table `n`. |

A tasks plugin, for example, can draw `TODO ` as a checkbox (`syntax`), index it as `{status::todo}` (`indexer`) and answer `task:open` (`filter`), all without the core knowing what a task is. Turned off, its blocks simply read `TODO buy milk` again.

## Actions

Behaviour that should happen when notes change is written as a small PHP file in `actions/` (your own, never committed with notd) or in a plugin's `actions/` folder. There is no rule language to learn; an action is a few lines of PHP:

```php
<?php
// actions/movie-needs-rating.php: tag every movie that has no rating yet
return [
    'on' => 'saved',                          // saved (created or edited), created, edited or deleted
    'match' => 'type:movie -has:rating',      // a query the block must answer (optional)
    'do' => fn(array $node, Actions $notd) => $notd->addTag($node, 'needs-rating'),
];
```

`do` runs inside the same transaction as the change: what it changes is saved, synced and exported with it, and if the change fails, so does the action's part. The block (`$node`) is in the protocol's shape (`id`, `text`, `page`, ...). `Actions` offers:

| Method | Does |
| --- | --- |
| `addTag($node, 'tag')` | Adds `#tag` to the block's first line, unless it is already tagged. |
| `setField($node, 'key', 'value')` | Sets `{key:: value}`, replacing an old value. |
| `edit($id, $text)` | Replaces a block's text. |
| `create($parentId, $text)` | Adds a block; returns its id. |
| `query('...')`, `node($id)` | Reads, like the query endpoint. |
| `run(['program', 'arg', ...], key, timeout, cwd)` | Runs a program **after** the change is saved, as a job (see below). Arguments are passed as they are, never through a shell. |
| `queue('kind', $payload, key)` | Queues a job for a plugin's job handler. |

Changes an action makes can set off actions again, at most three deep; a loop is stopped there and reported, and the change itself still goes in. An action that throws is reported (in the server's log) and skipped. No action runs in safe mode. Point `actions_dir` in `config.local.php` elsewhere to keep your actions with your notes.

## Jobs: effects outside notd

Running a program, committing to git or posting to a website must not happen inside a change: the change could still fail, and a slow program would hold everything up. So `run()` and `queue()` only add a **job** to a queue, in the same transaction as the change; a job exists exactly when its change does. notd runs waiting jobs right after it has answered the request (or `php tools/jobs.php`, from cron, if your web server cannot work after answering).

- A job has a time limit (30 s unless you give another); a program that runs longer is stopped.
- What it printed is kept; `GET /api/v1/jobs` lists the last 200 jobs with their status (`waiting`, `running`, `done`, `failed`) and output.
- A failed job is tried again, up to three times in all.
- A **key** makes jobs coalesce: queuing a job while another with the same key is still waiting replaces it, so ten quick edits give one git commit, not ten.

```php
<?php
// actions/done-tasks-ping.php: when a task is ticked, run a script of your own
return ['on' => 'edited', 'match' => 'task:done',
        'do' => fn(array $node, Actions $notd) => $notd->run(['/home/me/bin/task-done', $node['text']])];
```

A job can wait for quiet: `Jobs::queue($pdo, 'git.commit', [], 'git.commit', 60)` runs only after 60 seconds without a newer job of that key, on whichever request comes then. A plugin handles its own kinds of job with `$notd->jobHandler('git.commit', fn(array $payload): string => ...)`; the returned string is logged.

## Safe mode

Open notd with `?safe=1` in the address (`http://…/?safe=1`) and no plugin runs, in the browser or on the server; the save status in the bar says so. Use it when a plugin breaks notd, then switch that plugin off. `safe_mode` set to `'1'` in `config.local.php` does the same for every request.
