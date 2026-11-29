"""Field suggestions while typing: after { the fields in use, with a near miss
for a typo and a new field; after {key:: the values it has had, or for a date
field what a typed date means, and the date picker. Picking a value in the
middle of a field changes the whole value."""
import datetime
import time

from support import Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000a1'
B = '01900000-0000-7000-8000-0000000000a3'
C = '01900000-0000-7000-8000-0000000000a4'


def setup(s):
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Work'},
          {'op': 'create', 'parent': PAGE, 'text': 'Report {status:: open} {deadline:: 2026-12-04}', 'sort': 'a0'},
          {'op': 'create', 'parent': PAGE, 'text': 'Budget {status:: open} {deadline:: 2026-12-10}', 'sort': 'a1'},
          {'op': 'create', 'parent': PAGE, 'text': 'Venue {status:: closed}', 'sort': 'a2'},
          {'op': 'create', 'id': B, 'parent': PAGE, 'text': 'New thing', 'sort': 'a3'},
          {'op': 'create', 'id': C, 'parent': PAGE, 'text': 'Item {status:: open}', 'sort': 'a4'})


def text_of(s, id):
    return next(b['text'] for b in s.api('GET', 'page?title=Work')['blocks'] if b['id'] == id)


def until(s, id, want):
    for _ in range(100):
        if text_of(s, id) == want:
            return
        time.sleep(0.1)
    raise AssertionError(f'{text_of(s, id)!r} is not {want!r}')


def coming(weekday):
    d = datetime.date.today()
    return (d + datetime.timedelta(days=(weekday - d.weekday()) % 7)).isoformat()


@test
def a_field_is_typed_with_suggestions():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            page.click(f'.block[data-id="{B}"] .content')
            page.keyboard.press('End')
            page.keyboard.type(' {deadlnie')                                       # a typo: did you mean deadline?
            page.wait_for_selector('.suggest:not([hidden]) li.active:has-text("deadline")')
            assert 'did you mean' in page.inner_text('.suggest li.active')
            assert page.locator('.suggest li:has-text("New field: deadlnie")').count() == 1
            page.keyboard.press('Enter')
            page.wait_for_selector('.suggest:not([hidden]) li.active:has-text("Today")')   # a date field: dates
            page.keyboard.type('fri')
            page.wait_for_selector(f'.suggest:not([hidden]) li.active:has-text("{coming(4)}")')
            page.keyboard.press('Enter')
            page.keyboard.type(' {st')                                             # values it has had, most used first
            page.wait_for_selector('.suggest:not([hidden]) li.active:has-text("status")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.suggest:not([hidden]) li:has-text("closed")')
            assert page.inner_text('.suggest li.active').startswith('open')
            page.keyboard.press('Enter')
            page.keyboard.type(' {mood')                                           # a new field
            page.wait_for_selector('.suggest:not([hidden]) li.active:has-text("New field: mood")')
            page.keyboard.press('Enter')
            page.keyboard.type('fine')
            page.keyboard.press('Escape')
            until(s, B, f'New thing {{deadline:: {coming(4)}}} {{status:: open}} {{mood:: fine}}')
            assert errors == [], errors
    finally:
        s.stop()


@test
def a_value_changed_in_the_middle_and_one_from_the_calendar():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            page.click(f'.block[data-id="{C}"] .content')
            page.keyboard.press('Home')
            for _ in range(len('Item {status:: o')):
                page.keyboard.press('ArrowRight')
            page.keyboard.press('Backspace')                                       # {status:: |pen}: the values again
            page.wait_for_selector('.suggest:not([hidden]) li:has-text("closed")')
            page.click('.suggest li:has-text("closed")')
            page.keyboard.press('End')
            page.keyboard.type(' {deadline:: ')
            page.wait_for_selector('.suggest:not([hidden]) li:has-text("Pick on a calendar")')
            page.click('.suggest li:has-text("Pick on a calendar")')
            page.wait_for_selector('.datepicker:has-text("Deadline")')
            page.click('.datepicker-quick button:text("Tomorrow")')
            page.wait_for_selector(f'.block.editing[data-id="{C}"]')                 # back to writing
            page.keyboard.press('Escape')
            tomorrow = (datetime.date.today() + datetime.timedelta(days=1)).isoformat()
            until(s, C, f'Item {{status:: closed}} {{deadline:: {tomorrow}}}')
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
