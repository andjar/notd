// The git plugin in the browser: a History section under each page, with every
// saved version, a look at any of them, and a way back to it.

const states = new Map();

function stateFor(title) {
  if (!states.has(title)) {
    if (states.size >= 20) states.delete(states.keys().next().value);
    states.set(title, { versions: null, shown: null, error: '', open: false });
  }
  return states.get(title);
}

export function activate(notd) {
  notd.panels.register({
    id: 'history', slot: 'page.after', order: 50,
    when: (ctx) => !!ctx.page && !ctx.route?.journal,
    render: (el, ctx) => history(notd, el, ctx.page),
  });
  notd.commands.register({
    id: 'commit', title: 'Save a version now (git)',
    run: async () => {
      try {
        const r = await notd.api.post('git.commit');
        notd.notice(`Git: ${r.result || 'Saved.'}`);
        states.clear();
        notd.panels.refresh('page.after');
      } catch (e) {
        notd.notice(`Git: ${e.message}`, { error: true });
      }
    },
  });
}

function history(notd, el, page) {
  const { html, render } = notd.html;
  const s = stateFor(page.title);
  const draw = () => render(html`
    <details ?open=${s.open} @toggle=${(e) => { s.open = e.target.open; if (s.open && s.versions === null) load(); }}>
      <summary><h2>History</h2></summary>
      ${s.error ? html`<p class="git-error">${s.error}</p>` : ''}
      ${s.versions === null ? (s.open ? html`<p class="hint">Loading…</p>` : '') : s.versions.length === 0
        ? html`<p class="hint">No saved versions yet. Versions are saved a minute after you stop typing.</p>`
        : html`<ol class="git-versions">${s.versions.map((v) => html`<li>
            <button class=${s.shown?.commit === v.commit ? 'active' : ''} @click=${() => look(v.commit)}>
              ${new Date(v.time).toLocaleString()}</button></li>`)}</ol>`}
      ${s.shown ? html`<div class="git-version">
          <pre>${s.shown.markdown}</pre>
          <button class="git-restore" @click=${restore}>Restore this version</button>
        </div>` : ''}
    </details>`, el);
  async function load() {
    try { s.versions = await notd.api.get('git.history', { page: page.title }); s.error = ''; } catch (e) { s.error = e.message; s.versions = []; }
    draw();
  }
  async function look(commit) {
    try { s.shown = { commit, ...(await notd.api.get('git.version', { page: page.title, commit })) }; s.error = ''; } catch (e) { s.error = e.message; }
    draw();
  }
  async function restore() {
    if (!s.shown) return;
    try {
      await notd.api.post('git.restore', { page: page.title, commit: s.shown.commit });
      s.error = '';
      notd.notice(`Restored "${page.title}".`);
      notd.sync();
      notd.screen.reload();
    } catch (e) { s.error = e.message; draw(); }
  }
  draw();
}
