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
  const lines = text.replace(/\r\n?/g, '\n').replace(/\t/g, '  ').split('\n').filter((l, i, all) => l.trim() || i < all.length - 1);
  if (lines.length < 2 || !/^\s*[-*+] /.test(lines[0])) return null;
  const root = { children: [] };
  const stack = [{ indent: -1, node: root }];
  let last = null;
  for (const line of lines) {
    const m = line.match(/^(\s*)[-*+] (.*)$/);
    if (!m) {
      if (!last) return null;
      last.text += `\n${line.trim()}`;
      continue;
    }
    const indent = m[1].length;
    while (stack.at(-1).indent >= indent) stack.pop();
    last = { text: m[2], children: [] };
    stack.at(-1).node.children.push(last);
    stack.push({ indent, node: last });
  }
  return root.children;
}
