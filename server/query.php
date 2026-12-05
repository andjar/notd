<?php
// The query language, compiled to parameterised SQL.
//
//   type:movie rating>=4 -has:watched sort:-rating limit:20
//   tag:scifi OR tag:fantasy "space opera" group:type
//
// Filters: key:value, key!=value, key>N (>=, <, <=; numbers compare as numbers,
// anything else as text, so ISO dates work), has:key, and the built-in keys
// kind:, page:, parent:, tag:, links:, on: (a field dated that day, month or year),
// created> and updated> (dates). Free words and
// "phrases" search the text. A leading - negates a filter; OR joins the filters
// on either side of it. Options: sort:key or sort:-key (repeatable; also title,
// text, created, updated, order: the order in the outline), limit:N, offset:N,
// group:key (or group:key:day, :hour, :month, :year for dates and times);
// view: and columns: are passed back untouched for whoever shows the result.

declare(strict_types=1);

const QUERY_LIMIT = 100;
const QUERY_LIMIT_MAX = 1000;
/** Keys that are options, not field filters. */
const QUERY_OPTIONS = ['sort', 'limit', 'offset', 'group', 'view', 'columns'];
const QUERY_SCOPES = ['page', 'parent', 'kind'];   // say where to look, so they do not make tag:/links: inherit

final class Query
{
    /** Plugins' filters by key: fn(string $operator, string $value): [sql, params], on the nodes table aliased n. */
    public static array $filters = [];

    /** Parses a query into ['where' => sql, 'params' => [], 'order' => sql, 'orderParams' => [], 'limit' => n, 'group' => ?key, 'options' => []]. */
    public static function compile(string $q): array
    {
        preg_match_all('/(-?)(?:([\p{L}\p{N}_.-]+)(!=|>=|<=|:|>|<))?("[^"]*"|\S+)/u', $q, $m, PREG_SET_ORDER);
        $conds = [];
        $joinNext = false;
        $order = [];
        $orderParams = [];
        $limit = QUERY_LIMIT;
        $offset = 0;
        $group = null;
        $options = [];
        $mentionsArchived = false;
        $clauses = array_sum(array_map(fn($p) => ($p[2] === '' && $p[4] === 'OR') ? -1 : (($p[3] === ':' && in_array(strtolower($p[2]), [...QUERY_OPTIONS, ...QUERY_SCOPES], true)) ? 0 : 1), $m));
        $inherit = $clauses > 1;
        foreach ($m as [, $neg, $key, $opr, $value]) {
            $quoted = strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"');
            $value = $quoted ? substr($value, 1, -1) : $value;
            if ($key === '' && $value === 'OR' && !$quoted) {
                fail_if($neg === '-', 400, 'bad_query', 'OR cannot be negated.');
                fail_if(!$conds || $joinNext, 400, 'bad_query', 'OR needs a filter before it.');
                $joinNext = true;
                continue;
            }
            $key = strtolower($key);
            if ($opr === ':' && in_array($key, QUERY_OPTIONS, true)) {
                fail_if($neg === '-', 400, 'bad_query', "Option $key: cannot be negated.");
                if ($key === 'sort') {
                    [$sql, $params] = self::sortTerm($value);
                    $order[] = $sql;
                    array_push($orderParams, ...$params);
                } elseif ($key === 'limit') {
                    fail_if(!ctype_digit($value) || (int) $value < 1, 400, 'bad_query', 'limit must be a positive whole number.');
                    $limit = min((int) $value, QUERY_LIMIT_MAX);
                } elseif ($key === 'offset') {
                    fail_if(!ctype_digit($value), 400, 'bad_query', 'offset must be a non-negative whole number.');
                    $offset = (int) $value;
                } elseif ($key === 'group') {
                    $group = strtolower($value);
                } else {
                    $options[$key] = $value;
                }
                continue;
            }
            if ($key === 'archived' || ($key === 'has' && strtolower($value) === 'archived')) {
                $mentionsArchived = true;
            }
            if ($key === '') {
                $cond = self::text($value, $quoted);
            } else {
                $cond = self::filter($key, $opr, $value, $inherit);
            }
            if ($neg === '-') {
                $cond = ['NOT (' . $cond[0] . ')', $cond[1]];
            }
            if ($joinNext) {
                $prev = array_pop($conds);
                $cond = ['((' . $prev[0] . ') OR (' . $cond[0] . '))', [...$prev[1], ...$cond[1]]];
                $joinNext = false;
            }
            $conds[] = $cond;
        }
        fail_if($joinNext, 400, 'bad_query', 'OR needs a filter after it.');
        fail_if(!$conds, 400, 'bad_query', 'A query needs at least one filter or word.');
        if (!$mentionsArchived) {
            $conds[] = [NOT_ARCHIVED, []];              // archived notes only when asked for: has:archived, archived>2026-01-01
        }
        $order[] = 'n.updated DESC, n.id';
        return [
            'where' => implode(' AND ', array_map(fn($c) => $c[0], $conds)),
            'params' => array_merge(...array_map(fn($c) => $c[1], $conds)),
            'order' => implode(', ', $order), 'orderParams' => $orderParams,
            'limit' => $limit, 'offset' => $offset, 'group' => $group, 'options' => $options,
        ];
    }

    /**
     * Runs a query: ['nodes' => [...]] or, with group:, ['groups' => [['value' =>, 'nodes' => []]]]; plus 'options',
     * and 'more': whether there are more past the limit.
     */
    public static function run(PDO $pdo, string $q): array
    {
        $c = self::compile($q);
        $st = $pdo->prepare("SELECT n.*, p.title AS page_title FROM nodes n LEFT JOIN nodes p ON p.id = n.page_id
            WHERE {$c['where']} ORDER BY {$c['order']} LIMIT " . ($c['limit'] + 1) . ' OFFSET ' . $c['offset']);
        $st->execute([...$c['params'], ...$c['orderParams']]);
        $rows = $st->fetchAll();
        $more = count($rows) > $c['limit'];
        $rows = array_slice($rows, 0, $c['limit']);
        $fields = self::fieldsOf($pdo, array_column($rows, 'id'));
        $nodes = array_map(fn($row) => Nodes::shape($row) + ['pageTitle' => $row['page_title'], 'fields' => $fields[$row['id']] ?? (object) []], $rows);
        if ($c['group'] === null) {
            return ['nodes' => $nodes, 'options' => (object) $c['options'], 'more' => $more];
        }
        [$field, $by] = explode(':', $c['group'] . ':');      // group:published:day groups by the first 10 characters
        $cut = ['year' => 4, 'month' => 7, 'day' => 10, 'hour' => 13][$by] ?? null;
        $groups = [];
        foreach ($nodes as $node) {
            $values = is_array($node['fields']) ? ($node['fields'][$field] ?? ['']) : [''];
            foreach ($values as $v) {
                $k = title_key($v = $cut ? mb_substr($v, 0, $cut, 'UTF-8') : $v);
                $groups[$k] ??= ['value' => $v === '' ? null : $v, 'nodes' => []];
                $groups[$k]['nodes'][] = $node;
            }
        }
        $cut || ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);    // time buckets keep the order of the sort
        if (isset($groups[''])) {
            $none = $groups[''];
            unset($groups['']);
            $groups[''] = $none;
        }
        return ['groups' => array_values($groups), 'options' => (object) $c['options'], 'more' => $more];
    }

    /** [sql, params] for one filter. $inherit lets tag:/links: match descendants when combined with other filters. */
    private static function filter(string $key, string $opr, string $value, bool $inherit = false): array
    {
        $exists = fn(string $extra, array $p) => ['n.id IN (SELECT f.node_id FROM fields f WHERE f.key = ?' . $extra . ')', $p];
        if (isset(self::$filters[$key])) {
            return (self::$filters[$key])($opr, $value);
        }
        switch ($key) {
            case 'has':
                self::onlyColon($key, $opr);
                return $exists('', [strtolower($value)]);
            case 'kind':
                self::onlyColon($key, $opr);
                return ['n.kind = ?', [strtolower($value)]];
            case 'on':                                      // any field whose value starts with the date: on:2026-11-28 or on:today
                self::onlyColon($key, $opr);
                $v = self::resolveDate($value);
                return ['n.id IN (SELECT node_id FROM fields WHERE value >= ? AND value < ?)', [$v, $v . "\u{10FFFF}"]];
            case 'parent':
                self::onlyColon($key, $opr);
                return ['n.parent_id = ?', [strtolower(trim($value, '()'))]];
            case 'page':
                self::onlyColon($key, $opr);
                $tk = title_key($value);
                return ["n.kind = 'block' AND n.page_id IN (SELECT id FROM nodes WHERE title_key = ? UNION SELECT f.node_id FROM fields f JOIN nodes p ON p.id = f.node_id WHERE f.key = 'alias' AND f.value_key = ? AND p.kind IN ('page', 'doc'))", [$tk, $tk]];
            case 'tag':
            case 'links':
                self::onlyColon($key, $opr);
                $kinds = $key === 'tag' ? "'tag'" : "'link', 'tag'";
                $target = title_key(ltrim($value, '#'));
                $sql = $inherit
                    ? "EXISTS (WITH RECURSIVE anc(id) AS (SELECT n.id UNION ALL SELECT p.parent_id FROM nodes p JOIN anc ON p.id = anc.id WHERE p.parent_id IS NOT NULL) SELECT 1 FROM links l JOIN anc ON l.from_id = anc.id WHERE l.kind IN ($kinds) AND l.target = ?)"
                    : "n.id IN (SELECT l.from_id FROM links l WHERE l.kind IN ($kinds) AND l.target = ?)";
                return [$sql, [$target]];
            case 'created':
            case 'updated':
                $v = self::resolveDate($value);
                $isDateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
                fail_if(($opr === ':' || $opr === '!=') && !$isDateOnly, 400, 'bad_query', "$key needs a date like 2026-11-25.");
                try {
                    $tz = new DateTimeZone(date_default_timezone_get());
                    $start = new DateTimeImmutable($isDateOnly ? "$v 00:00:00" : $v, $tz);
                    $nextDay = $isDateOnly ? $start->modify('+1 day') : $start;
                } catch (Exception) {
                    throw new HttpError(400, 'bad_query', "$key needs a date like 2026-11-25.");
                }
                $startMs = $start->getTimestamp() * 1000;
                $endMs = $nextDay->getTimestamp() * 1000;
                if ($opr === ':') {
                    return ["(n.$key >= ? AND n.$key < ?)", [$startMs, $endMs]];
                }
                if ($opr === '!=') {
                    return ["NOT (n.$key >= ? AND n.$key < ?)", [$startMs, $endMs]];
                }
                if ($isDateOnly && $opr === '<=') {
                    return ["n.$key < ?", [$endMs]];
                }
                if ($isDateOnly && $opr === '>') {
                    return ["n.$key >= ?", [$endMs]];
                }
                return ["n.$key " . self::sqlOp($opr) . ' ?', [$startMs]];
        }
        $resolved = self::resolveDate($value);
        if ($opr === ':' || $opr === '!=') {
            $cond = $exists(' AND f.value_key = ?', [$key, title_key($resolved)]);
            return $opr === ':' ? $cond : ['NOT ' . $cond[0], $cond[1]];
        }
        if (is_numeric($resolved)) {
            return $exists(' AND f.num ' . self::sqlOp($opr) . ' ?', [$key, (float) $resolved]);
        }
        $valKey = title_key($resolved);
        // For date-only upper/lower bounds, include timed values on that day (e.g. "2026-12-06 14:00" <= "2026-12-06").
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $resolved)) {
            if ($opr === '<=') {
                return $exists(' AND f.value_key < ?', [$key, $valKey . "\u{10FFFF}"]);
            }
            if ($opr === '>') {
                return $exists(' AND f.value_key >= ?', [$key, $valKey . "\u{10FFFF}"]);
            }
        }
        return $exists(' AND f.value_key ' . self::sqlOp($opr) . ' ?', [$key, $valKey]);
    }

    /** Expands relative date tokens ("today", "yesterday", "tomorrow", "today+7d", "today-2w", "today+1m") to YYYY-MM-DD. */
    private static function resolveDate(string $value): string
    {
        $low = strtolower(trim($value));
        $tz = new DateTimeZone(date_default_timezone_get());
        $now = new DateTimeImmutable('today', $tz);
        if ($low === 'today') {
            return $now->format('Y-m-d');
        }
        if ($low === 'yesterday') {
            return $now->modify('-1 day')->format('Y-m-d');
        }
        if ($low === 'tomorrow') {
            return $now->modify('+1 day')->format('Y-m-d');
        }
        if (preg_match('/^today([+-])(\d+)([dwmy])$/', $low, $m)) {
            $unit = ['d' => 'days', 'w' => 'weeks', 'm' => 'months', 'y' => 'years'][$m[3]];
            return $now->modify("{$m[1]}{$m[2]} $unit")->format('Y-m-d');
        }
        return $value;
    }

    private static function text(string $value, bool $phrase): array
    {
        $fts = Search::ftsQuery($phrase ? '"' . $value . '"' : $value);
        fail_if($fts === null, 400, 'bad_query', "\"$value\" has nothing to search for.");
        return ['n.id IN (SELECT node_id FROM search WHERE search MATCH ?)', [$fts]];
    }

    /** [sql, params] for sort:key or sort:-key. */
    private static function sortTerm(string $value): array
    {
        $dir = str_starts_with($value, '-') ? 'DESC' : 'ASC';
        $agg = $dir === 'DESC' ? 'MAX' : 'MIN';
        $key = strtolower(ltrim($value, '-'));
        $column = ['created' => 'n.created', 'updated' => 'n.updated', 'order' => 'n.sort_key'][$key] ?? null;
        if ($column !== null) {
            return ["$column $dir", []];
        }
        if ($key === 'title' || $key === 'text') {
            return ["COALESCE(n.title_key, n.text) COLLATE NOCASE $dir", []];
        }
        $num = "(SELECT $agg(num) FROM fields WHERE node_id = n.id AND +key = ?)";
        $txt = "(SELECT $agg(value_key) FROM fields WHERE node_id = n.id AND +key = ?)";
        return ["$txt IS NULL, $num IS NULL, $num $dir, $txt $dir", [$key, $key, $key, $key]];
    }

    private static function sqlOp(string $opr): string
    {
        return ['>' => '>', '>=' => '>=', '<' => '<', '<=' => '<='][$opr];
    }

    private static function onlyColon(string $key, string $opr): void
    {
        fail_if($opr !== ':', 400, 'bad_query', "$key only takes $key:value.");
    }

    /** id => [key => [values]] for the given nodes. */
    private static function fieldsOf(PDO $pdo, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $st = $pdo->prepare('SELECT node_id, key, value FROM fields WHERE node_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY rowid');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[$row['node_id']][$row['key']][] = $row['value'];
        }
        return $out;
    }
}
