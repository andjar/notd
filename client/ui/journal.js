// The journal: today's page first, then earlier days that have something
// written, loaded a few at a time as you scroll down. Every day is an ordinary
// page, edited in place.

import { api } from '../lib/api.js';
import { today, pageLink, dayLabel, dayWeekday } from '../lib/route.js';
import { PageScreen } from './page.js';
import { forgetNodes } from './text.js';
import { notice } from '../lib/notice.js';

const BATCH = 5;

export class JournalScreen {
  constructor(root) {
    this.root = root;
    this.days = [];
    this.oldest = null;
    this.done = false;
    this.loading = false;
    this.disposed = false;
  }

  async show() {
    forgetNodes();
    this.root.replaceChildren();
    const first = today();
    this.oldest = first;
    await this.#day(first, true);
    if (this.disposed) return;
    this.sentinel = document.createElement('div');
    this.sentinel.className = 'journal-more';
    this.root.append(this.sentinel);
    this.observer = new IntersectionObserver((entries) => { if (entries.some((e) => e.isIntersecting)) this.more(); }, { rootMargin: '600px' });
    this.observer.observe(this.sentinel);
  }

  /** Loads the next few earlier days. */
  async more() {
    if (this.loading || this.done || this.disposed) return;
    this.loading = true;
    try {
      const days = await api.journalDays({ before: this.oldest, limit: BATCH });
      if (this.disposed) return;
      for (const d of days) await this.#day(d, false);
      if (this.disposed) return;
      if (days.length) this.oldest = days.at(-1);
      if (days.length < BATCH) {
        this.done = true;
        this.observer?.disconnect();
        this.sentinel.textContent = this.days.length > 1 ? '' : 'Earlier days with notes will appear here.';
      }
    } catch (e) {
      if (!this.disposed) notice(`Could not load earlier days: ${e.message}`, { error: true });
    } finally {
      this.loading = false;
    }
  }

  async #day(title, isToday) {
    if (this.disposed) return; // the journal was left while days were loading
    const section = document.createElement('section');
    section.className = 'journal-day' + (isToday ? ' today' : '');
    section.dataset.day = title;
    if (!isToday) {
      const h = document.createElement('h2');
      const a = document.createElement('a');
      a.href = pageLink(title);
      a.textContent = dayLabel(title);
      h.append(a);
      const wd = dayWeekday(title);
      if (wd) {
        const sub = document.createElement('span');
        sub.className = 'day-sub';
        sub.textContent = wd;
        h.append(sub);
      }
      section.append(h);
    }
    const body = document.createElement('div');
    section.append(body);
    if (this.sentinel?.parentNode === this.root) this.root.insertBefore(section, this.sentinel); else this.root.append(section);
    const screen = new PageScreen(body, { announce: isToday, journal: true, onEdge: (dir) => this.#moveAcrossDays(screen, dir) });
    this.days.push(screen);
    await screen.show(title);
  }

  /** Moves the caret from the first/last block of one day to the adjacent day in the journal. */
  #moveAcrossDays(screen, dir) {
    const i = this.days.indexOf(screen);
    for (let j = i + dir; j >= 0 && j < this.days.length; j += dir) {
      const target = this.days[j];
      const vis = target.view?.visible() ?? [];
      if (!vis.length) continue;
      screen.editor?.finish();
      target.editor?.edit(dir > 0 ? vis[0].id : vis.at(-1).id, dir > 0 ? 'start' : 'end');
      return;
    }
  }

  dispose() {
    this.disposed = true;
    this.observer?.disconnect();
    for (const d of this.days) d.dispose();
    this.days = [];
  }
}
