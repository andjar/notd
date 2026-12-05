// Blocks as text, for copying and pasting several at once (ui/selection.js):
// a Markdown outline, "- " per block, two spaces per level, a block's further
// lines under it. Copied blocks also travel as JSON (BLOCKS_TYPE), which keeps
// them exactly; a pasted Markdown outline from elsewhere becomes blocks too.
// No DOM; tested in Node.

/** The clipboard type for blocks copied from notd: JSON, [{ text, children: [...] }]. */
export const BLOCKS_TYPE = 'text/x-notd-blocks';

/** The blocks with these ids and everything under them, as trees: [{ text, children }]. */
export function blockTrees(model, ids) {
  const tree = (id) => ({ text: model.get(id).text, children: model.children(id).map((c) => tree(c.id)) });
  return ids.filter((id) => model.has(id)).map(tree);
}

/** Trees as a Markdown outline. */
export function outlineText(trees, depth = 0) {
  const pad = '  '.repeat(depth);
  return trees.map((t) => {
    const [first, ...rest] = t.text.split('\n');
    return [`${pad}- ${first}`, ...rest.map((l) => `${pad}  ${l}`), ...(t.children.length ? [outlineText(t.children, depth + 1)] : [])].join('\n');
  }).join('\n');
}

/**
 * A Markdown outline (two or more lines, every block starting "- ", "* " or "+ ") as trees, or null for
 * text that is not one. Indentation sets the levels; a line that is not a bullet continues the block above.
 */
export function parseOutline(text) {
  const raw = text.replace(/\r\n?/g, '\n').replace(/\t/g, '  ').split('\n');
  while (raw.length && raw.at(-1).trim() === '') raw.pop();
  if (raw.length < 2 || !/^\s*[-*+] /.test(raw[0])) return null;
  const root = { children: [] };
  const stack = [{ indent: -1, node: root }];
  let last = null;
  let lastIndent = 0;
  let fence = null;
  for (const line of raw) {
    const m = fence === null ? line.match(/^(\s*)[-*+] (.*)$/) : null;
    if (!m) {
      if (!last) return null;
      const body = line.slice(Math.min(line.search(/\S|$/), lastIndent + 2));
      const fm = body.match(/^\s*(```|~~~)/);
      if (fm) fence = fence === null ? fm[1] : (fence === fm[1] ? null : fence);
      last.text += `\n${body}`;
      continue;
    }
    const indent = m[1].length;
    while (stack.at(-1).indent >= indent) stack.pop();
    last = { text: m[2], children: [] };
    lastIndent = indent;
    stack.at(-1).node.children.push(last);
    stack.push({ indent, node: last });
  }
  return root.children;
}
