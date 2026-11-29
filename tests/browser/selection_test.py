"""Selecting several blocks: Escape leaves the block selected, Shift+arrows and
Shift+click grow the selection; Tab, Shift+Tab, Alt+Shift+arrows, Delete,
Ctrl+Enter, Alt+Shift+A and the block menu act on all of it, and one Ctrl+Z
undoes it. Copied blocks paste back as blocks, and so does a Markdown outline."""
import time

from support import Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000b1'
IDS = [f'01900000-0000-7000-8000-0000000000b{i}' for i in range(2, 8)]   # item 0 … item 5
KID = '01900000-0000-7000-8000-0000000000b9'

PASTE = """([text, json]) => {
  const data = new DataTransfer();
  data.setData('text/plain', text);
  if (json) data.setData('text/x-notd-blocks', json);
  return !document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));   // taken as blocks
}"""


def setup(s):
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Sel'},
          *[{'op': 'create', 'id': IDS[i], 'parent': PAGE, 'text': f'item {i}', 'sort': f'a{i}'} for i in range(6)],
          {'op': 'create', 'id': KID, 'parent': IDS[2], 'text': 'under item 2'})


def outline(s):
    """The page as (text, depth) in outline order."""
    blocks = s.api('GET', 'page?title=Sel')['blocks']
    depth = {PAGE: -1}
    out = []
    for b in blocks:
        depth[b['id']] = depth[b['parent']] + 1
        out.append((b['text'], depth[b['id']]))
    return out


def until(s, want):
    for _ in range(100):
        if outline(s) == want:
            return
        time.sleep(0.1)
    raise AssertionError(f'{outline(s)} is not {want}')


def selected(page):
    return page.evaluate("[...document.querySelectorAll('.block.selected')].map((e) => e.querySelector(':scope > .row .content').textContent)")


FLAT = [('item 0', 0), ('item 1', 0), ('item 2', 0), ('under item 2', 1), ('item 3', 0), ('item 4', 0), ('item 5', 0)]


@test
def blocks_are_selected_and_moved_together_with_one_undo():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Sel', errors)
            page.click(f'.block[data-id="{IDS[1]}"] .content')
            page.keyboard.press('Escape')                                         # left selected
            assert selected(page) == ['item 1']
            page.keyboard.press('Shift+ArrowDown')                                # with what is under it
            assert selected(page) == ['item 1', 'item 2', 'under item 2']
            page.keyboard.press('Shift+ArrowDown')
            assert selected(page) == ['item 1', 'item 2', 'under item 2', 'item 3']
            page.keyboard.press('Shift+ArrowUp')
            assert selected(page) == ['item 1', 'item 2', 'under item 2']
            page.keyboard.press('Tab')                                            # indented together, children with them
            until(s, [('item 0', 0), ('item 1', 1), ('item 2', 1), ('under item 2', 2), ('item 3', 0), ('item 4', 0), ('item 5', 0)])
            assert selected(page) == ['item 1', 'item 2', 'under item 2'], 'still selected'
            page.keyboard.press('Control+z')                                      # one undo for all of it
            until(s, FLAT)
            page.click(f'.block[data-id="{IDS[4]}"] .content')
            page.keyboard.press('Shift+ArrowUp')                                  # from the first line, the one above too
            assert selected(page) == ['item 3', 'item 4']
            page.keyboard.press('Alt+Shift+ArrowUp')
            until(s, [('item 0', 0), ('item 1', 0), ('item 3', 0), ('item 4', 0), ('item 2', 0), ('under item 2', 1), ('item 5', 0)])
            page.keyboard.press('Delete')
            until(s, [('item 0', 0), ('item 1', 0), ('item 2', 0), ('under item 2', 1), ('item 5', 0)])
            page.keyboard.press('Control+z')
            until(s, [('item 0', 0), ('item 1', 0), ('item 3', 0), ('item 4', 0), ('item 2', 0), ('under item 2', 1), ('item 5', 0)])
            assert errors == [], errors
    finally:
        s.stop()


@test
def commands_and_the_block_menu_act_on_the_selection():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Sel', errors)
            page.click(f'.block[data-id="{IDS[0]}"] .content')
            page.click(f'.block[data-id="{IDS[2]}"] > .row .content', modifiers=['Shift'])   # Shift+click: from the one being edited
            assert selected(page) == ['item 0', 'item 1', 'item 2', 'under item 2']
            page.keyboard.press('Control+Enter')                                  # each one a task
            until(s, [('TODO item 0', 0), ('TODO item 1', 0), ('TODO item 2', 0), ('TODO under item 2', 1), ('item 3', 0), ('item 4', 0), ('item 5', 0)])
            page.keyboard.press('Control+z')
            until(s, FLAT)
            page.keyboard.press('Alt+Shift+A')                                    # archived: the top ones; what is under them goes with them
            page.wait_for_selector('[data-panel=status] :text("Archived 3 notes")')
            page.wait_for_selector('.outline > .archived-line:text("3 archived")')
            assert selected(page) == []
            page.click('[data-panel=status] .notice-action:text("Undo")')
            page.wait_for_selector('.outline > .archived-line', state='detached')

            page.click(f'.block[data-id="{IDS[4]}"] .content')
            page.keyboard.press('Escape')
            page.keyboard.press('Shift+ArrowDown')
            page.click(f'.block[data-id="{IDS[5]}"] > .row > .bullet', button='right')   # the menu, for both
            page.click('.menu.block-menu li:has-text("Delete block")')
            until(s, FLAT[:5])
            page.keyboard.press('Escape')
            page.click(f'.block[data-id="{IDS[3]}"] .content')
            page.click('.page-title h1')                                          # a click elsewhere ends a selection
            assert selected(page) == []
            assert errors == [], errors
    finally:
        s.stop()


@test
def copied_blocks_and_markdown_outlines_paste_as_blocks():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Sel', errors)
            page.click(f'.block[data-id="{IDS[2]}"] .content')
            page.keyboard.press('Escape')
            copied = page.evaluate("""() => {
                const data = new DataTransfer();
                document.dispatchEvent(new ClipboardEvent('copy', { clipboardData: data, bubbles: true, cancelable: true }));
                return [data.getData('text/plain'), data.getData('text/x-notd-blocks')];
            }""")
            assert copied[0] == '- item 2\n  - under item 2', copied[0]
            page.click(f'.block[data-id="{IDS[5]}"] .content')
            page.keyboard.press('End')
            page.keyboard.press('Enter')                                          # a new empty block: the paste takes its place
            page.evaluate(PASTE, copied)
            page.keyboard.type(' (copy)')
            page.keyboard.press('Escape')
            until(s, FLAT + [('item 2', 0), ('under item 2 (copy)', 1)])
            page.click(f'.block[data-id="{IDS[0]}"] .content')                    # an outline from elsewhere, after a block with text
            page.evaluate(PASTE, ['* Plan\n\t* Book the venue\n* Budget', None])
            page.keyboard.press('Escape')
            until(s, [('item 0', 0), ('Plan', 0), ('Book the venue', 1), ('Budget', 0)] + FLAT[1:] + [('item 2', 0), ('under item 2 (copy)', 1)])
            page.click(f'.block[data-id="{IDS[1]}"] .content')
            assert page.evaluate(PASTE, ['just words\non two lines', None]) is False, 'plain text is left to the browser, typed in as before'
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
