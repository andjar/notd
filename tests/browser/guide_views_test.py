"""The examples of the guide's page "Views and layouts" do what it says. The
layout examples are taken from the page itself: its code blocks become a
plugin, so the page and notd cannot drift apart unnoticed."""
import datetime
import json
import os
import re
import tempfile

from support import ROOT, Server, browser, open_page, test, run

DOC = os.path.join(ROOT, 'docs', 'content', 'docs', 'guide', 'views.md')
U = lambda n: f'01900000-0000-7000-8000-{n:012x}'
ALPHA, CORR, KARI, BOOKS, READ, RECIPES, MONTH = (U(i) for i in range(0x100, 0x107))


def plugin_from_the_page():
    """The page's plugin.json and the layout examples, wrapped in activate(), as a plugin folder."""
    text = open(DOC, encoding='utf-8').read()
    part = text[text.index('## Layouts: what every page of a kind shows'):text.index('### Changing what notd itself shows')]
    blocks = re.findall(r'```(json|js)\n(.*?)```', part, re.S)
    assert blocks[0][0] == 'json' and 'activate' in blocks[1][1], 'the page starts the layouts with plugin.json and activate()'
    folder = tempfile.mkdtemp(prefix='notd-guide-plugins-')
    os.makedirs(os.path.join(folder, 'mine'))
    with open(os.path.join(folder, 'mine', 'plugin.json'), 'w') as f:
        f.write(blocks[0][1])
    with open(os.path.join(folder, 'mine', 'main.js'), 'w') as f:
        f.write('export function activate(notd) {\n' + '\n'.join(code for lang, code in blocks[2:] if lang == 'js') + '\n}\n')
    assert json.loads(blocks[0][1])['name'] == 'mine'
    return folder


def day(n):
    return (datetime.date.today() + datetime.timedelta(days=n)).isoformat()


def setup(s):
    month = day(0)[:7]
    s.api('POST', 'ops', {'ops': [
        {'op': 'create', 'kind': 'page', 'id': ALPHA, 'title': 'Projects/Alpha'},
        {'op': 'create', 'parent': ALPHA, 'text': f'Budget meeting with [[People/Kari]] #meeting {{date:: {day(4)} 10:00}}'},
        {'op': 'create', 'parent': ALPHA, 'text': f'Kick-off with [[People/Kari]] #meeting {{date:: {day(-20)} 09:00}}'},
        {'op': 'create', 'parent': ALPHA, 'text': f'TODO Send [[People/Kari]] the budget {{deadline:: {day(3)}}}'},
        {'op': 'create', 'parent': ALPHA, 'text': f'TODO Book the venue {{deadline:: {day(7)} 09:00}}'},
        {'op': 'create', 'parent': ALPHA, 'text': f'TODO Order the banners {{deadline:: {day(8)}}}'},
        {'op': 'create', 'parent': ALPHA, 'text': f'TODO Call the printer {{deadline:: {day(0)}}}'},
        {'op': 'create', 'id': CORR, 'parent': ALPHA, 'text': 'Correspondence {view:: group:from sort:-date}'},
        {'op': 'create', 'parent': CORR, 'text': f'Email: Budget #mail\n{{from:: kari@example.no}} {{date:: {day(-2)} 08:30}}'},
        {'op': 'create', 'parent': CORR, 'text': f'Email: Venue #mail\n{{from:: signe@example.no}} {{date:: {day(-1)} 13:05}}'},
        {'op': 'create', 'parent': CORR, 'text': f'Email: Re: Budget #mail\n{{from:: kari@example.no}} {{date:: {day(-1)} 09:00}}'},
        {'op': 'create', 'kind': 'page', 'id': KARI, 'title': 'People/Kari'},
        {'op': 'create', 'parent': KARI, 'text': 'Prefers mornings.'},
        {'op': 'create', 'kind': 'page', 'id': BOOKS, 'title': 'Books'},
        {'op': 'create', 'id': READ, 'parent': BOOKS, 'text': 'Reading {view:: group:finished:year sort:-finished}'},
        {'op': 'create', 'parent': READ, 'text': 'Piranesi {author:: Susanna Clarke} {finished:: 2026-03-14} {rating:: 5}'},
        {'op': 'create', 'parent': READ, 'text': 'The Dispossessed {author:: Ursula K. Le Guin} {finished:: 2025-11-02} {rating:: 4}'},
        {'op': 'create', 'parent': READ, 'text': 'Middlemarch {author:: George Eliot}'},
        {'op': 'create', 'parent': BOOKS, 'text': '{{query has:finished rating>=5 sort:-finished}}'},
        {'op': 'create', 'kind': 'page', 'id': RECIPES, 'title': 'Recipes'},
        {'op': 'create', 'parent': RECIPES, 'text': 'Lemon tart {course:: dessert}'},
        {'op': 'create', 'parent': RECIPES, 'text': 'Fish soup {course:: main}'},
        {'op': 'create', 'parent': RECIPES, 'text': 'Apple cake {course:: dessert}'},
        {'op': 'create', 'kind': 'page', 'id': MONTH, 'title': month},
        {'op': 'create', 'parent': MONTH, 'text': 'A month of moving house.'},
        {'op': 'create', 'parent': KARI, 'text': f'Dentist {{date:: {month}-01 14:00}}'},
        {'op': 'create', 'parent': KARI, 'text': f'DONE Hand in the report {{done:: {month}-02}}'},
    ]})
    return month


@test
def the_examples_on_the_views_and_layouts_page_work():
    s = Server(env={'NOTD_PLUGIN_DIRS': os.pathsep.join([os.path.join(ROOT, 'plugins'), plugin_from_the_page()])})
    try:
        month = setup(s)
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/', errors)
            text = lambda sel: page.inner_text(sel)

            page.wait_for_selector('[data-view="mine.ahead"] .query-item')          # the week ahead, on today
            ahead = text('[data-view="mine.ahead"]')
            assert 'Send' in ahead and 'Book the venue' in ahead, ahead
            assert 'Order the banners' not in ahead and 'Call the printer' not in ahead, ahead

            page.goto(s.url + '#/page/People%2FKari')                              # people pages that brief you
            page.wait_for_selector('[data-view="mine.meetings"] .query-item')
            assert 'Send' in text('[data-view="mine.tasks"]')
            meetings = text('[data-view="mine.meetings"]')
            assert meetings.index('Budget meeting') < meetings.index('Kick-off'), meetings

            page.goto(s.url + f'#/page/{day(4)}')                                   # one note, many places
            page.wait_for_selector('[data-view=dated] .query-text:has-text("Budget meeting")')

            page.goto(s.url + '#/page/Projects%2FAlpha')                            # correspondence by sender
            page.wait_for_selector(f'.block[data-id="{CORR}"] .query-item')
            corr = text(f'.block[data-id="{CORR}"]')
            assert corr.index('kari@example.no') < corr.index('Re: Budget') < corr.index('Email: Budget') < corr.index('signe@example.no'), corr

            page.goto(s.url + '#/page/Books')                                       # a reading log by year
            page.wait_for_selector(f'.block[data-id="{READ}"] .query-item')
            reading = text(f'.block[data-id="{READ}"]')
            assert reading.index('2026') < reading.index('2025') < reading.index('(no date)') < reading.index('Middlemarch'), reading
            page.wait_for_selector('.widget .query-text:has-text("Piranesi")')

            page.goto(s.url + '#/page/Recipes')                                     # a page shown another way
            page.wait_for_selector('[data-view="mine.courses"] .query-item')
            recipes = text('[data-view="mine.courses"]')
            assert recipes.index('dessert') < recipes.index('Apple cake') < recipes.index('Lemon tart') < recipes.index('main'), recipes
            assert 'course' not in recipes and page.locator('.outline:visible').count() == 0

            page.goto(s.url + f'#/page/{month}')                                    # a page for a month
            page.wait_for_selector('[data-view="mine.dated"] .query-item')
            dated = text('[data-view="mine.dated"]')
            assert 'notes dated this month' in dated and dated.index('Dentist') < dated.index('Hand in the report'), dated
            page.wait_for_selector('.block .content:text("A month of moving house.")')
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
