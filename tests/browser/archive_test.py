"""Archiving in the browser: a note archived from its block menu or with
Alt+Shift+A folds away behind "1 archived" at the end of its list, with Undo
in the bar; in a view, a note's archive button or "Archive all" on a heading
leaves them out; journal days and linked references leave archived notes out."""
import time

from support import Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000d1'
A, A1, B, C = (f'01900000-0000-7000-8000-0000000000d{i}' for i in (2, 3, 4, 5))
MAIL = '01900000-0000-7000-8000-0000000000e1'
M1, M2, M3 = (f'01900000-0000-7000-8000-0000000000e{i}' for i in (2, 3, 4))


def setup(s):
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Inbox'},
          {'op': 'create', 'kind': 'page', 'title': 'Kari'},
          {'op': 'create', 'id': A, 'parent': PAGE, 'text': 'Old thread [[Kari]]', 'sort': 'a0'},
          {'op': 'create', 'id': A1, 'parent': A, 'text': 'a reply in it', 'sort': 'a0'},
          {'op': 'create', 'id': B, 'parent': PAGE, 'text': 'Newsletter {date:: 2026-03-02}', 'sort': 'a1'},
          {'op': 'create', 'id': C, 'parent': PAGE, 'text': 'Keep this', 'sort': 'a2'},
          {'op': 'create', 'id': MAIL, 'parent': PAGE, 'text': 'Mail {view:: group:date:month sort:-date}', 'sort': 'a3'},
          {'op': 'create', 'id': M1, 'parent': MAIL, 'text': 'Email: Budget #mail {date:: 2026-02-10 09:00}'},
          {'op': 'create', 'id': M2, 'parent': MAIL, 'text': 'Email: Venue #mail {date:: 2026-02-12 10:00}'},
          {'op': 'create', 'id': M3, 'parent': MAIL, 'text': 'Email: Agenda #mail {date:: 2026-01-20 08:00}'})


def archived_ids(s):
    return sorted(n['id'] for n in s.api('GET', 'query?q=' + 'has:archived%20limit:50')['nodes'])


def until_archived(s, ids):
    """Waits until the server has these archived (the outbox sends edits after a short pause)."""
    for _ in range(100):
        if set(ids) <= set(archived_ids(s)):
            return
        time.sleep(0.1)
    raise AssertionError(f'not archived on the server: {set(ids) - set(archived_ids(s))}')


@test
def a_note_is_archived_from_the_outline_and_folds_away():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Inbox', errors)
            page.wait_for_selector(f'.block[data-id="{B}"]')
            page.click(f'.block[data-id="{B}"] > .row > .bullet', button='right')       # from the block menu
            page.click('.menu.block-menu li:has-text("Archive")')
            page.wait_for_selector(f'.block[data-id="{B}"]', state='hidden')
            page.wait_for_selector('.outline > .archived-line:text("1 archived")')
            page.wait_for_selector('[data-panel=status] :text("Archived “Newsletter”")')
            until_archived(s, [B])

            page.click('.outline > .archived-line')                                       # shown where it is, dimmed
            page.wait_for_selector(f'.block.archived[data-id="{B}"]', state='visible')
            assert page.inner_text('.outline > .archived-line') == 'Fold away 1 archived'
            page.click('.outline > .archived-line')
            page.wait_for_selector(f'.block[data-id="{B}"]', state='hidden')

            page.click(f'.block[data-id="{A}"] .content', position={'x': 4, 'y': 8})     # with the keys, while editing
            page.wait_for_selector(f'.block.editing[data-id="{A}"]')
            page.keyboard.press('Alt+Shift+A')
            page.wait_for_selector(f'.block[data-id="{A}"]', state='hidden')
            page.wait_for_selector('.outline > .archived-line:text("2 archived")')
            until_archived(s, [A, A1])                                                    # with what is under it
            page.click('[data-panel=status] .notice-action:text("Undo")')
            page.wait_for_selector(f'.block[data-id="{A}"]', state='visible')
            page.wait_for_selector('.outline > .archived-line:text("1 archived")')
            for _ in range(100):                                                           # the undo reached the server
                if archived_ids(s) == [B]:
                    break
                time.sleep(0.1)
            assert archived_ids(s) == [B], archived_ids(s)

            page.goto(s.url + '#/page/Kari')                                              # linked references: only what is not archived
            page.wait_for_selector('[data-view=backlinks] .query-text:has-text("Old thread")')
            page.goto(s.url + '#/page/2026-03-02')
            page.wait_for_selector('.page-title h1')
            page.wait_for_timeout(500)
            assert page.locator('[data-view=dated] .query-text:has-text("Newsletter")').count() == 0, 'not on its day'
            assert errors == [], errors
    finally:
        s.stop()


@test
def notes_in_a_view_are_archived_one_by_one_or_a_group_at_a_time():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Inbox', errors)
            view = f'.block[data-id="{MAIL}"]'
            page.wait_for_selector(f'{view} li[data-node="{M3}"]')
            page.hover(f'{view} li[data-node="{M3}"]')
            page.click(f'{view} li[data-node="{M3}"] .query-archive')
            page.wait_for_selector(f'{view} li[data-node="{M3}"]', state='detached')
            page.wait_for_selector('[data-panel=status] :text("Archived “Email: Agenda #mail”")')
            page.hover(f'{view} h4:has-text("February 2026")')
            page.click(f'{view} .view-archive-all:text("Archive all 2")')
            page.wait_for_selector(f'{view} .query-item', state='detached')
            page.wait_for_selector('[data-panel=status] :text("Archived 2 notes")')
            assert archived_ids(s) == sorted([M1, M2, M3]), archived_ids(s)
            page.click('[data-panel=status] .notice-action:text("Undo")')                # the two come back
            page.wait_for_selector(f'{view} li[data-node="{M1}"]')
            page.wait_for_selector(f'{view} li[data-node="{M2}"]')
            assert archived_ids(s) == [M3]
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
