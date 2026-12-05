<?php
// Reading a feed: fetching it over HTTP(S) and turning RSS 2.0, RSS 1.0 (RDF)
// or Atom into a title and a list of items. Elements are found by their local
// name, so the namespaces feeds actually use (dc:date, content:encoded, Atom
// in an RSS channel) all work. No external entities are ever loaded.

declare(strict_types=1);

final class FeedReader
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Checks that $url is a public http(s) URL (unless rss_allow_private=1). */
    public static function checkUrl(string $url): void
    {
        if (preg_match('/[\r\n\x00]/', $url) || !preg_match('~^https?://[^\s/]+~i', $url)) {
            throw new RuntimeException('A feed address starts with http:// or https://.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException('A feed address starts with http:// or https://.');
        }
        if (class_exists(Config::class, false) && Config::get('rss_allow_private') === '1') {
            return;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new RuntimeException("Refusing to fetch private host $host.");
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : [];
        if (!$ips) {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $rec) {
                $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
            if (!$ips) {
                $ips = @gethostbynamel($host) ?: [];
            }
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException("Refusing to fetch private address for $host.");
            }
        }
    }

    /** The body at an http(s) address, following up to 5 validated redirects, or an exception saying why not. */
    public static function get(string $url, int $timeout = 15): string
    {
        $agent = 'notd/4 (feed reader)';
        $current = $url;
        for ($hops = 0; $hops <= 5; $hops++) {
            self::checkUrl($current);
            [$status, $body, $location] = self::fetchOnce($current, $timeout, $agent);
            if ($status >= 300 && $status < 400 && $location !== null) {
                if ($hops === 5) {
                    throw new RuntimeException('Too many redirects.');
                }
                $current = self::resolveUrl($current, $location);
                continue;
            }
            if ($status >= 400) {
                throw new RuntimeException("The server answered $status.");
            }
            return $body;
        }
        throw new RuntimeException('Too many redirects.');
    }

    /** @return array{0: int, 1: string, 2: ?string} */
    private static function fetchOnce(string $url, int $timeout, string $agent): array
    {
        if (ini_get('allow_url_fopen')) {          // the stream wrapper uses the system's certificates, on Windows too
            $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 0, 'max_redirects' => 0,
                'user_agent' => $agent, 'header' => "Accept: application/rss+xml, application/atom+xml, application/xml, text/xml, */*\r\n", 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES);
            $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
            $status = self::status($headers);
            if ($body === false || $status === 0) {
                throw new RuntimeException('Could not reach ' . parse_url($url, PHP_URL_HOST) . '.');
            }
            return [$status, (string) $body, self::location($headers)];
        }
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            $buf = '';
            $headers = [];
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => $agent,
                CURLOPT_ENCODING => '',
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                    $headers[] = trim($line);
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buf): int {
                    $left = self::MAX_BYTES - strlen($buf);
                    if ($left <= 0) {
                        return 0;
                    }
                    $buf .= substr($chunk, 0, $left);
                    return strlen($chunk);
                },
            ] + (defined('CURLSSLOPT_NATIVE_CA') ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : []));
            $ok = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $error = curl_error($c);
            if (!$ok && strlen($buf) < self::MAX_BYTES) {
                throw new RuntimeException('Could not reach ' . parse_url($url, PHP_URL_HOST) . ": $error");
            }
            return [$status, $buf, self::location($headers)];
        }
        throw new RuntimeException('PHP cannot fetch web pages here: turn on allow_url_fopen or the curl extension.');
    }

    private static function location(array $headers): ?string
    {
        foreach ($headers as $h) {
            if (preg_match('/^Location:\s*(\S+)/i', $h, $m)) {
                return trim($m[1]);
            }
        }
        return null;
    }

    private static function resolveUrl(string $base, string $rel): string
    {
        if (preg_match('~^https?://~i', $rel)) {
            return $rel;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($rel, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $rel;
        }
        if (str_starts_with($rel, '/')) {
            return $origin . $rel;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/') ?? '/';
        return $origin . $dir . $rel;
    }

    /** The status of the last response in a list of headers (after redirects). */
    private static function status(array $headers): int
    {
        $status = 0;
        foreach ($headers as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }

    /** ['title' => string, 'items' => list of ['id', 'title', 'link', 'published' (Y-m-d H:i on this server's clock, or ''), 'summary'] in the feed's order]. */
    public static function parse(string $xml): array
    {
        $doc = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $ok = $xml !== '' && $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        $root = $ok ? $doc->documentElement : null;
        if ($root === null || !in_array($root->localName, ['rss', 'RDF', 'feed'], true)) {
            throw new RuntimeException('This is not an RSS or Atom feed.');
        }
        $channel = $root->localName === 'feed' ? $root : (self::child($root, 'channel') ?? $root);
        $items = [];
        $itemName = $root->localName === 'feed' ? 'entry' : 'item';
        $containers = $root->localName === 'RDF' ? [$root, $channel] : [$channel];
        foreach ($containers as $container) {
            foreach (self::children($container, $itemName) as $el) {
                $items[] = self::item($el);
            }
        }
        return ['title' => self::text(self::child($channel, 'title')), 'items' => array_values(array_filter($items, fn($i) => $i['id'] !== ''))];
    }

    private static function item(DOMElement $el): array
    {
        $link = '';
        foreach (self::children($el, 'link') as $l) {
            $href = $l->getAttribute('href');
            $rel = $l->getAttribute('rel') ?: 'alternate';
            if ($href !== '' && $rel === 'alternate') {
                $link = $href;
                break;
            }
            if ($href === '' && trim($l->textContent) !== '') {
                $link = trim($l->textContent);
                break;
            }
        }
        $link = trim(preg_replace('/[\r\n\x00]+/', '', $link) ?? '');
        if ($link !== '' && !preg_match('~^https?://~i', $link)) {
            $link = '';
        }
        $published = '';
        foreach (['pubDate', 'published', 'updated', 'date', 'issued'] as $name) {
            $t = self::text(self::child($el, $name));
            $ts = $t === '' ? false : strtotime($t);
            if ($ts !== false) {
                $published = date('Y-m-d H:i', $ts);
                break;
            }
        }
        $summary = '';
        foreach (['description', 'summary', 'encoded', 'content'] as $name) {
            $summary = self::plain(self::child($el, $name)?->textContent ?? '');
            if ($summary !== '') {
                break;
            }
        }
        $title = self::plain(self::child($el, 'title')?->textContent ?? '');
        $guid = self::text(self::child($el, 'guid')) ?: self::text(self::child($el, 'id')) ?: $link ?: $el->getAttributeNS('http://www.w3.org/1999/02/22-rdf-syntax-ns#', 'about');
        return ['id' => $guid ?: ($title !== '' ? sha1($title . $published) : ''), 'title' => $title, 'link' => $link, 'published' => $published, 'summary' => $summary];
    }

    /** HTML or text as one line of plain text. */
    public static function plain(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $s) ?? $s;
        $s = html_entity_decode(strip_tags(preg_replace('~<(br|/p|/div|/li)\b[^>]*>~i', ' ', $s) ?? $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private static function text(?DOMElement $el): string
    {
        return $el === null ? '' : trim($el->textContent);
    }

    private static function child(DOMElement $el, string $name): ?DOMElement
    {
        return self::children($el, $name)[0] ?? null;
    }

    /** @return list<DOMElement> */
    private static function children(DOMElement $el, string $name): array
    {
        $out = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name) {
                $out[] = $c;
            }
        }
        return $out;
    }
}
