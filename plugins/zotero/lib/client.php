<?php
// Talking to the Zotero app on this computer: its local API (Zotero 7 and
// later, the web API's requests under http://127.0.0.1:23119/api/) and, for
// citation keys, Better BibTeX's JSON-RPC when it is installed. Zotero answers
// only programs on the same computer and only when "Allow other applications
// on this computer to communicate with Zotero" is on (Settings → Advanced); it
// refuses browsers, which is why notd's server asks, not the page.
//
// zotero_url (default http://127.0.0.1:23119) and zotero_library (users/0, your
// own library, or groups/<id>) in config.local.php. Only this computer's
// addresses are allowed, so the setting cannot point notd anywhere else.

declare(strict_types=1);

final class ZoteroError extends RuntimeException
{
}

final class ZoteroClient
{
    public const PAGE = 100;            // items per request (Zotero's most)
    public const OFF = 'Zotero did not answer. Is it open on this computer, with “Allow other applications on this computer to communicate with Zotero” on (Zotero → Settings → Advanced)?';

    /** @var callable(string $method, string $url, ?string $body): array{0: int, 1: string} */
    private $http;

    public function __construct(?callable $http = null, private ?string $base = null, private ?string $library = null)
    {
        $this->http = $http ?? [self::class, 'request'];
        $this->base ??= rtrim((string) Config::get('zotero_url', 'http://127.0.0.1:23119'), '/');
        $this->library ??= trim((string) Config::get('zotero_library', 'users/0'), '/');
        if (!preg_match('~^http://(127\.0\.0\.1|localhost|\[::1\])(:\d{1,5})?$~i', $this->base)) {
            throw new ZoteroError('zotero_url must be Zotero on this computer, such as http://127.0.0.1:23119.');
        }
        if (!preg_match('~^(users/\d+|groups/\d+)$~', $this->library)) {
            throw new ZoteroError('zotero_library must be users/0 (your library) or groups/<number>.');
        }
    }

    /** How Zotero's own links name the library: "library" for yours, "groups/123" for a group. */
    public function linkLibrary(): string
    {
        return str_starts_with($this->library, 'groups/') ? $this->library : 'library';
    }

    public function library(): string
    {
        return $this->library;
    }

    /** Items whose title, creators or year match the words, references only, newest first. */
    public function search(string $q, int $limit = 15): array
    {
        $items = $this->get('items/top', ['q' => $q, 'qmode' => 'titleCreatorYear', 'limit' => 50, 'sort' => 'dateModified', 'direction' => 'desc']);
        $items = array_values(array_filter($items, fn($i) => is_array($i) && !in_array($i['data']['itemType'] ?? '', ZoteroItem::NOT_REFERENCES, true)));
        return array_slice($items, 0, $limit);
    }

    /** One item, or a ZoteroError saying it is not there. */
    public function item(string $key): array
    {
        self::checkKey($key);
        $item = $this->get("items/$key");
        if (!is_array($item) || !isset($item['data'])) {
            throw new ZoteroError("Zotero has no item $key.");
        }
        return $item;
    }

    /** An item's children (its notes and attachments; an attachment's children are its annotations), all pages of them. */
    public function children(string $key): array
    {
        self::checkKey($key);
        $all = [];
        for ($start = 0; $start < 50 * self::PAGE; $start += self::PAGE) {
            $page = $this->get("items/$key/children", ['limit' => self::PAGE, 'start' => $start]);
            $all = [...$all, ...array_filter($page, 'is_array')];
            if (count($page) < self::PAGE) {
                break;
            }
        }
        return $all;
    }

    /** The citation key Better BibTeX gives the item, when it is installed and answers; else null. */
    public function betterBibtexKey(string $key): ?string
    {
        if ($this->library !== 'users/0') {
            return null;                  // Better BibTeX names group items by a library number we do not know
        }
        try {
            [$status, $body] = ($this->http)('POST', $this->base . '/better-bibtex/json-rpc',
                json_encode(['jsonrpc' => '2.0', 'method' => 'item.citationkey', 'params' => [[$key]], 'id' => 1]));
        } catch (Throwable) {
            return null;
        }
        $r = $status === 200 ? json_decode($body, true) : null;
        $result = is_array($r) && is_array($r['result'] ?? null) ? $r['result'] : [];
        $found = $result[$key] ?? $result["1:$key"] ?? null;
        $clean = is_string($found) ? ZoteroItem::cleanKey($found) : '';
        return $clean === '' ? null : $clean;
    }

    /** A GET under the library: the decoded JSON, or a ZoteroError that says what to do. */
    public function get(string $path, array $query = []): array
    {
        $url = "{$this->base}/api/{$this->library}/$path" . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        try {
            [$status, $body] = ($this->http)('GET', $url, null);
        } catch (ZoteroError $e) {
            throw $e;
        } catch (Throwable) {
            throw new ZoteroError(self::OFF);
        }
        if ($status === 403) {
            throw new ZoteroError('Zotero is open but does not let other programs read it: in Zotero → Settings → Advanced, turn on “Allow other applications on this computer to communicate with Zotero”.');
        }
        if ($status === 404) {
            throw new ZoteroError(str_contains($path, '/') && preg_match('~^items/([A-Z0-9]{8})~', $path, $m) ? "Zotero has no item {$m[1]} (was it deleted?)." : 'This Zotero has no local API: Zotero 7 or later has.');
        }
        if ($status === 400 && str_ends_with($path, '/children')) {
            throw new ZoteroError('This Zotero does not give out annotations; a newer Zotero does.');
        }
        if ($status < 200 || $status >= 300) {
            throw new ZoteroError("Zotero answered $status.");
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ZoteroError('Zotero answered with something that is not JSON.');
        }
        return $data;
    }

    public static function checkKey(string $key): void
    {
        if (!preg_match('/^[A-Z0-9]{8}$/', $key)) {
            throw new ZoteroError("\"$key\" is not a Zotero item key.");
        }
    }

    /** One HTTP request to Zotero: [status, body]. Throws when nothing answers. */
    public static function request(string $method, string $url, ?string $body): array
    {
        $headers = ['Zotero-API-Version: 3', 'User-Agent: notd/4 (zotero plugin)', 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '']        // Zotero is on this computer: never through a proxy set for the web
                + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
            $out = curl_exec($c);
            if ($out === false) {
                throw new ZoteroError(self::OFF);
            }
            return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), (string) $out];
        }
        if (!ini_get('allow_url_fopen')) {
            throw new ZoteroError('PHP cannot reach Zotero here: turn on allow_url_fopen or the curl extension.');
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers) . "\r\n", 'content' => $body ?? '',
            'timeout' => 20, 'follow_location' => 0, 'ignore_errors' => true]]);
        $out = @file_get_contents($url, false, $ctx);
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = 0;
        foreach ($lines as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($out === false || $status === 0) {
            throw new ZoteroError(self::OFF);
        }
        return [$status, (string) $out];
    }
}
