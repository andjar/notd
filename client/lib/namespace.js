// Pages inside pages: which titles sit directly under a title. Kept free of
// the page so it can be tested on its own.

/** The pages directly under `parent`, with how many there are under each in turn. */
export function childrenOf(parent, titles) {
  const baseParts = parent.split('/').filter(Boolean);
  const baseFold = baseParts.map((s) => s.toLowerCase());
  const found = new Map();                       // lower-case name -> { title, below }
  for (const t of titles) {
    const parts = t.split('/').filter(Boolean);
    if (parts.length <= baseParts.length) continue;
    if (!baseFold.every((p, i) => parts[i].toLowerCase() === p)) continue;
    const name = parts[baseParts.length];
    const key = name.toLowerCase();
    const entry = found.get(key) ?? { title: parent + '/' + name, below: 0 };
    if (parts.length > baseParts.length + 1) entry.below++;
    else entry.title = t;                        // the page's own spelling
    found.set(key, entry);
  }
  return [...found.values()].sort((a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base', numeric: true }));
}
