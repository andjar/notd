// Fields as text and the suggestions while typing them (client/lib/fields.js).
import test from 'node:test';
import assert from 'node:assert/strict';
import { getField, setField, isArchived, typedField, suggestKeys, suggestValues } from '../../client/lib/fields.js';

test('get, set and remove a field in the text', () => {
  assert.equal(getField('Pay {Deadline:: 2026-12-04} now', 'deadline'), '2026-12-04');
  assert.equal(setField('Pay', 'deadline', '2026-12-04'), 'Pay {deadline:: 2026-12-04}');
  assert.equal(setField('Pay {deadline:: 2026-12-04} now', 'deadline', '2026-12-05'), 'Pay {deadline:: 2026-12-05} now');
  assert.equal(setField('Email: X\n{from:: a}', 'archived', '2026-11-29'), 'Email: X {archived:: 2026-11-29}\n{from:: a}', 'on the first line');
  assert.equal(setField('Pay {deadline:: 2026-12-04} now', 'deadline', null), 'Pay now');
  assert.ok(isArchived('x {archived:: 2026-11-29}') && !isArchived('x'));
});

test('the field being typed: its key after {, its value after {key::', () => {
  assert.deepEqual(typedField('Pay {dead', 9), { part: 'key', start: 4, query: 'dead' });
  assert.deepEqual(typedField('{', 1), { part: 'key', start: 0, query: '' });
  assert.deepEqual(typedField('Pay {deadline:: fri', 19), { part: 'value', key: 'deadline', start: 16, query: 'fri' });
  assert.deepEqual(typedField('Pay {Status::op}', 15), { part: 'value', key: 'status', start: 13, query: 'op' });
  assert.equal(typedField('{{query tag:x', 13), null, 'a query is not a field');
  assert.equal(typedField('Pay {deadline:: 2026-12-04} now', 31), null, 'a finished field');
  assert.equal(typedField('a { b', 5), null);
});

const fields = [{ key: 'status', count: 9 }, { key: 'deadline', count: 7, kind: 'date' }, { key: 'date', count: 5, kind: 'date' }, { key: 'rating', count: 2 }];

test('keys: starting with what is typed, then containing it, then near misses', () => {
  assert.deepEqual(suggestKeys(fields, 'd').map((f) => f.key), ['deadline', 'date']);
  assert.deepEqual(suggestKeys(fields, 'at').map((f) => f.key), ['status', 'date', 'rating']);
  assert.deepEqual(suggestKeys(fields, 'deadlnie').map((f) => [f.key, f.near]), [['deadline', true]]);
  assert.deepEqual(suggestKeys(fields, 'rateing').map((f) => [f.key, f.near]), [['rating', true]]);
  assert.deepEqual(suggestKeys(fields, 'zzz'), []);
  assert.equal(suggestKeys(fields, '').length, 4, 'all, most used first');
});

test('values: starting with what is typed, then containing it; the one typed in full is not offered', () => {
  const values = [{ value: 'open', count: 5 }, { value: 'closed', count: 3 }, { value: 'reopened', count: 1 }];
  assert.deepEqual(suggestValues(values, 'op').map((v) => v.value), ['open', 'reopened']);
  assert.deepEqual(suggestValues(values, '').map((v) => v.value), ['open', 'closed', 'reopened']);
  assert.deepEqual(suggestValues(values, 'open').map((v) => v.value), ['reopened']);
});

test('fields inside code spans and fences are ignored by getField and setField', () => {
  assert.equal(getField('`{status:: fake}` real {status:: open}', 'status'), 'open');
  assert.equal(isArchived('`{archived:: 2026-11-29}`'), false);
  assert.equal(setField('`{a:: 1}` text', 'a', '2'), '`{a:: 1}` text {a:: 2}');
  assert.equal(getField('x {foo.bar:: ok}', 'foo.bar'), 'ok');
});
