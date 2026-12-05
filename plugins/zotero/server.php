<?php
// The Zotero plugin, server side (see lib/zotero.php). Endpoints:
//
//   GET  /api/v1/zotero.search?q=words     items in Zotero: key, title, creators, year, type, publication, citekey, page
//   POST /api/v1/zotero.cite {"key"}       makes or updates the item's page; says its title
//   POST /api/v1/zotero.refresh {"page"}   updates one page's references, or all ({"all": true}, about 15 s at a time:
//                                          send the answer's "since" back to go on)
//   POST /api/v1/zotero.open {"url"}       opens a zotero:// link in Zotero, when the browser is on this computer
//
// Zotero's own complaints (not open, not allowed) come back as 503 with what to do.

declare(strict_types=1);

require_once __DIR__ . '/lib/zotero.php';

return function (PluginApi $notd): void {
    $zotero = function (callable $fn): array {
        try {
            return $fn(new ZoteroClient());
        } catch (ZoteroError $e) {
            throw new HttpError(503, 'zotero', $e->getMessage());
        }
    };
    $itemKey = function (mixed $key): string {
        fail_if(!is_string($key) || !preg_match('/^[A-Z0-9]{8}$/', $key), 400, 'bad_request', '"key" must be a Zotero item key (8 letters and digits).');
        return $key;
    };
    $notd->endpoint('search', [
        'GET' => fn(Request $r): array => $zotero(function (ZoteroClient $z) use ($r): array {
            $q = trim($r->string('q'));
            $pdo = Db::get();
            $items = [];
            foreach ($z->search($q) as $item) {
                $s = ZoteroItem::summary($item);
                $page = Zotero::findPage($pdo, $z, $s['key'], Zotero::state($pdo, $z, $s['key']));
                $items[] = $s + ['page' => $page['title'] ?? null];
            }
            return ['items' => $items];
        }),
    ]);
    $notd->endpoint('cite', [
        'POST' => function (Request $r) use ($zotero, $itemKey): array {
            $key = $itemKey($r->body()['key'] ?? null);
            return $zotero(fn(ZoteroClient $z): array => Zotero::cite(Db::get(), $z, $key));
        },
    ]);
    $notd->endpoint('refresh', [
        'POST' => function (Request $r) use ($zotero): array {
            $b = $r->body();
            $page = is_string($b['page'] ?? null) ? $b['page'] : null;
            if ($page === null && ($b['all'] ?? false) !== true) {
                throw new HttpError(400, 'bad_request', 'Say which reference: {"page": id}, or {"all": true}.');
            }
            $since = is_int($b['since'] ?? null) ? $b['since'] : null;
            return $zotero(fn(ZoteroClient $z): array => Zotero::refresh(Db::get(), $z, $page, ($b['force'] ?? false) === true, 15.0, $since));
        },
    ]);
    $notd->endpoint('open', [
        'POST' => function (Request $r) use ($zotero, $itemKey): array {
            $b = $r->body();
            $url = (string) ($b['url'] ?? '');
            if (isset($b['key'])) {
                $key = $itemKey($b['key']);
                $url = $zotero(fn(ZoteroClient $z): array => [ZoteroItem::selectUrl($z->linkLibrary(), $key)])[0];
            }
            if (!str_starts_with($url, 'zotero://')) {
                throw new HttpError(400, 'bad_request', 'Send a zotero:// link as "url", or an item key as "key".');
            }
            $proxied = isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_FORWARDED']) || isset($_SERVER['HTTP_X_REAL_IP']);
            $local = !$proxied && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
            return ['opened' => Zotero::open($url, $local), 'url' => $url];
        },
    ]);
};
