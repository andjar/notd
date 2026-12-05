// Typed dates for the date picker (client/lib/dates.js), from Sunday 29 November 2026.
import test from 'node:test';
import assert from 'node:assert/strict';
import { parseDate, addDays, dateValue } from '../../client/lib/dates.js';

const today = '2026-11-29';                       // a Sunday
const day = (s) => parseDate(s, today)?.day ?? null;

test('words and offsets', () => {
  assert.equal(day('today'), '2026-11-29');
  assert.equal(day('Tomorrow'), '2026-11-30');
  assert.equal(day('yesterday'), '2026-11-28');
  assert.equal(day('+3'), '2026-12-02');
  assert.equal(day('3d'), '2026-12-02');
  assert.equal(day('in 2 weeks'), '2026-12-13');
  assert.equal(day('+1m'), '2026-12-29');
  assert.equal(day('3'), null, 'a bare number is not a date');
});

test('weekdays: the coming one, today on that day, or a week later with next', () => {
  assert.equal(day('fri'), '2026-12-04');
  assert.equal(day('Friday'), '2026-12-04');
  assert.equal(day('sun'), '2026-11-29');
  assert.equal(day('mon'), '2026-11-30');
  assert.equal(day('next mon'), '2026-12-07');
  assert.equal(day('frog'), null);
});

test('written dates: day before month, month names, ISO', () => {
  assert.equal(day('12.12'), '2026-12-12');
  assert.equal(day('3/1'), '2026-01-03');
  assert.equal(day('24.12.27'), '2027-12-24');
  assert.equal(day('1.2.2028'), '2028-02-01');
  assert.equal(day('12 dec'), '2026-12-12');
  assert.equal(day('dec 12, 2027'), '2027-12-12');
  assert.equal(day('5. mai'), null, 'month names are English');
  assert.equal(day('2026-02-30'), null, 'no such day');
  assert.equal(day('2026-12-12'), '2026-12-12');
});

test('a time after the date, or alone for today', () => {
  assert.deepEqual(parseDate('fri 14:00', today), { day: '2026-12-04', time: '14:00' });
  assert.deepEqual(parseDate('12.12 9:30', today), { day: '2026-12-12', time: '09:30' });
  assert.deepEqual(parseDate('2026-12-12 08:05', today), { day: '2026-12-12', time: '08:05' });
  assert.deepEqual(parseDate('16:45', today), { day: '2026-11-29', time: '16:45' });
  assert.equal(parseDate('fri 25:00', today), null);
  assert.equal(dateValue({ day: '2026-12-04', time: null }), '2026-12-04');
  assert.equal(dateValue({ day: '2026-12-04', time: '14:00' }), '2026-12-04 14:00');
  assert.equal(addDays('2026-03-28', 1), '2026-03-29', 'across a clock change');
  assert.equal(addDays('2027-01-31', 1, 'm'), '2027-02-28', 'the last of a shorter month');
  assert.equal(day('next month'), null, 'month does not falsely match Monday');
});
