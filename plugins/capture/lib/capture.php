<?php
// Capture: a web page (its address, title and the text selected on it) and a note of your own
// become one note, at the end of the inbox page or of today's journal page:
//
//   [The page's title](https://example.org/article) {captured:: 2026-12-05 00:56}
//   Your note, with #tags or TODO if you like
//     > the text you had selected
//
// The page's title and the selected text come from another site, so links, fields and widgets
// in them are made harmless; your own note is written as you typed it.

declare(strict_types=1);

final class Capture
{
    public const MAX_QUOTE = 10000;

    /**
     * Adds a capture. $in: url, title, text (the selection), note, to ('inbox' or 'today'), day
     * (today's date where the capture was made, YYYY-MM-DD) and key (the same key gives the same
     * note, so sending again after a lost answer adds nothing).
     */
    public static function add(PDO $pdo, array $in, ?string $inbox = null): array
    {
        $s = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        [$url, $title, $quote, $note, $key] = [$s('url'), self::line($s('title')), $s('text'), $s('note'), $s('key')];
        fail_if($url === '' && $quote === '' && $note === '' && $title === '', 400, 'bad_request', 'Nothing to capture: send "url", "text" or "note".');
        fail_if(!in_array($in['to'] ?? 'inbox', ['inbox', 'today'], true), 400, 'bad_request', '"to" must be "inbox" or "today".');
        fail_if(strlen($key) > 100, 400, 'bad_request', '"key" is too long.');
        $page = ($in['to'] ?? 'inbox') === 'today' ? self::day($s('day')) : (trim((string) $inbox) ?: 'Inbox');

        $id = $key !== '' ? self::id($key) : new_id();
        if (($old = Nodes::get($pdo, $id)) !== null) {
            return ['id' => $id, 'page' => Nodes::get($pdo, (string) $old['page'])['title'] ?? $page, 'added' => false];
        }
        $target = Nodes::byTitle($pdo, $page);
        $pageId = $target['id'] ?? new_id();
        $ops = $target === null ? [['op' => 'create', 'kind' => 'page', 'id' => $pageId, 'title' => $page]] : [];
        $ops[] = ['op' => 'create', 'id' => $id, 'parent' => $pageId, 'text' => self::text($url, $title, $note, date('Y-m-d H:i'))];
        if ($quote !== '') {
            $ops[] = ['op' => 'create', 'id' => self::id("$id/quote"), 'parent' => $id, 'text' => self::quote($quote)];
        }
        Ops::apply($pdo, $ops);
        return ['id' => $id, 'page' => $target['title'] ?? $page, 'added' => true];
    }

    /** The note's own text: the link (or the title), when it was captured, and the note under it. */
    public static function text(string $url, string $title, string $note, string $when): string
    {
        $title = self::safe(str_replace(['[', ']'], ['(', ')'], $title));
        if (preg_match('#^https?://[^\s]+$#i', $url)) {
            $href = str_replace([' ', '(', ')', '<', '>'], ['%20', '%28', '%29', '%3C', '%3E'], $url);
            $head = '[' . ($title !== '' ? $title : self::safe(str_replace(['[', ']'], ['(', ')'], self::shortUrl($url)))) . "]($href)";
        } else {
            $head = $title !== '' ? $title : ($url !== '' ? '`' . str_replace('`', "'", self::line($url)) . '`' : 'Clipping');
            if (preg_match('/^(#|>|[-*+] |\d+[.)] |TODO |DOING |DONE |WAITING |CANCELLED )/', $head)) {
                $head = "Clipping: $head";             // a title never becomes a heading, a list or a task
            }
        }
        return "$head {captured:: $when}" . ($note !== '' ? "\n" . str_replace("\r\n", "\n", $note) : '');
    }

    /** The selected text as a Markdown quote, shortened to MAX_QUOTE characters. */
    public static function quote(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (mb_strlen($text) > self::MAX_QUOTE) {
            $text = rtrim(mb_substr($text, 0, self::MAX_QUOTE)) . '…';
        }
        $lines = preg_split('/\n{3,}/', $text) ?: [$text];        // no long gaps
        return implode("\n", array_map(fn($l) => rtrim('> ' . $l), explode("\n", self::safe(implode("\n\n", $lines)))));
    }

    /** Today's journal page: the date the browser sent, or the server's today. */
    private static function day(string $day): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $day;
        }
        return date('Y-m-d');
    }

    /** No links, fields, widgets or block references in text from another site. */
    private static function safe(string $s): string
    {
        $s = preg_replace('/\{([A-Za-z0-9_.-]+::[^{}\n]*)\}/', '($1)', $s) ?? $s;     // {key:: value} → (key:: value)
        $s = str_replace(['[[', ']]', '((', '))', '{{', '}}'], ['[ [', '] ]', '( (', ') )', '{ {', '} }'], $s);
        return preg_replace('/\{(?=[A-Za-z0-9_.-]+::)/', '(', $s) ?? $s;
    }

    private static function line(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private static function shortUrl(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        return preg_replace('/^www\./', '', $host) . (mb_strlen($path) > 40 ? mb_substr($path, 0, 39) . '…' : $path);
    }

    /** The same id for the same key, in the UUID layout (version 8). */
    private static function id(string $seed): string
    {
        $h = sha1('notd-capture:' . $seed);
        return sprintf('%s-%s-8%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3),
            (hexdec($h[16]) & 0x3) | 0x8, substr($h, 17, 3), substr($h, 20, 12));
    }
}
