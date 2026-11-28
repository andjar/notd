"""The Outlook archive plugin in the browser: "Import an Outlook archive" picks
a .pst file, uploads it in pieces no larger than PHP takes, and imports it step
by step, saying how far it has got and what was left out."""
import os
import tempfile
from support import ROOT, Server, browser, open_page, test, run

FIXTURES = os.path.join(ROOT, 'plugins/pst/tests/fixtures')


def small_uploads():
    """PHP settings that make the server take pieces of 256 KB, so even the small archive comes in two."""
    d = tempfile.mkdtemp(prefix='notd-ini-')
    with open(os.path.join(d, 'zz-notd-test.ini'), 'w') as f:
        f.write('upload_max_filesize = 320K\npost_max_size = 400K\n')
    return {'PHP_INI_SCAN_DIR': os.pathsep + d}           # a leading separator adds to PHP's own folder


def import_file(page, path):
    with page.expect_file_chooser() as chooser:
        page.keyboard.press('Control+k')
        page.fill('.menu.palette input', 'outlook archive')
        page.click('.menu.palette li:has-text("Import an Outlook archive (.pst)")')
    chooser.value.set_files(path)


@test
def an_archive_is_uploaded_in_pieces_and_imported():
    s = Server(env=small_uploads())
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url, errors)
            uploads = []
            page.on('request', lambda r: uploads.append(r.url) if r.url.endswith('pst.upload') else None)
            page.wait_for_selector('.page')
            import_file(page, os.path.join(FIXTURES, 'dist-list.pst'))
            page.wait_for_selector('[data-panel=status] :text("Imported 0 e-mails from dist-list.pst; left out 1 calendar items, 2 contacts")', timeout=30000)
            assert len(uploads) == 2, uploads                       # 271 KB in pieces of 256 KB
            assert s.api('GET', 'pst.status')['imports'] == [], 'nothing left unfinished'
            assert errors == [], errors
    finally:
        s.stop()


@test
def enron_emails_arrive_on_the_days_they_were_sent():
    enron = os.path.join(FIXTURES, 'enron.pst')
    if not os.path.exists(enron):
        print('  (enron.pst is not here: sh plugins/pst/tests/fetch-enron.sh)')
        return
    s = Server(env={'NOTD_TIMEZONE': 'America/Chicago'})
    try:
        with browser() as b:
            errors = []
            page = open_page(b, s.url, errors)
            page.wait_for_selector('.page')
            import_file(page, enron)
            page.wait_for_selector('[data-panel=status] :text("Imported 71 e-mails from enron.pst")', timeout=120000)
            day = s.api('GET', 'page?title=2001-10-22')['blocks']
            assert any(b['text'].startswith("Email: New OBA's #mail") for b in day), [b['text'][:40] for b in day]
            page.goto(s.url + '#/page/2001-10-22')
            page.wait_for_selector(".block .content:has-text(\"Email: New OBA's\")")
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
