<?php
// Zotero's JSON (the local API gives the same shape as the web API) as notd
// text: the citation key, the reference's fields, a note's HTML as Markdown,
// an annotation as a line with a link back to its place in the PDF. Nothing
// here reads the network or the notebook, so it is all tested on fixtures.

declare(strict_types=1);

final class ZoteroItem
{
    public const AUTHORS = 10;          // authors written out; more become "et al."
    public const NOTE_MAX = 20000;      // characters of a Zotero note kept

    /** Zotero's highlight colours by name, so {highlight:: yellow} can be queried. */
    public const COLORS = ['#ffd400' => 'yellow', '#ff6666' => 'red', '#5fb236' => 'green', '#2ea8e5' => 'blue',
        '#a28ae5' => 'purple', '#e56eee' => 'magenta', '#f19837' => 'orange', '#aaaaaa' => 'gray'];

    /** Kinds of Zotero item that are not references in their own right. */
    public const NOT_REFERENCES = ['attachment', 'note', 'annotation'];

    /** The citation key Zotero or Better BibTeX has for the item: the citationKey field, else "Citation Key:" in Extra; or null. */
    public static function storedKey(array $data): ?string
    {
        $key = trim((string) ($data['citationKey'] ?? ''));
        if ($key === '' && preg_match('/^\s*Citation\s+Key\s*:\s*(\S+)\s*$/mi', (string) ($data['extra'] ?? ''), $m)) {
            $key = $m[1];
        }
        $key = self::cleanKey($key);
        return $key === '' ? null : $key;
    }

    /** A key made up when the item has none: the first author's family name and the year, "jarmund2021". */
    public static function madeKey(array $data, ?array $meta = null): string
    {
        $name = '';
        foreach (self::people($data) as $c) {
            $name = $c['lastName'] ?? $c['name'] ?? '';
            break;
        }
        if ($name === '') {
            $words = preg_split('/\s+/u', self::plainTitle((string) ($data['title'] ?? ''))) ?: [];
            $name = (string) (array_values(array_filter($words, fn($w) => mb_strlen($w) > 3))[0] ?? $words[0] ?? 'ref');
        }
        $ascii = class_exists(Transliterator::class) ? (string) Transliterator::create('Any-Latin; Latin-ASCII; Lower()')?->transliterate($name) : strtolower($name);
        $ascii = preg_replace('/[^a-z0-9]+/', '', $ascii) ?: 'ref';
        return $ascii . (self::year($data, $meta) ?? '');
    }

    /** Only what a citation key may hold, so it makes a clean page title. */
    public static function cleanKey(string $key): string
    {
        return preg_replace('/[^\p{L}\p{N}_:.\-+\/]+/u', '', $key) ?? '';
    }

    /** The year, from Zotero's parsed date or the first four-digit year in the date. */
    public static function year(array $data, ?array $meta = null): ?string
    {
        if (preg_match('/^(\d{4})/', (string) ($meta['parsedDate'] ?? ''), $m) || preg_match('/\b(\d{4})\b/', (string) ($data['date'] ?? ''), $m)) {
            return $m[1];
        }
        return null;
    }

    /** The authors, or editors when there are none, or whoever is listed. */
    private static function people(array $data): array
    {
        $creators = array_values(array_filter($data['creators'] ?? [], 'is_array'));
        foreach (['author', 'editor'] as $role) {
            $some = array_values(array_filter($creators, fn($c) => ($c['creatorType'] ?? '') === $role));
            if ($some) {
                return $some;
            }
        }
        return $creators;
    }

    /** A creator's name as it is written: "Anders Hagen Jarmund", or a one-field name as it is. */
    public static function name(array $c): string
    {
        $name = isset($c['name']) ? (string) $c['name'] : trim(($c['firstName'] ?? '') . ' ' . ($c['lastName'] ?? ''));
        return trim(str_replace(['[', ']', '{', '}', ','], ['(', ')', '(', ')', ''], $name));
    }

    /** "Jarmund et al. 2021": how an item is shown in the picker. */
    public static function summary(array $item): array
    {
        $data = $item['data'] ?? [];
        $people = self::people($data);
        $first = $people ? (string) ($people[0]['lastName'] ?? $people[0]['name'] ?? '') : '';
        $who = (string) ($item['meta']['creatorSummary'] ?? '') ?: match (true) {
            count($people) > 2 => "$first et al.",
            count($people) === 2 => $first . ' and ' . (string) ($people[1]['lastName'] ?? $people[1]['name'] ?? ''),
            default => $first,
        };
        return [
            'key' => (string) ($item['key'] ?? $data['key'] ?? ''),
            'title' => self::plainTitle((string) ($data['title'] ?? '')) ?: '(no title)',
            'creators' => $who,
            'year' => self::year($data, $item['meta'] ?? null),
            'type' => (string) ($data['itemType'] ?? ''),
            'publication' => self::publication($data),
            'citekey' => self::storedKey($data),
        ];
    }

    /** Where the item appeared: a journal, a book, a conference, a website. */
    public static function publication(array $data): string
    {
        foreach (['publicationTitle', 'bookTitle', 'proceedingsTitle', 'encyclopediaTitle', 'dictionaryTitle', 'websiteTitle', 'blogTitle', 'forumTitle', 'programTitle', 'seriesTitle'] as $k) {
            $v = trim((string) ($data[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /** Who put it out: a publisher, a university, an institution. */
    private static function publisher(array $data): string
    {
        foreach (['publisher', 'university', 'institution', 'company', 'label', 'studio', 'network'] as $k) {
            $v = trim((string) ($data[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * The first note on a reference's page: its title, then one field per line, ending with
     * {zotero:: KEY}, which links back to Zotero and lets notd find the page again.
     */
    public static function metaText(array $item): string
    {
        $data = $item['data'] ?? [];
        $lines = [self::richTitle((string) ($data['title'] ?? '')) ?: '(no title)'];
        $people = self::people($data);
        if ($people) {
            $names = array_map(fn($c) => '[[' . self::name($c) . ']]', array_slice(array_values(array_filter($people, fn($c) => self::name($c) !== '')), 0, self::AUTHORS));
            $lines[] = '{authors:: ' . implode(', ', $names) . (count($people) > self::AUTHORS ? ', et al.' : '') . '}';
        }
        $field = function (string $key, string $value) use (&$lines): void {
            $value = trim(preg_replace('/\s+/u', ' ', self::noSyntax($value, true)) ?? '');
            if ($value !== '') {
                $lines[] = '{' . $key . ':: ' . $value . '}';
            }
        };
        $field('year', self::year($data, $item['meta'] ?? null) ?? '');
        $field('item-type', (string) ($data['itemType'] ?? ''));
        $field('publication', self::publication($data));
        $field('publisher', self::publisher($data));
        $field('doi', (string) ($data['DOI'] ?? self::extraLine($data, 'DOI') ?? ''));
        $url = trim((string) ($data['url'] ?? ''));
        $field('url', preg_match('~^https?://~i', $url) ? str_replace(' ', '%20', $url) : '');
        $tags = [];
        foreach ($data['tags'] ?? [] as $t) {
            if (is_array($t) && (int) ($t['type'] ?? 0) === 0 && trim((string) ($t['tag'] ?? '')) !== '') {   // the tags you gave it, not the ones imported with it
                $tags[] = self::tagName((string) $t['tag']);
            }
        }
        if ($tags) {
            $lines[] = '{tags:: ' . implode(', ', array_unique($tags)) . '}';
        }
        $lines[] = '{zotero:: ' . ($item['key'] ?? $data['key']) . '}';
        return implode("\n", $lines);
    }

    private static function extraLine(array $data, string $name): ?string
    {
        return preg_match('/^\s*' . preg_quote($name, '/') . '\s*:\s*(.+?)\s*$/mi', (string) ($data['extra'] ?? ''), $m) ? $m[1] : null;
    }

    /** A Zotero tag as an item of {tags:: …}: a plain word, or [[two words]]. */
    private static function tagName(string $tag): string
    {
        $tag = trim(str_replace(['[', ']', '{', '}', ','], ['(', ')', '(', ')', ' '], $tag));
        return preg_match('/^[\p{L}\p{N}_\/-]+$/u', $tag) ? $tag : "[[$tag]]";
    }

    /** A title with Zotero's rich text (<i>, <b>, <sub>, <sup>) as Markdown. */
    public static function richTitle(string $title): string
    {
        $t = preg_replace(['~</?(i|em)>~i', '~</?(b|strong)>~i'], ['*', '**'], $title) ?? $title;
        return trim(preg_replace('/\s+/u', ' ', self::noSyntax(html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
    }

    public static function plainTitle(string $title): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    /**
     * Text from elsewhere, so it means only what it says in notd: a {field::}, {{macro}} or [[link]] in it is
     * escaped with a backslash (shown as written, not read as syntax). In a field value, braces cannot appear at all.
     */
    public static function noSyntax(string $s, bool $inField = false): string
    {
        if ($inField) {
            return str_replace(['{', '}'], ['(', ')'], $s);
        }
        $s = preg_replace('/\{([A-Za-z0-9_.-]+)::/', '{$1\\::', $s) ?? $s;
        return str_replace(['{{', '[['], ['\\{\\{', '\\[\\['], $s);
    }

    /** A Zotero note's HTML as Markdown, one note's worth (headings, lists, emphasis, links, quotes). */
    public static function noteText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $doc = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        $body = $doc->getElementsByTagName('body')->item(0);
        $out = $body ? self::blocks($body, '') : '';
        $out = trim(preg_replace("/\n{3,}/", "\n\n", $out) ?? $out);
        $out = self::noSyntax($out);
        if (mb_strlen($out) > self::NOTE_MAX) {
            $out = rtrim(mb_substr($out, 0, self::NOTE_MAX)) . "\n… (the rest of this note is in Zotero)";
        }
        return $out;
    }

    /** Block-level HTML as lines; $prefix is put before each (list markers, "> "). */
    private static function blocks(DOMNode $el, string $prefix): string
    {
        $out = '';
        $inline = '';
        $flush = function () use (&$out, &$inline, $prefix): void {
            $text = trim(preg_replace('/[ \t]+/u', ' ', $inline) ?? $inline);
            if ($text !== '') {
                foreach (explode("\n", $text) as $line) {
                    $out .= $prefix . trim($line) . "\n";
                }
            }
            $inline = '';
        };
        foreach ($el->childNodes as $c) {
            $name = $c instanceof DOMElement ? strtolower($c->tagName) : '#text';
            if (in_array($name, ['p', 'div', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'table', 'hr'], true)) {
                $flush();
                $out .= match (true) {
                    $name === 'hr' => "$prefix---\n",
                    $name === 'ul', $name === 'ol' => self::list($c, $prefix, $name === 'ol'),
                    $name === 'blockquote' => self::blocks($c, $prefix . '> '),
                    $name === 'table' => self::table($c, $prefix),
                    $name === 'pre' => $prefix . '`' . trim($c->textContent) . "`\n",
                    $name[0] === 'h' => self::heading($c, $prefix, (int) $name[1]),
                    default => self::blocks($c, $prefix),
                };
            } elseif ($name === 'br') {
                $inline .= "\n";
            } else {
                $inline .= self::inline($c);
            }
        }
        $flush();
        return $out;
    }

    private static function heading(DOMElement $h, string $prefix, int $level): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', self::inline($h)) ?? '');
        return $text === '' ? '' : $prefix . str_repeat('#', min(3, $level)) . ' ' . $text . "\n";
    }

    private static function list(DOMElement $list, string $prefix, bool $numbered): string
    {
        $out = '';
        $n = 0;
        foreach ($list->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $marker = $numbered ? (++$n) . '. ' : '- ';
            $lines = explode("\n", rtrim(self::blocks($li, '')));
            foreach ($lines as $i => $line) {
                if ($line !== '') {
                    $out .= $prefix . ($i === 0 ? $marker : str_repeat(' ', strlen($marker))) . $line . "\n";
                }
            }
        }
        return $out;
    }

    private static function table(DOMElement $table, string $prefix): string
    {
        $out = '';
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if ($td instanceof DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', self::inline($td)) ?? '');
                }
            }
            if (array_filter($cells, fn($c) => $c !== '')) {
                $out .= $prefix . implode(' | ', $cells) . "\n";
            }
        }
        return $out;
    }

    private static function inline(DOMNode $n): string
    {
        if ($n instanceof DOMText) {
            return preg_replace('/\s+/u', ' ', $n->data) ?? $n->data;
        }
        if (!$n instanceof DOMElement) {
            return '';
        }
        $inner = '';
        foreach ($n->childNodes as $c) {
            $inner .= strtolower($c instanceof DOMElement ? $c->tagName : '') === 'br' ? "\n" : self::inline($c);
        }
        $wrap = function (string $mark) use ($inner): string {
            $t = trim($inner);
            return $t === '' ? $inner : (str_starts_with($inner, ' ') ? ' ' : '') . $mark . $t . $mark . (str_ends_with($inner, ' ') ? ' ' : '');
        };
        return match (strtolower($n->tagName)) {
            'strong', 'b' => $wrap('**'),
            'em', 'i' => $wrap('*'),
            'code' => $wrap('`'),
            's', 'del', 'strike' => $wrap('~~'),
            'a' => self::link($n, $inner),
            'script', 'style' => '',
            default => $inner,
        };
    }

    private static function link(DOMElement $a, string $inner): string
    {
        $href = trim($a->getAttribute('href'));
        $text = trim($inner);
        if (!preg_match('~^(https?|zotero)://~i', $href) || $text === '') {
            return $inner;
        }
        return '[' . str_replace(['[', ']'], ['(', ')'], $text) . '](' . str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $href) . ')';
    }

    /** zotero://select/<library>/items/KEY: Zotero's own link to an item (library: "library" or "groups/123"). */
    public static function selectUrl(string $library, string $key): string
    {
        return "zotero://select/$library/items/$key";
    }

    /**
     * An annotation as a note: its colour, the highlighted text in quotes, a link to its page (Zotero
     * opens the PDF there, with the annotation selected), the comment and the annotation's tags.
     */
    public static function annotationText(array $data, string $library, string $attachmentKey): string
    {
        $type = (string) ($data['annotationType'] ?? 'highlight');
        $quote = trim(preg_replace('/\s+/u', ' ', self::noSyntax((string) ($data['annotationText'] ?? ''))) ?? '');
        $comment = trim(self::noSyntax(str_replace("\r", '', (string) ($data['annotationComment'] ?? ''))));
        $label = trim((string) ($data['annotationPageLabel'] ?? ''));
        $query = [];
        $pos = json_decode((string) ($data['annotationPosition'] ?? ''), true);
        if (is_array($pos) && is_int($pos['pageIndex'] ?? null)) {
            $query[] = 'page=' . ($pos['pageIndex'] + 1);
        }
        if (preg_match('/^[A-Z0-9]{8}$/', (string) ($data['key'] ?? ''))) {
            $query[] = 'annotation=' . $data['key'];
        }
        $url = "zotero://open-pdf/$library/items/$attachmentKey" . ($query ? '?' . implode('&', $query) : '');
        if ($label === '' && is_array($pos) && is_int($pos['pageIndex'] ?? null)) {
            $label = (string) ($pos['pageIndex'] + 1);
        }
        $where = '[' . ($label !== '' ? 'p. ' . str_replace(['[', ']'], '', $label) : 'open') . "]($url)";
        $lines = $comment === '' ? [] : explode("\n", $comment);
        $first = match (true) {
            $quote !== '' => "“{$quote}” $where",
            $type === 'image' => "Image, $where",
            $type === 'ink' => "Drawing, $where",
            $lines !== [] => trim((string) array_shift($lines)) . " $where",     // a sticky note: its text, then where it is
            default => $where,
        };
        $comment = trim(implode("\n", $lines));
        $color = self::COLORS[strtolower((string) ($data['annotationColor'] ?? ''))] ?? null;
        if ($color !== null) {
            $first = "{highlight:: $color} $first";      // first, so it is drawn as a dot in front, as Zotero marks it
        }
        $tags = [];
        foreach ($data['tags'] ?? [] as $t) {
            if (is_array($t) && trim((string) ($t['tag'] ?? '')) !== '') {
                $name = trim(str_replace(['[', ']', '{', '}'], ['(', ')', '(', ')'], (string) $t['tag']));
                $tags[] = preg_match('/^[\p{L}\p{N}_\/-]+$/u', $name) ? "#$name" : "#[[$name]]";
            }
        }
        $rest = trim($comment . ($tags ? ($comment === '' ? '' : ' ') . implode(' ', $tags) : ''));
        return $rest === '' ? $first : "$first\n$rest";
    }
}
