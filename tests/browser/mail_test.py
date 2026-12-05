"""The mail plugin in the browser: an .eml file dropped onto a block becomes an
e-mail note under that block; dropped a second time, nothing is added twice. An
Outlook .msg (what dragging a message out of Outlook for Windows gives) and a
raw message pasted into a block (Gmail's "Show original") are added the same
way. Dropped onto a note in a view (the page "Mail", by month), it goes under
that note."""
import base64
import os
from support import ROOT, Server, browser, open_page, test, run

PAGE = '01900000-0000-7000-8000-0000000000d1'
B1 = '01900000-0000-7000-8000-000000000d01'
FIXTURES = os.path.join(ROOT, 'plugins/mail/tests/fixtures')
EML = base64.b64encode(open(os.path.join(FIXTURES, 'mixed.eml'), 'rb').read()).decode()
MSG = base64.b64encode(open(os.path.join(FIXTURES, 'attachments.msg'), 'rb').read()).decode()
RAW = open(os.path.join(FIXTURES, 'plain.eml'), encoding='utf-8').read()

DROP = """([selector, b64, name = 'Biobank list.eml', type = 'message/rfc822']) => {
  const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
  const dt = new DataTransfer();
  dt.items.add(new File([bytes], name, { type }));
  const el = document.querySelector(selector);
  el.dispatchEvent(new DragEvent('dragover', { dataTransfer: dt, bubbles: true, cancelable: true }));
  el.dispatchEvent(new DragEvent('drop', { dataTransfer: dt, bubbles: true, cancelable: true }));
}"""


@test
def a_dropped_message_becomes_a_note_under_the_block_it_was_dropped_onto():
    s = Server()
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Biobank'},
          {'op': 'create', 'id': B1, 'parent': PAGE, 'text': 'The list from Signe:'})
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Biobank', errors)
            page.wait_for_selector(f'.block[data-id="{B1}"]')
            page.evaluate(DROP, [f'.block[data-id="{B1}"] .content', EML])
            page.wait_for_selector('[data-panel=status] [role=alert]:has-text("Added the e-mail “Biobank list” to Biobank")')
            assert 'not stored: tool.exe' in page.text_content('[data-panel=status]')
            page.wait_for_selector(f'.block[data-id="{B1}"] .block .content:has-text("Email: Biobank list")')
            blocks = s.api('GET', 'page?title=Biobank')['blocks']
            mail = blocks[1]
            assert mail['text'].startswith('Email: Biobank list #mail') and mail['collapsed'] and mail['parent'] == B1, mail
            assert any('[biobank list.pdf](file:' in b['text'] for b in blocks), blocks
            assert '((' not in blocks[0]['text'], 'no reference: it is under the block'

            page.evaluate(DROP, ['.page', EML])                       # onto the page, a second time
            page.wait_for_selector('[data-panel=status] [role=status]:has-text("is on Biobank already")')
            assert len(s.api('GET', 'page?title=Biobank')['blocks']) == len(blocks), 'nothing added twice'
            page.keyboard.press('Control+k')
            page.fill('.menu.palette input', '>e-mail')
            page.wait_for_selector('.menu.palette li:has-text("Add an e-mail (.eml or .msg file)")')
            assert errors == [], errors
    finally:
        s.stop()


PASTE = """([, text]) => {                 // to what has the focus, as a real paste
  const dt = new DataTransfer();
  dt.setData('text/plain', text);
  document.activeElement.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
}"""


@test
def an_outlook_message_and_a_pasted_raw_message_become_notes():
    s = Server()
    s.ops({'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Biobank'},
          {'op': 'create', 'id': B1, 'parent': PAGE, 'text': 'From Outlook:'})
    mails = lambda: [b for b in s.api('GET', 'page?title=Biobank')['blocks'] if b['text'].startswith('Email:')]
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Biobank', errors)
            page.wait_for_selector(f'.block[data-id="{B1}"]')
            page.evaluate(DROP, [f'.block[data-id="{B1}"] .content', MSG, 'attachmentFiles.msg', ''])   # Outlook gives no type
            page.wait_for_selector(f'.block[data-id="{B1}"] .block .content:has-text("Email: attachmentFiles")')
            assert any('![png.png](file:' in b['text'] for b in s.api('GET', 'page?title=Biobank')['blocks'])

            page.click(f'.block[data-id="{B1}"] .content', position={'x': 4, 'y': 8})   # on its text, not the reference; Gmail: Show original, Copy to clipboard
            page.keyboard.press('End')
            page.keyboard.type(' and Gmail: ')
            page.wait_for_selector(f'.block[data-id="{B1}"].editing')
            page.evaluate(PASTE, [f'.block[data-id="{B1}"] .content', RAW])
            page.wait_for_selector('[data-panel=status] [role=status]:has-text("Added the e-mail “Blabærsyltetøy for møte” to Biobank")')
            page.keyboard.press('Escape')
            page.wait_for_selector(f'.block[data-id="{B1}"] .block .content:has-text("Email: Blabærsyltetøy for møte")')
            text = page.text_content(f'.block[data-id="{B1}"] > .row .content')
            assert 'Delivered' not in text and 'Message-ID' not in text, text

            page.click(f'.block[data-id="{B1}"] .content', position={'x': 4, 'y': 8})   # ordinary text pastes as text
            page.keyboard.press('End')
            page.evaluate(PASTE, [f'.block[data-id="{B1}"] .content', 'From: me, about the list'])
            page.keyboard.press('Escape')
            assert len(mails()) == 2 and all(m['parent'] == B1 for m in mails()), mails()
            assert errors == [], errors
    finally:
        s.stop()


@test
def the_mail_page_shows_e_mails_by_month_and_takes_one_dropped_onto_a_note():
    s = Server()
    try:
        s.api('POST', 'ops', {'ops': [{'op': 'create', 'kind': 'page', 'id': PAGE, 'title': 'Mail'}]})
        with browser() as b:
            errors = []
            page = open_page(b, s.url + '#/page/Mail', errors)
            page.wait_for_selector('.page-title h1:text("Mail")')
            page.evaluate(DROP, ['.page', EML])                       # onto the page: at its end
            view = '.page-views.body [data-view="mail.box"]'
            page.wait_for_selector(f'{view} h4:text("November 2026")')
            row = f'{view} .query-item:has-text("Email: Biobank list")'
            page.wait_for_selector(row)
            node = page.get_attribute(row, 'data-node')
            page.evaluate(DROP, [f'{view} [data-node="{node}"] .query-text', MSG, 'attachmentFiles.msg', ''])   # onto a note in the view: under it
            page.wait_for_selector('[data-panel=status] [role=status]:has-text("Added the e-mail “attachmentFiles” to Mail")')
            blocks = s.api('GET', 'page?title=Mail')['blocks']
            first = next(b for b in blocks if b['text'].startswith('Email: Biobank list'))
            second = next(b for b in blocks if b['text'].startswith('Email: attachmentFiles'))
            assert first['parent'] == PAGE and second['parent'] == first['id'], (first, second)
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
