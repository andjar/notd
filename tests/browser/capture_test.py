"""The capture plugin: the bookmarklet (taken from notd's own "Capture bookmarklet" box) run
on a page of another site opens a small notd window with the page's address, title and the
selected text; Save puts it on the inbox page and closes the window. On a phone it opens in
the same tab and goes back to the page after saving, here to today's journal page."""
import json
import urllib.parse
from support import Server, browser, test, run

ARTICLE = 'https://example.org/peas?x=1'
HTML = ('<!doctype html><title>Sowing [peas] in November</title>'
        '<p id="lead">Peas can go in now, under glass. {status:: done}</p><p>Other text.</p>')
SELECT = """() => { const r = document.createRange(); r.selectNodeContents(document.getElementById('lead'));
  getSelection().removeAllRanges(); getSelection().addRange(r); }"""


def bookmarklet_code(s, b, errors):
    """The bookmarklet as notd offers it, decoded the way a browser runs it."""
    page = b.new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(s.url)
    page.wait_for_function('() => !!window.notd?.commands?.get?.("capture.bookmarklet")')
    page.evaluate("() => { notd.commands.run('capture.bookmarklet'); }")
    link = page.wait_for_selector('.capture-dialog a.capture-bookmarklet')
    href = link.get_attribute('href')
    assert href.startswith('javascript:'), href
    page.click('.capture-dialog button:has-text("Done")')
    assert page.query_selector('.capture-dialog') is None
    page.close()
    return urllib.parse.unquote(href[len('javascript:'):])


def inbox_texts(s, title):
    found = s.api('GET', 'page?title=' + urllib.parse.quote(title))
    return found['blocks']


@test
def the_bookmarklet_saves_a_page_to_the_inbox_and_closes_its_window():
    s = Server()
    try:
        with browser() as b:
            errors = []
            ctx = b.new_context(viewport={'width': 1280, 'height': 900}, bypass_csp=True)
            ctx.route('https://example.org/**', lambda r: r.fulfill(status=200, content_type='text/html', body=HTML))
            code = bookmarklet_code(s, ctx, errors)
            article = ctx.new_page()
            article.goto(ARTICLE)
            article.evaluate(SELECT)
            with ctx.expect_page() as info:
                article.evaluate(code)
            popup = info.value
            popup.on('pageerror', lambda e: errors.append(str(e)))
            popup.wait_for_selector('.capture-dialog')
            assert popup.input_value('.capture-dialog input[name=title]') == 'Sowing [peas] in November'
            assert popup.input_value('.capture-dialog textarea[name=text]').startswith('Peas can go in now')
            assert '#/capture' not in popup.url, 'a reload does not ask again'
            popup.fill('.capture-dialog textarea[name=note]', 'TODO sow them #garden')
            popup.click('.capture-dialog .capture-to label:has-text("Inbox")')
            with popup.expect_event('close', timeout=5000):
                popup.keyboard.press('Control+Enter')
            blocks = inbox_texts(s, 'Inbox')
            top = [x for x in blocks if x['parent'] == x['page']]
            assert len(top) == 1, blocks
            assert top[0]['text'].startswith('[Sowing (peas) in November](https://example.org/peas?x=1) {captured:: '), top[0]['text']
            assert top[0]['text'].endswith('\nTODO sow them #garden'), top[0]['text']
            quote = [x for x in blocks if x['parent'] == top[0]['id']]
            assert quote[0]['text'] == '> Peas can go in now, under glass. (status:: done)', quote
            assert errors == [], errors
    finally:
        s.stop()


@test
def on_a_phone_it_opens_in_the_tab_and_goes_back_after_saving():
    s = Server()
    try:
        with browser() as b:
            errors = []
            ctx = b.new_context(viewport={'width': 390, 'height': 800}, bypass_csp=True)
            ctx.route('https://example.org/**', lambda r: r.fulfill(status=200, content_type='text/html', body=HTML))
            code = bookmarklet_code(s, ctx, errors)
            page = ctx.new_page()
            page.on('pageerror', lambda e: errors.append(str(e)))
            page.goto(ARTICLE)
            page.evaluate(code)
            page.wait_for_selector('.capture-dialog')
            page.click('.capture-dialog .capture-to label:has-text("Today")')
            page.click('.capture-dialog button:has-text("Save")')
            page.wait_for_url(ARTICLE, timeout=5000)
            today = page.evaluate("""() => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; }""")
            blocks = inbox_texts(s, today)
            assert any(x['text'].startswith('[Sowing (peas) in November]') for x in blocks), blocks

            # The choice is remembered, and Cancel saves nothing and goes back too.
            page.evaluate(code)
            page.wait_for_selector('.capture-dialog .capture-to label.on:has-text("Today")')
            page.click('.capture-dialog button:has-text("Cancel")')
            page.wait_for_url(ARTICLE, timeout=5000)
            assert len(inbox_texts(s, today)) == len(blocks)
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
