"""The Outlook archive plugin in the browser: "Import an Outlook archive" picks
a .pst file, uploads it in pieces no larger than PHP takes, and imports it step
by step, saying how far it has got and what was left out. Each folder is a page
that shows its e-mails by month; each e-mail is in the journal on the day it
was sent, too."""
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
        page.fill('.menu.palette input', '>outlook archive')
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
            page.wait_for_selector(r'[data-panel=status] :text-matches("Imported 0 e-mails from dist-list.pst; \\d+ calendar events; left out 2 contacts")', timeout=30000)   # a weekly meeting since 2016
            assert len(uploads) == 2, uploads                       # 271 KB in pieces of 256 KB
            assert s.api('GET', 'pst.status')['imports'] == [], 'nothing left unfinished'
            assert errors == [], errors
    finally:
        s.stop()


@test
def enron_folders_are_pages_of_e_mails_by_month_and_each_is_on_its_day():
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
            page.goto(s.url + '#/page/Outlook%20archive%2Flokay-m%2FMLOKAY%20(Non-Privileged)%2FTW-Commercial%20Group')
            folder = '.page-views.body [data-view="pst.folder"]'
            page.wait_for_selector(f"{folder} section:has(h4:text('October 2001')) .query-text:has-text(\"Email: New OBA's\")")
            assert page.locator('.outline .block').count() == 0, 'shown by month, not as a tree'
            page.goto(s.url + '#/page/Outlook%20archive%2Flokay-m')
            page.wait_for_selector('[data-view=subpages] a:text("MLOKAY (Non-Privileged)")')
            page.goto(s.url + '#/page/2001-10-22')                                  # the day it was sent
            page.wait_for_selector("[data-view=dated] .query-text:has-text(\"Email: New OBA's\")")
            assert errors == [], errors
    finally:
        s.stop()


if __name__ == '__main__':
    run()
