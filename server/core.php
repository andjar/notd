<?php
// Loads the core and wires its parts together. Endpoints, tools and tests
// require this one file.

declare(strict_types=1);

require_once __DIR__ . '/http.php';
if (PHP_SAPI === 'cli') {                   // tools and tests; requests are checked in Http::dispatch
    try { Http::requireExtensions(); } catch (HttpError $e) { fwrite(STDERR, "notd: {$e->getMessage()}\n"); exit(1); }
}

foreach (['db', 'nodes', 'sortkeys', 'ops', 'indexer', 'read', 'search', 'query', 'files', 'feed', 'auth', 'markdown', 'plugins', 'actions', 'jobs'] as $part) {
    require_once __DIR__ . "/$part.php";       // in this order: each needs only those before it
}

$tz = Config::get('timezone');
if ($tz !== null && $tz !== '' && !@date_default_timezone_set($tz)) {
    error_log("notd: ignoring unknown timezone \"$tz\"");
}
Ops::$listeners['index'] = [Indexer::class, 'onChange'];
Ops::$listeners['search'] = [Search::class, 'onChange'];
