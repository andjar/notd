// Pages inside pages. A title with slashes, such as "Projects/Alpha/Notes",
// puts the page under "Projects/Alpha", which is under "Projects". Above the
// title, the pages it is under lead up; under the page, the pages directly
// under it are listed (with a page that only has pages under it listed too,
// so every level can be reached; that list is a view, in client/layouts.js).

import { html, render } from '../lib/html.js';
import { pageLink } from '../lib/route.js';

const title = (ctx) => ctx.page?.title ?? ctx.route?.title ?? '';

/** Above the title of "A/B/C": links to A and A/B. */
export function parentsPanel() {
  return {
    id: 'parents', slot: 'page.header', order: 5,
    when: (ctx) => title(ctx).includes('/') && !title(ctx).toLowerCase().startsWith('notd/'),
    render(el, ctx) {
      const parts = title(ctx).split('/').filter(Boolean).slice(0, -1);
      if (!parts.length) { render('', el); return; }
      const links = parts.map((p, i) => html`<a href=${pageLink(parts.slice(0, i + 1).join('/'))}>${p}</a>`);
      render(html`<nav class="parents" aria-label="Pages this page is under">${links.map((a, i) => html`${i ? ' / ' : ''}${a}`)} /</nav>`, el);
    },
  };
}
