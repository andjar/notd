---
title: "Zotero"
weight: 28
description: "References from Zotero: cite with /Zotero, a page per reference with its fields, abstract, Zotero notes and PDF highlights."
---

The Zotero plugin brings references from the [Zotero](https://www.zotero.org) app on your computer into notd. Citing an item puts a link to it in your note, `[[@anes2021]]`, and gives it a page of its own: its title and fields, its abstract, the notes you wrote in Zotero, and the passages you highlighted in its PDF, each with a link that opens the PDF at that place. Your own notes on the reference go on the same page, and every note that cites it is listed under it.

## Setting it up

The plugin reads Zotero through Zotero's local API, which Zotero 7 and later have. It works when notd's server runs on the same computer as Zotero, as it does in phpdesktop, and while Zotero is open.

1. In Zotero, open **Settings** › **Advanced** and turn on **Allow other applications on this computer to communicate with Zotero**.
2. That is all. notd asks Zotero at `http://127.0.0.1:23119`.

Two settings in `config.local.php`, for when you need them:

```php
'zotero_url' => 'http://127.0.0.1:23119',   // another port, if you changed Zotero's
'zotero_library' => 'users/0',              // your library; a group library is 'groups/<number>'
```

Only addresses on this computer are accepted for `zotero_url`. Zotero does not answer browsers, so notd's server asks it, never the page.

## Citing

Type **/Zotero** in a block (or **/cite**) and pick **Cite from Zotero**. A search box opens under the caret: type words from the title, an author's name or a year. Pick an item with the arrow keys and Enter, or a click. notd makes the item's page, puts `[[@citekey]]` where you were writing, and you write on. **Escape** closes the box and changes nothing.

From the command palette, **Cite from Zotero** makes or updates the page and opens it.

The results show the authors, the year and the journal. An item that already has a page in notd says so (`in notd: @anes2021`), and citing it again only brings its page up to date.

## The page

A reference's page is called `@` and its citation key, the same key LaTeX, Pandoc and Quarto use. The key comes from Zotero (its citation key field), or from Better BibTeX (a pinned key in Extra, or the key Better BibTeX gives the item, when it is installed). An item with no key gets one made of the first author's family name and the year, `anes2021`; a second item that would get the same title gets a letter, `@anes2021a`.

The page holds these notes, made from Zotero:

```text
Cytokines in *preeclampsia*: a review
{authors:: [[Kari Ånes]], [[Anders Hagen Jarmund]]}
{year:: 2021}
{item-type:: journalArticle}
{publication:: Frontiers in Immunology}
{doi:: 10.3389/fimmu.2021.123}
{tags:: preeclampsia}
{zotero:: ABCD2345}
Abstract                                        (folded, the abstract under it)
Notes from Zotero                               (each Zotero note under it, as Markdown)
Highlights [open](zotero://open-pdf/…)          (each highlight under it, in the order they are in the PDF)
```

- The first note is the reference itself. Its fields are shown in a quiet card under the title: **Open in Zotero** selects the item in Zotero, and the DOI is a link. Each author is a link, so an author's page lists everything you have cited by them. Tags are the ones you gave the item in Zotero, not the ones it was imported with. More than ten authors end in "et al.".
- A highlight looks like this, with a dot in its colour in front:

  ```text
  {highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)
  Key definition #definition
  ```

  The link opens the PDF in Zotero on that page, with the highlight selected. Your comment on it is the second line, and its Zotero tags become tags. A sticky note shows its text, an image or a drawing says so, each with its link.
- With more than one PDF, each has its own **Highlights** note, named after the file. EPUBs and saved web pages work the same way.

Write your own notes on the page as you like, above, between or below these.

## Keeping it up to date

When you open a reference's page, notd asks Zotero what is new, at most every ten minutes. New highlights go in their place among the others, a new Zotero note goes under **Notes from Zotero**, and a changed title, field, comment or note is changed. When Zotero is not running, nothing happens and nothing is said.

**Update the references on this page from Zotero** and **Update all references from Zotero** in the command palette do it at once and say what came in, or why not.

Updating never takes your work away:

- A note you have edited in notd is yours: Zotero's later changes to it are not brought in.
- A note you have deleted stays away. A **Highlights** note you deleted comes back only when there is a new highlight for it, with only the new one.
- Something deleted in Zotero stays in notd.
- Each note has the same id every time, so updating never makes copies.

## Finding references

The fields make the references queryable like any other notes:

```text
{{query has:zotero sort:-year view:table columns:authors,year,publication}}    every reference, as a table
{{query has:zotero year>=2020 tag:preeclampsia}}                              some of them
{{query highlight:red}}                                                       every passage marked red
```

## Pages you already have

If the item already has a page, citing it uses that page instead of making a new one. That covers a page with the item's `{zotero:: KEY}` field, a page with a link to the item in Zotero (as the pages from Logseq's Zotero import have: `zotero://select/library/items/KEY`), and a page titled `@` and the item's citation key. The reference's notes go at the top, above yours. Renaming the page is fine: notd finds it again by the field.

## When something is wrong

| The picker says | What to do |
| --- | --- |
| Zotero did not answer. Is it open…? | Start Zotero, and turn on **Allow other applications on this computer to communicate with Zotero** (Settings › Advanced). |
| Zotero is open but does not let other programs read it | Turn on that setting. |
| This Zotero has no local API | Update Zotero to version 7 or later. |
| This Zotero does not give out annotations | The page is made, without highlights; a newer Zotero gives them. |

Links to Zotero (`zotero://…`) are opened by notd's server when your browser is on the same computer, because phpdesktop's browser cannot open them itself. On another device the browser follows the link, and Zotero opens if it is installed there.
