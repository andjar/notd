---
title: "Capture"
weight: 10
description: "Capture from anywhere: a bookmarklet, or a link from a phone, sends a web page and the text you selected to the inbox or to today."
---

The capture plugin gets things into notd while you are somewhere else: reading an article, looking at a product page, in the middle of a long thread. Click a button in the browser's bookmarks bar. A small notd window opens with the page's title, its address and the text you had selected, and asks for a note. Press Ctrl+Enter, and the window closes again.

## Setting it up

Open the command palette (Ctrl+K) and pick **Capture bookmarklet**. Drag the **Save to notd** button onto the browser's bookmarks bar (Ctrl+Shift+B shows the bar in Chrome and Edge). That is all: the button knows this notd's address.

The button is a *bookmarklet*: a bookmark whose address is a few lines of JavaScript. It runs only when you click it. It reads the page's address, its title and the selected text (at most 5,000 characters), and opens notd with them in the address's fragment (`#/capture?…`). The fragment never reaches the server's log. Nothing is sent anywhere else, and the page you are on cannot see what you save.

## What you get

```text
[Sowing peas in November](https://example.org/peas) {captured:: 2026-12-05 09:14}
TODO sow them #garden
    > Peas can go in now, under glass.
```

- The first line links to the page, with its title. `captured` is when you saved it (on the server's clock, see `timezone`), so the note also shows on that day in the journal, under **Captured**, and `{{query has:captured}}` finds everything you have captured.
- Your note goes on the next lines of the same block, written as you typed it: tags, links, `TODO` and fields all work. A `TODO` makes the capture a task.
- The selected text, if any, is a quote under it. You can shorten it in the capture box before saving.

The page's title and the selected text come from another site, so notd makes the syntax in them harmless: `[[links]]`, `((block refs))`, `{{widgets}}` and `{fields:: …}` stay plain text.

## Where it goes

The capture box asks for one of two places, and remembers the last one you picked (on that device):

- **Inbox**: the end of the page "Inbox", made when it is missing. Go through it now and then: move notes to where they belong (Alt+Shift+arrows, or drag), archive them, or delete them. Set `capture_page` in `config.local.php` to use another page.
- **Today**: the end of today's journal page (today on the device you captured from).

## In a small window, or in the tab

On a computer, the capture opens in a small window, which closes a moment after you save or press Cancel or Escape. Clicking the button again while that window is open uses the same window.

On a phone, or where the browser blocks small windows, the capture opens in the same tab instead, and goes back to the page after you save or cancel.

## On a phone

- **The bookmarklet works in mobile browsers too.** Copy it with **Copy the bookmarklet** in the same box, add any bookmark, and edit it: paste the copied text as its address and call it "Save to notd". To use it in Chrome on Android, type "Save to notd" in the address bar and tap the bookmark. Safari on iOS has it under Bookmarks.
- **A share-sheet shortcut** (iOS Shortcuts, or HTTP Shortcuts on Android) can open this address, with the parts after `=` filled in and URL-encoded. The box shows it with your notd's address:

  ```text
  https://your-notd/#/capture?url=URL&title=TITLE&text=TEXT&back=1
  ```

  If a share sheet hands over the address inside the text, as many apps do, notd takes it out and uses it as the link. Add `&to=inbox` or `&to=today` to choose the place in advance.

## Mail

To capture by e-mail, forward messages to an address your mail server pipes to `php plugins/mail/mail.php`. See [Mail](../mail/): forwarded messages land on the page "Mail".

## For other programs

`POST /api/v1/capture.add` with `{"url", "title", "text", "note", "to": "inbox" | "today", "day": "YYYY-MM-DD", "key"}` adds a capture and answers `{"id", "page", "added"}`. A request with a `key` that was used before adds nothing (`"added": false`), so a capture sent twice after a lost answer is saved once. Like every endpoint that changes notes, it needs the login cookie and refuses requests from other sites. So the bookmarklet always goes through the notd window rather than sending the capture itself.
