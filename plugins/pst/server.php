<?php
// The Outlook archive plugin, server side. The browser uploads a .pst file in
// pieces, starts its import, and then asks for one step after another until it
// is done; see lib/import.php. The command-line tool (pst.php) does the same
// with a file on this computer, in one go.
//
//   GET  /api/v1/pst.status               unfinished imports, and how big a piece may be
//   POST /api/v1/pst.upload  (multipart)  id, offset, piece: one piece of an archive
//   POST /api/v1/pst.start   {id, name}   reads the uploaded archive's folders and items
//   POST /api/v1/pst.step    {id}         imports the next items, for a few seconds
//   POST /api/v1/pst.cancel  {id}         stops, and removes the uploaded archive

declare(strict_types=1);

require_once __DIR__ . '/lib/import.php';

return function (PluginApi $notd): void {
    $id = function (mixed $id): string {
        if (!is_string($id) || !PstImport::validId($id)) {
            throw new HttpError(400, 'bad_request', '"id" must be 16 hexadecimal digits.');
        }
        return $id;
    };
    $bytes = function (string $v): int {
        $v = trim($v);
        $n = (int) $v;
        if ($n <= 0) {
            return PHP_INT_MAX; // 0 means unlimited in php.ini
        }
        return $n * (['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower(substr($v, -1))] ?? 1);
    };
    $notd->endpoint('status', [
        'GET' => function (Request $r) use ($bytes): array {
            $limit = min($bytes(ini_get('upload_max_filesize') ?: '2M'), $bytes(ini_get('post_max_size') ?: '8M'));
            $piece = min(8 * 1024 * 1024, max(64 * 1024, $limit - min(64 * 1024, intdiv($limit, 4))));
            return ['imports' => PstImport::unfinished(), 'piece' => $piece];
        },
    ]);
    $notd->endpoint('upload', [
        'POST' => function (Request $r) use ($id): array {
            $upload = $id($r->form['id'] ?? null);
            $offset = (int) ($r->form['offset'] ?? -1);
            $f = $r->files['piece'] ?? null;
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new HttpError(400, 'bad_request', 'Send the piece as multipart form data in the field "piece" (it may be larger than upload_max_filesize allows).');
            }
            $maxBytes = (int) Config::get('pst_max_bytes', (string) (2 * 1024 * 1024 * 1024));
            $path = PstImport::dir() . "/$upload.pst";
            $out = fopen($path, 'c+b');
            if ($out === false) {
                throw new RuntimeException('Cannot open upload file.');
            }
            try {
                flock($out, LOCK_EX);
                fseek($out, 0, SEEK_END);
                $size = (int) ftell($out);
                if ($offset !== $size) {
                    throw new HttpError(409, 'conflict', "The upload has $size bytes; send the piece from there.");
                }
                $pieceSize = (int) filesize($f['tmp_name']);
                if ($size + $pieceSize > $maxBytes) {
                    throw new HttpError(413, 'too_large', 'The uploaded archive exceeds the server limit.');
                }
                $in = fopen($f['tmp_name'], 'rb');
                if ($in === false) {
                    throw new RuntimeException('Cannot read uploaded piece.');
                }
                try {
                    stream_copy_to_stream($in, $out);
                } finally {
                    fclose($in);
                }
                fflush($out);
                fseek($out, 0, SEEK_END);
                return ['size' => (int) ftell($out)];
            } finally {
                flock($out, LOCK_UN);
                fclose($out);
            }
        },
    ]);
    $notd->endpoint('start', [
        'POST' => function (Request $r) use ($id): array {
            $upload = $id($r->body()['id'] ?? null);
            $path = PstImport::dir() . "/$upload.pst";
            if (!is_file($path)) {
                throw new HttpError(404, 'not_found', 'Nothing was uploaded under that id.');
            }
            try {
                return PstImport::plan($path, basename((string) ($r->body()['name'] ?? 'archive.pst')), $upload, true);
            } catch (RuntimeException $e) {
                PstImport::cancel($upload);
                throw new HttpError(422, 'not_pst', $e->getMessage());
            }
        },
    ]);
    $notd->endpoint('step', [
        'POST' => fn(Request $r): array => PstImport::step(Db::get(), $id($r->body()['id'] ?? null)),
    ]);
    $notd->endpoint('cancel', [
        'POST' => function (Request $r) use ($id): array {
            PstImport::cancel($id($r->body()['id'] ?? null));
            return ['ok' => true];
        },
    ]);
};
