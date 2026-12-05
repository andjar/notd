---
title: "Outlook archive"
weight: 22
description: "Import an Outlook archive (.pst): each folder becomes a page of e-mails by month, and each e-mail shows on the day it was sent."
---

The pst plugin imports an Outlook data file (`.pst`), such as an archive Outlook made with **File** › **Cleanup tools** › **Archive**, or one exported with **Open & Export** › **Import/Export**. Every e-mail in it becomes the same note a dragged-in message does (see [Mail](../mail/)): `Email: <subject> #mail`, folded, with its sender, recipients, text, attachments and attached e-mails.

## Importing

**Import an Outlook archive (.pst)** in the command palette picks the file. It is uploaded in pieces as large as the server takes, then imported a few seconds at a time, with the count in the bar at the bottom: “Importing archive.pst: 1,200 of 5,400 items”. Closing notd halfway is fine; the import goes on the next time notd is opened. When it is done, the bar says how many e-mails (and calendar events) came in and what was left out.

On the computer notd runs on, the command-line tool is quicker for a big archive, and the file stays where it is:

```sh
php plugins/pst/pst.php archive.pst
php plugins/pst/pst.php --list archive.pst      # only shows its folders and how many items each holds
```

In phpdesktop: `php\php.exe www\plugins\pst\pst.php C:\Users\you\Documents\Outlook\archive.pst`.

Importing the same archive twice, or two archives that share messages, adds nothing twice: a note's id comes from the message's `Message-ID`.

## Where the e-mails go

Each folder of the archive becomes a page under **Outlook archive**, and its e-mails are the notes at the top of that page: the Inbox is the page `Outlook archive/Inbox`, a folder in it is `Outlook archive/Inbox/Projects` (a page under the Inbox's page). The page **Outlook archive** lists the folders, and each folder's page lists its subfolders.

A folder's page shows its e-mails by month, newest first, 500 at a time, instead of as an outline; open one to read it, or zoom into it to see and edit what is under it. Each e-mail also shows in the journal on the day it was sent, among the notes dated that day, because of its date:

```text
Email: New OBA's #mail
{from:: Dennis.Lee@ENRON.com} {date:: 2001-10-22 15:06}
```

For other ways to see the archive, use a [query or a view](../../guide/#views-showing-a-blocks-children-another-way):

```text
{{query tag:mail from:kari@example.no sort:-date}}                               everything from one person
{{query tag:mail page:"Outlook archive/Inbox" view:table columns:from,date}}     one folder as a table
```

Times are on the notebook's clock (the `timezone` setting). An e-mail without a readable date is under “(no date)” at the end of its folder.

## What is imported

- E-mails, meeting requests and replies, from every folder under the top of the archive (Inbox, Sent Items, your own folders, Deleted Items).
- Attachments, stored as notd files. Outlook's own kinds (`.msg`), old Office files (`.doc`, `.xls`, `.ppt`), PDFs, images and the rest of the [accepted types](../../protocol/files/); others are named under “Not stored”.
- Calendar items, as events on their folder's page (`Outlook archive/Calendar`), each on its day, when the [calendar plugin](../calendar/) is on. A repeating meeting is added for each time it happened, up to the day of the import, with the times that were deleted left out and moved ones where they were moved to.
- Left out, and counted: contacts, tasks, notes, journal entries and delivery reports (and calendar items, without the calendar plugin).

Archives from Outlook 2003 and later are read, encrypted with Outlook's usual (“compressible”) encryption or not at all. An Outlook 97–2002 file, or one with Outlook's “high” encryption, is refused with a message saying so: open it in a newer Outlook and export it again. A password-protected archive is read like any other (Outlook's password does not encrypt the file).
