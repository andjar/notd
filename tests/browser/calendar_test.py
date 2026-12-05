"""The calendar plugin: a block with {calendar:: ...} gets the calendar's events under
it; each shows on its journal day under "Calendar", with a "Meeting notes" button that
writes notes for it on that day from the template (and opens them when pressed again).
/Meeting notes for the meeting now puts them into a block, undoably. An .ics file picked
from the palette goes on the page Calendar, shown by month."""
import datetime
import json
import os
import socket
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request
from support import Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000e1'
SUB = '01900000-0000-7000-8000-0000000000e2'
TODAY = datetime.date.today()
DAY = TODAY.isoformat()


def ics(day, title):
    d = day.strftime('%Y%m%d')
    after = (day + datetime.timedelta(days=3)).strftime('%Y%m%d')
    return '\r\n'.join([
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'X-WR-CALNAME:Work',
        'BEGIN:VEVENT', 'UID:review@test', f'SUMMARY:{title}', f'DTSTART:{d}T000500', f'DTEND:{d}T235500',   # going on all day: "the meeting now"
        'LOCATION:Room 2', 'ORGANIZER;CN=Per Hansen:mailto:per@example.org', 'ATTENDEE;CN=Kari Nordmann:mailto:kari@example.org',
        'DESCRIPTION:Bring the numbers.', 'END:VEVENT',
        'BEGIN:VEVENT', 'UID:trip@test', 'SUMMARY:Trip', f'DTSTART;VALUE=DATE:{after}', 'END:VEVENT',
        'END:VCALENDAR', ''])


class Calendars:
    """The test calendar, served over HTTP by a second PHP server."""
    def __init__(self):
        self.dir = tempfile.mkdtemp(prefix='notd-ics-')
        with open(os.path.join(self.dir, 'work.ics'), 'w', newline='') as f:
            f.write(ics(TODAY, 'Budget review'))
        with socket.socket() as s:
            s.bind(('127.0.0.1', 0))
            self.port = s.getsockname()[1]
        self.url = f'http://127.0.0.1:{self.port}/work.ics'
        self.log = tempfile.TemporaryFile()
        self.proc = subprocess.Popen(['php', '-S', f'127.0.0.1:{self.port}', '-t', self.dir], stdout=self.log, stderr=subprocess.STDOUT)
        for _ in range(100):
            try:
                urllib.request.urlopen(self.url, timeout=1)
                return
            except Exception:
                time.sleep(0.05)
        raise RuntimeError('the calendar server did not start')

    def stop(self):
        self.proc.terminate()
        self.proc.wait()


def blocks_of(s, title):
    with urllib.request.urlopen(s.url + 'api/v1/page?title=' + urllib.parse.quote(title)) as r:
        return json.loads(r.read())['blocks']


CALENDAR_GROUP = """() => [...document.querySelectorAll('.journal-day:first-child .view section')]
  .filter((s) => s.querySelector('h4')?.textContent.startsWith('Calendar'))
  .flatMap((s) => [...s.querySelectorAll('.query-text')].map((t) => t.textContent))"""


@test
def meetings_show_on_their_day_and_meeting_notes_start_from_the_button():
    s, c = Server(env={'NOTD_RSS_ALLOW_PRIVATE': '1'}), Calendars()
    try:
        s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Work'},
              {'op': 'create', 'id': SUB, 'parent': PAGE, 'text': f'Work {{calendar:: {c.url}}} {{view:: group:event:day sort:event}}'})
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Work', errors)
            page.wait_for_selector(f'.block[data-id="{SUB}"] .query-text:has-text("Budget review")')     # read after the block was saved
            assert page.locator(f'.block[data-id="{SUB}"] .query-text:has-text("Trip")').count() == 1

            page.goto(s.url + '#/')
            page.wait_for_function(f'({CALENDAR_GROUP})().some((t) => t.includes("Budget review"))')
            button = page.locator('.journal-day:first-child .view .query-item:has-text("Budget review") .calendar-notes')
            assert button.inner_text() == 'Meeting notes'
            button.click()
            page.wait_for_function(f'location.hash.startsWith("#/page/{DAY}/")')
            page.wait_for_selector('.block a.block-ref:has-text("Budget review")')
            notes = [b for b in blocks_of(s, DAY) if b['text'].startswith('Meeting notes: ((')]
            assert len(notes) == 1, notes
            kids = [b['text'] for b in blocks_of(s, DAY) if b['parent'] == notes[0]['id']]
            assert kids == ['With Kari Nordmann, Per Hansen', ''], kids
            assert len(blocks_of(s, 'notd/templates/Meeting notes')) == 3, 'the template, made to be changed'
            page.wait_for_selector('[data-panel=status] :text("Made the template notd/templates/Meeting notes")')

            page.goto(s.url + '#/')                                    # pressed again: the same notes open
            page.locator('.journal-day:first-child .view .query-item:has-text("Budget review") .calendar-notes').click()
            page.wait_for_function(f'location.hash === "#/page/{DAY}/{notes[0]["id"]}"')
            assert len([b for b in blocks_of(s, DAY) if b['text'].startswith('Meeting notes: ((')]) == 1
            assert errors == [], errors
    finally:
        s.stop()
        c.stop()


@test
def meeting_notes_for_the_meeting_now_go_into_the_block_and_one_undo_takes_them_out():
    s, c = Server(env={'NOTD_RSS_ALLOW_PRIVATE': '1'}), Calendars()
    try:
        s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Work'},
              {'op': 'create', 'id': SUB, 'parent': PAGE, 'text': f'Work {{calendar:: {c.url}}}'})
        s.api('POST', 'calendar.refresh', {})
        with browser() as b:
            errors = []
            page = open_page(b, s.url + f'#/page/{DAY}', errors)
            page.wait_for_selector('.page-title')
            page.click('.add-block')
            page.keyboard.type('/meeting now')
            page.wait_for_selector('.menu:not([hidden]) li.active:has-text("Meeting notes for the meeting now")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.block a.block-ref:has-text("Budget review")')
            page.keyboard.type('Agreed on the numbers')                 # the caret is at {{cursor}}
            page.keyboard.press('Escape')
            texts = page.evaluate("[...document.querySelectorAll('#page .block > .row > .content')].map((c) => c.textContent)")
            assert texts[0].startswith('Meeting notes: Budget review'), texts
            assert texts[1:3] == ['With Kari Nordmann, Per Hansen', 'Agreed on the numbers'], texts
            page.keyboard.press('Control+z')
            page.keyboard.press('Control+z')
            page.wait_for_function("document.querySelectorAll('#page a.block-ref').length === 0")
            assert errors == [], errors
    finally:
        s.stop()
        c.stop()


@test
def an_ics_file_from_the_palette_goes_on_the_page_calendar_by_month():
    s = Server()
    try:
        path = os.path.join(tempfile.mkdtemp(prefix='notd-ics-'), 'invite.ics')
        with open(path, 'w', newline='') as f:
            f.write(ics(TODAY, 'Kickoff'))
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/', errors)
            page.wait_for_function('() => !!window.notd?.commands?.get?.("calendar.import")')   # plugins load after the page shows
            with page.expect_file_chooser() as chooser:
                page.evaluate("notd.commands.run('calendar.import')")
            chooser.value.set_files(path)
            page.wait_for_selector('[data-panel=status] :text("Work: 2 new events, on Calendar")')
            page.goto(s.url + '#/page/Calendar')
            page.wait_for_selector('.view section h4')                # by month
            assert page.locator('.view .query-text:has-text("Kickoff")').count() == 1
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
