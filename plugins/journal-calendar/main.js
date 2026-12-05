// The month calendar in the left sidebar, as a plugin: a click on a day opens its
// journal page, a dot marks the days that have notes, and Today goes back to
// today. It uses only what any plugin has: a panel, api.journalDays and the core's
// cache and route helpers. To change it, copy this folder under another name and
// switch this one off; to do without it, switch it off.

import { html, render } from '../../client/lib/html.js';
import { cached } from '../../client/lib/cache.js';
import { pageLink, today } from '../../client/lib/route.js';

const ARROW = { '-1': 'm12 5-5 5 5 5', '1': 'm8 5 5 5-5 5' };

export function activate(notd) {
  let shown = null;            // the first day of the month on display
  let dots = new Set();
  let host = null;
  let selected = '';           // the day on screen, if a day is
  let routeTitle = null;
  const monthOf = (d) => today(d).slice(0, 7);

  async function load() {
    const month = monthOf(shown);
    let days = [];
    try { days = await cached(`journal-days:${month}`, () => notd.api.journalDays(month)); } catch { /* no dots, then */ }
    if (month !== monthOf(shown)) return;   // moved to another month meanwhile
    dots = new Set(days);
    draw();
  }

  function show(date) {
    shown = new Date(date.getFullYear(), date.getMonth(), 1);
    dots = new Set();
    draw();
    load();
  }

  function goToday() {
    show(new Date());
    notd.go(today());
  }

  function draw() {
    if (!host) return;
    const first = (shown.getDay() + 6) % 7; // Monday first
    const days = new Date(shown.getFullYear(), shown.getMonth() + 1, 0).getDate();
    const cells = [...Array(first).fill(null), ...Array.from({ length: days }, (_, i) => today(new Date(shown.getFullYear(), shown.getMonth(), i + 1)))];
    const now = today();
    const monthLabel = shown.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
    const weekdays = Array.from({ length: 7 }, (_, i) => new Date(2026, 10, 30 + i).toLocaleDateString(undefined, { weekday: 'narrow' }));
    const arrow = (delta, label) => html`<button type="button" class="icon" aria-label=${label} title=${label}
      @click=${() => show(new Date(shown.getFullYear(), shown.getMonth() + delta, 1))}>
      <svg viewBox="0 0 20 20" aria-hidden="true"><path d=${ARROW[delta]}/></svg></button>`;
    render(html`<section class="month-card" aria-label="Calendar">
      <div class="calendar-head">
        <span>${monthLabel}</span>
        <div class="calendar-nav">
          ${arrow(-1, 'Previous month')}
          <button type="button" class="calendar-today" @click=${goToday} ?disabled=${selected === now && monthOf(shown) === monthOf(new Date())}
            title="Today's journal">Today</button>
          ${arrow(1, 'Next month')}
        </div>
      </div>
      <div class="calendar" role="group" aria-label=${monthLabel}>
        ${weekdays.map((d) => html`<span class="dow" aria-hidden="true">${d}</span>`)}
        ${cells.map((d) => d === null ? html`<span aria-hidden="true"></span>` : html`<a href=${pageLink(d)} data-day=${d}
            aria-label=${new Date(d + 'T12:00').toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}
            aria-current=${d === selected ? 'date' : 'false'}
            class=${[d === now ? 'today' : '', d === selected ? 'selected' : '', dots.has(d) ? 'dot' : ''].join(' ')}>${Number(d.slice(8))}</a>`)}
      </div>
    </section>`, host);
  }

  notd.panels.register({
    id: 'month', slot: 'app.left', order: 9.5,   // under the links to Journals, All pages and the task lists
    render(el, ctx) {
      host = el;
      const t = ctx.route?.title ?? '';
      if (t !== routeTitle) {                 // a new page: show its month; otherwise keep the month browsed to
        routeTitle = t;
        selected = /^\d{4}-\d{2}-\d{2}$/.test(t) ? t : '';
        const base = selected ? new Date(selected + 'T00:00') : new Date();
        shown = new Date(base.getFullYear(), base.getMonth(), 1);
      }
      load();
    },
  });
}
