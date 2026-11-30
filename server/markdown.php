<?php
// Markdown export: one file per page, written so that the same notebook always
// gives the same bytes, and only files whose content changed are touched. This
// is what the git plugin commits, and what import reads back.
//
//   journals/2026-11-25.md     pages/Østfold.md     files/2026/11/<sha256>.png
//
// A page file:
//
//   title:: Østfold
//   {alias:: Ostfold}            <- the page's own text, if any
//
//   - Fredrikstad                <- blocks as a bulleted outline, two spaces per level
//     id:: 0192f6a0-...          <- only for blocks that something refers to
//     collapsed:: true
//     - a second line of a block is indented under its bullet
//
// Links to stored files, ](file:<id>), are written as relative paths to the
// copy under files/, so the export reads well in any Markdown tool.

declare(strict_types=1);

final class Markdown
{
    private const RESERVED_WIN = '/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i';

    /** Writes the whole notebook to $dir; returns ['written' => n, 'unchanged' => n, 'deleted' => n]. */
    public static function export(PDO $pdo, string $dir): array
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $stats = ['written' => 0, 'unchanged' => 0, 'deleted' => 0];
        $snapshot = self::snapshot($pdo);
        $files = [];
        $keepFiles = [];
        foreach ($snapshot['files'] as $row) {
            $files[$row['node_id']] = $row['path'];
            $keepFiles[$row['path']] = true;
            $stats[self::put("$dir/{$row['path']}", null, Config::dataDir() . '/' . $row['path'], $row['sha256'])]++;
        }
        $keep = [];
        foreach ($snapshot['pages'] as [$page, $blocks]) {
            if ($blocks === [] && trim($page['text']) === '' && Read::isJournalTitle($page['title'])) {
                continue; // a journal day that was opened but never written in
            }
            $rel = self::fileName($page);
            $keep[$rel] = true;
            $stats[self::put("$dir/$rel", self::page($page, $blocks, $snapshot['referenced'], $files))]++;
        }
        foreach (['pages', 'journals'] as $sub) {
            if (!is_dir("$dir/$sub")) {
                continue;
            }
            foreach (new DirectoryIterator("$dir/$sub") as $f) {
                if (!$f->isFile() || !str_ends_with($f->getFilename(), '.md')) {
                    continue;
                }
                $rel = "$sub/" . $f->getFilename();
                if (!isset($keep[$rel]) && unlink($f->getPathname())) {
                    $stats['deleted']++;
                }
            }
        }
        if (is_dir("$dir/files")) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$dir/files", FilesystemIterator::SKIP_DOTS)) as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1);
                if (!isset($keepFiles[$rel]) && unlink($f->getPathname())) {
                    $stats['deleted']++;
                }
            }
        }
        return $stats;
    }

    /** Reads a consistent snapshot of pages, blocks, referenced ids and files. */
    private static function snapshot(PDO $pdo): array
    {
        $inTx = $pdo->inTransaction();
        if (!$inTx) {
            $pdo->exec('BEGIN');
        }
        try {
            $referenced = array_flip($pdo->query("SELECT DISTINCT target FROM links WHERE kind IN ('ref', 'embed')")->fetchAll(PDO::FETCH_COLUMN));
            $files = $pdo->query('SELECT node_id, path, sha256 FROM files')->fetchAll();
            $pages = [];
            foreach ($pdo->query("SELECT id FROM nodes WHERE kind IN ('page', 'doc') ORDER BY title_key")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $page = Nodes::get($pdo, $id);
                if ($page !== null) {
                    $pages[] = [$page, Read::descendants($pdo, $id)];
                }
            }
            if (!$inTx) {
                $pdo->exec('COMMIT');
            }
            return ['referenced' => $referenced, 'files' => $files, 'pages' => $pages];
        } catch (Throwable $e) {
            if (!$inTx && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /** The Markdown of one page. */
    public static function page(array $page, array $blocks, array $referenced = [], array $files = []): string
    {
        $out = 'title:: ' . $page['title'] . "\n";
        if (($page['kind'] ?? 'page') === 'doc') {
            $out .= "kind:: doc\n";
        }
        if (trim($page['text']) !== '') {
            $body = self::fileLinks(rtrim(self::lf($page['text']), "\n"), $files);
            $out .= preg_replace('/^(\\\\*)(- |\* |\+ |(?:title|kind)::)/im', '\\\\$1$2', $body) . "\n";
        }
        $depth = [$page['id'] => -1];
        $out .= $blocks ? "\n" : '';
        foreach ($blocks as $b) {
            $d = $depth[$b['id']] = $depth[$b['parent']] + 1;
            $pad = str_repeat('  ', $d);
            $lines = explode("\n", self::fileLinks(self::lf($b['text']), $files));
            $first = array_shift($lines);
            $out .= $pad . ($first === '' ? '-' : "- $first") . "\n";
            if (isset($referenced[$b['id']])) {
                $out .= "$pad  id:: {$b['id']}\n";
            }
            if ($b['collapsed']) {
                $out .= "$pad  collapsed:: true\n";
            }
            $fence = null;
            foreach ($lines as $line) {
                if (preg_match('/^\s*(```|~~~)/', $line, $fm)) {
                    $fence = $fence === null ? $fm[1] : ($fence === $fm[1] ? null : $fence);
                } elseif ($fence === null) {
                    $line = preg_replace('/^(\\\\*)(- |\* |\+ |(?:id|collapsed)::)/i', '\\\\$1$2', $line) ?? $line;
                }
                $out .= ($line === '' ? '' : "$pad  $line") . "\n";
            }
        }
        return $out;
    }

    /**
     * Strict lossless parser for Markdown produced by Markdown::page().
     * $pathToFileId maps "files/YYYY/MM/<sha>.ext" => "<file node uuid>".
     * Returns ['title', 'kind', 'text', 'blocks' => [['id', 'text', 'collapsed', 'children']]].
     */
    public static function parse(string $md, string $fallbackTitle = '', array $pathToFileId = []): array
    {
        $md = self::lf(preg_replace('/^\xEF\xBB\xBF/', '', $md) ?? $md);
        if (str_ends_with($md, "\n")) {
            $md = substr($md, 0, -1);
        }
        $title = $fallbackTitle;
        $kind = 'page';
        $root = ['children' => []];
        $stack = [[-1, &$root]];
        $head = [];
        $cur = null;
        $fence = null;
        $restoreFiles = function (string $text) use ($pathToFileId): string {
            if (!$pathToFileId) {
                return $text;
            }
            return preg_replace_callback('/\]\(\.\.\/(files\/[^)\s]+)\)/', fn($m) => isset($pathToFileId[$m[1]])
                ? '](file:' . $pathToFileId[$m[1]] . ')' : $m[0], $text) ?? $text;
        };
        foreach (explode("\n", $md) as $line) {
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            if ($fence === null && preg_match('/^ *-($| (.*)$)/', $line, $m)) {
                while ($stack[count($stack) - 1][0] >= $indent) {
                    array_pop($stack);
                }
                $parent = &$stack[count($stack) - 1][1];
                $parent['children'][] = ['id' => null, 'lines' => [$m[2] ?? ''], 'collapsed' => false, 'children' => [], 'indent' => $indent, 'meta' => true];
                $cur = &$parent['children'][count($parent['children']) - 1];
                $stack[] = [$indent, &$cur];
                unset($parent);
                continue;
            }
            if ($cur === null) {
                $head[] = $line;
                continue;
            }
            $body = $line === '' ? '' : substr($line, min($indent, $cur['indent'] + 2));
            if ($cur['meta'] && $fence === null && preg_match('/^(id|collapsed)::\s*(.*)$/i', $body, $pm)) {
                $k = strtolower($pm[1]);
                if ($k === 'id' && is_id(strtolower(trim($pm[2])))) {
                    $cur['id'] = strtolower(trim($pm[2]));
                    continue;
                }
                if ($k === 'collapsed' && trim($pm[2]) === 'true') {
                    $cur['collapsed'] = true;
                    continue;
                }
            }
            $cur['meta'] = false;
            if (preg_match('/^\s*(```|~~~)/', $body, $fm)) {
                $fence = $fence === null ? $fm[1] : ($fence === $fm[1] ? null : $fence);
            } elseif ($fence === null) {
                $body = preg_replace('/^\\\\(\\\\*)(- |\* |\+ |(?:id|collapsed)::)/i', '$1$2', $body) ?? $body;
            }
            $cur['lines'][] = $body;
        }
        unset($cur);
        $pageLines = [];
        $inHeader = true;
        foreach ($head as $line) {
            if ($inHeader && preg_match('/^(title|kind):: ?(.*)$/i', $line, $m)) {
                if (strtolower($m[1]) === 'title') {
                    $title = trim($m[2]);
                } elseif (strtolower($m[1]) === 'kind' && trim($m[2]) === 'doc') {
                    $kind = 'doc';
                }
                continue;
            }
            $inHeader = false;
            $pageLines[] = preg_replace('/^\\\\(\\\\*)(- |\* |\+ |(?:title|kind)::)/i', '$1$2', $line) ?? $line;
        }
        while ($pageLines !== [] && end($pageLines) === '') {
            array_pop($pageLines);
        }
        $finish = function (array $b) use (&$finish, $restoreFiles): array {
            return [
                'id' => $b['id'],
                'text' => $restoreFiles(implode("\n", $b['lines'])),
                'collapsed' => $b['collapsed'],
                'children' => array_map($finish, $b['children']),
            ];
        };
        return [
            'title' => trim($title),
            'kind' => $kind,
            'text' => $restoreFiles(implode("\n", $pageLines)),
            'blocks' => array_map($finish, $root['children']),
        ];
    }

    /** journals/<date>.md for journal pages, pages/<title>.md for the rest; names safe on every file system. */
    public static function fileName(array $page): string
    {
        $title = $page['title'];
        if (Read::isJournalTitle($title)) {
            return "journals/$title.md";
        }
        $name = preg_replace_callback('/[\x00-\x1F\x7F\/\\\\:*?"<>|%]|^\.|\.$/u', fn($m) => sprintf('%%%02X', ord($m[0])), $title);
        if (preg_match(self::RESERVED_WIN, $name)) {
            $name = sprintf('%%%02X', ord($name[0])) . substr($name, 1);
        }
        if (strlen($name) > 200) {
            $name = mb_strcut($name, 0, 180, 'UTF-8') . '~' . substr(hash('sha256', $title), 0, 12);
        }
        return "pages/$name.md";
    }

    private static function fileLinks(string $text, array $files): string
    {
        return preg_replace_callback('/\]\(file:(' . UUID_RE . ')\)/i', fn($m) => isset($files[strtolower($m[1])])
            ? '](../' . $files[strtolower($m[1])] . ')' : $m[0], $text) ?? $text;
    }

    private static function lf(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** Writes $content (or copies $source) to $path unless it already holds exactly that. */
    private static function put(string $path, ?string $content, ?string $source = null, ?string $sourceSha = null): string
    {
        if (is_file($path)) {
            if ($source !== null) {
                $same = filesize($path) === filesize($source) && ($sourceSha !== null
                    ? (filemtime($path) >= filemtime($source) || hash_file('sha256', $path) === $sourceSha)
                    : hash_file('sha256', $path) === hash_file('sha256', $source));
                if ($same) {
                    return 'unchanged';
                }
            } elseif (file_get_contents($path) === $content) {
                return 'unchanged';
            }
        }
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0770, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create ' . dirname($path));
        }
        $ok = $source !== null ? copy($source, $path) : file_put_contents($path, $content, LOCK_EX) !== false;
        if (!$ok) {
            throw new RuntimeException("Cannot write $path");
        }
        return 'written';
    }
}
