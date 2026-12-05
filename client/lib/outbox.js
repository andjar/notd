// The outbox: operations waiting to reach the server, in order. Ported from notd 3.
//
// - Operations are sent in the order they were made, one request at a time.
// - The queue is kept in localStorage, so edits survive a reload, a crash or
//   being offline, and go out when the server can be reached again.
// - Every operation has an opId; the server skips ids it has seen, so sending
//   again after a lost response is safe.
// - Edits to the same block are folded together while they wait.
// - Network failures and 5xx answers are retried with a growing pause; nothing
//   is rolled back locally. A 4xx means the batch itself is wrong (a bug): it is
//   dropped and onRejected lets the app reload the page from the server.

const MAX_BATCH = 200;
const EDIT_DELAY_MS = 400;

export class Outbox {
  constructor({ send, onApplied = () => {}, onRejected = () => {}, onStatus = () => {}, onAuthExpired = () => {}, storage, key = 'notd.outbox' }) {
    this.send = send;               // async (ops) => response data; throws { status } on failure
    this.onApplied = onApplied;
    this.onRejected = onRejected;
    this.onStatus = onStatus;       // ('saved' | 'pending' | 'offline' | 'error', size)
    this.onAuthExpired = onAuthExpired;
    this.storage = storage === undefined ? (typeof localStorage === 'undefined' ? null : localStorage) : storage;
    this.baseKey = key;
    this.tabId = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`;
    this.key = this.storage ? `${key}.${this.tabId}` : key;
    this.queue = this.#loadAll();
    this.inFlight = null;
    this.timer = null;
    this.retryDelay = 0;
    this.waiters = [];
    this.status = null;
    if (this.queue.length) this.#persist();
    if (this.storage && typeof addEventListener === 'function') addEventListener('pagehide', (e) => e.persisted || this.release());
  }

  /** The page is going away (a reload, or the tab closed): the next page takes the queue over at once. */
  release() { try { this.storage?.removeItem(this.key + ':ts'); } catch { /* ignore */ } }

  #readKey(k) {
    try {
      const v = JSON.parse(this.storage?.getItem(k) ?? '[]');
      return Array.isArray(v) ? v : [];
    } catch { return []; }
  }

  /** Loads legacy shared key plus any orphaned tab queues without clobbering active sibling tabs. */
  #loadAll() {
    if (!this.storage) return [];
    const seen = new Set();
    const merged = [];
    const add = (list) => {
      for (const op of list) {
        if (op?.opId && seen.has(op.opId)) continue;
        if (op?.opId) seen.add(op.opId);
        merged.push(op);
      }
    };
    add(this.#readKey(this.baseKey));
    try { this.storage.removeItem(this.baseKey); } catch { /* ignore */ }
    if (typeof this.storage.length === 'number' && typeof this.storage.key === 'function') {
      const stale = [];
      for (let i = 0; i < this.storage.length; i++) {
        const k = this.storage.key(i);
        if (k && k.startsWith(this.baseKey + '.') && !k.endsWith(':ts') && k !== this.key) {
          const stamp = Number(this.storage.getItem(k + ':ts') ?? 0);
          if (!stamp || Date.now() - stamp > 60000) stale.push(k);
        }
      }
      for (const k of stale) {
        add(this.#readKey(k));
        try { this.storage.removeItem(k); this.storage.removeItem(k + ':ts'); } catch { /* ignore */ }
      }
    }
    return merged;
  }

  #persist() {
    try {
      const all = this.pending();
      if (all.length) {
        this.storage?.setItem(this.key, JSON.stringify(all));
        this.storage?.setItem(this.key + ':ts', String(Date.now()));
      } else {
        this.storage?.removeItem(this.key);
        this.storage?.removeItem(this.key + ':ts');
      }
    } catch (e) { console.warn('outbox: cannot keep the queue', e); }
  }

  get size() { return this.queue.length + (this.inFlight?.length ?? 0); }
  pending() { return [...(this.inFlight ?? []), ...this.queue]; }

  /** Is an unsent operation of one of these kinds waiting for block id? */
  hasPending(id, kinds) {
    return this.pending().some((op) => op.id === id && (!kinds || kinds.includes(op.op)));
  }

  enqueue(op) {
    if (op.op === 'edit') {
      for (let i = this.queue.length - 1; i >= 0; i--) {
        const q = this.queue[i];
        if (q.id !== op.id) continue;
        if (q.op === 'delete' || q._attempted) break; // never mutate an opId the server may already have applied
        if (q.op === 'create' || q.op === 'edit') {
          this.queue[i] = { ...q, text: op.text };
          this.#persist();
          this.#schedule(EDIT_DELAY_MS);
          return;
        }
      }
    }
    this.queue.push(op);
    this.#persist();
    this.#schedule(op.op === 'edit' ? EDIT_DELAY_MS : 0);
  }

  #schedule(delay) {
    this.#setStatus(this.retryDelay ? this.status : 'pending');
    if (this.inFlight || this.retryDelay) return;
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.#run(), delay);
  }

  #wire(ops) {
    return ops.map(({ _attempted, ...rest }) => rest);
  }

  async #run() {
    this.timer = null;
    if (this.inFlight) return;
    while (this.queue.length) {
      this.inFlight = this.queue.splice(0, MAX_BATCH);
      this.#persist();
      let data;
      try {
        data = await this.send(this.#wire(this.inFlight));
      } catch (e) {
        const s = e?.status ?? 0;
        if (s === 401) {
          this.queue.unshift(...this.inFlight.map((o) => ({ ...o, _attempted: true })));
          this.inFlight = null;
          this.#persist();
          this.#setStatus('error');
          const w = this.waiters;
          this.waiters = [];
          w.forEach((x) => x.reject(e));
          try { this.onAuthExpired(e); } catch (x) { console.error(x); }
          return;
        }
        if (s >= 400 && s < 500 && s !== 408 && s !== 429) {
          const sent = this.inFlight;
          this.inFlight = null;
          this.#persist();
          if (sent.length > 1) {
            // Isolate the single bad/conflicting op so unrelated edits in the batch are not lost.
            await this.#salvage(sent);
          } else {
            try { this.onRejected(e, sent); } catch (x) { console.error(x); }
          }
          continue;
        }
        this.queue.unshift(...this.inFlight.map((o) => ({ ...o, _attempted: true })));
        this.inFlight = null;
        this.#persist();
        this.#retryLater(s === 0 ? 'offline' : 'error', e);
        return;
      }
      const sent = this.inFlight;
      this.inFlight = null;
      this.retryDelay = 0;
      this.#persist();
      try { this.onApplied(data, sent); } catch (x) { console.error(x); }
    }
    this.#setStatus('saved');
    const w = this.waiters;
    this.waiters = [];
    w.forEach((x) => x.resolve());
  }

  async #salvage(ops) {
    for (let i = 0; i < ops.length; i++) {
      const op = ops[i];
      try {
        const data = await this.send(this.#wire([op]));
        try { this.onApplied(data, [op]); } catch (x) { console.error(x); }
      } catch (err) {
        const s = err?.status ?? 0;
        if (s >= 400 && s < 500 && s !== 408 && s !== 429 && s !== 401) {
          try { this.onRejected(err, [op]); } catch (x) { console.error(x); }
        } else {
          this.queue.unshift(...ops.slice(i).map((o) => ({ ...o, _attempted: true })));
          this.#persist();
          this.#retryLater(s === 0 ? 'offline' : 'error', err);
          return;
        }
      }
    }
  }

  #retryLater(status, error) {
    this.retryDelay = Math.min(this.retryDelay ? this.retryDelay * 2 : 1000, 30000);
    this.#setStatus(status);
    clearTimeout(this.timer);
    this.timer = setTimeout(() => { this.#run(); }, this.retryDelay);
    const w = this.waiters;
    this.waiters = [];
    w.forEach((x) => x.reject(error));
  }

  /** Sends waiting operations now instead of after the edit pause (a block was left). */
  flushSoon() {
    if (this.queue.length && !this.retryDelay) this.#schedule(0);
  }

  /** Try again now (the browser came back online). */
  retryNow() {
    if (!this.queue.length || this.inFlight) return;
    clearTimeout(this.timer);
    this.retryDelay = 0;
    this.#run();
  }

  /** Resolves once everything is confirmed; rejects if the server cannot be reached (the queue keeps trying). */
  flush() {
    if (!this.size) return Promise.resolve();
    const p = new Promise((resolve, reject) => this.waiters.push({ resolve, reject }));
    if (!this.inFlight) {
      clearTimeout(this.timer);
      this.retryDelay = 0;
      this.#run();
    }
    return p;
  }

  #setStatus(status) {
    if (status === this.status && status !== 'pending') return;
    this.status = status;
    try { this.onStatus(status, this.size); } catch { /* ignore */ }
  }
}
