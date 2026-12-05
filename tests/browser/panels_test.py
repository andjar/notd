"""Core panels: search, favourites, recent pages, the save status; and the month calendar (the journal-calendar plugin)."""
from support import Server, browser, open_page, test, run

P = '01900000-0000-7000-8000-0000000000a1'
D = '01900000-0000-7000-8000-0000000000a2'


def setup(s):
    s.ops({'op': 'create', 'kind': 'page', 'id': P, 'title': 'Kitchen renovation'},
          {'op': 'create', 'parent': P, 'text': 'Choose tiles for the kitchen floor'},
          {'op': 'create', 'kind': 'page', 'title': '2026-11-03'})
    j = s.api('GET', 'page?title=2026-11-03')['page']['id']
    s.ops({'op': 'create', 'parent': j, 'text': 'wrote something'})


def ready(page):
    page.wait_for_selector('#app:not([hidden])')


@test
def search_finds_pages_and_blocks_and_offers_to_create():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url, errors)
            ready(page)
            page.keyboard.press('Control+k')                                # search is in the palette since 0aca0c7
            page.fill('.menu.palette input', 'kitch')
            page.wait_for_selector('.menu.palette .menu-snippet')             # blocks come with the full-text search
            items = page.locator('.menu.palette li').all_inner_texts()
            assert items[0].startswith('Kitchen renovation'), items
            assert any('tiles' in i for i in items), items
            assert items[-1].startswith('Create page “kitch”'), items
            assert page.locator('.menu.palette .menu-snippet mark').count() >= 1
            page.press('.menu.palette input', 'Enter')
            page.wait_for_function("document.title === 'Kitchen renovation · notd'")
            page.keyboard.press('Control+k')
            page.fill('.menu.palette input', 'Brand new page')
            page.wait_for_selector('.menu.palette li:has-text("Create page “Brand new page”")')
            page.press('.menu.palette input', 'End')
            for _ in range(page.locator('.menu.palette li').count() - 1):
                page.press('.menu.palette input', 'ArrowDown')
            page.press('.menu.palette input', 'Enter')
            page.wait_for_function("document.title === 'Brand new page · notd'")
            assert errors == [], errors
    finally:
        s.stop()


@test
def favourites_are_kept_in_the_notebook():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Kitchen%20renovation', errors)
            ready(page)
            page.wait_for_selector('.page-title h1:text("Kitchen renovation")')
            page.wait_for_selector('[data-panel=favourites]', state='hidden')   # no favourites: no panel
            page.click('.star')
            page.wait_for_selector('[data-panel=favourites] a:has-text("Kitchen renovation")')
            assert page.get_attribute('.star', 'aria-pressed') == 'true'
            fav = s.api('GET', 'page?title=notd/favourites')
            assert [b['text'] for b in fav['blocks']] == ['[[Kitchen renovation]]'], fav
            page.reload()
            ready(page)
            page.wait_for_selector('.star.on')
            page.click('.star')
            page.wait_for_selector('[data-panel=favourites]', state='hidden')
            assert s.api('GET', 'page?title=notd/favourites')['blocks'] == []
            assert errors == [], errors
    finally:
        s.stop()


@test
def recent_pages_and_the_calendar():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/2026-11-03', errors)
            ready(page)
            page.wait_for_selector('.calendar a.dot[data-day="2026-11-03"]')
            assert page.locator('.calendar a.selected').get_attribute('data-day') == '2026-11-03'
            assert 'November 2026' in page.text_content('.calendar-head span')
            page.click('.calendar a[data-day="2026-11-10"]')
            page.wait_for_function("document.title === '2026-11-10 · notd'")
            page.click('[aria-label="Previous month"]')
            page.wait_for_selector('.calendar-head span:has-text("October 2026")')
            s.ops({'op': 'create', 'kind': 'page', 'id': D, 'title': '2026-10-05'},   # another device writes a day
                  {'op': 'create', 'parent': D, 'text': 'from the phone'})
            page.evaluate('notd.feed.poll()')
            page.wait_for_selector('.calendar a.dot[data-day="2026-10-05"]')    # the feed brings it ...
            assert 'October 2026' in page.text_content('.calendar-head span')     # ... and the month browsed to stays
            page.evaluate("location.hash = '#/page/Kitchen%20renovation'")
            page.wait_for_selector('[data-panel=recent] li:first-child a:has-text("Kitchen renovation")')
            recent = page.eval_on_selector_all('[data-panel=recent] a', 'els => els.map((a) => [a.title, a.textContent])')
            assert [t for t, _ in recent[:3]] == ['Kitchen renovation', '2026-11-10', '2026-11-03'], recent
            assert recent[1][1] == '2026-11-10', recent                                 # a day is shown as it is written (0aca0c7)
            page.click('.calendar-today')                                               # Today: today's journal, in its month
            today = page.evaluate("(() => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); })()")
            page.wait_for_function(f"document.title === '{today} · notd'")
            page.wait_for_selector(f'.calendar a.selected[data-day="{today}"]')
            assert page.is_disabled('.calendar-today')                                 # nothing to go back to now
            page.evaluate("notd.forPlugin('mine').panels.remove('search')")           # a plugin can take a core panel away ...
            page.wait_for_selector('.search-trigger', state='detached')
            page.evaluate("""notd.forPlugin('mine').panels.register({ id: 'search', slot: 'app.top',
                render: (el) => { el.innerHTML = '<button class="my-search">Find</button>'; el.firstChild.onclick = () => notd.forPlugin('mine').commands.run('palette.open'); } })""")
            page.click('.my-search')                                                   # ... and put its own in its place
            page.wait_for_selector('.palette input:focus, [role=dialog] input:focus')
            assert page.get_attribute('[data-panel=recent] a >> nth=0', 'aria-current') == 'page'
            assert page.inner_text('[data-panel=status]') == 'Saved'
            assert errors == [], errors
    finally:
        s.stop()


@test
def each_read_reaches_the_server_once():
    """Panels are drawn again on every route, page and feed event; what they read
    (favourites, the calendar's days) is asked for once until the notebook changes.
    Every request counts on a server that starts PHP for each one (phpdesktop)."""
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors, asked = [], []
            page = b.new_page(viewport={'width': 1280, 'height': 900}, bypass_csp=True)
            page.on('console', lambda m: m.type == 'error' and errors.append(m.text))
            page.on('request', lambda r: '/api/v1/' in r.url and asked.append(r.method + ' ' + r.url.split('/api/v1/', 1)[1]))
            page.goto(s.url)
            ready(page)
            page.wait_for_selector('.calendar a')
            page.evaluate("location.hash = '#/page/Kitchen%20renovation'")
            page.wait_for_selector('.page-title h1:text("Kitchen renovation")')
            page.wait_for_selector('[data-panel=favourites]', state='hidden')
            page.wait_for_timeout(300)
            again = sorted({a for a in asked if asked.count(a) > 1})
            assert again == [], f'asked more than once: {again}\nall: {asked}'
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
