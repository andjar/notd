"""The Zotero plugin, against a stand-in for Zotero's local API: /Zotero opens the
picker, typing searches the library, Enter cites the item as [[@citekey]] and
makes its page (fields, abstract, Zotero notes, highlights linking to their place
in the PDF); a click on such a link asks the server to open it in Zotero; when
Zotero is not running, the picker says what to do."""
import os
import socket
import subprocess
import tempfile
import time
import urllib.request

from support import Server, browser, open_page, test, run, ROOT

PAGE = '01900000-0000-7000-8000-0000000000d1'
NOTE = '01900000-0000-7000-8000-0000000000d2'


class FakeZotero:
    """plugins/zotero/tests/fake-zotero.php under a second PHP server, where Zotero would listen."""
    def __init__(self):
        with socket.socket() as s:
            s.bind(('127.0.0.1', 0))
            self.port = s.getsockname()[1]
        self.url = f'http://127.0.0.1:{self.port}'
        self.log = tempfile.TemporaryFile()
        self.proc = subprocess.Popen(['php', '-S', f'127.0.0.1:{self.port}', 'fake-zotero.php'], cwd=os.path.join(ROOT, 'plugins/zotero/tests'),
                                     stdout=self.log, stderr=subprocess.STDOUT)
        for _ in range(100):
            try:
                urllib.request.urlopen(self.url + '/api/users/0/items/top', timeout=1)
                return
            except Exception:
                time.sleep(0.05)
        raise RuntimeError('the stand-in for Zotero did not start')

    def stop(self):
        self.proc.terminate()
        self.proc.wait()


def text_of(s, id):
    return s.api('GET', f'node?id={id}')['node']['text']


def until(fn, what):
    for _ in range(100):
        if fn():
            return
        time.sleep(0.1)
    raise AssertionError(what)


@test
def an_item_is_cited_from_the_picker_and_gets_its_page():
    z = FakeZotero()
    s = Server(env={'NOTD_ZOTERO_URL': z.url})
    try:
        s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Reading'},
              {'op': 'create', 'id': NOTE, 'parent': PAGE, 'text': 'Cytokines matter, as shown by'})
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Reading', errors)
            page.click(f'.block[data-id="{NOTE}"] .content')
            page.keyboard.press('End')
            page.keyboard.type(' /zoter')
            page.wait_for_selector('.menu.slash li.active:has-text("Cite from Zotero")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.zotero-picker input:focus')
            page.keyboard.type('cytokines')
            page.wait_for_selector('.zotero-result[aria-selected="true"]:has-text("Cytokines in preeclampsia")')
            assert page.locator('.zotero-result').nth(1).inner_text().startswith('Placentas'), 'the note in the search is left out'
            assert 'Ånes and Jarmund · 2021 · Frontiers in Immunology' in page.locator('.zotero-result').first.inner_text()
            page.screenshot(path=os.path.join(tempfile.gettempdir(), 'zotero-picker.png'))
            page.keyboard.press('Enter')
            page.wait_for_selector('[data-panel=status] :text("Made @anes2021 from Zotero")')
            until(lambda: text_of(s, NOTE) == 'Cytokines matter, as shown by [[@anes2021]]', text_of(s, NOTE))
            page.wait_for_selector(f'.block.editing[data-id="{NOTE}"]')            # still writing, after the link
            page.keyboard.type('.')
            page.keyboard.press('Escape')
            until(lambda: text_of(s, NOTE) == 'Cytokines matter, as shown by [[@anes2021]].', text_of(s, NOTE))

            page.click(f'.block[data-id="{NOTE}"] a.page-ref:text("@anes2021")')
            page.wait_for_selector('.block .content:has-text("Cytokines in preeclampsia: a {review}")')
            assert page.locator('.field-strip .zotero-link:text("Open in Zotero")').count() == 1
            assert page.locator('.field-strip a[href="https://doi.org/10.3389/fimmu.2021.123"]').count() == 1
            assert page.locator('.block .content:has-text("Abstract")').count() == 1
            assert not page.locator('.block .content:has-text("Preeclampsia is a")').first.is_visible(), 'the abstract starts folded'
            page.wait_for_selector('.content a.zotero-link:text("p. 5")')
            assert page.locator('.content a.page-ref:text("Kari Ånes")').count() == 1, 'authors are links'
            page.screenshot(path=os.path.join(tempfile.gettempdir(), 'zotero-page.png'), full_page=True)

            with page.expect_response('**/api/v1/zotero.open') as r:
                page.click('.content a.zotero-link:text("p. 5")')
            assert r.value.json()['url'] == 'zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451', r.value.json()
            page.wait_for_timeout(300)
            assert [e for e in errors if 'zotero://' not in e] == [], errors     # no Zotero here: the browser's own attempt may complain
    finally:
        s.stop()
        z.stop()


@test
def the_picker_says_what_to_do_when_zotero_does_not_answer():
    z = FakeZotero()
    s = Server(env={'NOTD_ZOTERO_URL': z.url})
    z.stop()
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url, errors)
            page.wait_for_function('() => !!window.notd?.commands')
            page.wait_for_selector('.add-block')                                 # today's journal is on screen
            page.keyboard.press('Control+Shift+P')                              # from the command palette
            page.keyboard.type('Cite from Zot')
            page.wait_for_selector('.menu li:has-text("Cite from Zotero")')
            page.keyboard.press('Enter')
            page.wait_for_selector('.zotero-picker input:focus')
            page.keyboard.type('anything')
            page.wait_for_selector('.zotero-hint.bad:has-text("Is it open on this computer")')
            page.keyboard.press('Escape')
            assert page.locator('.zotero-picker').count() == 0
            assert [e for e in errors if '503' not in e] == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
