<?php
// Files: uploads are stored once per identical content, under
// data/files/YYYY/MM/<sha256>.<ext>, each described by a node of kind "file".

declare(strict_types=1);

/** Allowed extensions and the content types they may have (as PHP's finfo sees them). */
const OLE = ['application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'];   // what finfo may call an old Office file
const FILE_TYPES = [
    'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'gif' => ['image/gif'],
    'webp' => ['image/webp'], 'avif' => ['image/avif'], 'svg' => ['image/svg+xml', 'text/xml', 'text/plain'],
    'pdf' => ['application/pdf'], 'txt' => ['text/plain'], 'md' => ['text/plain', 'text/markdown'],
    'csv' => ['text/csv', 'text/plain', 'application/csv'], 'json' => ['application/json', 'text/plain'], 'excalidraw' => ['application/json', 'text/plain'],
    'mp3' => ['audio/mpeg'], 'm4a' => ['audio/mp4', 'audio/x-m4a'], 'wav' => ['audio/x-wav', 'audio/wav'],
    'ogg' => ['audio/ogg', 'video/ogg'], 'mp4' => ['video/mp4'], 'webm' => ['video/webm'],
    'zip' => ['application/zip'], 'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'], 'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
    'doc' => ['application/msword', ...OLE], 'xls' => ['application/vnd.ms-excel', ...OLE], 'ppt' => ['application/vnd.ms-powerpoint', ...OLE], 'msg' => ['application/vnd.ms-outlook', ...OLE],
    'rtf' => ['text/rtf', 'application/rtf', 'text/plain'], 'tif' => ['image/tiff'], 'tiff' => ['image/tiff'], 'eml' => ['message/rfc822', 'text/plain'],
];
const FILE_MAX_BYTES = 50 * 1024 * 1024;

final class Files
{
    /**
     * Stores a file and returns its node. An identical file that is already stored returns
     * the existing node, so the same content is never kept twice.
     */
    public static function store(PDO $pdo, string $tmpPath, string $name): array
    {
        fail_if(!mb_check_encoding($name, 'UTF-8'), 400, 'bad_request', 'File name must be valid UTF-8.');
        $parts = preg_split('#[/\\\\]#', $name) ?: [''];
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) end($parts)) ?? '');
        if (mb_strlen($name) > TITLE_MAX) {
            $extTmp = pathinfo($name, PATHINFO_EXTENSION);
            $suffix = $extTmp !== '' ? ".$extTmp" : '';
            $name = mb_substr($name, 0, max(1, TITLE_MAX - mb_strlen($suffix))) . $suffix;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = self::types();
        fail_if($name === '' || !isset($types[$ext]), 415, 'bad_type', "Files of type .$ext are not accepted.");
        $size = filesize($tmpPath);
        fail_if($size === false || $size > FILE_MAX_BYTES, 413, 'too_large', 'A file can be at most ' . (FILE_MAX_BYTES >> 20) . ' MB.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: 'application/octet-stream';
        $isText = in_array('text/plain', $types[$ext], true) && self::isUtf8File($tmpPath);
        fail_if(!in_array($mime, $types[$ext], true) && !$isText, 415, 'bad_type', "The content ($mime) does not match the name .$ext.");
        $mime = $types[$ext][0];
        $sha = hash_file('sha256', $tmpPath);
        $createdFile = null;
        try {
            return Db::write($pdo, function (PDO $pdo) use ($tmpPath, $name, $ext, $size, $mime, $sha, &$createdFile): array {
                $st = $pdo->prepare('SELECT node_id FROM files WHERE sha256 = ?');
                $st->execute([$sha]);
                if (($existing = $st->fetchColumn()) !== false) {
                    return self::node($pdo, $existing);
                }
                $rel = 'files/' . gmdate('Y/m') . "/$sha.$ext";
                $abs = Config::dataDir() . '/' . $rel;
                if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0770, true) && !is_dir(dirname($abs))) {
                    throw new RuntimeException('Cannot create ' . dirname($abs));
                }
                if (!is_file($abs)) {
                    if (!copy($tmpPath, $abs)) {
                        throw new RuntimeException("Cannot write $abs");
                    }
                    $createdFile = $abs;
                }
                $id = new_id();
                $now = now_ms();
                $pdo->prepare("INSERT INTO nodes (id, kind, page_id, title, created, updated) VALUES (?, 'file', ?, ?, ?, ?)")
                    ->execute([$id, $id, $name, $now, $now]);
                $pdo->prepare('INSERT INTO files (node_id, sha256, size, mime, path) VALUES (?, ?, ?, ?, ?)')->execute([$id, $sha, $size, $mime, $rel]);
                Ops::changed($pdo, 'create', $id);
                return self::node($pdo, $id);
            });
        } catch (Throwable $e) {
            if ($createdFile !== null && is_file($createdFile)) {
                @unlink($createdFile);
            }
            throw $e;
        }
    }

    /** Extra file types plugins may register: ext => [canonical mime, accepted finfo mimes...]. */
    public static array $extraTypes = [];

    public static function types(): array
    {
        return self::$extraTypes + FILE_TYPES;
    }

    /** Streams a file in chunks to verify UTF-8 without loading 50 MB into RAM. */
    private static function isUtf8File(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return false;
        }
        $carry = '';
        try {
            while (!feof($h)) {
                $chunk = $carry . (string) fread($h, 65536);
                $carry = '';
                $len = strlen($chunk);
                if (!feof($h) && $len > 0) {
                    // Hold up to 3 trailing bytes if they start an incomplete multi-byte UTF-8 sequence.
                    $cut = 0;
                    for ($i = 1; $i <= min(3, $len); $i++) {
                        $b = ord($chunk[$len - $i]);
                        if (($b & 0xC0) !== 0x80) {
                            $need = ($b & 0xE0) === 0xC0 ? 2 : (($b & 0xF0) === 0xE0 ? 3 : (($b & 0xF8) === 0xF0 ? 4 : 1));
                            if ($need > $i) {
                                $cut = $i;
                            }
                            break;
                        }
                    }
                    if ($cut > 0) {
                        $carry = substr($chunk, $len - $cut);
                        $chunk = substr($chunk, 0, $len - $cut);
                    }
                }
                if ($chunk !== '' && !mb_check_encoding($chunk, 'UTF-8')) {
                    return false;
                }
            }
            return $carry === '' || mb_check_encoding($carry, 'UTF-8');
        } finally {
            fclose($h);
        }
    }

    /** A file node with its file details: sha256, size, mime, url. */
    public static function node(PDO $pdo, string $id): array
    {
        $st = $pdo->prepare('SELECT n.*, f.sha256, f.size, f.mime, f.path FROM nodes n JOIN files f ON f.node_id = n.id WHERE n.id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        fail_if($row === false, 404, 'not_found', "No file $id.");
        return Nodes::shape($row) + ['sha256' => $row['sha256'], 'size' => (int) $row['size'], 'mime' => $row['mime'],
            'url' => 'api/v1/file?id=' . $row['id'], 'path' => $row['path']];
    }

    public static function response(PDO $pdo, string $id): FileResponse
    {
        $f = self::node($pdo, $id);
        $abs = Config::dataDir() . '/' . $f['path'];
        fail_if(!is_file($abs), 404, 'not_found', "The content of file $id is missing; run tools/verify.php.");
        return new FileResponse($abs, $f['mime'], $f['title'], $f['sha256']);
    }

    /**
     * Checks every stored file: missing content, content that does not match its SHA-256, and
     * files in the folder that no node describes. With $clean, the last are deleted.
     */
    public static function verify(PDO $pdo, bool $clean = false): array
    {
        $dir = rtrim(str_replace('\\', '/', Config::dataDir()), '/');
        $report = ['checked' => 0, 'missing' => [], 'corrupt' => [], 'orphans' => []];
        $known = [];
        foreach ($pdo->query('SELECT node_id, sha256, path FROM files') as $row) {
            $report['checked']++;
            $relPath = str_replace('\\', '/', (string) $row['path']);
            $known[$relPath] = true;
            $abs = "$dir/$relPath";
            if (!is_file($abs)) {
                $report['missing'][] = $relPath;
            } elseif (hash_file('sha256', $abs) !== $row['sha256']) {
                $report['corrupt'][] = $relPath;
            }
        }
        if (is_dir("$dir/files")) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$dir/files", FilesystemIterator::SKIP_DOTS)) as $f) {
                $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1);
                if (!isset($known[$rel])) {
                    $report['orphans'][] = $rel;
                    if ($clean) {
                        unlink($f->getPathname());
                    }
                }
            }
        }
        return $report;
    }
}
