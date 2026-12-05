// Talking to the server: one function per kind of request. Errors come back as
// ApiError with the protocol's code, status and message.

export class ApiError extends Error {
  constructor(status, code, message) {
    super(message);
    this.status = status;
    this.code = code;
  }
}

const BASE = new URL('api/v1/', document.baseURI);
const ENDPOINT_RE = /^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)?$/;
const SAFE = new URLSearchParams(location.search).get('safe') === '1'; // no plugin code runs on the server either

async function call(method, name, { query, body, timeout = 30000 } = {}) {
  if (!ENDPOINT_RE.test(name)) throw new ApiError(400, 'bad_endpoint', `Invalid endpoint: ${name}`);
  const url = new URL(name, BASE);
  for (const [k, v] of Object.entries(query ?? {})) if (v !== undefined && v !== null) url.searchParams.set(k, v);
  let res;
  try {
    const signal = typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(timeout) : undefined;
    res = await fetch(url, {
      method,
      credentials: 'same-origin',
      signal,
      headers: { ...(body !== undefined && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}), ...(SAFE ? { 'X-Notd-Safe': '1' } : {}) },
      body: body instanceof FormData ? body : body !== undefined ? JSON.stringify(body) : undefined,
    });
  } catch (e) {
    throw new ApiError(0, 'offline', e?.name === 'TimeoutError' ? 'The server took too long to answer.' : 'The server cannot be reached.');
  }
  let data = null;
  if ((res.headers.get('content-type') || '').includes('json')) {
    try { data = await res.json(); } catch { throw new ApiError(res.status || 502, 'bad_json', 'The server returned unreadable JSON.'); }
  }
  if (!res.ok) throw new ApiError(res.status, data?.error?.code ?? 'http_' + res.status, data?.error?.message ?? res.statusText);
  return data;
}

export const api = {
  /** Any endpoint, such as a plugin's: api.get('git.history', { page }) and api.post('git.restore', { ... }). */
  get: (name, query) => call('GET', name, { query }),
  post: (name, body = {}) => call('POST', name, { body }),
  fileUrl: (id) => new URL('file?id=' + encodeURIComponent(id), BASE).href,
  async file(id) {
    const res = await fetch(new URL('file?id=' + encodeURIComponent(id), BASE), { credentials: 'same-origin' });
    if (!res.ok) throw new ApiError(res.status, 'http_' + res.status, res.statusText);
    return res;
  },
  ping: () => call('GET', 'ping'),
  login: (password) => call('POST', 'login', { body: { password } }),
  logout: () => call('POST', 'logout', { body: {} }),
  page: (title, block) => call('GET', 'page', { query: { title, block } }),   // block: the branch of a block on a big page
  pageById: (id) => call('GET', 'page', { query: { id } }),
  node: (id) => call('GET', 'node', { query: { id } }),
  backlinks: (id, tree = false) => call('GET', 'backlinks', { query: { id, ...(tree ? { tree: 1 } : {}) } }),
  pages: () => call('GET', 'pages'),
  fields: (key) => call('GET', 'fields', { query: { key } }),   // the fields in use, or the values of one
  journalDays: (q) => call('GET', 'journal-days', { query: typeof q === 'string' ? { month: q } : q }),
  search: (q, limit) => call('GET', 'search', { query: { q, limit } }),
  query: (q) => call('GET', 'query', { query: { q } }),
  changes: (since) => call('GET', 'changes', { query: { since } }),
  ops: (ops) => call('POST', 'ops', { body: { ops } }),
  plugins: () => call('GET', 'plugins'),
  setPlugin: (name, enabled) => call('POST', 'plugins', { body: { name, enabled } }),
  upload: (file) => { const f = new FormData(); f.append('file', file); return call('POST', 'files', { body: f }); },
};
