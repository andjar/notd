"""The date picker: a click on a date opens it, typed dates and the month grid
set the field, /deadline makes a task with a deadline and goes on editing,
Escape changes nothing, No date takes the field away, and a date in a view is
changed on the server."""
import datetime
import time

from support import Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000f1'
TASK, PLAIN, MEET = (f'01900000-0000-7000-8000-0000000000f{i}' for i in (2, 3, 4))


def setup(s):
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Work'},
          {'op': 'create', 'id': TASK, 'parent': PAGE, 'text': 'TODO Send the report {deadline:: 2026-12-02 09:00}', 'sort': 'a0'},
          {'op': 'create', 'id': PLAIN, 'parent': PAGE, 'text': 'Book the venue', 'sort': 'a1'},
          {'op': 'create', 'id': MEET, 'parent': PAGE, 'text': 'Budget meeting {date:: 2026-12-03 10:00}', 'sort': 'a2'})


def text_of(s, id):
    return next(b['text'] for b in s.api('GET', 'page?title=Work')['blocks'] if b['id'] == id)


def until(s, id, want):
    for _ in range(100):
        if text_of(s, id) == want:
            return
        time.sleep(0.1)
    raise AssertionError(f'{text_of(s, id)!r} is not {want!r}')


def day(n):
    return (datetime.date.today() + datetime.timedelta(days=n)).isoformat()


@test
def a_date_is_changed_by_typing_or_with_the_month():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            chip = f'.block[data-id="{TASK}"] .field-date[data-key=deadline]'
            page.click(chip)                                                    # a click on the date: the picker, not editing
            page.wait_for_selector('.datepicker:has-text("Deadline")')
            assert page.locator('.block.editing').count() == 0
            assert page.inner_text('.datepicker-grid [aria-selected=true]') == '2'
            page.keyboard.type('12.12 14:30')
            page.wait_for_selector('.datepicker-hint:has-text("14:30")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.datepicker', state='detached')
            until(s, TASK, 'TODO Send the report {deadline:: 2026-12-12 14:30}')

            page.click(chip)                                                    # arrows in the month; the time is kept
            page.keyboard.press('ArrowDown')
            page.keyboard.press('ArrowRight')
            page.keyboard.press('ArrowDown')
            page.keyboard.press('Enter')
            until(s, TASK, 'TODO Send the report {deadline:: 2026-12-20 14:30}')

            page.click(chip)                                                    # Escape: nothing changes
            page.keyboard.type('nonsense')
            page.wait_for_selector('.datepicker-hint.bad')
            page.keyboard.press('Escape')
            page.wait_for_selector('.datepicker', state='detached')
            page.click(chip)
            page.click('.datepicker-quick button:text("No date")')               # No date: the field goes
            until(s, TASK, 'TODO Send the report')
            assert errors == [], errors
    finally:
        s.stop()


@test
def slash_deadline_makes_a_task_and_goes_on_editing():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            page.click(f'.block[data-id="{PLAIN}"] .content')
            page.keyboard.press('End')
            page.keyboard.type(' /deadl')
            page.wait_for_selector('.menu.slash li.active:has-text("Deadline…")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.datepicker:has-text("Deadline")')
            page.click('.datepicker-quick button:text("Tomorrow")')
            page.wait_for_selector(f'.block.editing[data-id="{PLAIN}"]')            # still editing, caret at the end
            page.keyboard.type(' first')
            page.keyboard.press('Escape')
            until(s, PLAIN, f'TODO Book the venue {{deadline:: {day(1)}}} first')

            box = page.locator(f'.block[data-id="{PLAIN}"] .content').bounding_box()        # Alt+Shift+D while editing
            page.mouse.click(box['x'] + box['width'] - 4, box['y'] + 8)                     # at the end, past the task's box
            page.wait_for_selector(f'.block.editing[data-id="{PLAIN}"]')
            page.keyboard.press('Alt+Shift+D')
            page.wait_for_selector('.datepicker:has-text("Deadline")')
            page.keyboard.type('+3')
            page.keyboard.press('Enter')
            page.keyboard.press('Escape')
            until(s, PLAIN, f'TODO Book the venue {{deadline:: {day(3)}}} first')
            assert errors == [], errors
    finally:
        s.stop()


@test
def a_date_shown_in_a_view_is_changed_on_the_server():
    s = Server()
    setup(s)
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/2026-12-03', errors)
            chip = f'[data-view=dated] li[data-node="{MEET}"] .field-date'
            page.click(chip)
            page.wait_for_selector('.datepicker:has-text("Date")')
            page.keyboard.type('2026-12-05 11:00')
            page.keyboard.press('Enter')
            until(s, MEET, 'Budget meeting {date:: 2026-12-05 11:00}')
            page.wait_for_selector(f'[data-view=dated] li[data-node="{MEET}"]', state='detached')   # no longer dated this day
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
