"""Layouts: a journal day is a date, and shows every note dated on it (any field
whose value is that day), grouped by the field, big groups folded; a day with
only dated notes is in the journal too. A plugin can add a kind of page and a
view on it, and take it away again. A view placed in the body takes the
outline's place, some notes at a time; a page too big to load whole shows its
top-level notes that way, and opening one shows its branch as a tree."""
import datetime
from support import Server, browser, open_page, test, run

P = '01900000-0000-7000-8000-0000000000a1'
FEED = '01900000-0000-7000-8000-0000000000a2'
TASK = '01900000-0000-7000-8000-0000000000a3'
DAY = '01900000-0000-7000-8000-0000000000a4'
WROTE = '01900000-0000-7000-8000-0000000000a5'


def setup(s, today, earlier):
    ops = [{'op': 'create', 'kind': 'page', 'id': P, 'title': 'Work'},
           {'op': 'create', 'id': TASK, 'parent': P, 'text': f'TODO Send the report {{deadline:: {today}}}', 'sort': 'a0'},
           {'op': 'create', 'parent': P, 'text': f'Tiles arrive {{date:: {today}}}', 'sort': 'a1'},
           {'op': 'create', 'parent': P, 'text': f'Old invoice {{date:: {earlier}}}', 'sort': 'a2'},
           {'op': 'create', 'parent': P, 'text': 'No date at all', 'sort': 'a3'},
           {'op': 'create', 'id': FEED, 'parent': P, 'text': 'Feed {view:: group:published:day sort:-published}', 'sort': 'a4'},
           {'op': 'create', 'kind': 'page', 'title': 'Projects/Alpha'},
           {'op': 'create', 'kind': 'page', 'id': DAY, 'title': today},
           {'op': 'create', 'id': WROTE, 'parent': DAY, 'text': f'Written today, due {{deadline:: {today}}}'}]
    for i in range(14):
        ops.append({'op': 'create', 'parent': FEED, 'text': f'Item {i} {{published:: {today} {8 + i % 10:02d}:{i:02d}}}'})
    s.ops(*ops)


@test
def a_day_shows_what_is_dated_on_it():
    s = Server()
    today = datetime.date.today().isoformat()
    earlier = (datetime.date.today() - datetime.timedelta(days=40)).isoformat()
    setup(s, today, earlier)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url, errors)
            dated = '.today [data-view=dated]'
            page.wait_for_selector(f'{dated} h2:text("15 notes dated this day")')     # today, the open task is in the agenda (8b5ed11)
            headings = page.locator(f'{dated} > section > h4, {dated} > details summary h4').all_inner_texts()
            assert headings == ['Published', 'Dated'], headings
            assert page.locator(f'{dated} li[data-node="{TASK}"]').count() == 0, 'not twice on today'
            assert page.locator(f'{dated} > details:not([open])').count() == 1, 'the 14 feed items start folded'
            assert page.inner_text(f'{dated} > details summary .view-count') == '14'
            assert 'date' not in page.inner_text(f'{dated} > section:has(h4:text("Dated"))'), 'the date the heading says is left out'
            assert 'No date' not in page.inner_text(dated)
            assert 'Written today' not in page.inner_text(dated), 'what is on the day itself is in its tree, not twice'

            page.click(f'.today [data-view="tasks.agenda"] li[data-node="{TASK}"] .task-box')   # a task there is the task itself
            page.wait_for_function(f"""() => fetch('api/v1/page?title=Work').then((r) => r.json())
                .then((p) => p.blocks.find((b) => b.id === '{TASK}').text.startsWith('DOING'))""")

            page.evaluate("window.scrollTo(0, document.body.scrollHeight)")              # a day with only a dated note
            page.wait_for_selector(f'.journal-day[data-day="{earlier}"] [data-view=dated] .query-text:text("Old invoice")', timeout=15000)

            page.goto(s.url + f'#/page/{today}/{WROTE}')                                # zoomed in: the block, no day view
            page.wait_for_selector('.crumbs')
            assert page.locator('[data-view=dated]').count() == 0
            assert errors == [], errors
    finally:
        s.stop()


@test
def a_plugin_adds_a_kind_of_page_and_a_view_on_it():
    s = Server()
    setup(s, datetime.date.today().isoformat(), '2026-01-01')
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Projects%2FAlpha', errors)
            page.wait_for_selector('.page-title h1')
            page.evaluate("""() => {
                const demo = window.notd.forPlugin('demo');
                demo.layouts.kind({ id: 'project', match: (p) => p.title.startsWith('Projects/') });
                demo.layouts.view({ id: 'work', on: 'demo.project', place: 'before', title: 'From the work page',
                                    query: () => 'page:Work has:date sort:text', where: false });
            }""")
            page.wait_for_selector('[data-view="demo.work"] h2:text("From the work page")')
            texts = page.locator('.page-views.before [data-view="demo.work"] .query-text').all_inner_texts()
            assert [t.split('\n')[0].strip() for t in texts] == ['Old invoice', 'Tiles arrive'], texts
            page.goto(s.url + '#/page/Work')
            page.wait_for_selector('.page-title h1:text("Work")')
            assert page.locator('[data-view="demo.work"]').count() == 0, 'only on its kind of page'
            page.goto(s.url + '#/page/Projects%2FAlpha')
            page.wait_for_selector('[data-view="demo.work"]')
            page.evaluate("window.notd.forPlugin('demo').layouts.remove('work')")
            page.wait_for_selector('[data-view="demo.work"]', state='detached')
            assert errors == [], errors
    finally:
        s.stop()


@test
def a_body_view_takes_the_outlines_place():
    s = Server()
    setup(s, datetime.date.today().isoformat(), '2026-01-01')
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            page.wait_for_selector(f'.block[data-id="{TASK}"]')
            page.evaluate("""() => window.notd.forPlugin('demo').layouts.view({ id: 'list', on: 'page', place: 'body',
                when: ({ page }) => page.title === 'Work', query: ({ page }) => `parent:${page.id} sort:order`, pageSize: 2, where: false })""")
            body = '.page-views.body [data-view="demo.list"]'
            page.wait_for_selector(f'{body} .query-item')
            assert page.locator('.outline:visible').count() == 0, 'the tree is not shown'
            first = [t.split('\n')[0] for t in page.locator(f'{body} .query-text').all_inner_texts()]
            assert 'Send the report' in first[0] and first[1].startswith('Tiles arrive'), first
            page.click(f'{body} .view-pager button:text("Next 2")')
            page.wait_for_selector(f'{body} .query-text:has-text("Old invoice")')
            assert page.inner_text(f'{body} .view-pager span') == '3–4'
            page.click(f'{body} .query-item:has-text("Old invoice") .query-open')       # open one: its tree
            page.wait_for_selector('.crumbs')
            assert page.locator('.page-views.body [data-view]').count() == 0
            page.goto(s.url + '#/page/Work')
            page.wait_for_selector(f'{body} .query-item')
            page.click('.add-block:text("Add a note")')                                      # a new note, opened to write in
            page.wait_for_selector('.crumbs')
            page.wait_for_selector('.block.editing')
            page.keyboard.type('Written on its own')
            page.keyboard.press('Escape')
            page.goto(s.url + '#/page/Work')
            for shown in ('3–4', '5–6'):
                page.click(f'{body} .view-pager button:text("Next 2")')
                page.wait_for_selector(f'{body} .view-pager span:text("{shown}")')
            page.wait_for_selector(f'{body} .query-text:text("Written on its own")')        # at the end of the page
            assert page.is_disabled(f'{body} .view-pager button:text("Next 2")'), 'nothing after the last'
            page.evaluate("window.notd.forPlugin('demo').layouts.remove('list')")           # gone: the tree is back
            page.wait_for_selector(f'.block[data-id="{TASK}"]')
            assert errors == [], errors
    finally:
        s.stop()


@test
def a_page_too_big_to_load_whole_shows_its_notes_some_at_a_time():
    s = Server()
    big = '01900000-0000-7000-8000-0000000000b9'
    first = '01900000-0000-7000-8000-0000000000ba'
    s.ops({'op': 'create', 'kind': 'page', 'id': big, 'title': 'Log'},
          {'op': 'create', 'id': first, 'parent': big, 'text': 'Entry 0000', 'sort': 'a0'},
          {'op': 'create', 'parent': first, 'text': 'what happened first'})
    for entries in (range(1, 1001), range(1001, 2000)):                                     # 2,001 blocks in all
        s.ops(*[{'op': 'create', 'parent': big, 'text': f'Entry {i:04d}'} for i in entries])
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Log', errors)
            view = '.page-views.body [data-view=big]'
            page.wait_for_selector(f'{view} .query-note:has-text("This page has 2,001 notes")')
            assert page.locator(f'{view} .query-item').count() == 500
            assert page.locator('.outline .block').count() == 0, 'no tree of 2,001 blocks'
            page.click(f'{view} .view-pager button:text("Next 500")')
            page.wait_for_selector(f'{view} .query-text:text("Entry 0500")')
            page.goto(s.url + f'#/page/Log/{first}')                                       # open one: its branch, as a tree
            page.wait_for_selector('.block .content:text("what happened first")')
            assert page.locator('.outline .block').count() == 2
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
