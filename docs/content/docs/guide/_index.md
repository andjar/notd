---
title: "Using notd"
weight: 15
description: "How to find your way around notd 4. Grows with every step that adds something you can use."
---

notd opens on the **journal**: today's page at the top, ready to write in, and below it the earlier days on which you wrote something, newest first. More days load as you scroll down, and every day can be edited right there. Click a day's date to open it on its own. Days you opened but never wrote in are left out.

Any other page has an address of its own, `#/page/<title>`, shown in the address bar.

## Pages and blocks

A page is an outline of **blocks**: each bullet is one block, and blocks nest under each other. The small triangle left of a bullet that has children folds them away; a bullet with a ring around it has hidden children. **Zooming:** click a bullet to show just that block and what is under it. Breadcrumbs above it lead back to the page and to the blocks around it. Enter in the zoomed block adds a child, so new blocks stay in view.

**Moving with the mouse or a finger:** drag a block by its bullet. A line shows where it will go: above or below the block under the pointer, or, further to the right, as its first child. Its children move with it.

**Pages inside pages:** a slash in a title puts the page under another one. `Projects/Alpha/Notes` is under `Projects/Alpha`, which is under `Projects`. Above its title, links lead up to the pages it is under; under a page, the pages directly under it are listed, with how many pages are under each of those in turn. A page only has to exist for its own title: `Projects` lists `Gamma` as soon as `Projects/Gamma/Plan` exists.

A link to a page that does not exist yet shows “There is no page called … yet” with a button to create it. Journal pages (titles like `2026-11-25`) are created the moment you open them.

**Every block has one parent**, a block or a page; pages have none. That one tree is where a note was written or where it came from, and it is all that is kept. Everything else is worked out from it and shown around it: the pages under a page (from their names), linked references, a day's dated notes, queries and views.

## What a page shows

Around its own notes, a page shows views that depend on what kind of page it is:

- **Every page:** the pages under it, then its linked references (see Links).
- **A journal day** is a date. Under what was written on it, it lists every note **dated that day**: any note with a field whose value is that date, such as `{deadline:: 2026-11-28}`, `{scheduled:: …}`, a feed item's `{published:: 2026-11-28 14:05}` or an e-mail's `{date:: …}`, wherever the note is. They are grouped by the field (Due, Scheduled, Published, Dated, Done, …), the latest first; a group of more than twelve starts folded, a click away. A task there can be ticked; the dot or the page name opens a note where it is. A day with only dated notes on it is in the journal, and marked in the calendar, like a day you wrote on.
- **Today** also shows, above its notes, **To do**: tasks that are late (scheduled or due before today) and tasks in progress (the tasks plugin).
- **A page of e-mails** (the page "Mail", and each folder of an imported Outlook archive) shows its e-mails by month, newest first, instead of as an outline (the mail and pst plugins).
- **A page too big to load whole**, with more than 2,000 notes, shows the notes at its top level, in order, 500 at a time, with **Previous** and **Next**. Open one, with the dot before it, to see and edit what is under it as an outline.

The notes are the same either way: each is kept under one parent, and a view only changes how they are shown. So a note in a view is the note itself: click its text to edit it in place (Enter, Escape or clicking elsewhere saves it; Shift+Enter starts a new line), tick its task, or drop an e-mail onto it. To indent, move or add notes under it, open it with the dot before it: zoomed into a block, a page shows just the block, as an outline. On a page shown as a view, **Add a note** at the end adds one at the end of the page and opens it to write in. In the journal, days leave out the pages under them and their linked references, to keep the days short; open a day for those.

What each kind of page shows is set in one place in the code, `client/layouts.js`, and plugins add kinds of page and views of their own (see [Plugins](../plugins/#layouts-what-pages-show)). [Views and layouts](views/) explains the idea, with examples: people pages that brief you, the week ahead on today, a page for a month.

## Writing

Click a block's text to edit it; you then see and edit its raw text (a heading shows its `#`). Click below the last block, or on “Click here to write” on an empty page, to add a block at the end. Changes are saved as you type.

| Key | Does |
| --- | --- |
| Enter | Splits the block at the caret: the text after it becomes a new block below. |
| Shift+Enter | A new line inside the block. |
| Tab / Shift+Tab | Indents the block under the one above / moves it back out. |
| Backspace at the start | Joins the block onto the one above (an empty block is removed). |
| Delete at the end | Joins the block below onto this one. |
| ↑ / ↓ on the first / last line | Moves to the block above / below. |
| Alt+Shift+↑ / ↓ | Moves the block, with its children, up or down. |
| Ctrl+↑ / ↓ (Cmd on a Mac) | Folds / unfolds the block's children. The triangle left of the bullet does the same. |
| Alt+Shift+A | Archives the block, or takes it out of the archive (see *Archiving* below). |
| Alt+Shift+D | Sets the block's deadline with the date picker (the tasks plugin; see *Dates* below). |
| Escape | Stops editing; the block is left selected (see *Selecting blocks* below). |
| Shift+↑ / ↓ on the first / last line | Selects the block and the one above / below. |
| Ctrl+Z / Ctrl+Shift+Z (Cmd on a Mac) | Undoes / redoes the last action: a split, an indent, a move, a join. Text you typed in the block you are editing is undone first. |

## Selecting blocks

To act on several blocks at once, select them: press **Escape** while editing a block (it stays selected), then **Shift+↓** or **Shift+↑** to take in the blocks below or above; or **Shift+click** another block while editing one. A selected block carries what is shown under it. Then:

| Key | Does |
| --- | --- |
| ↑ / ↓ | Selects the block above / below instead. Shift+↑ / ↓ grows or shrinks the selection. |
| Tab / Shift+Tab | Indents / outdents them all. |
| Alt+Shift+↑ / ↓ | Moves them up / down, in their order. |
| Backspace or Delete | Deletes them. |
| Ctrl+Enter | Makes each a task, ticks it, or makes it a block again (the tasks plugin). |
| Alt+Shift+A | Archives them. |
| Ctrl+C / Ctrl+X | Copies / cuts them, with what is under them, as an outline (`- ` per block, indented). |
| Ctrl+A | Selects every block on the page. |
| Enter | Edits the first selected block. |
| Escape | Ends the selection; so does a click anywhere. |

The block menu (right-click a selected bullet) acts on the whole selection too, and one Ctrl+Z undoes what was done to them all. Copied blocks paste back as blocks, with their children: into the block being edited when it is empty, or after it. A Markdown outline copied from elsewhere (lines starting `- `, `* ` or `+ `, indented for levels) pastes as blocks the same way.

## What you can write

Text is Markdown: `**bold**`, `*italic*`, `` `code` ``, `[a link](https://…)`, lists, quotes, tables and fenced code. A block starting with `# `, `## ` or `### ` is a heading: its first line is, and lines after it (Shift+Enter) are ordinary text under it. On top of that:

| Write | Shows |
| --- | --- |
| `[[Page]]` | A link to a page (it need not exist yet). |
| `#tag`, `#[[two words]]` | A tag: a link that says what the block is about. |
| `((block id))` | The text of another block, linked to it. |
| `{{embed ((block id))}}`, `{{embed [[Page]]}}` | A block with its children, or a whole page, shown in place. |
| `{rating:: 5}` | A field, shown as a small label; fields can be queried. A date (`{deadline:: 2026-12-04}`, or with a time, `2026-12-04 14:00`) can be clicked to change it with the date picker. While you type, suggestions help (see *Fields* below). |
| `{{query tag:book rating>=4}}` | The notes a query finds, listed in place and kept up to date (see *Queries* below). |
| `![name](file:id)` | A stored image (or `[name](file:id)` for a link to a file). You rarely type these: see *Files and images* below. |

## Commands

- **Ctrl+K** (Cmd+K on a Mac) opens the command palette: type a few letters of what you want, Enter runs it. Every command, including those plugins add, is there, with its key if it has one.
- **/** in a block opens the slash menu: headings, today's date, a link, a code block, and whatever plugins add. Keep typing to narrow it, Enter or Tab picks.
- **Right-click a bullet** (or long-press it on a phone) for the block's menu: copy a reference to it, zoom in, fold or unfold everything under it, set a date or a deadline, attach a file, archive it, delete it.
- **Ctrl+/** goes to search.

## Queries

`{{query ...}}` in a block lists the notes that a query finds, right there, and keeps the list up to date as notes change, here or on another device. The block holding the query is never in its own list.

```text
{{query tag:project task:open}}               open tasks tagged #project
{{query type:book sort:-rating}}              books, best first
{{query type:book view:table columns:rating,author}}   the same as a table
{{query task:open group:priority}}            open tasks under a heading per priority
{{query has:published group:published:day}}   notes by the day in their published field
{{query links:"Kitchen renovation"}}          everything that links to a page
```

The language (fields, tags, links, pages, dates, words, `OR`, `-` for not, `sort:`, `limit:`, `group:`) is described under [Queries](../protocol/queries/). A task in the results can be ticked where it is shown; the note itself changes, wherever it lives. Click a result's page name to go there; click the query's grey heading to change the query.

**/query** in a block offers ready-made ones: an empty query, *tagged …*, *what links here*, *changed today*, and from the tasks plugin *open tasks*, *open tasks on this page*, *due within a week* and *done this week*.

## Views: showing a block's children another way

The outline is one way to show notes, not the only one. A block with a `view` field shows its children through a query instead of as the tree: grouped, sorted, or as a table. The children stay where they are. Only how they are shown changes.

```text
Garden blog {feed:: …} {view:: group:published:day sort:-published}      by day, newest first
Garden blog {feed:: …} {view:: group:published:hour sort:-published}     by day, then by hour
Reading list {view:: group:status sort:title}                          a heading per status
Films {view:: view:table columns:rating,year sort:-rating}             a table
```

Anything a query can say goes in a view; the view only ever shows the block's own children (it adds `parent:` and the block's id). `group:field:day` groups by the day of a date or date and time, `:hour` by the hour (under a heading per day), `:month` and `:year` likewise; a time-grouped view leaves the grouped field out of each note, since the heading shows it. A view shows the first 100 notes; add `limit:300` for more.

- **The tree is one click away.** Click the block's bullet: zoomed into it, its children are shown as blocks again, to edit, move or delete.
- **Keys go past it.** Arrow keys skip the children, and Enter at the end of the block makes a new block after it, not a hidden child.
- **Take it out** by deleting the `{view:: …}` field: the children are shown as the tree again.

More examples, such as a project's correspondence by sender and a reading log by year, are under [Views and layouts](views/).

Times and days are read on the server's clock. If notd runs somewhere set to another time zone than yours, set `timezone` in `config.local.php`, such as `'timezone' => 'Europe/Oslo'`.

## Fields

Type `{` and the fields already in use appear, most used first; keep typing to narrow them, and Enter or Tab picks one. A typo is caught: `{deadlnie` offers **deadline** (“did you mean this?”) before **New field: deadlnie**. Picking a field writes `{deadline:: }` and goes on to its value:

- For most fields, the values it already has, most used first: `{status:: ` offers `open`, `closed`, … .
- For a field that holds dates (`deadline`, `scheduled`, `date`, and any field whose values are mostly dates), **Today**, **Tomorrow** and **Pick on a calendar…**; type a date the way the date picker takes it (`fri`, `+3`, `12.12 14:00`) and the suggestion shows the date it means, ready for Enter.

Suggestions work in the middle of a field too: put the caret in a value, delete a letter, and picking another value changes the whole value.

## Dates

A field whose value is a date, such as `{deadline:: 2026-12-04}` or `{date:: 2026-12-04 14:00}`, puts the note on that day in the journal. You rarely need to type one:

- **Click a date**, wherever it is shown (in the outline, in a query, on a journal day), and the date picker opens under it.
- **/date** in a block, or **Date…** in its menu, sets `{date:: …}`; **/deadline** and **/scheduled** (or **Deadline…** and **Scheduled…** in the menu, or **Alt+Shift+D** for a deadline) set those, and make the block a task.

In the picker, type a date and press Enter: `today`, `tomorrow`, `fri` (the coming Friday), `next fri`, `+3` (in three days), `+2w`, `12.12` or `12/12` (day first), `12 dec`, `2026-12-12`, each with a time if you like: `fri 14:00`. Or click **Today**, **Tomorrow** or **Next week**, or go to a day with the arrow keys (Page Up and Page Down change the month) and press Enter. **No date** takes the field away; Escape, or a click elsewhere, changes nothing. A time already on the date is kept when you pick another day.

## Archiving

Archive what you are done with but want to keep: an old e-mail, a finished project's notes. **Archive** in a block's menu (or **Alt+Shift+A** while editing it) adds `{archived:: 2026-11-29}`, the day you archived it, and the block, with everything under it, is no longer shown:

- **In its outline** it is folded away behind a quiet line at the end of the list it is in, “3 archived”. Click it to see the archived blocks, dimmed, where they are; click again to fold them away.
- **Everywhere else** it is left out: journal days, linked references, `{view:: …}`, queries, the pages of e-mails. A query sees archived notes when it mentions them: `{{query has:archived sort:-archived}}` lists everything archived, newest first.
- **In a view**, point at a note and click the box at the end of its row to archive it, or **Archive all** on a heading to archive a whole group at once, such as a month of e-mail.
- **Search** still finds archived notes.

The bar says what was archived, with **Undo**. **Unarchive** in the block's menu (or Alt+Shift+A again) brings it back. Archiving is only a field in the text, so it is kept in the Markdown export and the history, and nothing is moved or copied.

## Templates

A template is a page whose title starts with `notd/templates/`, such as `notd/templates/Meeting`: its blocks are what the template puts in. Every template is in the slash menu: type **/template** and a few letters of its name. In an empty block, the template's first block takes its place, children and all, and the rest follow; in a block with text, the whole template goes in after it. One **Ctrl+Z** takes it all back.

These placeholders are filled in as the template goes in:

| Write | Becomes |
| --- | --- |
| `{{date}}`, `{{time}}`, `{{datetime}}` | `2026-11-27`, `14:05`, `2026-11-27 14:05` |
| `{{year}}`, `{{month}}`, `{{day}}`, `{{weekday}}` | `2026`, `11`, `27`, `Friday` |
| `{{page}}` | the title of the page it goes into, so `{{query task:open page:"{{page}}"}}` lists that page's tasks |
| `{{cursor}}` | nothing; the caret is put there |

To make one, write it on a page of that name, or right-click a block's bullet and choose **Save as a template**: the block and its children become a template named after its first line.

## Files and images

- **Paste** a screenshot or a copied image while you write in a block: it is stored and shows in place. A pasted screenshot gets a name with the date and time.
- **Drop** files from your computer onto a block to add them to it, or onto the page (not on a block) for a new block with them.
- **/file** in a block, or **Attach a file** in its menu, opens your computer's (or phone's) file picker.

Images show in the note; other files are links with a paper clip. Anything up to 50 MB of the usual kinds is accepted: images, PDF, text and CSV, audio and video, Office and OpenDocument files, zip (the full list is under [Files](../protocol/files/#accepted-files)). Storing the same file twice keeps one copy. The bar above the page says what is being uploaded, and why a file was refused.

## Tasks

A block that starts with `TODO`, `DOING`, `WAITING`, `DONE` or `CANCELLED` is a task (the tasks plugin, on by default).

- The **checkbox** ticks it: an open task becomes `DONE` and gets `{done:: …}` with the date and time; ticking a done task makes it `TODO` again.
- The **word** after the checkbox steps through `TODO` → `DOING` → `WAITING`. The first time a task becomes `DOING` it gets `{start:: …}`.
- **Ctrl+Enter** (Cmd+Enter) in a block makes it a task, ticks it, and makes it a plain block again.
- In the slash menu: `/todo`, `/doing`, `/waiting`, `/done`, `/cancelled`, and `/scheduled` or `/deadline`, which open the date picker (see *Dates*); **Alt+Shift+D** sets a deadline too. The block becomes a task if it is not one.
- On **today's journal**, **To do** above the page lists open tasks scheduled or due before today, and what is in progress. A task scheduled or due on a day is in that day's dated notes (see What a page shows).
- In queries: `task:open`, `task:todo`, `task:doing`, `task:waiting`, `task:done`, `task:cancelled`, `task:any`, together with any other filter, for example `{{query task:open deadline<=2026-12-01}}`.

Everything is in the text, so with the plugin switched off a task simply reads `TODO buy milk`. Ticking is undone with Ctrl+Z like any other change.

## Version history

notd keeps every version of your notes (the git plugin, on by default). A minute after you stop typing, the whole notebook is saved as Markdown files and committed to a git repository in the data folder (`history/`). Under every page, **History** lists the saved versions: click one to read it, and **Restore this version** to bring it back. Restoring is itself a change, so it can be undone the same way. The repository is ordinary git: you can push it anywhere as a backup, or read your notes with any tool.

## Links

Type `[[` or `#` and notd suggests pages as you type (their aliases count too). Arrow keys choose, Enter or Tab picks, Escape closes the list. The last entry, “New page: …”, links to a page that does not exist yet; it is created when you open it.

Under every page, **linked references** list the blocks on other pages that link to it or tag it, also through its aliases, grouped by page. Click a page's name to open it, or the dot before a block to go to the block.

**Renaming:** click a page's title, type the new name and press Enter (Escape cancels). Every `[[link]]` and `#tag` that pointed at the old name is changed to the new one, in one go. Links that use one of the page's aliases are left as they are; they still work.

## Around the page

- **Search** sits in the bar above the page. Type a few letters of any words, in any order; titles come first, then notes, with the matching words marked. Arrow keys move, Enter opens. If no page has that exact title, the last entry creates it and opens it. Quotes search for a phrase and `-word` leaves out notes with that word.
- **The star** next to a page's title adds it to your **favourites** in the left sidebar. Favourites are stored in the notebook itself, as links on the page `notd/favourites`, so every device shows the same list and you can reorder them by editing that page.
- **Recent** lists the pages you opened last on this device.
- **The calendar** shows the month of the journal page you are on; a dot marks days you wrote something on or that have notes dated on them. Click a day to open it, the arrows to change month, or **Today** to go back to today's page. It is the `journal-calendar` plugin, so it can be switched off or replaced. Journal pages are titled with their date (`2026-11-27`) but shown as dates in your browser's language, such as "Friday 27 November".
- **The save status**, at the right end of the bar above the page, says whether your changes are saved.
- **notd**, at the top of the left sidebar, goes to today's journal.
- The two **sidebar** buttons at the ends of the bar hide and show the sidebars. On a phone they open the sidebars as drawers; tap the page to close them.

## On a phone

notd works in the phone's browser. While you edit a block, a toolbar sits just above the keyboard: ⇤ outdent, ⇥ indent, ↑ and ↓ move the block, `[[` starts a link, ↶ and ↷ undo and redo, ✓ stops editing. Drag a bullet with your finger to move a block. The sidebars open as drawers from the sidebar buttons at the ends of the bar. Long words, code and tables never make the page wider than the screen; code and tables scroll inside their own box.

## Several devices

Open notd on another computer or your phone and it shows the same notebook. Changes made on one device appear on the others within about ten seconds, and at once when you switch back to a tab. A block you are typing in is never overwritten: what you type wins until it is saved. A block you have open but have not changed takes the new text.

notd follows your system's light or dark setting.
