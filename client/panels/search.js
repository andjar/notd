// Slim search trigger in the top bar: opens the unified Ctrl/Cmd+K quick switcher & search modal.

import { html, render } from '../lib/html.js';
import { keyLabel } from '../lib/commands.js';

export function searchPanel({ open }) {
  return {
    id: 'search', slot: 'app.top', order: 10,
    render(el) {
      if (el.firstChild) return;
      render(html`<button type="button" class="search-trigger" @click=${() => open()} aria-label="Search or jump to page">
        <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5.5"/><path d="m13 13 4 4"/></svg>
        <span>Search or jump…</span>
        <kbd>${keyLabel('Mod+K')}</kbd>
      </button>`, el);
    },
  };
}
