// The Outlook archive plugin, browser side. "Import an Outlook archive (.pst)"
// in the command palette picks the file, uploads it in pieces, and then has
// the server import it a few seconds at a time, saying how far it has got. An
// import that was interrupted (the window closed, the computer asleep) goes on
// when notd is opened again. Each folder of the archive is a page, "Outlook
// archive/Inbox", which shows its e-mails by month, newest first (a layout: the
// e-mails are the page's notes, shown another way; open one to see the rest).

const count = (n, one, many) => `${n.toLocaleString()} ${n === 1 ? one : many}`;

export function activate(notd) {
  let running = false;
  let activeId = null;
  let cancelled = false;

  const say = (text, opts = {}) => notd.notice(text, opts);

  async function cancelImport(id = activeId) {
    if (!id) { say('No Outlook archive import is running.'); return; }
    cancelled = true;
    try {
      await notd.api.post('pst.cancel', { id });
      say('Cancelled the Outlook archive import.');
    } catch (e) {
      say(`Could not cancel import: ${e.message}`, { error: true });
    }
  }

  notd.layouts.kind({ id: 'folder', match: (page) => page.title.startsWith('Outlook archive/') });
  notd.layouts.view({
    id: 'folder', on: 'pst.folder', place: 'body', order: 10,
    query: ({ page }) => `parent:${page.id} group:date:month sort:-date`,
    pageSize: 500,
    where: false,
    empty: 'No e-mails in this folder.',
  });

  /** Steps through an import until it is done. */
  async function run(status) {
    running = true;
    activeId = status.id;
    cancelled = false;
    try {
      while (!status.finished && !cancelled) {
        say(`Importing ${status.name}: ${status.done.toLocaleString()} of ${status.total.toLocaleString()} items`, {
          sticky: true,
          action: { label: 'Cancel', run: () => cancelImport(status.id) },
        });
        status = await notd.api.post('pst.step', { id: status.id });
        if (status.busy && !cancelled) await new Promise((r) => setTimeout(r, 2000));
        notd.sync();
      }
      if (cancelled) return;
      const left = Object.entries(status.left ?? {}).map(([kind, n]) => `${n.toLocaleString()} ${kind}`);
      const parts = [`Imported ${count(status.added, 'e-mail', 'e-mails')} from ${status.name}`];
      if (status.there) parts.push(`${status.there.toLocaleString()} were there already`);
      if (status.events) parts.push(count(status.events, 'calendar event', 'calendar events'));
      if (left.length) parts.push(`left out ${left.join(', ')}`);
      if (status.problems.length) parts.push(`${count(status.problems.length, 'problem', 'problems')}: ${status.problems.slice(-3).join('; ')}`);
      say(parts.join('; '), { error: status.problems.length > 0, sticky: true });
    } catch (e) {
      if (!cancelled) {
        say(`Importing ${status.name} stopped: ${e.message}. It goes on when notd is opened again.`, { error: true, sticky: true });
      }
    } finally {
      running = false;
      activeId = null;
    }
  }

  /** Uploads a file in pieces the server accepts, from where an earlier try stopped. */
  async function upload(file, piece) {
    const id = [...crypto.getRandomValues(new Uint8Array(8))].map((b) => b.toString(16).padStart(2, '0')).join('');
    for (let offset = 0; offset < file.size || offset === 0;) {
      say(`Uploading ${file.name}: ${Math.floor((offset / Math.max(1, file.size)) * 100)}%`, { sticky: true });
      const form = new FormData();
      form.append('id', id);
      form.append('offset', String(offset));
      form.append('piece', file.slice(offset, offset + piece), 'piece');
      offset = (await notd.api.post('pst.upload', form)).size;
      if (file.size === 0) break;
    }
    return id;
  }

  async function pick() {
    if (running) { say('An Outlook archive is being imported already.'); return; }
    const input = Object.assign(document.createElement('input'), { type: 'file', accept: '.pst' });
    input.addEventListener('change', async () => {
      const file = input.files[0];
      if (!file) return;
      running = true;
      try {
        const { piece } = await notd.api.get('pst.status');
        const id = await upload(file, piece);
        say(`Reading the folders of ${file.name}…`, { sticky: true });
        const status = await notd.api.post('pst.start', { id, name: file.name });
        running = false;
        await run(status);
      } catch (e) {
        running = false;
        say(`${file.name}: ${e.message}`, { error: true, sticky: true });
      }
    }, { once: true });
    input.click();
  }

  notd.commands.register({ id: 'import', title: 'Import an Outlook archive (.pst)', run: pick });
  notd.commands.register({ id: 'cancel', title: 'Cancel Outlook archive import', when: () => !!activeId, run: () => cancelImport() });

  // An import that did not finish goes on.
  notd.api.get('pst.status').then(({ imports }) => { if (imports[0] && !running) run(imports[0]); }).catch(() => {});
}
