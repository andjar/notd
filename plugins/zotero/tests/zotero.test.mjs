import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addSyntax, toHtml } from '../../../client/lib/markdown.js';
import { LINK, FIELD, DOI, MARK, render, said, putIn } from '../main.js';
import { describe } from '../picker.js';

addSyntax({ name: 'zotero_link', pattern: LINK, render: render.link });
addSyntax({ name: 'zotero_field', pattern: FIELD, render: render.field });
addSyntax({ name: 'zotero_doi', pattern: DOI, render: render.doi });
addSyntax({ name: 'zotero_mark', pattern: MARK, render: render.mark });

test('a highlight\'s link to its page opens in Zotero, through a command, since zotero:// links are not kept', () => {
  const html = toHtml('{highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)');
  assert.match(html, /<a class="zotero-link" href="#" data-command="zotero.open" data-value="zotero:\/\/open-pdf\/library\/items\/PDF23456\?page=5&amp;annotation=ANN23451" title="Open in Zotero">p\. 5<\/a>/);
  assert.match(html, /^<p><span class="zotero-mark zotero-yellow" data-key="highlight" title="Highlighted in yellow in Zotero"/, 'the colour, as a dot in front');
  assert.doesNotMatch(html, /field-strip/, 'no card under it');
  assert.match(toHtml('{highlight:: teal}'), /class="field"/, 'a colour Zotero does not have is an ordinary field');
  assert.match(toHtml('[Local library](zotero://select/library/items/ABCD2345)'), /data-value="zotero:\/\/select\/library\/items\/ABCD2345" title="Open in Zotero">Local library<\/a>/, 'Logseq\'s links too');
  assert.match(toHtml('[web](https://example.org)'), /<a href="https:\/\/example.org" target="_blank"/, 'other links are left alone');
});

test('a reference\'s fields: {zotero::} opens the item, {doi::} is a link', () => {
  const html = toHtml('Cytokines\n{year:: 2021}\n{doi:: 10.3389/fimmu.2021.123}\n{zotero:: ABCD2345}');
  assert.match(html, /<span class="field zotero-ref" data-key="zotero"><span class="field-key">zotero<\/span> <a class="zotero-link" href="#" data-command="zotero.open-item" data-value="ABCD2345"/);
  assert.match(html, /<a href="https:\/\/doi.org\/10.3389\/fimmu.2021.123" target="_blank" rel="noopener noreferrer">10.3389\/fimmu.2021.123<\/a>/);
  assert.match(html, /<div class="field-strip">/, 'still in the quiet strip under the title');
  assert.doesNotMatch(toHtml('{zotero:: not-a-key}'), /zotero-ref/);
});

test('what citing said, and where the link goes', () => {
  assert.equal(said({ title: '@anes2021', created: true, added: 9, updated: 0, warnings: [] }), 'Made @anes2021 from Zotero');
  assert.equal(said({ title: '@anes2021', created: false, added: 1, updated: 2, warnings: [] }), '@anes2021: 1 new note, 2 changed from Zotero');
  assert.equal(said({ title: '@anes2021', created: false, added: 0, updated: 0, warnings: ['No highlights.'] }), '@anes2021 is up to date with Zotero; No highlights.');
  assert.deepEqual(putIn('As shown by', 11, '[[@a]]'), { text: 'As shown by [[@a]]', caret: 18 });
  assert.deepEqual(putIn('See () here', 5, '[[@a]]'), { text: 'See ([[@a]]) here', caret: 11 });
  assert.deepEqual(putIn('', 0, '[[@a]]'), { text: '[[@a]]', caret: 6 });
});

test('a result in the picker', () => {
  assert.deepEqual(describe({ title: 'Cytokines', creators: 'Ånes and Jarmund', year: '2021', publication: 'Frontiers', citekey: null, page: '@anes2021' }),
    { title: 'Cytokines', line: 'Ånes and Jarmund · 2021 · Frontiers', badge: '@anes2021' });
  assert.equal(describe({ title: 'P', creators: '', year: null, publication: '', citekey: 'smith2019', page: null }).badge, '@smith2019');
});
