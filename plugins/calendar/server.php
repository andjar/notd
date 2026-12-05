<?php
// The calendar plugin, server side; see lib/calendar.php.
//
//   POST /api/v1/calendar.refresh  {} or {"id": …}   reads every subscription (or one) now; says what changed
//   POST /api/v1/calendar.add      (multipart)       an .ics file in "file" (or its text in "text"), put under
//                                                    "parent" (a note or page), else on the page "Calendar"
//   GET  /api/v1/calendar.pages                      pages with events right under them, shown by month
//
// Subscriptions are read by a job when the address is saved, then every hour
// (calendar_every, in minutes). Feeds are fetched as the RSS plugin fetches them.

declare(strict_types=1);

require_once dirname(__DIR__) . '/rss/lib/feed.php';
require_once __DIR__ . '/lib/calendar.php';

return function (PluginApi $notd): void {
    $notd->jobHandler('calendar.fetch', fn(array $payload): string => Calendar::job());
    $notd->onChange(fn(PDO $pdo, string $op, string $id) => Calendar::changed($pdo, $op, $id));
    $notd->endpoint('refresh', [
        'POST' => function (Request $r): array {
            $id = $r->body()['id'] ?? null;
            return ['calendars' => Calendar::refresh(Db::get(), true, is_string($id) ? $id : null)];
        },
    ]);
    $notd->endpoint('add', [
        'POST' => function (Request $r): array {
            $f = $r->files['file'] ?? null;
            $text = is_string($r->form['text'] ?? null) ? $r->form['text'] : null;
            if ($text === null) {
                fail_if(!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null),
                    400, 'bad_request', 'Send the calendar as multipart form data in the field "file" (or its text in "text").');
                $text = (string) file_get_contents($f['tmp_name']);
            }
            $parent = is_string($r->form['parent'] ?? null) && $r->form['parent'] !== '' ? $r->form['parent'] : null;
            return Calendar::import(Db::get(), $text, $parent);
        },
    ]);
    $notd->endpoint('pages', [
        'GET' => fn(Request $r): array => ['pages' => Calendar::pages(Db::get())],
    ]);
};
