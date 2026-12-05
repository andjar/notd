// The calendar plugin, browser side. Events are notes with {event:: …} (see
// lib/calendar.php), so a journal day shows its meetings under "Calendar" with
// the other notes dated that day. This side adds:
//
//   - a "Meeting notes" button by a timed {event:: …}: notes for the meeting on
//     its day, from the template notd/templates/Meeting notes, referring to the
//     event (see lib/notes.js); pressed again, it opens them;
//   - /Meeting notes in a block (or "Meeting notes for the meeting now" in the
//     palette): the same for the meeting going on now, or the next one;
//   - /Calendar subscription, "Read this calendar now", "Read all calendars now";
//   - .ics files dropped onto a note, pasted, or picked with "Import a calendar
//     file (.ics)", which go under that note (or on the page Calendar);
//   - pages whose notes are all events (Calendar, an Outlook calendar folder)
//     shown by month.

import { newId } from '../../client/lib/keys.js';
import { eventOf, refsIn, meetingNotes, treeOf, pickEvent, isoDay, nextDay, DEFAULT, TEMPLATE } from './lib/notes.js';

const ICS = /\.(ics|ical|icalendar|ifb)$/i;
const TYPES = ['text/calendar'];
const VIEW = '{view:: group:event:day sort:event}';
const TIMED = /\{event::\s*(\d{4}-\d{2}-\d{2} \d{2}:\d{2})\s*\}/;
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const count = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const journal = (title) => /^\d{4}-\d{2}-\d{2}$/.test(title ?? '');

/** What reading a calendar did, in a sentence. */
export function said(r, name = r.title || r.name || r.url || 'The calendar') {
  if (r.error) return `${name}: ${r.error}`;
  const parts = [r.added ? count(r.added, 'new event', 'new events') : 'no new events'];
  if (r.updated) parts.push(`${r.updated} changed`);
  if (r.removed) parts.push(`${r.removed} gone`);
  return `${name}: ${parts.join(', ')}`;
}

/** A timed {event:: …}: its date, which a click changes as any date field's, and the button for meeting notes. */
export const renderEvent = (m) => `<span class="field field-date" data-key="event" data-command="field.date" data-value="${esc(m[1])}" title="Change the date" tabindex="0">`
  + `<span class="field-key">event</span> ${esc(m[1])}</span><button type="button" class="calendar-notes" data-command="calendar.notes" title="Notes for this meeting, on its day">Meeting notes</button>`;

export function activate(notd) {
  notd.layouts.datedField('event', 'Calendar');
  notd.layouts.datedField('ends', 'Calendar');          // the last day of an event over several
  notd.syntax.register({ name: 'event', pattern: TIMED, render: renderEvent });

  // Pages whose notes are all events, by month, newest first.
  let pages = new Set();
  let stale = true;                                     // asked again only after the feed brought changes
  const isEvents = (page) => pages.has(page.title.toLowerCase());
  const loadPages = async () => {
    stale = false;
    let list;
    try { list = (await notd.api.get('calendar.pages')).pages.map((t) => t.toLowerCase()); } catch { return; }
    if (list.length === pages.size && list.every((t) => pages.has(t))) return;
    pages = new Set(list);
    notd.layouts.kind({ id: 'events', match: isEvents });    // registering again draws pages again
  };
  notd.layouts.kind({ id: 'events', match: isEvents });
  notd.layouts.view({
    id: 'events', on: 'calendar.events', place: 'body', order: 5,
    query: ({ page }) => `parent:${page.id} group:event:month sort:-event`,
    pageSize: 500,
    where: false,
    empty: 'No events here.',
  });
  loadPages();
  notd.on('changes', () => { stale = true; });
  notd.on('route', () => stale && loadPages());

  // Subscriptions.
  const read = async (id) => {
    let r;
    try { r = await notd.api.post('calendar.refresh', id ? { id } : {}); } catch (e) { notd.notice(`Calendars: ${e.message}`, { error: true }); return; }
    const list = r.calendars;
    if (!list.length) {
      notd.notice(id ? 'This block has no calendar address.' : 'No calendars yet: write {calendar:: https://…} in a block.', { error: true });
      return;
    }
    const failed = list.filter((c) => c.error);
    notd.notice(list.length === 1 ? said(list[0]) : list.map((c) => said(c)).join('; '), { error: failed.length > 0 });
    if (list.some((c) => c.added || c.updated || c.removed)) notd.sync();
  };
  const textOf = (ctx) => ctx.outline?.model.get(ctx.id)?.text;
  notd.commands.register({ id: 'refresh', title: 'Read all calendars now', run: () => read(null) });
  notd.commands.register({ id: 'read', title: 'Read this calendar now', menu: 'block', when: (ctx) => /\{calendar::/i.test(textOf(ctx) ?? ''), run: (ctx) => read(ctx.id) });
  notd.commands.register({ id: 'new', title: 'Calendar subscription', slash: true, slashOnly: true, run: (ctx) => ctx.insert(`{calendar:: } ${VIEW}`, 12) });

  // .ics files.
  const add = async (file, { block = null, page = null } = {}) => {
    const form = new FormData();
    form.append('file', file);
    if (block ?? page?.id) form.append('parent', block ?? page.id);
    const r = await notd.api.post('calendar.add', form);
    notd.notice(`${said(r, r.name || file.name)}, on ${r.page}`);
    loadPages();
    return '';                                          // the events are notes of their own, under the one it was put into
  };
  notd.files.register({
    accept: (f) => ICS.test(f.name) || TYPES.includes(f.type),
    handle: add,
    acceptText: (text) => /^\s*BEGIN:VCALENDAR\b/i.test(text),
    handleText: (text, ctx) => add(new File([text], 'pasted calendar.ics', { type: 'text/calendar' }), ctx),
  });
  notd.commands.register({
    id: 'import', title: 'Import a calendar file (.ics)',
    run() {
      const input = Object.assign(document.createElement('input'), { type: 'file', multiple: true, accept: `.ics,${TYPES.join(',')}` });
      input.addEventListener('change', async () => {
        for (const f of input.files) await add(f).catch((e) => notd.notice(`${f.name}: ${e.message}`, { error: true }));
        notd.sync();
      }, { once: true });
      input.click();
    },
  });

  // Meeting notes.
  const nodeOf = async (id) => { try { return (await notd.api.node(id)).node; } catch { return null; } };
  /** The event a note is, or the first one it refers to. */
  const eventFor = async (id) => {
    const n = id ? await nodeOf(id) : null;
    if (!n || eventOf(n.text)) return n;
    for (const ref of refsIn(n.text)) {
      const r = await nodeOf(ref);
      if (r && eventOf(r.text)) return r;
    }
    return null;
  };
  /** The template as a tree; made from DEFAULT the first time, so that it can be changed. */
  const template = async () => {
    const there = (await notd.api.pages()).some((p) => p.title.toLowerCase() === TEMPLATE.toLowerCase());
    if (there) {
      const r = await notd.api.page(TEMPLATE);
      return Array.isArray(r.blocks) ? treeOf(r.page, r.blocks) : DEFAULT;
    }
    const page = newId();
    const ops = [{ op: 'create', kind: 'page', id: page, title: TEMPLATE }];
    const put = (blocks, parent) => { for (const b of blocks) { const id = newId(); ops.push({ op: 'create', id, parent, text: b.text }); put(b.children, id); } };
    put(DEFAULT, page);
    try {
      await notd.api.ops(ops);
      notd.notice(`Made the template ${TEMPLATE}: change it to change how meeting notes start`);
    } catch { /* made meanwhile, or no room: the default does for now */ }
    return DEFAULT;
  };

  /** Opens the notes for an event on its day, or writes them there from the template first. */
  async function notesFor(id) {
    const event = await eventFor(id);
    const ev = event && eventOf(event.text);
    if (!ev) { notd.notice('Meeting notes are for a note with {event:: date}.', { error: true }); return; }
    const linked = await notd.api.backlinks(event.id).catch(() => []);
    const there = linked.find((g) => g.page?.title === ev.date)?.blocks?.[0];
    if (there) { notd.go(ev.date, there.id); return; }
    const { blocks } = meetingNotes(await template(), ev, event.id, ev.date);
    if (!blocks.length) { notd.notice(`The template ${TEMPLATE} has nothing in it for this meeting.`, { error: true }); return; }
    const { page } = await notd.api.page(ev.date);
    const ops = [];
    let top = null;
    const put = (list, parent) => {
      for (const b of list) {
        const nid = newId();
        top ??= nid;
        ops.push({ op: 'create', id: nid, parent, text: b.text, ...(b.collapsed ? { collapsed: true } : {}) });
        put(b.children, nid);
      }
    };
    put(blocks, page.id);
    await notd.api.ops(ops);
    notd.sync();
    notd.go(ev.date, top);
  }

  /** Puts the notes for an event into the block a slash command was typed in (one undo takes them out again). */
  async function notesHere(ctx, event) {
    const ev = eventOf(event.text);
    const { blocks, caret } = meetingNotes(await template(), ev, event.id, ctx.page?.title ?? ev.date);
    const o = ctx.outline;
    const cur = o.model.get(ctx.id);
    if (!cur || !blocks.length) return;
    const ids = new Map();
    const children = (list, parent, path) => {
      let after = null;
      list.forEach((b, i) => {
        const id = newId();
        ids.set([...path, i].join('.'), id);
        o.create({ id, parent, after, text: b.text, collapsed: b.collapsed });
        children(b.children, id, [...path, i]);
        after = id;
      });
    };
    let rest = blocks;
    let first = 0;
    if (cur.text.trim() === '' && !o.model.hasChildren(ctx.id)) {     // an empty block becomes the first one
      if (ctx.editor?.editing === ctx.id) ctx.editor.replaceText(ctx.id, blocks[0].text);
      else o.edit(ctx.id, blocks[0].text, { undoable: true });
      ids.set('0', ctx.id);
      children(blocks[0].children, ctx.id, [0]);
      rest = blocks.slice(1);
      first = 1;
    }
    let after = ctx.id;
    rest.forEach((b, i) => {
      const id = newId();
      ids.set(String(i + first), id);
      o.create({ id, parent: cur.parent, after, text: b.text, collapsed: b.collapsed });
      children(b.children, id, [i + first]);
      after = id;
    });
    const at = caret && ids.get(caret.path.join('.'));
    if (at && ctx.editor?.view?.root?.isConnected) ctx.editor.edit(at, caret.at);
  }

  notd.commands.register({
    id: 'notes', title: 'Meeting notes', menu: 'block',
    when: (ctx) => { const t = textOf(ctx); return t === undefined ? !!ctx.id : !!eventOf(t); },
    run: (ctx) => notesFor(ctx.id).catch((e) => notd.notice(`Meeting notes: ${e.message}`, { error: true })),
  });
  notd.commands.register({
    id: 'now', title: 'Meeting notes for the meeting now', slash: true,
    async run(ctx) {
      const day = journal(ctx.page?.title) ? ctx.page.title : isoDay(new Date());
      ctx.insert?.('');
      try {
        const r = await notd.api.query(`event>=${day} event<${nextDay(day)} sort:event limit:200`);
        const event = pickEvent(r.nodes);
        if (!event) { notd.notice(`No meetings on ${day}.`, { error: true }); return; }
        if (ctx.insert && ctx.outline?.model.get(ctx.id)) await notesHere(ctx, event);
        else await notesFor(event.id);
      } catch (e) {
        notd.notice(`Meeting notes: ${e.message}`, { error: true });
      }
    },
  });
}
