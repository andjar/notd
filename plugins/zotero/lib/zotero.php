<?php
// References from Zotero as pages. Citing an item makes (or finds) its page,
// titled @citekey, with these notes, each made from Zotero:
//
//   the item's fields          title, {authors::}, {year::}, … {zotero:: KEY}
//   Abstract                   folded, the abstract under it
//   Notes from Zotero          each Zotero note under it, as Markdown
//   Highlights                 one per PDF: each annotation, with a link to its place
//
// Updating (on request, or when the page is opened) brings in what is new and
// changes a note only while it still reads as notd wrote it: a note you have
// edited is yours, and a note you deleted stays away. What was written and
// seen is kept per item in meta ("zotero:<library>:<KEY>"). Each note has the
// same id every time (from the library, the item and what it is), so updating
// never makes copies.
//
// The page is found by the item's {zotero:: KEY} field, or by a link to the
// item (zotero://select/…/items/KEY, as Logseq's Zotero pages have), or by its
// title @citekey; only when none is there is a page made.

declare(strict_types=1);

require_once __DIR__ . '/item.php';
require_once __DIR__ . '/client.php';

final class Zotero
{
    public const QUIET = 600;          // seconds an opened page waits before Zotero is asked again

    /** Cites an item: its page, made or brought up to date. ['title', 'page', 'created', 'added', 'updated', 'warnings']. */
    public static function cite(PDO $pdo, ZoteroClient $z, string $key): array
    {
        $item = $z->item($key);
        [$tree, $warnings] = self::tree($z, $item);
        $state = self::state($pdo, $z, $key);
        $page = self::findPage($pdo, $z, $key, $state);
        $created = false;
        if ($page === null) {
            [$page, $created] = self::newPage($pdo, $z, $item);
        }
        $r = self::write($pdo, $z, $key, $page['id'], $tree, $state);
        return ['title' => $page['title'], 'page' => $page['id'], 'created' => $created] + $r + ['warnings' => $warnings];
    }

    /**
     * Updates references already in the notebook: one page's ($pageId), or all of them within the time budget
     * ($force asks Zotero even about pages updated in the last few minutes; $since, the 'since' of an earlier
     * answer, leaves out those updated since then, so a long update goes on where it stopped).
     * ['references' => [...], 'left' => n, 'since' => ms].
     */
    public static function refresh(PDO $pdo, ZoteroClient $z, ?string $pageId = null, bool $force = false, float $budget = 15.0, ?int $since = null): array
    {
        $deadline = microtime(true) + $budget;
        $start = $since ?? now_ms();
        $keys = self::known($pdo, $z, $pageId);
        $done = [];
        $left = 0;
        foreach ($keys as $key) {
            $state = self::state($pdo, $z, $key);
            if ((!$force && $state['fetched'] > now_ms() - self::QUIET * 1000) || ($since !== null && $state['fetched'] >= $since)) {
                continue;
            }
            if ($done !== [] && microtime(true) >= $deadline) {
                $left++;
                continue;
            }
            try {
                $r = self::cite($pdo, $z, $key);
                $done[] = ['key' => $key, 'title' => $r['title'], 'added' => $r['added'], 'updated' => $r['updated'], 'error' => null, 'warnings' => $r['warnings']];
            } catch (ZoteroError $e) {
                $done[] = ['key' => $key, 'title' => null, 'added' => 0, 'updated' => 0, 'error' => $e->getMessage(), 'warnings' => []];
                if ($e->getMessage() === ZoteroClient::OFF || str_contains($e->getMessage(), 'Settings')) {
                    $left += count($keys) - count($done);     // Zotero is not there: the rest would fail the same way
                    break;
                }
            }
        }
        return ['references' => $done, 'left' => $left, 'since' => $start];
    }

    /** The item keys of the references in the notebook (or on one page), from their {zotero::} fields. */
    public static function known(PDO $pdo, ZoteroClient $z, ?string $pageId = null): array
    {
        $sql = "SELECT DISTINCT f.value FROM fields f JOIN nodes n ON n.id = f.node_id WHERE f.key = 'zotero'" . ($pageId !== null ? ' AND n.page_id = ?' : '') . ' ORDER BY n.created';
        $st = $pdo->prepare($sql);
        $st->execute($pageId !== null ? [$pageId] : []);
        return array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN), fn($k) => preg_match('/^[A-Z0-9]{8}$/', (string) $k)));
    }

    /** The page this item already has, if any (see the top of this file). */
    public static function findPage(PDO $pdo, ZoteroClient $z, string $key, array $state): ?array
    {
        $page = $state['page'] !== null ? Nodes::get($pdo, $state['page']) : null;
        if ($page !== null && $page['kind'] === 'page') {
            return $page;
        }
        $st = $pdo->prepare("SELECT n.page_id FROM fields f JOIN nodes n ON n.id = f.node_id WHERE f.key = 'zotero' AND f.value = ? ORDER BY n.created LIMIT 1");
        $st->execute([$key]);
        $id = $st->fetchColumn();
        if (!$id) {
            $st = $pdo->prepare("SELECT COALESCE(page_id, id) FROM nodes WHERE text LIKE ? ESCAPE '\\' ORDER BY created LIMIT 1");
            $st->execute(['%zotero://select/' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $z->linkLibrary()) . '/items/' . $key . '%']);
            $id = $st->fetchColumn();
        }
        $page = $id ? Nodes::get($pdo, (string) $id) : null;
        return $page !== null && $page['kind'] === 'page' ? $page : null;
    }

    /** A new page @citekey (Zotero's or Better BibTeX's key, else one made up; a title another item has gets a, b, c…): [page, made]. */
    private static function newPage(PDO $pdo, ZoteroClient $z, array $item): array
    {
        $key = ZoteroItem::storedKey($item['data']) ?? $z->betterBibtexKey($item['key']);
        $made = $key === null;
        $key ??= ZoteroItem::madeKey($item['data'], $item['meta'] ?? null);
        foreach (['', ...range('a', 'z')] as $suffix) {
            $title = '@' . $key . $suffix;
            $page = Nodes::byTitle($pdo, $title);
            if ($page === null) {
                $id = new_id();
                Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $id, 'title' => $title]]);
                return [Nodes::get($pdo, $id), true];
            }
            if (!$made && $suffix === '' && !self::known($pdo, $z, $page['id'])) {
                return [$page, false];   // a page named for this very key (one you made, or from Logseq): it is the one
            }
        }
        throw new ZoteroError("Every title from @$key to @{$key}z is taken.");
    }

    /**
     * What the item's page should hold: a list of [part, parent part (null: the page), text, folded],
     * parents before children, and warnings about what Zotero would not give.
     */
    public static function tree(ZoteroClient $z, array $item): array
    {
        $key = $item['key'];
        $data = $item['data'];
        $lib = $z->linkLibrary();
        $tree = [['meta', null, ZoteroItem::metaText($item), false]];
        $abstract = trim(ZoteroItem::noSyntax(str_replace("\r", '', (string) ($data['abstractNote'] ?? ''))));
        if ($abstract !== '') {
            $tree[] = ['abstract', null, 'Abstract', true];
            $tree[] = ['abstract.text', 'abstract', $abstract, false];
        }
        $warnings = [];
        $children = (int) ($item['meta']['numChildren'] ?? 1) > 0 ? $z->children($key) : [];
        $notes = array_values(array_filter($children, fn($c) => ($c['data']['itemType'] ?? '') === 'note'));
        usort($notes, fn($a, $b) => strcmp((string) ($a['data']['dateAdded'] ?? ''), (string) ($b['data']['dateAdded'] ?? '')));
        $noteParts = [];
        foreach ($notes as $n) {
            $text = ZoteroItem::noteText((string) ($n['data']['note'] ?? ''));
            if ($text !== '') {
                $noteParts[] = ['note:' . $n['key'], 'notes', $text, false];
            }
        }
        if ($noteParts) {
            $tree[] = ['notes', null, 'Notes from Zotero', false];
            array_push($tree, ...$noteParts);
        }
        $files = array_values(array_filter($children, fn($c) => ($c['data']['itemType'] ?? '') === 'attachment' && (int) ($c['meta']['numChildren'] ?? 1) > 0
            && preg_match('~^(application/pdf|application/epub\+zip|text/html)$~', (string) ($c['data']['contentType'] ?? ''))));
        foreach ($files as $f) {
            try {
                $anns = array_values(array_filter($z->children($f['key']), fn($c) => ($c['data']['itemType'] ?? '') === 'annotation'));
            } catch (ZoteroError $e) {
                $warnings[] = $e->getMessage();
                break;
            }
            if (!$anns) {
                continue;
            }
            usort($anns, fn($a, $b) => strcmp((string) ($a['data']['annotationSortIndex'] ?? ''), (string) ($b['data']['annotationSortIndex'] ?? '')));
            $name = trim(ZoteroItem::noSyntax(str_replace(['[', ']'], ['(', ')'], (string) ($f['data']['title'] ?? ''))));
            $open = '[open](' . "zotero://open-pdf/$lib/items/{$f['key']})";
            $tree[] = ['file:' . $f['key'], null, (count($files) > 1 && $name !== '' ? "Highlights: $name" : 'Highlights') . " $open", false];
            foreach ($anns as $a) {
                $tree[] = ['ann:' . $a['key'], 'file:' . $f['key'], ZoteroItem::annotationText($a['data'] + ['key' => $a['key']], $lib, $f['key']), false];
            }
        }
        return [$tree, array_values(array_unique($warnings))];
    }

    /** Brings the page in line with the tree (see the top of this file). ['added' => n, 'updated' => n]. */
    public static function write(PDO $pdo, ZoteroClient $z, string $key, string $pageId, array $tree, array $state): array
    {
        return Db::write($pdo, function (PDO $pdo) use ($z, $key, $pageId, $tree, $state): array {
            $added = 0;
            $updated = 0;
            $seen = array_flip($state['seen']);
            $hashes = $state['h'];
            $id = fn(?string $part) => $part === null ? $pageId : self::id($z->library(), $key, $part);
            $wanted = [];                                   // parts under each parent, in order
            foreach ($tree as [$part, $parent]) {
                $wanted[$parent ?? ''][] = $part;
            }
            foreach ($tree as [$part, $parent, $text, $folded]) {
                $nodeId = $id($part);
                $node = Nodes::get($pdo, $nodeId);
                if ($node !== null) {
                    $current = $node['text'];
                    if ($current !== $text && isset($hashes[$part]) && $hashes[$part] === sha1($current)) {
                        Ops::apply($pdo, [['op' => 'edit', 'id' => $nodeId, 'text' => $text]]);
                        $hashes[$part] = sha1($text);
                        $updated++;
                    } elseif ($current === $text) {
                        $hashes[$part] = sha1($text);
                    }
                    $seen[$part] = true;
                    continue;
                }
                $isNew = !isset($seen[$part]);
                if (!$isNew) {                              // deleted here: a group comes back only for something new in it
                    $kids = $wanted[$part] ?? [];
                    if (!$kids || !array_filter($kids, fn($k) => !isset($seen[$k]))) {
                        continue;
                    }
                }
                $parentId = $id($parent);
                if (Nodes::get($pdo, $parentId) === null) {
                    continue;
                }
                Ops::apply($pdo, [['op' => 'create', 'id' => $nodeId, 'parent' => $parentId, 'text' => $text,
                    'sort' => self::place($pdo, $parentId, $part, $wanted[$parent ?? ''], $id), 'collapsed' => $folded]]);
                $hashes[$part] = sha1($text);
                $seen[$part] = true;
                $added++;
            }
            self::save($pdo, $z, $key, ['page' => $pageId, 'fetched' => now_ms(), 'h' => $hashes, 'seen' => array_keys($seen)]);
            return ['added' => $added, 'updated' => $updated];
        });
    }

    /** A sort key right after the nearest part before this one that is on the page, or first when none is. */
    private static function place(PDO $pdo, string $parentId, string $part, array $order, callable $id): string
    {
        $kids = Nodes::children($pdo, $parentId);
        $at = array_search($part, $order, true);
        for ($i = $at - 1; $i >= 0; $i--) {
            $before = $id($order[$i]);
            foreach ($kids as $j => $k) {
                if ($k['id'] === $before) {
                    return SortKeys::between($k['sort'], $kids[$j + 1]['sort'] ?? null);
                }
            }
        }
        return SortKeys::between(null, $kids[0]['sort'] ?? null);
    }

    /** The same id every time for the same part of the same item, in the UUID layout (version 8). */
    public static function id(string $library, string $key, string $part): string
    {
        $h = sha1("zotero\0$library\0$key\0$part");
        $h[12] = '8';
        $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    /** What is known about an item: ['page' => id, 'fetched' => ms, 'h' => [part => sha1 of the text written], 'seen' => parts]. */
    public static function state(PDO $pdo, ZoteroClient $z, string $key): array
    {
        $st = $pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $st->execute(['zotero:' . $z->library() . ":$key"]);
        $s = json_decode((string) $st->fetchColumn(), true);
        return (is_array($s) ? $s : []) + ['page' => null, 'fetched' => 0, 'h' => [], 'seen' => []];
    }

    private static function save(PDO $pdo, ZoteroClient $z, string $key, array $state): void
    {
        $pdo->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)')
            ->execute(['zotero:' . $z->library() . ":$key", json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * Opens a zotero:// link in the Zotero app, when the browser is on this computer: the server hands it to
     * the system (explorer, open or xdg-open), which works where the browser itself cannot (phpdesktop).
     * Returns true when it was handed over; otherwise the browser follows the link itself.
     */
    public static function open(string $url, bool $local): bool
    {
        if (!$local || !preg_match('~^zotero://(select|open-pdf)/(library|groups/\d+)/items/[A-Z0-9]{8}(\?(page=\d+)?&?(annotation=[A-Z0-9]{8})?)?$~', $url) || !function_exists('proc_open')) {
            return false;
        }
        $cmd = match (PHP_OS_FAMILY) {
            'Windows' => ['explorer.exe', $url],
            'Darwin' => ['open', $url],
            default => ['xdg-open', $url],
        };
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $p = @proc_open($cmd, [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);
        if (!is_resource($p)) {
            return false;
        }
        $status = proc_close($p);
        return PHP_OS_FAMILY === 'Windows' || $status === 0;     // explorer.exe says 1 even when it opened the link
    }
}
