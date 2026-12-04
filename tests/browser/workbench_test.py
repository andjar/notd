"""End-to-end tests for the workbench upgrade: tree-aware backlinks, ancestor query
inheritance, property strips, unified Ctrl+K switcher, Right Sidebar, All Pages,
and outliner editing ergonomics."""
from support import Server, browser, open_page, test, run

P_DISP = '01900000-0000-7000-8000-0000000000a1'
P_PRERISK = '01900000-0000-7000-8000-0000000000a2'
P_CONF = '01900000-0000-7000-8000-0000000000a3'
B_DISP = '01900000-0000-7000-8000-0000000000b1'
B_EMAIL = '01900000-0000-7000-8000-0000000000b2'
B_PRERISK = '01900000-0000-7000-8000-0000000000b3'
B_TASK = '01900000-0000-7000-8000-0000000000b4'


def setup(s):
    d1 = s.api('GET', 'page?title=2026-11-20')['page']['id']
    d2 = s.api('GET', 'page?title=2026-12-03')['page']['id']
    s.ops(
        {'op': 'create', 'kind': 'page', 'id': P_DISP, 'title': 'Disputas'},
        {'op': 'create', 'kind': 'page', 'id': P_PRERISK, 'title': 'PRERISK'},
        {'op': 'create', 'kind': 'page', 'id': P_CONF, 'title': 'Prosjekter/Konferanser/2026/ISIR'},
        {'op': 'create', 'id': B_DISP, 'parent': d2, 'text': '[[Disputas]]'},
        {'op': 'create', 'id': B_EMAIL, 'parent': B_DISP, 'text': 'Email from committee about March 5'},
        {'op': 'create', 'parent': d1, 'text': 'Earlier note on [[Disputas]]'},
        {'op': 'create', 'id': B_PRERISK, 'parent': d2, 'text': '[[PRERISK]]'},
        {'op': 'create', 'id': B_TASK, 'parent': B_PRERISK, 'text': 'TODO Screening {priority:: high}'},
        {'op': 'create', 'parent': P_PRERISK, 'text': '{{query links:PRERISK task:open}}'},
    )


@test
def tree_backlinks_filter_and_ancestor_query_inheritance():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Disputas', errors)
            page.wait_for_selector('[data-view=backlinks] .ref-tree .query-text')
            headings = page.locator('[data-view=backlinks] section h4 a').all_inner_texts()
            assert headings == ['2026-12-03', '2026-11-20'], headings
            assert 'Email from committee about March 5' in page.inner_text('[data-view=backlinks] .ref-tree')
            page.fill('[data-view=backlinks] .ref-filter', 'committee')
            assert page.locator('[data-view=backlinks] section:not([hidden])').count() == 1
            page.evaluate("location.hash = '#/page/PRERISK'")
            page.wait_for_selector('.query .query-text')
            assert 'Screening' in page.inner_text('.query')
            assert errors == [], errors
    finally:
        s.stop()


@test
def unified_switcher_right_sidebar_and_all_pages():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/2026-12-03', errors)
            page.wait_for_selector('.page-ref')
            # Shift+Click opens Disputas in Right Sidebar
            page.locator('.page-ref:text-is("Disputas")').click(modifiers=['Shift'])
            page.wait_for_selector('.rs-card-title:text-is("Disputas")')
            assert not page.locator('#app').evaluate("el => el.classList.contains('no-right')")
            # Unified Ctrl+K fuzzy matches nested namespace
            page.keyboard.press('Control+k')
            page.wait_for_selector('.menu.palette:not([hidden]) input')
            page.keyboard.type('konf isir')
            page.wait_for_selector('.menu.palette li:has-text("ISIR")')
            page.keyboard.press('Enter')
            page.wait_for_function("document.title.includes('ISIR')")
            # Back button navigates back
            page.click('[data-nav="back"]')
            page.wait_for_function("document.title.includes('2026-12-03')")
            # All pages plugin works
            page.click('a:has-text("All pages")')
            page.wait_for_selector('.allpages-table')
            assert 'Disputas' in page.inner_text('.allpages-table')
            assert errors == [], errors
    finally:
        s.stop()


@test
def formatting_shortcuts_enter_outdent_and_property_strip():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Disputas', errors)
            page.wait_for_selector('.add-block')
            page.click('.add-block')
            page.keyboard.type('hello')
            page.keyboard.press('Control+a')
            page.keyboard.press('Control+b')
            page.keyboard.press('End')
            page.keyboard.press('Enter')
            page.keyboard.press('Tab')
            page.keyboard.type('nested')
            page.keyboard.press('Enter')
            page.keyboard.press('Enter')  # empty indented block outdents
            page.keyboard.type('DONE Finished {done:: 2026-12-03 10:00}')
            page.keyboard.press('Escape')
            page.wait_for_selector('[data-panel=status] span:text("Saved")')
            blocks = s.api('GET', 'page?title=Disputas')['blocks']
            assert [x['text'] for x in blocks] == ['**hello**', 'nested', 'DONE Finished {done:: 2026-12-03 10:00}'], blocks
            assert blocks[2]['parent'] == P_DISP, 'Enter on empty indented block outdented to page root'
            assert page.locator('.field-strip').count() >= 1
            # Clicking start of a TODO block places caret right before text, not before TODO
            page.evaluate("location.hash = '#/page/2026-12-03'")
            tcontent = page.locator(f'.block[data-id="{B_TASK}"] .content')
            tcontent.wait_for()
            kw = page.locator(f'.block[data-id="{B_TASK}"] .task-keyword').bounding_box()
            page.mouse.click(kw['x'] + kw['width'] + 4, kw['y'] + kw['height'] / 2)
            page.keyboard.type('Quick ')
            page.keyboard.press('End')
            page.keyboard.press('Enter')  # creates empty sibling block
            # Click outside to blur: empty newly created block auto-cleans
            page.click('.page-title h1')
            page.wait_for_selector('[data-panel=status] span:text("Saved")')
            day_blocks = s.api('GET', 'page?title=2026-12-03')['blocks']
            assert any(x['text'].startswith('TODO Quick Screening') for x in day_blocks), day_blocks
            assert not any(x['text'] == '' for x in day_blocks), ('empty orphan block stayed:', day_blocks)
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
