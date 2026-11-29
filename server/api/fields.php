<?php
// GET /api/v1/fields: the fields in use, most used first: [{key, count, kind}], kind "date" or "number"
// when most of its values are. With ?key=status, that field's values: [{value, count}], most used first.

declare(strict_types=1);

require_once __DIR__ . '/../core.php';

return ['GET' => fn(Request $r): array => Read::fields(Db::get(), is_string($r->query['key'] ?? null) ? $r->query['key'] : null)];
