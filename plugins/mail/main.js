// The mail plugin, browser side. An e-mail file dropped onto notd, pasted, or
// picked with /file or "Attach a file" is added as an e-mail note (instead of
// being stored as a file) under the note it was dropped onto or put into, or at
// the end of the page when dropped onto the page itself. That is an .eml
// (Gmail's "Download message", new Outlook, Thunderbird, Apple Mail) or an
// Outlook .msg (what Outlook for Windows gives when a message is dragged out of
// it). A raw message pasted into a block (Gmail's "Show original", then "Copy to
// clipboard") is added the same way. "Add an e-mail" in the command palette
// picks files and adds them to the page on screen. Each e-mail shows on the day
// it was sent, too: a journal day shows the notes dated that day.

import { looksLikeMail } from './lib/raw.js';

const MAIL_FILE = /\.(eml|msg)$/i;
const MAIL_TYPES = ['message/rfc822', 'application/vnd.ms-outlook'];

export function activate(notd) {
  // The page "Mail", where e-mails go that were not put anywhere (the command line): by month, newest first.
  notd.layouts.kind({ id: 'box', match: (page) => page.title === 'Mail' });
  notd.layouts.view({
    id: 'box', on: 'mail.box', place: 'body', order: 10,
    query: ({ page }) => `parent:${page.id} group:date:month sort:-date`,
    pageSize: 500,
    where: false,
  });
  const add = async (file, { block = null, page = null } = {}) => {
    const form = new FormData();
    form.append('file', file);
    if (block ?? page?.id) form.append('parent', block ?? page.id);
    const r = await notd.api.post('mail.add', form);
    const where = r.added ? `Added the e-mail “${r.subject}” to ${r.page}` : `The e-mail “${r.subject}” is on ${r.page} already`;
    notd.notice(r.warnings.length ? `${where}; not stored: ${r.warnings.join('; ')}` : where, { error: r.warnings.length > 0 });
    return '';                                          // it is a note of its own, under the one it was put into
  };
  notd.files.register({
    accept: (f) => MAIL_FILE.test(f.name) || MAIL_TYPES.includes(f.type),
    handle: add,
    acceptText: looksLikeMail,
    handleText: (text, ctx) => add(new File([text], 'pasted message.eml', { type: 'message/rfc822' }), ctx),
  });
  notd.commands.register({
    id: 'add', title: 'Add an e-mail (.eml or .msg file)',
    run(ctx) {
      const input = Object.assign(document.createElement('input'), { type: 'file', multiple: true, accept: `.eml,.msg,${MAIL_TYPES.join(',')}` });
      input.addEventListener('change', async () => {
        for (const f of input.files) await add(f, { page: ctx?.page }).catch((e) => notd.notice(`${f.name}: ${e.message}`, { error: true }));
        notd.sync();
      }, { once: true });
      input.click();
    },
  });

  // Reading-pane paste: "From:/Fra: ...\nSubject:/Emne: ...\n\nBody" pasted into an empty block
  // becomes clean {from:: ...} {subject:: ...} metadata + an indented body block, like Logseq.
  document.addEventListener('paste', (e) => {
    if (e.defaultPrevented) return;
    const content = e.target?.closest?.('.block.editing > .row > .content');
    if (!content || content.textContent.trim() !== '') return;
    const raw = (e.clipboardData?.getData('text/plain') ?? '').replace(/\r\n?/g, '\n');
    if (!raw || looksLikeMail(raw)) return;
    const sep = raw.indexOf('\n\n');
    if (sep < 0) return;
    const headLines = raw.slice(0, sep).split('\n');
    const body = raw.slice(sep + 2).trim();
    if (!body || headLines.length < 2 || headLines.length > 8) return;
    const hdr = {};
    for (const line of headLines) {
      const m = /^(From|Fra|Sender|Subject|Emne|Sent|Sendt|Date|Dato|To|Til):\s*(.+)$/i.exec(line.trim());
      if (!m) return;
      hdr[m[1].toLowerCase()] = m[2].trim().replace(/[{}]/g, '');
    }
    const from = hdr.from ?? hdr.fra ?? hdr.sender;
    const subject = hdr.subject ?? hdr.emne;
    if (!from || !subject) return;
    const blockEl = content.closest('.block');
    const ctx = notd.commands ? { id: blockEl?.dataset.id } : null;
    if (!ctx?.id) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    notd.commands.run('mail.paste-headers', { id: ctx.id, from, subject, body });
  }, true);

  notd.commands.register({
    id: 'paste-headers', title: 'Paste copied e-mail headers', slashOnly: true,
    run(ctx) {
      if (!ctx.outline || !ctx.id || !ctx.from) return;
      const meta = `{from:: ${ctx.from}} {subject:: ${ctx.subject}}`;
      if (ctx.editor?.editing === ctx.id) ctx.editor.finish();
      ctx.outline.edit(ctx.id, meta, { undoable: true });
      const quoted = ctx.body.split('\n').map((l) => `> ${l}`).join('\n');
      ctx.outline.create({ parent: ctx.outline.model.get(ctx.id)?.parent, after: ctx.id, text: quoted });
    },
  });
}
