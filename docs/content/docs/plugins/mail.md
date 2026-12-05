---
title: "Mail"
weight: 20
description: "E-mail messages as notes, with their attachments: from Outlook, Gmail and any mail program."
---

The mail plugin turns an e-mail message into a note. It reads the two formats messages travel in: `.eml`, which most mail programs save and mail servers pass on, and Outlook's own `.msg`.

## From your mail program

- **Outlook for Windows (the classic program):** drag a message, or several, from Outlook onto notd in Chrome or Edge. Outlook hands each one over as a `.msg` file. Dropped onto a block, the message becomes a note under that block; dropped onto the page itself, at the end of the page. In phpdesktop, if the drop does not arrive, drag the messages to a folder first (Outlook saves them as `.msg` files there), then drop those.
- **The new Outlook and Outlook on the web:** they do not let messages be dragged into web pages. Use **Save as** › **Save as EML** (on the web: **Download** › **Download as EML**), then drop the file. Chrome's download list can be dragged from directly.
- **Gmail:** open the message, then ⋮ › **Download message** and drop the `.eml` file, from Chrome's download list or from your Downloads folder. Or ⋮ › **Show original** › **Copy to clipboard**, then paste into a block in notd: the pasted message becomes a note under that block.
- **Thunderbird, Apple Mail and others:** drag the message out to save it as an `.eml` file, then drop that.

**Add an e-mail (.eml or .msg file)** in the command palette opens the file picker and adds the messages to the page on screen; **/file** or **Attach a file** in a block put them under that block.

A message can be dropped onto a note in a view too, such as an e-mail on the page "Mail" (below): it goes under that note.

## What the note looks like

The message becomes one folded block, `Email: <subject> #mail`, with the sender and the time as fields: `{from:: kari@example.no} {date:: 2026-11-27 09:30}`. Because of its date, it shows in the journal on the day it was sent, among the notes dated that day, wherever it is kept. Unfold it for the sender, the recipients and the time as written, then the text, then the attachments. Attachments are stored as notd files: images show, other files are links. One notd does not accept, such as a program, is named under "Not stored". An e-mail attached to the message becomes a note of the same kind under it, `Attached e-mail: <subject>`. An Outlook calendar item, contact or task dragged in starts with `Meeting:`, `Contact:` or `Outlook task:` instead.

Times are on the notebook's clock (the `timezone` setting), so a view such as `{view:: group:date:day sort:-date}` on a block of messages sorts them into days.

So all mail is one query away, `tag:mail`, and all mail from one person too: `tag:mail from:kari@example.no`.

A message is added only once. Its note's id is worked out from its `Message-ID` (or, without one, from what it says), so a mail server that delivers twice, or a second drag and drop, changes nothing.

The text is read the way mail programs write it: any character set, `quoted-printable` and `base64`, encoded subjects and names, messages with both a text and an HTML version (the text one is used), and HTML-only messages, turned into Markdown with their links, lists and emphasis. From `.msg` files: Unicode and older 8-bit messages in their own code page (Japanese, Cyrillic, Central European and so on), and the headers the message arrived with, when Outlook kept them.

## From the command line or a mail server

On the computer notd runs on:

```sh
php plugins/mail/mail.php message.eml          # or several, .eml or .msg, or a folder of them
php plugins/mail/mail.php < message.eml        # a message on standard input
php plugins/mail/mail.php --page Inbox message.msg
```

In phpdesktop: `php\php.exe www\plugins\mail\mail.php message.msg`.

Messages go to the end of the page "Mail" (or the page given with `--page`). The page "Mail" shows its e-mails by month, newest first, 500 at a time, instead of as an outline: open one to read it, or zoom into it, to see and edit what is under it.

A mail server can pipe a dedicated address to the tool. With Postfix, for example, an alias:

```text
notes: "|php /path/to/notd/plugins/mail/mail.php"
```

The tool exits as mail servers expect: `0` when the message was added or was there already, `65` when the input is not an e-mail message, `75` when notd is busy (the server keeps the message and tries again later), and `1` for anything else. The mail server's user must be able to write to notd's data folder.

## Archiving e-mails

When you are done with an e-mail, archive it: point at it on the page "Mail" (or in any view) and click the archive box at the end of its row, or **Archive all** on a month's heading to archive the whole month. In an outline, **Archive** is in the block's menu. An archived e-mail stays where it is, with its attachments, but is no longer shown in views, queries or on its day; `{{query tag:mail has:archived}}` finds them, and search still does. See [Archiving](../../guide/#archiving).

For a whole Outlook archive (`.pst`), see the [Outlook archive](../pst/) plugin.
