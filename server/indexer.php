<?php
// The indexer: reads fields, links, tags, references and embeds out of a node's
// text into the fields and links tables. The text stays the truth; reindex()
// rebuilds everything from it.
//
//   {key::value}          a field (key in lower case); tags and alias hold lists: {tags:: a, [[b c]]}
//   [[Page]]              a link to a page, by title
//   #tag  #[[two words]]  a tag, which is also a link to the page of that name
//   ((id))                a reference to a block
//   {{embed ((id))}}      an embedded block; {{embed [[Page]]}} an embedded page
//   ![name](file:id)      a stored file, shown or linked (also [name](file:id))
//
// Nothing inside `code` or ``` fenced code ``` counts. A block under an archived
// one ({archived:: 2026-11-29}) gets its archived field too, so queries, linked
// references and journal days can leave the whole branch out.

declare(strict_types=1);

/** SQL: the node n is not archived (with a block above it, or itself). */
const NOT_ARCHIVED = "NOT EXISTS (SELECT 1 FROM fields a WHERE a.node_id = n.id AND a.key = 'archived')";

const LIST_FIELDS = ['tags', 'alias'];
const UUID_RE = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

/** @return array{fields: list<array{0: string, 1: string}>, links: list<array{0: string, 1: string}>} */
function parse_text(string $text): array
{
    $text = preg_replace(['/^(```|~~~)[^\n]*\n.*?(^\1[ \t]*\r?$|\z)/ms', '/(`+)(?!`).*?(?<!`)\1(?!`)/s'], ' ', $text) ?? $text;
    $fields = [];
    $links = [];
    $add = function (string $kind, string $target) use (&$links): void {
        $target = in_array($kind, ['ref', 'embed-block', 'file'], true) ? strtolower($target) : title_key($target);
        if ($target !== '') {
            $links[$kind . "\0" . $target] = [$kind === 'embed-block' ? 'embed' : $kind, $target];
        }
    };

    preg_match_all('/\{([A-Za-z0-9_.-]+)::([^}\n]*)\}/u', $text, $m, PREG_SET_ORDER);
    foreach ($m as [, $key, $value]) {
        $key = strtolower($key);
        $values = in_array($key, LIST_FIELDS, true) ? split_list($value) : [trim($value)];
        foreach ($values as $v) {
            if ($v === '') {
                continue;
            }
            $fields[] = [$key, $v];
            if ($key === 'tags') {
                $add('tag', $v);
            }
        }
    }
    $text = preg_replace('/\{(?:tags|alias)::[^}\n]*\}/iu', ' ', $text) ?? $text; // their items are not also links
    preg_match_all('/\{\{embed\s+\(\((' . UUID_RE . ')\)\)\s*\}\}/i', $text, $m);
    foreach ($m[1] as $id) {
        $add('embed-block', $id);
    }
    preg_match_all('/\{\{embed\s+\[\[([^\]\n]+)\]\]\s*\}\}/iu', $text, $m);
    foreach ($m[1] as $title) {
        $add('embed', $title);
    }
    $text = preg_replace('/\{\{embed\s[^}]*\}\}/iu', ' ', $text) ?? $text;
    $tagText = preg_replace('/\b(?:https?:\/\/|www\.)\S+/i', ' ', $text) ?? $text;
    preg_match_all('/(*UCP)(?<![\w#&\/])#(?:\[\[([^\]\n]+)\]\]|([\p{L}\p{N}_][\p{L}\p{N}_\/-]*))/u', $tagText, $m, PREG_SET_ORDER);
    foreach ($m as $match) {
        $add('tag', ($match[1] ?? '') !== '' ? $match[1] : $match[2]);
    }
    preg_match_all('/(?<!#)\[\[([^\]\n]+)\]\]/u', $text, $m);
    foreach ($m[1] as $title) {
        $add('link', $title);
    }
    preg_match_all('/\]\(file:(' . UUID_RE . ')\)/i', $text, $m);
    foreach ($m[1] as $id) {
        $add('file', $id);
    }
    preg_match_all('/\(\((' . UUID_RE . ')\)\)/i', $text, $m);
    foreach ($m[1] as $id) {
        $add('ref', $id);
    }
    return ['fields' => $fields, 'links' => array_values($links)];
}

/** "a, [[Smith, John]], #d" => ['a', 'Smith, John', 'd'] (keeps commas inside [[...]]). */
function split_list(string $value): array
{
    $out = [];
    foreach (preg_split('/,(?![^\[]*\]\])/', $value) ?: [] as $item) {
        $item = trim($item);
        if (preg_match('/^#?\[\[(.*)\]\]$/su', $item, $mm)) {
            $item = $mm[1];
        }
        $item = trim(ltrim($item, '#'));
        if ($item !== '') {
            $out[] = $item;
        }
    }
    return $out;
}

final class Indexer
{
    /** Plugins' indexers: fn(string $text, array $node): list of [key, value] fields to add. */
    public static array $extra = [];

    /** Rebuilds the index rows of one node from its text (and a page's title is not indexed here). */
    public static function node(PDO $pdo, string $id): void
    {
        $was = self::archived($pdo, $id);
        $pdo->prepare('DELETE FROM fields WHERE node_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM links WHERE from_id = ?')->execute([$id]);
        $node = Nodes::get($pdo, $id);
        $text = $node['text'] ?? '';
        $parent = $node['parent'] ?? null;
        $parsed = $text === '' ? ['fields' => [], 'links' => []] : parse_text($text);
        foreach ($text === '' ? [] : self::$extra as $name => $fn) {
            try {
                foreach ($fn($text, $node) as [$key, $value]) {
                    $parsed['fields'][] = [strtolower((string) $key), (string) $value];
                }
            } catch (Throwable $e) {
                error_log("notd: indexer $name: " . $e->getMessage());
            }
        }
        $own = array_values(array_filter($parsed['fields'], fn($f) => $f[0] === 'archived'))[0][1] ?? null;
        $above = ($own === null && $parent !== null) ? self::archived($pdo, $parent) : null;
        if ($own === null && $above !== null) {
            $parsed['fields'][] = ['archived', $above];         // archived with the block above it
        }
        $field = $pdo->prepare('INSERT INTO fields (node_id, key, value, value_key, num) VALUES (?, ?, ?, ?, ?)');
        foreach ($parsed['fields'] as [$key, $value]) {
            $field->execute([$id, $key, $value, title_key($value), is_numeric($value) ? (float) $value : null]);
        }
        $link = $pdo->prepare('INSERT INTO links (from_id, kind, target) VALUES (?, ?, ?)');
        foreach ($parsed['links'] as [$kind, $target]) {
            $link->execute([$id, $kind, $target]);
        }
        if (($now = $own ?? $above ?? null) !== $was) {
            self::inherit($pdo, $id, $now);
        }
    }

    /** A node's archived field ({archived:: day}, its own or a block's above it), or null. */
    private static function archived(PDO $pdo, string $id): ?string
    {
        $st = $pdo->prepare("SELECT value FROM fields WHERE node_id = ? AND key = 'archived'");
        $st->execute([$id]);
        return ($v = $st->fetchColumn()) === false ? null : (string) $v;
    }

    /** Gives every block under $id that is not archived itself the archived field $value (null: takes it away). */
    private static function inherit(PDO $pdo, string $id, ?string $value): void
    {
        $st = $pdo->prepare('SELECT id, text FROM nodes WHERE parent_id = ?');
        $del = $pdo->prepare("DELETE FROM fields WHERE key = 'archived' AND node_id = ?");
        $ins = $pdo->prepare('INSERT INTO fields (node_id, key, value, value_key, num) VALUES (?, ?, ?, ?, ?)');
        $vk = $value === null ? '' : title_key($value);
        $num = $value !== null && is_numeric($value) ? (float) $value : null;
        $queue = [$id];
        while ($queue !== []) {
            $pid = array_shift($queue);
            $st->execute([$pid]);
            foreach ($st->fetchAll() as $row) {
                $own = false;
                if ($row['text'] !== '' && stripos($row['text'], '{archived::') !== false) {
                    foreach (parse_text($row['text'])['fields'] as [$k]) {
                        if ($k === 'archived') {
                            $own = true;
                            break;
                        }
                    }
                }
                if ($own) {
                    continue; // child has its own real archived field: stop propagating here
                }
                $del->execute([$row['id']]);
                if ($value !== null) {
                    $ins->execute([$row['id'], 'archived', $value, $vk, $num]);
                }
                $queue[] = $row['id'];
            }
        }
    }

    /** Rebuilds the whole index (parents before children); returns the number of nodes read. */
    public static function reindex(PDO $pdo): int
    {
        return Db::write($pdo, function (PDO $pdo): int {
            $pdo->exec('DELETE FROM fields');
            $pdo->exec('DELETE FROM links');
            $ids = $pdo->query("WITH RECURSIVE tree(id, depth) AS (
                    SELECT id, 0 FROM nodes WHERE parent_id IS NULL
                    UNION ALL
                    SELECT n.id, tree.depth + 1 FROM nodes n JOIN tree ON n.parent_id = tree.id
                ) SELECT n.id FROM tree JOIN nodes n ON n.id = tree.id WHERE n.text <> '' ORDER BY tree.depth, n.n")
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                self::node($pdo, $id);
            }
            Search::rebuild($pdo);
            return (int) $pdo->query('SELECT COUNT(*) FROM nodes')->fetchColumn();
        });
    }

    /** The Ops listener: index after a create, an edit or a move (which can archive a block, with the one it went under). */
    public static function onChange(PDO $pdo, string $op, string $id): void
    {
        if ($op === 'create' || $op === 'edit' || $op === 'move') {
            self::node($pdo, $id);
        }
    }
}
