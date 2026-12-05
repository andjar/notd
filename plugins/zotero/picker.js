// The Zotero picker: a search box under the caret (or in the middle of the
// window). Typing asks Zotero, through notd's server, for items whose title,
// creators or year match; arrow keys and Enter, or a click, pick one. Escape,
// or a click elsewhere, closes it. Resolves with the picked item, or null.

const el = (tag, props = {}, ...kids) => { const e = Object.assign(document.createElement(tag), props); e.append(...kids.filter(Boolean)); return e; };

let current = null;

/** A result as it is shown: title, then "Ånes and Jarmund · 2021 · Frontiers in Immunology", then where it is in notd. */
export function describe(item) {
  return {
    title: item.title,
    line: [item.creators, item.year, item.publication].filter(Boolean).join(' · '),
    badge: item.page ?? (item.citekey ? `@${item.citekey}` : ''),
  };
}

export function pickItem(notd, anchor) {
  current?.done(null);
  return new Promise((resolve) => {
    const input = el('input', { className: 'zotero-input', type: 'search', placeholder: 'Title, author or year', ariaLabel: 'Search Zotero' });
    const hint = el('p', { className: 'zotero-hint', ariaLive: 'polite', textContent: 'Search your Zotero library.' });
    const list = el('ul', { className: 'zotero-results', role: 'listbox', ariaLabel: 'Items in Zotero' });
    const box = el('div', { className: 'zotero-picker', role: 'dialog', ariaLabel: 'Cite from Zotero' },
      el('div', { className: 'zotero-title', textContent: 'Cite from Zotero' }), input, hint, list);
    let items = [];
    let chosen = 0;
    let asked = 0;
    let timer = null;

    const draw = () => {
      list.replaceChildren(...items.map((item, i) => {
        const d = describe(item);
        const li = el('li', { role: 'option', className: 'zotero-result', id: `zotero-result-${i}` },
          el('span', { className: 'zotero-result-title', textContent: d.title }),
          d.line ? el('span', { className: 'zotero-result-line', textContent: d.line }) : null,
          d.badge ? el('span', { className: 'zotero-result-badge', textContent: item.page ? `in notd: ${d.badge}` : d.badge }) : null);
        li.setAttribute('aria-selected', String(i === chosen));
        li.addEventListener('pointerdown', (e) => { e.preventDefault(); done(item); });
        li.addEventListener('pointermove', () => { if (chosen !== i) { chosen = i; draw(); } });
        return li;
      }));
      input.setAttribute('aria-activedescendant', items.length ? `zotero-result-${chosen}` : '');
      list.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
    };

    const search = async () => {
      timer = null;
      const q = input.value.trim();
      const n = ++asked;
      if (!q) { items = []; hint.textContent = 'Search your Zotero library.'; hint.classList.remove('bad'); draw(); return; }
      hint.textContent = 'Asking Zotero…';
      try {
        const r = await notd.api.get('zotero.search', { q });
        if (n !== asked || !box.isConnected) return;
        items = r.items;
        chosen = 0;
        hint.textContent = items.length ? '' : 'Nothing in Zotero matches.';
        hint.classList.remove('bad');
      } catch (e) {
        if (n !== asked || !box.isConnected) return;
        items = [];
        hint.textContent = e.message;
        hint.classList.add('bad');
      }
      draw();
    };

    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 250); });
    box.addEventListener('keydown', (e) => {
      if (e.isComposing) return;
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(null); }
      else if (e.key === 'ArrowDown' && items.length) { e.preventDefault(); chosen = (chosen + 1) % items.length; draw(); }
      else if (e.key === 'ArrowUp' && items.length) { e.preventDefault(); chosen = (chosen - 1 + items.length) % items.length; draw(); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        if (timer && input.value.trim()) { clearTimeout(timer); timer = null; search(); return; }     // Enter before the results came: ask now
        if (items[chosen]) done(items[chosen]);
      }
    });
    const outside = (e) => { if (!box.contains(e.target)) done(null); };

    function done(item) {
      if (!box.isConnected) return;
      clearTimeout(timer);
      box.remove();
      removeEventListener('pointerdown', outside, true);
      removeEventListener('hashchange', leave);
      current = null;
      resolve(item);
    }
    const leave = () => done(null);
    current = { done };
    document.body.append(box);
    place(box, anchor);
    addEventListener('pointerdown', outside, true);
    addEventListener('hashchange', leave);
    input.focus();
  });
}

/** Under the anchor (above it when there is no room below), or near the top of the window without one. */
function place(box, anchor) {
  const r = anchor?.getBoundingClientRect?.();
  const w = box.offsetWidth;
  if (!r) {
    box.style.left = `${Math.max(8, (innerWidth - w) / 2)}px`;
    box.style.top = `${Math.round(innerHeight * 0.18)}px`;
    return;
  }
  const room = 340;
  box.style.left = `${Math.max(8, Math.min(r.left, innerWidth - w - 8))}px`;
  box.style.top = `${r.bottom + 4 + room > innerHeight && r.top - room - 4 > 8 ? r.top - room - 4 : Math.max(8, Math.min(r.bottom + 4, innerHeight - room - 8))}px`;
}
