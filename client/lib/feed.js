// Live updates: asks the server's change feed what changed since last time,
// every 10 seconds and whenever the tab comes back into view, and hands each
// change to whoever listens. Changes this device made come back too; merging
// them changes nothing.

import { api } from './api.js';

export class Feed {
  constructor({ onChanges, onReset = () => {}, interval = 10000 }) {
    this.onChanges = onChanges;
    this.onReset = onReset;
    this.interval = interval;
    this.since = null;
    this.timer = null;
    this.busy = false;
    this.again = false;
    this.abort = null;
  }

  async start() {
    if (this.abort) return;
    this.abort = new AbortController();
    const { signal } = this.abort;
    document.addEventListener('visibilitychange', () => { if (!document.hidden) this.poll(); }, { signal });
    addEventListener('focus', () => this.poll(), { signal });
    const first = await api.changes(Number.MAX_SAFE_INTEGER).catch(() => null);
    this.since = first?.next ?? null;       // if offline at start, initialize cursor on next poll (never replay from 0)
    this.#schedule();
  }

  stop() {
    clearTimeout(this.timer);
    this.timer = null;
    this.abort?.abort();
    this.abort = null;
  }

  #schedule() {
    clearTimeout(this.timer);
    if (!this.abort) return;
    this.timer = setTimeout(() => this.poll(), this.interval);
  }

  /** Fetches and delivers everything new now. */
  async poll() {
    if (this.busy) { this.again = true; return; }
    this.busy = true;
    try {
      if (this.since === null) {
        const first = await api.changes(Number.MAX_SAFE_INTEGER);
        this.since = first.next;
        this.onReset();
        return;
      }
      let more = true;
      while (more) {
        const r = await api.changes(this.since);
        if (r.reset) {
          this.since = r.next;
          this.onReset();
          return;
        }
        if (r.changes.length) this.onChanges(r.changes);
        this.since = r.next;
        more = r.more;
      }
    } catch (e) {
      if (e.code !== 'offline') console.warn('feed:', e.message);
    } finally {
      this.busy = false;
      if (this.again) {
        this.again = false;
        this.poll();
      } else {
        this.#schedule();
      }
    }
  }
}
