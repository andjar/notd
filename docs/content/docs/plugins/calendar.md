---
title: "Calendar"
weight: 11
description: "Meetings on their days: calendar subscriptions, .ics files and Outlook calendars as notes, with meeting notes from a template."
---

The calendar plugin puts your meetings into the journal. Each event becomes a note that says when it is, so it shows on its day with the other notes dated that day, under **Calendar**. Next to each meeting's time is a **Meeting notes** button that starts notes for it on that day.

## Subscribing to a calendar

Write a block with a `calendar` field holding the calendar's address (**/Calendar subscription** in the slash menu writes it for you):

```text
Work {calendar:: https://calendar.google.com/calendar/ical/…/basic.ics} {view:: group:event:day sort:event}
```

The events come in under that block, one note for each time a meeting happens. The calendar is read as soon as the block is saved, then every hour (`calendar_every` in the config, in minutes). **Read this calendar now** in the block's menu, or **Read all calendars now** in the command palette, reads it at once and says what came in.

Where to find the address:

- **Google Calendar**: Settings → the calendar → *Integrate calendar* → *Secret address in iCal format*.
- **Outlook / Microsoft 365**: Settings → Calendar → *Shared calendars* → *Publish a calendar* → the ICS link.
- **iCloud**: share the calendar as a *Public Calendar* and copy the link.

`webcal://` addresses work too. The calendar is fetched by the server notd runs on, as feeds are (see [RSS](../rss/)), so it needs the RSS plugin and a way to reach the internet.

A subscription keeps the last week and the next 60 days (`calendar_past` and `calendar_ahead`, in days). As the days go by, new meetings come into that stretch and are added.

## What an event looks like

```text
Budget review, Q1
{event:: 2026-12-07 10:00} {ends:: 11:00} {location:: Room 2}
With Kari Nordmann, Ola Nordmann (organiser: Per Hansen) · [Join online](https://teams.microsoft.com/…)
Bring the numbers.
```

- `event` is when it starts, on the notebook's clock (the `timezone` setting), whatever zone the calendar was made in, summer time included. An all-day event has just a date: `{event:: 2026-12-24}`.
- `ends` is the time it ends, or the date and time when that is on a later day. An event over several days shows on its first and last day.
- The people asked (not those who declined, nor rooms), a link to join online when there is one (Teams, Zoom, Meet, Webex, Whereby), and the start of the description, without the meeting service's boilerplate.
- A cancelled meeting starts with “Cancelled:”.

Any note with an `event` field is an event, so you can write your own: `Dentist {event:: 2026-12-10 14:30}`. Find events with a query: `{{query has:event event>=2026-12-01 sort:event}}`.

## Events follow the calendar until you change them

When a meeting moves or is renamed in the calendar, its note changes too, until you edit the note. Once you have, the note is yours and the calendar leaves it alone. A note you delete stays deleted. A future meeting that disappears from a subscription is removed, unless you changed its note or wrote something under it. Meetings that have passed are never removed.

Your notes about a meeting don't go into the event's note anyway. They go on the meeting's day (see below), so a moved or cancelled meeting never touches them.

## Meeting notes

**Meeting notes** next to a meeting's time (or in the block menu of an event) writes notes for it on the day it happens, then opens them:

```text
Meeting notes: ((the event))
    With Kari Nordmann, Ola Nordmann, Per Hansen
    |
```

The reference shows the meeting's title and links to it, and the event's page of linked references lists the notes. Pressed again, the button opens the notes that are already there.

**/Meeting notes for the meeting now** in a block puts the notes right there, for the meeting going on now (or the next one today; on another journal day, its first meeting). One undo takes them out again. From the command palette it does the same on the meeting's day.

The notes come from the template **notd/templates/Meeting notes**, made the first time you use it. Change that page to change how meeting notes start. Besides the usual [template placeholders](../../guide/#templates), here on the meeting's day and time, it can hold:

| Placeholder | Becomes |
| --- | --- |
| `{{event}}` | a reference to the event's note |
| `{{event.title}}` | Budget review, Q1 |
| `{{event.time}}` | 10:00–11:00 (or “all day”) |
| `{{event.date}}` | 2026-12-07 |
| `{{event.location}}` | Room 2 |
| `{{event.with}}` | the people asked, and the organiser |
| `{{event.link}}` | the address to join it online |

A template block whose `{{event.…}}` placeholders are all empty is left out, with what is under it: “With {{event.with}}” for a meeting with nobody else in it.

## Calendar files

An `.ics` file dropped onto a note, pasted into one, or picked with **Import a calendar file (.ics)** in the command palette becomes events: under the note it was dropped onto, or on the page **Calendar** (shown by month). One-off events are added whatever their date. Repeating ones are added from two years ago to a year ahead. Importing the same file again adds nothing twice, and brings unchanged notes up to date.

## Outlook calendars

With this plugin on, the [Outlook archive](../pst/) import brings in calendar items as events: each calendar folder becomes a page, `Outlook archive/Calendar`, shown by month, and each meeting shows on its day. A repeating meeting is added for each time it happened, up to the day of the import, without the times that were deleted and with those that were moved where they were moved to.

## Repeats and time zones

Repeating events are worked out as RFC 5545 describes: daily, weekly, monthly and yearly; “the second Tuesday”, “the last working day”, the 31st or the last day of shorter months; with an end date or a number of times; with the times that were left out (`EXDATE`) and those moved or renamed (`RECURRENCE-ID`). Repeats every hour or by week number are rare and not worked out: such an event is shown once.

Time zones come from the calendar: a named zone (`Europe/Oslo`), the zone a calendar describes for itself (Outlook's “W. Europe Standard Time”), UTC, or a time with no zone at all, which is read on the calendar's own zone (`X-WR-TIMEZONE`) or else the notebook's.
