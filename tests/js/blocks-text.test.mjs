// Blocks as a Markdown outline and back (client/lib/blocks-text.js).
import test from 'node:test';
import assert from 'node:assert/strict';
import { outlineText, parseOutline } from '../../client/lib/blocks-text.js';

const trees = [
  { text: 'Plan', children: [{ text: 'Book the venue\nby Friday', children: [] }, { text: 'TODO Order banners', children: [{ text: 'blue', children: [] }] }] },
  { text: 'Budget {status:: open}', children: [] },
];
const md = `- Plan
  - Book the venue
    by Friday
  - TODO Order banners
    - blue
- Budget {status:: open}`;

test('blocks as an outline, and back', () => {
  assert.equal(outlineText(trees), md);
  assert.deepEqual(parseOutline(md), trees);
});

test('outlines from elsewhere: tabs, * and + bullets, uneven indents', () => {
  assert.deepEqual(parseOutline('* a\n\t* b\n\t\t+ c\n* d\n'), [
    { text: 'a', children: [{ text: 'b', children: [{ text: 'c', children: [] }] }] }, { text: 'd', children: [] }]);
  assert.deepEqual(parseOutline('- a\n   - b\n - c'), [{ text: 'a', children: [{ text: 'b', children: [] }, { text: 'c', children: [] }] }]);
});

test('text that is not an outline', () => {
  assert.equal(parseOutline('- just one line'), null);
  assert.equal(parseOutline('Dear Kari,\n- a\n- b'), null);
  assert.equal(parseOutline('plain\ntext'), null);
});

test('code fences inside multiline blocks survive round-trip with indentation', () => {
  const code = [{ text: 'Example\n```js\n  if (a) {\n    - not a bullet\n  }\n```', children: [] }, { text: 'After', children: [] }];
  assert.deepEqual(parseOutline(outlineText(code)), code);
});
