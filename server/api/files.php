<?php
// POST /api/v1/files (multipart, field "file"): store a file; returns its node.

declare(strict_types=1);

require_once __DIR__ . '/../core.php';

return [
    'POST' => function (Request $r): array {
        $f = $r->files['file'] ?? null;
        if (!is_array($f) || !is_string($f['tmp_name'] ?? null)) {
            $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($r->files === [] && $r->form === [] && $len > ((int) ini_get('post_max_size') ?: PHP_INT_MAX) * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr(trim((string) ini_get('post_max_size')), -1))] ?? 1)) {   // PHP dropped a body over post_max_size
                throw new HttpError(413, 'too_large', 'The upload exceeds the server post_max_size limit.');
            }
            throw new HttpError(400, 'bad_request', 'Send the file as multipart form data in the field "file".');
        }
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $big = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            throw new HttpError($big ? 413 : 400, $big ? 'too_large' : 'bad_request', 'The upload failed (PHP error ' . $f['error'] . ').');
        }
        return Files::store(Db::get(), $f['tmp_name'], (string) ($f['name'] ?? ''));
    },
];
