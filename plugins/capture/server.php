<?php
// The capture plugin, server side: POST /api/v1/capture.add with {url, title, text, note, to,
// day, key} adds a web page as a note on the inbox page (capture_page in the config, "Inbox"
// by default) or on today's journal page; see lib/capture.php.

declare(strict_types=1);

require_once __DIR__ . '/lib/capture.php';

return function (PluginApi $notd): void {
    $notd->endpoint('add', [
        'POST' => fn(Request $r): array => Capture::add(Db::get(), $r->body(), (string) $notd->config('capture_page', 'Inbox')),
    ]);
};
