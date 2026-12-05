---
title: "Decisions"
weight: 30
description: "Why notd 4 is built the way it is. New decisions are added at the end."
---

Each entry says what was decided, and why. A decision that is later changed is not deleted; a new entry replaces it and says so.

## 1. A clean rewrite, on the `next` branch (2026-11-25)

notd 3 grew around many tables and features that the core had to know about. notd 4 starts again around one table of nodes and a small core. It lives on `next` so that notd 3 stays usable on `main` until notd 4 is good enough for daily use. Notes move over through the Markdown import; there are no migration scripts.

## 2. PHP, SQLite and plain JavaScript, no build step (2026-11-25)

These are the parts most likely to still run, unchanged, in twenty years. No Composer or npm packages at runtime; third-party browser libraries are committed as prebuilt files, each with a script to rebuild it.

## 3. One server instead of peer-to-peer sync (2026-11-25)

notd has one user. A server every device can reach, with a change feed, is far simpler than merging replicas, and conflicts are rare enough that keeping both versions is the right answer.

## 4. The text is the source of truth (2026-11-25)

Fields (`{key::value}`), links and tags are written in the note and parsed into indexes. The indexes can always be rebuilt, the Markdown export loses nothing, and nothing depends on hidden metadata.

## 5. Links and backlinks are core; everything else extra is a plugin (2026-11-25)

Linking is what makes an outliner a notebook, so it stays in the core. Tasks, kanban, SQL, citations, git and the rest are plugins on the public API, to avoid the feature creep that made Logseq large. CI enforces a line budget on the core.

## 6. Plugin behaviour is code in files, not a rule language (2026-11-25)

Reacting to changes ("tag movies without a rating") is done by small PHP action files. A rule language written in notes was considered and rejected as more to learn and debug than a few lines of PHP.

## 7. lit-html instead of Alpine.js (2026-11-25)

Alpine is built for sprinkling behaviour on server-rendered HTML, keeps logic in attribute strings and cost about 150 ms of DOM observation on a 3,000-note page. lit-html is 3 KB compressed, plain JavaScript template literals, with no virtual DOM. Mithril and Preact with htm were considered; their component models are not needed. Plugins are not bound to it.

## 8. Version history through Markdown export and git (2026-11-25)

A deterministic export committed by the git plugin gives history in a format every tool can read, without building versioning into the database.

## 9. One milestone, and frameworks only on their second use (2026-11-25)

The first plan tried to build every framework (exports, templates, layout from notes) before using notd 4. The cut: reach daily use after about 40 small pull requests (phases 0 to 3), then build each framework when a second real use asks for it. Accepted gaps: native mobile apps, live collaboration, whiteboards, flashcards, PDF annotation, AI. If daily use is not reached in about three months of part-time work, the plan is reconsidered, including adopting SiYuan or TriliumNext instead.

## 10. Plain HTTP and JSON, GET and POST only (2026-11-25)

The protocol is `/api/v1/<name>`, GET for reads and POST with a JSON body for writes, errors as `{"error": {"code", "message"}}`. Minimal web servers such as phpdesktop handle only GET and POST, and plain JSON over HTTP is the most likely to still be understood by tools in twenty years.

## 11. Pages addressed in the fragment, and a strict Content-Security-Policy (2026-11-25)

The browser app addresses pages as `#/page/<title>`. Unlike paths, fragments never reach the server, so notd runs from any folder of any web server (Apache, phpdesktop, `php -S`) without rewrite rules, and every relative URL keeps working. The app page allows scripts only from notd itself (`script-src 'self'`), and has no inline script ([decision 14](#14-no-import-map-relative-imports-and-lf-line-endings-2026-11-25)).

## 12. Import is a tool, not part of the core (2026-11-25)

Reading a Logseq graph or a notd 3 export is done once, from the command line, so the importer lives in `tools/lib/import.php` and does not count towards the core's size budget. It still goes through the operations pipeline, so imported notes are indexed exactly like typed ones. This kept the core within 2,500 lines of PHP once actions and jobs were added.

## 13. Outside effects run as jobs after the change (2026-11-25)

Actions may run programs, but only through a job queue written in the same transaction as the change and run after the answer, with a time limit, a log, retries and keys that coalesce repeated jobs. A program never runs inside a change, never through a shell, and never for a change that did not happen.

## 14. No import map: relative imports and LF line endings (2026-11-25)

The first version had an inline import map, so modules could import `lit-html` by name, and the page's CSP allowed it by its hash, computed by the server from the file. On a Windows checkout with CRLF line endings the server hashed the bytes on disk, while the browser hashes the script after its parser has turned CRLF into LF. The hashes never matched, the browser refused the import map, and every module that imported `lit-html` by name failed, so notd did not start. An import map in a file of its own (`<script type="importmap" src>`) would need no hash, but browsers do not load one.

So there is no import map and no inline script. Every module, core, vendored or plugin, imports by relative path to a `.js` file (lit-html through `client/lib/html.js`), and the CSP is plain `script-src 'self'`. `.gitattributes` checks text files out with LF line endings everywhere, so notd serves the same bytes on every system. A Node test rejects bare names, `.mjs` files and inline scripts, and a browser test runs the app under its real CSP from a copy with CRLF line endings. The cost: a plugin imports lit-html as `../../client/lib/html.js` rather than as `lit-html`.

## 15. The look: a quiet page with serif titles (2026-11-27)

The first interface worked but looked like a default: capitalised labels over every panel, lines between everything, a full-width bar and a status line for one word, text glyphs for icons, browser checkboxes, and titles, boxes and notes that each started at a different place. The aim is elegant, inviting and clean, without the flat look of Material or Apple's glass.

So the note text keeps the system's sans-serif, which reads well on every platform, while titles and headings use Newsreader, a serif drawn for screens. It is vendored (OFL) so it looks the same everywhere. The colours are warm greys with an ink-blue accent, in light and dark, and every text colour reaches 4.5:1 contrast. Small labels are in sentence case: all-caps text is harder to read, and it shouts. Space and a tinted sidebar separate things before a line does. Titles, the agenda, linked references and the history all line up with the note text, with bullets and toggles hanging to the left. Icons are drawn (SVG), checkboxes are styled, and focus shows as an accent ring. The sidebar runs the full height of the window, and the save status moved into the bar above the page. Journal pages keep their `YYYY-MM-DD` titles but are shown as dates in the reader's language.

## 16. One stored tree; everything else is how notes are shown (2026-11-28)

Asked to split a busy feed into days and hours, the first idea was to make day and hour blocks under the feed. The owner pointed out that this is a question of display, not structure: the outline with its parents and siblings is one way to order and nest notes, not the only one.

So notd keeps one hierarchy: every block has exactly one parent (a block or a page), meaning where it was written or where it came from; pages have no parent, and a page under another (`Projects/Alpha`) is only a name. Everything else is worked out from the notes and their fields and shown around them, never stored as extra blocks. A block's children can be shown through a view (`{view:: group:published:hour …}`) instead of the tree. A journal day is a date: it shows what was written on it, then every note dated that day by any of its fields. What a page shows is a list of views chosen by the kinds of page it is, defined in code in one place (`client/layouts.js`) and extended by plugins, and drawn by one renderer (`ui/view.js`). Layouts are not kept in notes: per-page choices already are (`{view:: …}`, queries), and a layout kept in code needs no defaults, no repair when edited into a broken state, and no redrawing of every page when it changes. A view is plain data, so reading layouts from notes later would be a small step.

The same holds for where things are put. An e-mail dropped onto a block becomes a child of that block, not a note on today's journal with a reference left behind; its date shows it on the day it was sent. Each folder of an imported Outlook archive is a page whose e-mails are its top-level notes, and a view in the page's body shows them by month instead of as an outline. A page too big to load whole (over 2,000 notes) is shown the same way, its top-level notes some at a time; opening one loads only its branch. Since a view shows the notes themselves, not copies, a note is edited in place where a view shows it; changing the structure (indenting, moving) is done in the outline, by opening the note.

## 17. Fields stay in the text; archiving is a field (2026-11-29)

The owner asked whether writing fields into the text, `{deadline:: 2026-12-04}`, is the best way to keep them. It is kept: the text is the only truth, so nothing has to be kept in step with hidden data; a note's fields go wherever the note goes (copied, moved, pasted); the Markdown export, the history and the Logseq import stay lossless and readable; fields belong to blocks, not only to pages (unlike front matter); and they cost no extra nodes (unlike fields kept as child notes). The server reads them into an index, so queries stay fast. Keeping them elsewhere would only pay for fields the user is never meant to see.

What was weak was handling them, not keeping them: typing exact formats, typos that silently make new fields, braces while editing, no types, no fields on pages, and the code that sets a field copied between plugins. That is where the work goes, a piece at a time: one `setField` in the core (`client/lib/fields.js`); the date picker, opened by a click on any date and by commands (`client/ui/datepicker.js`); suggestions for keys and values while typing, with near misses for typos and typed dates (`GET /api/v1/fields`; the kind of a field, date or number, is read from the values it holds, so nothing has to be declared); then optional types declared where reading them is not enough (a choice of values), and a place for a page's own fields.

Archiving follows the same rule. An archived note gets `{archived:: <the day>}` and stays where it is; nothing is moved to an archive page. The index gives every block under it the same field, so queries, linked references and journal days leave the whole branch out with one condition, and a query that mentions `archived` sees them. The outline folds archived blocks behind one line per list. It is display, as decision 16 says, and the field is in the export like any other.

## 18. Pre-ship hardening: lossless Markdown core, strict boundaries, and code-only budget (2026-11-30)

Before shipping notd 4, four structural boundaries were tightened:

- **Lossless Markdown round-trip lives in the core.** `server/markdown.php` pairs `Markdown::export()` with a strict `Markdown::parse()` that reverses `../files/...` links back to `file:<uuid>`, preserves `kind:: doc` and multiline block continuation lines, and is used directly by the git plugin's restore. Logseq-specific migration rewrites (`LATER`/`NOW`/`[#A]`, `:LOGBOOK:`) stay isolated in `tools/lib/import.php` for Logseq graphs only.
- **Untrusted note content cannot trigger commands, widgets, or network requests.** Raw HTML in note text is escaped before DOMPurify (which also forbids inline `style` attributes), so only notd's own syntax extensions emit `data-command` and `data-widget` hooks. Imported emails neutralize `{...}` field/widget syntax, and the RSS reader blocks private/loopback/link-local addresses across redirects.
- **Plugins declare dependencies and stay on the public API.** `plugin.json` supports `"requires"`, enforced by the plugin host, and both server `PluginApi` and browser `notd.forPlugin()` expose the small primitives plugins actually need (`notd.sync()`, `fields`, `remote`, server-side KV/query/ops/file types) so plugins do not reach into internals.
- **The core line budget counts code, not comments.** `tools/budget.mjs` ignores comment-only lines and sets the PHP limit to 3,000 code lines, keeping the core lean without discouraging comments or defensive server checks.

## 19. The look follows Logseq's Markdown version (2026-12-05)

The owner came from Logseq and wanted notd to look like its Markdown (file-graph) version, 0.10, and above all its task checkboxes; the newer database version, with round status icons, was tried and found less nice. The values were read from the compiled stylesheet of the installed Logseq 0.10.15 with its default "logseq" colours, not guessed from screenshots.

So all text is Inter (vendored, OFL, as Logseq ships it) at 16 px on 24 px rows, and titles are 36 px at weight 500. Light is near white (`#fcfcfc`, sidebar `#f8f8f8`, text `#171717`) with Logseq's link blue `#1b6898`; dark is Logseq's dark teal (`#002b36`). Bullets are 6 px pale dots that sit in a 16 px disc when folded or pointed at; the line down a block's children is barely there. A task's checkbox is a 16 px square in pale blue `#9dbbd8`, filled whether ticked or not, with a white tick when ticked, growing a little under the pointer. TODO and DOING follow it small and bold in the link colour at 70 %; WAITING the same in the text colour. A done or cancelled task shows no word, its first line is struck through at 70 %, and a cancelled one shows no box. Fields sit in Logseq's grey properties box, key bold and value plain, and inline code is grey on grey. Decision 15's rules still hold: sentence case for small labels, everything lined up with the note text, and 4.5:1 contrast for every text colour.

## 20. What notd 3's look did better is kept (2026-12-05)

After decision 19 the owner asked for notd 3's design and the Logseq look to be compared from a designer's and a UI specialist's point of view, and for the best of notd 3 to be brought over. The Logseq look stays the base: its checkbox, colours, Inter and 16 px on 24 px rows. These points of notd 3 were judged better and are kept:

- **notd's own logo** at the top of the sidebar (the swirl between n and td), with a dark variant whose letters take the dark text colour. It gives the app an identity that a plain word does not. The word stays in the page for screen readers.
- **A hairline under the page title**, starting at the note text's edge, as notd 3 had. It ends the page's header and gives the title a base to sit on.
- **A hairline under h1 and h2 headings**, so a long page reads as sections and can be scanned. Because the rule now marks the section, the headings are a step smaller than Logseq's (1.75, 1.375 and 1.15 rem instead of 2, 1.5 and 1.2) and the emoji in them less loud. The space above them grew a little.
- **Fields as wide as their content.** notd 3 showed fields as small chips, while Logseq draws a full-width grey slab even under a one-field note, which breaks the outline's rhythm. The box stays Logseq's, but it is only as wide as the fields.
- **The calendar never outshouts the page.** The day on screen is a pale disc with the number in the accent, as in notd 3, not a solid dark disc that was the heaviest thing on the screen. Today keeps its bold accent number.
- **Quieter inline code.** notd 3 set code as plain monospace. Logseq's grey-on-grey chips are noisy in running text and only 3.9:1. Code now sits on a lighter tint in darker grey, at 7.8:1.

Not taken: notd 3's outlined 20 px checkbox and full-size keywords (the owner prefers Logseq's), its right-hand sidebar (linked references sit under the page), its loose and uneven spacing between task rows, its 1.7 line height (1.5 suits short outline lines), and its "Today" button (Journals already goes to today).

## 21. Corners, the sidebar, and the calendar as a plugin (2026-12-05)

The owner asked about sharp or rounded corners, a Today button, a less crowded sidebar, a centred logo that opens the journal, and whether the calendar and search should have been plugins.

**Corners: a small, fixed scale.** Two radii and a circle, used by rule. That consistency matters more than the choice between sharp and round. Fully sharp would read severe next to Inter's round letters. Large radii read soft and app-like, and they waste space in a dense outline. So: 4 px (`--radius`) for small things (buttons, chips, code, fields, rows under the pointer, inputs); 8 px (`--radius-lg`) for containers (the calendar card, the agenda, menus, dialogs); circles only for points (bullets, calendar days, dots). Logseq's square checkbox is the one deliberate exception, its signature at 16 px. The 22 corners that were hard-coded (2–8 px, and a few 999 px pills) now use the two tokens.

**Today button: yes.** The calendar is often browsed months away, and coming back took a click on Journals and a scroll. **Today** sits between the arrows. It opens today's page in its month, and is greyed out when that is already on screen. notd 3 had one.

**The sidebar in sections, kept apart by space rather than lines.** From the top:
- the logo, centred, with space below it; it opens the journal;
- Journals and All pages;
- the calendar on a soft grey tint, with no border, so it sits in the sidebar rather than on top of it;
- sections with a small heading each, all foldable: Tasks ("To do" and "Waiting", now in sentence case), Favourites, Recent;
- New page and Plugins at the foot.

Every icon, heading and the month's name start on one edge (they were up to 5 px apart). The calendar's own "Calendar" heading went, which made room for Today. Two other arrangements were tried and set aside: the calendar first under the logo looked top-heavy, and the task links without a heading floated between the calendar and the lists. The owner chose this one from three shown side by side.

**Calendar: a plugin, `journal-calendar`.** It is one view onto journal days among others, and it needs nothing the plugin API lacks (a panel, `api.journalDays`, the core's cache and route helpers). As a plugin it can be switched off, or copied under another name and changed, without touching the core. It also took about 70 lines out of the core's JavaScript budget, which had 2 lines left. (`calendar` is the .ics plugin, hence the name.)

**Search: the engine stays in the core, the bar can be replaced.** Finding and opening pages is how notd is used at all. Ctrl+K, New page, links and page creation all go through the switcher, and the full-text index belongs to the server's core job of "links, backlinks, fields, search". A notd without it would not work, so it is not optional. What a user may want to change is how search looks and where it sits. For that, plugins gained `panels.remove(id)`, which takes away any panel, the core's included. A plugin can remove `search` and put its own bar in its place, running `palette.open`. The same goes for favourites, recent pages and the rest.
