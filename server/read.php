<?php
// Reading: pages with their blocks, nodes with their descendants, backlinks,
// page names and journal days.

declare(strict_types=1);

const PAGE_BLOCKS_MAX = 2000;

final class Read
{
    /** 'YYYY-MM-DD' titles that are real dates are journal pages. */
    public static function isJournalTitle(string $title): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $title, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * A page and all its blocks (flat, parents before children, siblings in order), found by
     * title, alias or id. A journal page that does not exist yet is created. With more than $max
     * blocks (0: always), blocks is null: such a page is shown as a view of its notes, in pieces;
     * or, zoomed into block $zoom, that block's ancestors, the block and everything under it.
     */
    public static function page(PDO $pdo, ?string $title, ?string $id = null, int $max = PAGE_BLOCKS_MAX, ?string $zoom = null): array
    {
        $via = null;
        if ($id !== null) {
            $page = Nodes::get($pdo, $id);
        } else {
            $page = Nodes::byTitle($pdo, (string) $title);
            if ($page === null && ($page = self::byAlias($pdo, (string) $title)) !== null) {
                $via = 'alias';
            }
            if ($page === null && self::isJournalTitle(trim((string) $title))) {
                $day = trim((string) $title);
                try {
                    $newId = new_id();
                    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $newId, 'title' => $day]]);
                    $page = Nodes::get($pdo, $newId);
                } catch (HttpError $e) {
                    if ($e->codeName !== 'title_taken') {
                        throw $e;
                    }
                    $page = Nodes::byTitle($pdo, $day); // created concurrently by another request
                }
            }
        }
        fail_if($page === null || !in_array($page['kind'], ['page', 'doc'], true), 404, 'not_found', 'No such page: ' . ($id ?? $title));
        ($size = $pdo->prepare("SELECT count(*) FROM nodes WHERE page_id = ? AND kind = 'block'"))->execute([$page['id']]);
        $size = (int) $size->fetchColumn();
        if ($size <= $max) {
            $blocks = self::descendants($pdo, $page['id']);
        } elseif ($zoom === null) {
            $blocks = null;
        } else {
            $above = self::above($pdo, $zoom, $page['id']);
            $blocks = $above === [] ? [] : [...$above, ...self::descendants($pdo, $zoom)];
        }
        return ['page' => $page, 'via' => $via, 'size' => $size, 'blocks' => $blocks];
    }

    /** Block $id of page $pageId and the blocks above it, from the top down. */
    private static function above(PDO $pdo, string $id, string $pageId): array
    {
        $st = $pdo->prepare("WITH RECURSIVE up(id, depth) AS (SELECT ?, 0 UNION ALL SELECT n.parent_id, up.depth + 1 FROM nodes n JOIN up ON n.id = up.id)
            SELECT n.* FROM up JOIN nodes n ON n.id = up.id WHERE n.kind = 'block' AND n.page_id = ? ORDER BY up.depth DESC");
        $st->execute([$id, $pageId]);
        return array_map([Nodes::class, 'shape'], $st->fetchAll());
    }

    /** A node and its descendants (flat, in outline order). */
    public static function node(PDO $pdo, string $id): array
    {
        $node = Nodes::get($pdo, $id);
        fail_if($node === null, 404, 'not_found', "No node $id.");
        return ['node' => $node, 'descendants' => self::descendants($pdo, $id)];
    }

    /** All nodes under $id in outline order: depth first, siblings by sort key. */
    public static function descendants(PDO $pdo, string $id, bool $skipArchived = false): array
    {
        $where = $skipArchived ? ' WHERE ' . NOT_ARCHIVED : '';
        $st = $pdo->prepare('WITH RECURSIVE down(id, path) AS (
              SELECT id, sort_key || char(1) || id FROM nodes WHERE parent_id = ?
              UNION ALL
              SELECT n.id, down.path || char(2) || n.sort_key || char(1) || n.id FROM nodes n JOIN down ON n.parent_id = down.id)
            SELECT n.* FROM down CROSS JOIN nodes n ON n.id = down.id' . $where . ' ORDER BY down.path');
        $st->execute([$id]);
        return array_map([Nodes::class, 'shape'], $st->fetchAll());
    }

    /**
     * Blocks that point at a page (links, tags, embeds, also through its aliases) or at a
     * block (references, embeds), grouped by the page they are on (newest journal days first).
     * With $tree = true, each block carries its ancestor breadcrumbs and non-archived descendants.
     */
    public static function backlinks(PDO $pdo, string $id, bool $tree = false): array
    {
        $node = Nodes::get($pdo, $id);
        fail_if($node === null, 404, 'not_found', "No node $id.");
        if ($node['kind'] === 'block' || $node['kind'] === 'file') {
            $targets = [$id];
            $kinds = $node['kind'] === 'block' ? ['ref', 'embed'] : ['file'];
        } else {
            ($st = $pdo->prepare("SELECT value FROM fields WHERE node_id = ? AND key = 'alias'"))->execute([$id]);
            $targets = [title_key($node['title'] ?? ''), ...array_map('title_key', $st->fetchAll(PDO::FETCH_COLUMN))];
            $kinds = ['link', 'tag', 'embed'];
        }
        $t = implode(',', array_fill(0, count($targets), '?'));
        $k = implode(',', array_fill(0, count($kinds), '?'));
        $isDay = "p.title_key GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'";
        $st = $pdo->prepare("SELECT DISTINCT n.*, p.title AS page_title FROM links l JOIN nodes n ON n.id = l.from_id
            JOIN nodes p ON p.id = n.page_id WHERE l.target IN ($t) AND l.kind IN ($k) AND n.page_id <> ? AND " . NOT_ARCHIVED . "
            ORDER BY CASE WHEN $isDay THEN 0 ELSE 1 END, CASE WHEN $isDay THEN p.title_key END DESC, p.title_key ASC, n.page_id, n.created, n.id");
        $st->execute([...$targets, ...$kinds, $node['page']]);
        $groups = [];
        foreach ($st->fetchAll() as $row) {
            $groups[$row['page_id']] ??= ['page' => ['id' => $row['page_id'], 'title' => $row['page_title']], 'blocks' => []];
            $groups[$row['page_id']]['blocks'][] = Nodes::shape($row);
        }
        if ($tree) {
            foreach ($groups as &$g) {
                $ids = array_flip(array_column($g['blocks'], 'id'));
                $g['blocks'] = array_values(array_filter(array_map(function ($b) use ($pdo, $g, $ids) {
                    $anc = array_slice(self::above($pdo, $b['id'], $g['page']['id']), 0, -1);
                    if (array_filter($anc, fn($a) => isset($ids[$a['id']]))) return null;
                    return $b + ['ancestors' => array_map(fn($a) => ['id' => $a['id'], 'text' => $a['text']], $anc), 'descendants' => self::descendants($pdo, $b['id'], true)];
                }, $g['blocks'])));
            }
        }
        return array_values($groups);
    }

    /** Every page title with its aliases, for link suggestions. */
    /** The fields in use, or the values of the field $key (see api/fields.php), for suggestions while typing. */
    public static function fields(PDO $pdo, ?string $key): array
    {
        if ($key !== null) {
            ($st = $pdo->prepare('SELECT min(value) AS value, count(*) AS count FROM fields WHERE key = ? GROUP BY value_key ORDER BY count DESC, value LIMIT 50'))->execute([strtolower($key)]);
            return array_map(fn($r) => ['value' => $r['value'], 'count' => (int) $r['count']], $st->fetchAll());
        }
        return array_map(fn($r) => ['key' => $r['key'], 'count' => (int) $r['count'], 'kind' => $r['dates'] * 2 > $r['count'] ? 'date' : ($r['nums'] * 2 > $r['count'] ? 'number' : 'text')],
            $pdo->query("SELECT key, count(*) AS count, sum(value GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]*') AS dates, sum(num IS NOT NULL) AS nums
                FROM fields GROUP BY key ORDER BY count DESC, key LIMIT 500")->fetchAll());
    }

    public static function pages(PDO $pdo): array
    {
        $aliases = [];
        foreach ($pdo->query("SELECT f.node_id, f.value FROM fields f JOIN nodes n ON n.id = f.node_id
            WHERE f.key = 'alias' AND n.kind <> 'block'") as $row) {
            $aliases[$row['node_id']][] = $row['value'];
        }
        $out = [];
        foreach ($pdo->query("SELECT id, kind, title, updated FROM nodes WHERE kind IN ('page', 'doc') ORDER BY title_key") as $row) {
            $out[] = ['id' => $row['id'], 'kind' => $row['kind'], 'title' => $row['title'], 'updated' => (int) $row['updated'],
                'aliases' => $aliases[$row['id']] ?? []];
        }
        return $out;
    }

    /** Days of a month ('YYYY-MM') with something on them: text on the day's page, or notes dated that day. */
    public static function journalDays(PDO $pdo, string $month): array
    {
        fail_if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 400, 'bad_request', '"month" must look like 2026-11.');
        return self::days($pdo, "$month-01", "$month-32", false, 31);
    }

    /** The latest such days before a date ('YYYY-MM-DD'), newest first. */
    public static function journalDaysBefore(PDO $pdo, string $before, int $limit): array
    {
        fail_if(!self::isJournalTitle($before), 400, 'bad_request', '"before" must be a date like 2026-11-25.');
        return self::days($pdo, '0000-00-00', $before, true, max(1, min($limit, 100)));
    }

    /** Days in [$from, $to) with text on their page or a field dated on them; each next dated day is one index step. */
    private static function days(PDO $pdo, string $from, string $to, bool $desc, int $limit): array
    {
        $st = $pdo->prepare("SELECT p.title FROM nodes p WHERE p.kind = 'page' AND p.title_key >= ? AND p.title_key < ? AND p.title_key GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'
            AND (trim(p.text) <> '' OR EXISTS (SELECT 1 FROM nodes b WHERE b.page_id = p.id AND b.kind = 'block' AND trim(b.text) <> ''
                AND NOT EXISTS (SELECT 1 FROM fields a WHERE a.node_id = b.id AND a.key = 'archived')))
            ORDER BY p.title_key " . ($desc ? 'DESC' : 'ASC') . " LIMIT $limit");
        $st->execute([$from, $to]);
        $days = $st->fetchAll(PDO::FETCH_COLUMN);
        $next = $pdo->prepare('SELECT ' . ($desc ? 'max' : 'min') . "(value) FROM fields f WHERE value >= ? AND value < ? AND value GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]*'
            AND NOT EXISTS (SELECT 1 FROM fields a WHERE a.node_id = f.node_id AND a.key = 'archived')");
        for ($i = 0; $i < $limit && $from < $to && $next->execute([$from, $to]) && ($v = $next->fetchColumn()); $i++) {
            $days[] = $day = substr((string) $v, 0, 10);
            if ($desc) {
                $to = $day;
            } else {
                // Advance strictly past any UTF-8 suffix on $day (e.g. en-dash '–' > '~') to the next calendar day.
                $from = self::isJournalTitle($day) ? (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d') : ($day . "\u{10FFFF}");
            }
        }
        $days = array_values(array_unique(array_filter($days, [self::class, 'isJournalTitle'])));
        $desc ? rsort($days) : sort($days);
        return array_slice($days, 0, $limit);
    }

    private static function byAlias(PDO $pdo, string $title): ?array
    {
        $st = $pdo->prepare("SELECT n.* FROM fields f JOIN nodes n ON n.id = f.node_id
            WHERE f.key = 'alias' AND f.value_key = ? AND n.kind IN ('page', 'doc') LIMIT 1");
        $st->execute([title_key($title)]);
        $row = $st->fetch();
        return $row === false ? null : Nodes::shape($row);
    }
}
