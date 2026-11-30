// The date picker: a small calendar that opens under a date being set or shown.
// Type a date ("fri", "tomorrow", "+3", "12.12", "fri 14:00"; lib/dates.js),
// pick one of Today, Tomorrow or Next week, or move through the month with the
// arrow keys (Page Up and Page Down change the month) and press Enter. Escape,
// or a click elsewhere, closes it without a change. A time already on the date
// is kept unless a new one is typed.
//
// askDate(ctx, key) is what commands use: it opens the picker for the field
// `key` of the note ctx.id ({deadline:: …}) and writes the answer into the note.

import { parseDate, dateValue, isoDay, addDays, dayDate } from '../lib/dates.js';
import { getField, setField } from '../lib/fields.js';
import { today, dayLabel } from '../lib/route.js';
import { notice } from '../lib/notice.js';

let current = null;   // the picker on screen: { el, done }

const el = (tag, props = {}, ...kids) => { const e = Object.assign(document.createElement(tag), props); e.append(...kids.filter(Boolean)); return e; };

/** Opens the picker under anchor. Resolves with the new value, '' for "No date", or undefined when closed. */
export function pickDate(anchor, { value = null, title = 'Date' } = {}) {
  current?.done(undefined);
  return new Promise((resolve) => {
    const now = today();
    const time = value?.slice(11, 16) || null;
    let cursor = value && /^\d{4}-\d{2}-\d{2}/.test(value) ? value.slice(0, 10) : now;
    const box = el('div', { className: 'datepicker', role: 'dialog', ariaLabel: title });
    const input = el('input', { className: 'datepicker-input', type: 'text', placeholder: 'fri, tomorrow, +3, 12.12, fri 14:00', ariaLabel: `${title}: type a date` });
    const hint = el('p', { className: 'datepicker-hint', ariaLive: 'polite' });
    const month = el('span', { className: 'datepicker-month' });
    const grid = el('div', { className: 'datepicker-grid', role: 'grid' });
    const quick = (label, day) => el('button', { type: 'button', textContent: label, onclick: () => done(dateValue({ day, time })) });
    box.append(
      el('div', { className: 'datepicker-title', textContent: title }), input, hint,
      el('div', { className: 'datepicker-quick' }, quick('Today', now), quick('Tomorrow', addDays(now, 1)),
        quick('Next week', addDays(now, ((8 - dayDate(now).getDay()) % 7) || 7)),
        value ? el('button', { type: 'button', textContent: 'No date', onclick: () => done('') }) : null),
      el('div', { className: 'datepicker-head' },
        el('button', { type: 'button', className: 'icon', ariaLabel: 'Previous month', textContent: '‹', onclick: () => move(addDays(cursor, -1, 'm'), false) }),
        month,
        el('button', { type: 'button', className: 'icon', ariaLabel: 'Next month', textContent: '›', onclick: () => move(addDays(cursor, 1, 'm'), false) })),
      grid);

    function draw(focus) {
      const first = dayDate(cursor.slice(0, 8) + '01');
      month.textContent = first.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
      const start = addDays(isoDay(first), -((first.getDay() + 6) % 7));       // weeks start on Monday
      const headRow = el('div', { role: 'row', style: 'display:contents' },
        ...[...Array(7)].map((_, i) => el('span', { className: 'datepicker-wd', role: 'columnheader', textContent: dayDate(addDays('2026-11-30', i)).toLocaleDateString(undefined, { weekday: 'narrow' }) })));
      const rows = [...Array(6)].map((_, w) => el('div', { role: 'row', style: 'display:contents' },
        ...[...Array(7)].map((__, d) => {
          const day = addDays(start, w * 7 + d);
          const b = el('button', { type: 'button', role: 'gridcell', textContent: String(Number(day.slice(8))), tabIndex: day === cursor ? 0 : -1, ariaLabel: dayLabel(day) });
          b.dataset.day = day;
          b.classList.toggle('other', day.slice(0, 7) !== cursor.slice(0, 7));
          b.classList.toggle('today', day === now);
          b.classList.toggle('chosen', day === value?.slice(0, 10));
          b.setAttribute('aria-selected', String(day === cursor));
          b.onclick = () => done(dateValue({ day, time }));
          return b;
        })));
      grid.replaceChildren(headRow, ...rows);
      if (focus) grid.querySelector(`[data-day="${cursor}"]`)?.focus();
      if (!input.value.trim()) hint.textContent = dayLabel(cursor) + (time ? ` ${time}` : '');
    }
    const move = (day, focus = true) => { cursor = day; draw(focus); };

    input.addEventListener('input', () => {
      const p = parseDate(input.value, now);
      hint.textContent = !input.value.trim() ? dayLabel(cursor) : p ? `${dayLabel(p.day)}${p.time ? ` ${p.time}` : ''}` : 'Not a date I know';
      hint.classList.toggle('bad', !!input.value.trim() && !p);
      if (p) { cursor = p.day; draw(false); }
    });
    box.addEventListener('keydown', (e) => {
      if (e.isComposing) return;
      if (e.key === 'Escape') { e.preventDefault(); return done(undefined, true); }
      if (e.key === 'Tab') {
        const focusable = [...box.querySelectorAll('input, button:not([tabindex="-1"])')].filter((el) => !el.disabled && el.offsetParent !== null);
        if (focusable.length) {
          const i = focusable.indexOf(document.activeElement);
          const next = focusable[(i + (e.shiftKey ? -1 : 1) + focusable.length) % focusable.length];
          e.preventDefault();
          next.focus();
        }
        return;
      }
      const onDay = e.target.dataset?.day;
      if (e.target === input) {
        if (e.key === 'Enter') {
          e.preventDefault();
          const p = input.value.trim() ? parseDate(input.value, now) : { day: cursor, time };
          if (p) done(dateValue({ day: p.day, time: p.time ?? time }), true);
        } else if (e.key === 'ArrowDown') { e.preventDefault(); draw(true); }
        return;
      }
      if (!onDay) return;
      const step = { ArrowLeft: [-1], ArrowRight: [1], ArrowUp: [-7], ArrowDown: [7], PageUp: [-1, 'm'], PageDown: [1, 'm'] }[e.key];
      if (step) { e.preventDefault(); move(addDays(cursor, ...step)); }
    });
    const outside = (e) => { if (!box.contains(e.target)) done(undefined, false); };

    function done(result, restoreFocus = true) {
      if (!box.isConnected) return;
      box.remove();
      removeEventListener('pointerdown', outside, true);
      removeEventListener('hashchange', closeOnLeave);
      current = null;
      if (restoreFocus && anchor?.isConnected && typeof anchor.focus === 'function') anchor.focus({ preventScroll: true });
      resolve({ value: result, restoreFocus });
    }
    const closeOnLeave = () => done(undefined, false);
    current = { el: box, done };
    document.body.append(box);
    draw(false);
    place(box, anchor);
    addEventListener('pointerdown', outside, true);
    addEventListener('hashchange', closeOnLeave);
    input.focus();
  });
}

/** Under the anchor, or above it when there is no room below; always inside the window. */
function place(box, anchor) {
  const r = anchor?.getBoundingClientRect?.() ?? { left: innerWidth / 2 - 140, bottom: innerHeight / 3, top: innerHeight / 3 };
  const h = box.offsetHeight;
  const w = box.offsetWidth;
  box.style.left = `${Math.max(8, Math.min(r.left, innerWidth - w - 8))}px`;
  box.style.top = `${Math.max(8, r.bottom + 4 + h > innerHeight && r.top - h - 4 > 8 ? r.top - h - 4 : Math.min(r.bottom + 4, innerHeight - h - 8))}px`;
}

/**
 * Asks for the date in the field `key` of the note ctx.id and writes it into the note (through the
 * editor or the outline, undoable; for a note in a view, on the server), with `also` applied to the
 * text too when a date was picked. A block being edited is edited again afterwards, caret at the end.
 */
export async function askDate(ctx, key, { title = key[0].toUpperCase() + key.slice(1), also = (t) => t } = {}) {
  const n = ctx.outline?.model.get(ctx.id);
  if (!n) return;
  const editing = ctx.editor && ctx.editor.editing === ctx.id;
  const anchor = ctx.element?.isConnected ? ctx.element : ctx.editor?.view?.contentOf(ctx.id) ?? null;
  const { value: picked, restoreFocus } = await pickDate(anchor, { value: getField(n.text, key), title });
  const text = ctx.outline.model.get(ctx.id)?.text;
  if (picked !== undefined && text !== undefined) {
    const next = setField(also(text), key, picked === '' ? null : picked);
    try {
      if (ctx.editor?.editing === ctx.id) ctx.editor.replaceText(ctx.id, next);
      else await ctx.outline.edit(ctx.id, next, { undoable: true });
    } catch (e) {
      notice(`Could not save date: ${e.message}`, { error: true });
    }
  }
  if (editing && restoreFocus && ctx.editor?.view?.root?.isConnected) ctx.editor.edit(ctx.id, 'end');
}
