import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addSyntax, toHtml } from '../../../client/lib/markdown.js';
import { eventOf, fillEvent, meetingNotes, pickEvent, treeOf, refsIn, nextDay, DEFAULT } from '../lib/notes.js';
import { said, renderEvent } from '../main.js';

addSyntax({ name: 'calendar_event', pattern: /\{event::\s*(\d{4}-\d{2}-\d{2} \d{2}:\d{2})\s*\}/, render: renderEvent });

const ID = '0190aaaa-bbbb-8ccc-8ddd-eeeeeeeeeeee';
const REVIEW = 'Budget review, Q1\n{event:: 2026-12-07 10:00} {ends:: 11:00} {location:: Room 2, Main building}\n'
  + 'With Nordmann, Kari, ola@example.org (organiser: Per Hansen) · [Join online](https://teams.microsoft.com/l/meetup-join/19%3a)\nBring the numbers.';

test('what an event note says', () => {
  assert.deepEqual(eventOf(REVIEW), {
    title: 'Budget review, Q1', date: '2026-12-07', time: '10:00', end: '11:00', location: 'Room 2, Main building',
    with: 'Nordmann, Kari, ola@example.org, Per Hansen', link: 'https://teams.microsoft.com/l/meetup-join/19%3a',
  });
  assert.deepEqual(eventOf('Dentist {event:: 2026-12-10 14:30}'), { title: 'Dentist', date: '2026-12-10', time: '14:30', end: '', location: '', with: '', link: '' },
    'any note with {event::} is one');
  assert.equal(eventOf('Cancelled: Late\n{event:: 2026-12-07 23:00} {ends:: 2026-12-08 01:00}').end, '', 'ends another day');
  assert.equal(eventOf('Event: # Conference\n{event:: 2026-12-10} {ends:: 2026-12-12}').title, '# Conference');
  assert.equal(eventOf('Dentist\n{event:: 2026-12-10 09:00}\nOrganiser: Per · [Join online](https://meet.google.com/x)').with, 'Per');
  assert.equal(eventOf('Not an event {date:: 2026-12-10}'), null);
});

test('the template filled in for the meeting: its placeholders, the usual ones on its day, empty lines left out', () => {
  const ev = eventOf(REVIEW);
  assert.equal(fillEvent('{{event}} {{event.title}}, {{event.time}} in {{event.location}} on {{weekday}} {{date}} at {{time}}', ev, ID),
    `((${ID})) Budget review, Q1, 10:00–11:00 in Room 2, Main building on ${new Date(2026, 11, 7).toLocaleDateString(undefined, { weekday: 'long' })} 2026-12-07 at 10:00`);
  assert.equal(fillEvent('{{event.time}} {{query has:event}}', eventOf('Holiday {event:: 2026-12-24}'), ID), 'all day {{query has:event}}');

  const { blocks, caret } = meetingNotes(DEFAULT, ev, ID, '2026-12-07');
  assert.deepEqual(blocks, [{ text: `Meeting notes: ((${ID}))`, collapsed: false, children: [
    { text: 'With Nordmann, Kari, ola@example.org, Per Hansen', collapsed: false, children: [] },
    { text: '', collapsed: false, children: [] },
  ] }]);
  assert.deepEqual(caret, { path: [0, 1], at: 0 });
  const alone = meetingNotes(DEFAULT, eventOf('Focus time {event:: 2026-12-07 13:00}'), ID).blocks[0].children;
  assert.deepEqual(alone.map((b) => b.text), [''], 'nobody else in it: no "With" line');
});

test('a template page as a tree; references in a note', () => {
  const page = { id: 'p' };
  assert.deepEqual(treeOf(page, [{ id: 'a', parent: 'p', text: 'A' }, { id: 'b', parent: 'a', text: 'B', collapsed: true }, { id: 'c', parent: 'p', text: 'C' }]),
    [{ text: 'A', collapsed: undefined, children: [{ text: 'B', collapsed: true, children: [] }] }, { text: 'C', collapsed: undefined, children: [] }]);
  assert.deepEqual(refsIn(`Meeting notes: ((${ID.toUpperCase()})) and ((nope))`), [ID]);
  assert.equal(nextDay('2026-12-31'), '2027-01-01');
});

test('the meeting now: the one going on, else the next, else the last; on another day the first', () => {
  const day = [
    { id: 'a', text: 'Standup\n{event:: 2026-12-07 09:15} {ends:: 09:30}' },
    { id: 'x', text: 'Cancelled: Lunch\n{event:: 2026-12-07 11:30} {ends:: 12:00}' },
    { id: 'b', text: 'Review\n{event:: 2026-12-07 10:00} {ends:: 11:00}' },
    { id: 'c', text: 'Planning\n{event:: 2026-12-07 13:00} {ends:: 14:00}' },
    { id: 'h', text: 'Holiday\n{event:: 2026-12-07}' },
  ];
  const at = (h, m) => new Date(2026, 11, 7, h, m);
  assert.equal(pickEvent(day, at(10, 30), '2026-12-07').id, 'b', 'going on');
  assert.equal(pickEvent(day, at(11, 45), '2026-12-07').id, 'c', 'next (the cancelled lunch is left out)');
  assert.equal(pickEvent(day, at(8, 0), '2026-12-07').id, 'a');
  assert.equal(pickEvent(day, at(18, 0), '2026-12-07').id, 'c', 'after the last');
  assert.equal(pickEvent(day, at(18, 0), '2026-12-08').id, 'a', 'another day: its first');
  assert.equal(pickEvent([day[4]], at(9, 0), '2026-12-07'), null, 'an all-day event is no meeting');
});

test('a timed {event::} shows its date, which a click changes, and a button for meeting notes', () => {
  const html = toHtml(REVIEW);
  assert.match(html, /<span class="field field-date" data-key="event" data-command="field.date" data-value="2026-12-07 10:00"[^>]*><span class="field-key">event<\/span> 2026-12-07 10:00<\/span><button type="button" class="calendar-notes" data-command="calendar.notes"/);
  assert.match(html, /^<p>Budget review, Q1<br>With Nordmann/, 'the title, then the rest; the fields in the card under it');
  assert.doesNotMatch(toHtml('Holiday\n{event:: 2026-12-24}'), /calendar-notes/, 'no button for an all-day event');
  assert.equal(said({ title: 'Work', added: 3, updated: 1, removed: 0 }), 'Work: 3 new events, 1 changed');
  assert.equal(said({ url: 'https://x.org/c.ics', added: 0, error: 'The server answered 404.' }), 'https://x.org/c.ics: The server answered 404.');
});
