<?php
// GET /api/v1/page?title=... or ?id=...: a page and all its blocks. Past 2,000 blocks (or with
// &blocks=0) blocks is null, and &block=id gives that block, what is above it and what is under it.

declare(strict_types=1);

require_once __DIR__ . '/../core.php';

return [
    'GET' => function (Request $r): array {
        $text = fn(string $key) => is_string($r->query[$key] ?? null) ? $r->query[$key] : null;
        fail_if($text('id') === null && $text('title') === null, 400, 'bad_request', 'Give "title" or "id".');
        return Read::page(Db::get(), $text('title'), $text('id'), $text('blocks') === '0' ? 0 : PAGE_BLOCKS_MAX, $text('block'));
    },
];
