import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readCapture, firstUrl, captureUrl, bookmarklet, bookmarkletCode, localDay } from '../lib/capture.js';

test('a capture is read from the fragment; anything else is not a capture', () => {
  const c = readCapture(captureUrl('http://n/', { url: 'https://e.org/a?b=1&c=2', title: 'A & B', text: 'Line 1\nLine 2 + more', back: true, to: 'today' }).slice(9));
  assert.deepEqual(c, { url: 'https://e.org/a?b=1&c=2', title: 'A & B', text: 'Line 1\nLine 2 + more', back: true, to: 'today' });
  assert.deepEqual(readCapture('#/capture'), { url: '', title: '', text: '', back: false, to: null });
  assert.equal(readCapture('#/capture?to=elsewhere').to, null);
  for (const h of ['', '#/', '#/page/capture', '#/captured?x=1']) assert.equal(readCapture(h), null, h);
});

test('a phone\'s share sheet: the address in the text becomes the url; a text that only repeats the title goes', () => {
  const c = readCapture('#/capture?' + new URLSearchParams({ title: 'Peas', text: 'Look at this https://e.org/peas). Nice' }));
  assert.equal(c.url, 'https://e.org/peas');
  assert.equal(c.text, 'Look at this ). Nice');
  assert.equal(readCapture('#/capture?' + new URLSearchParams({ url: 'https://e.org', title: 'Peas', text: 'Peas' })).text, '');
  assert.equal(firstUrl('nothing here'), '');
  assert.equal(localDay(new Date(2026, 0, 5, 23, 59)), '2026-01-05');
});

/** Runs the bookmarklet as a browser would, on a page with this address, title, selection and width. */
function click(href, { width = 1200, popups = true, selection = ' Selected  text ' } = {}) {
  assert.ok(href.startsWith('javascript:'));
  const code = decodeURIComponent(href.slice('javascript:'.length));
  const opened = [];
  const location = { href: 'https://example.org/article?id=1#top' };
  const window = {
    innerWidth: width,
    getSelection: () => ({ toString: () => selection }),
    open: (u, name, features) => { opened.push({ u, name, features }); return popups ? {} : null; },
  };
  new Function('window', 'document', 'location', 'URLSearchParams', code)(window, { title: 'An "article" – ÆØÅ' }, location, URLSearchParams);
  return { opened, location };
}

test('the bookmarklet opens the capture in a small window, or in the tab on a phone or when windows are blocked', () => {
  const base = 'https://notd.example/sub/';
  assert.equal(bookmarkletCode(base).includes('%'), false, 'nothing a browser would percent-decode');
  const { opened, location } = click(bookmarklet(base));
  assert.equal(opened.length, 1);
  assert.equal(opened[0].name, 'notd-capture');
  assert.match(opened[0].features, /popup/);
  assert.ok(opened[0].u.startsWith(base + '#/capture?'));
  assert.deepEqual(readCapture(opened[0].u.slice(base.length)),
    { url: 'https://example.org/article?id=1#top', title: 'An "article" – ÆØÅ', text: 'Selected  text', back: false, to: null });
  assert.equal(location.href, 'https://example.org/article?id=1#top', 'the page stays');

  const phone = click(bookmarklet(base), { width: 400 });
  assert.equal(phone.opened.length, 0);
  assert.equal(readCapture(phone.location.href.slice(base.length)).back, true);
  const blocked = click(bookmarklet(base), { popups: false });
  assert.ok(blocked.location.href.startsWith(base + '#/capture?'));

  const long = click(bookmarklet(base), { selection: 'x'.repeat(9000) });
  assert.equal(readCapture(long.opened[0].u.slice(base.length)).text.length, 5000);
});
