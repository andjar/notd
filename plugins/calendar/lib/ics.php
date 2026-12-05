<?php
// Reading iCalendar (.ics, RFC 5545) text into components: nested BEGIN/END
// blocks, each a name, its properties and its sub-components. A property is
// its name, its parameters and its value, still as written (only unfolded);
// text values are unescaped by Ics::text(). What the components mean (events,
// time zones, repeats) is series.php's business.
//
//   $cal = Ics::parse($text);       ['name' => 'VCALENDAR', 'props' => [...], 'children' => [...]]
//   Ics::first($event, 'SUMMARY')   ['value' => 'Project sync', 'params' => ['LANGUAGE' => 'en']]

declare(strict_types=1);

final class Ics
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** The VCALENDAR in $text, or an exception that says why it is not one. */
    public static function parse(string $text): array
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new RuntimeException('This calendar is larger than 10 MB.');
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = preg_replace('/\r\n?/', "\n", $text) ?? $text;
        $text = preg_replace('/\n[ \t]/', '', $text) ?? $text;          // unfold continued lines
        $root = null;
        $stack = [];
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $p = self::line($line);
            if ($p === null) {
                continue;
            }
            if ($p['name'] === 'BEGIN') {
                if (count($stack) > 8) {
                    throw new RuntimeException('This calendar nests too deeply.');
                }
                $stack[] = ['name' => strtoupper(trim($p['value'])), 'props' => [], 'children' => []];
                continue;
            }
            if ($p['name'] === 'END') {
                $done = array_pop($stack);
                if ($done === null) {
                    continue;
                }
                if ($stack) {
                    $stack[count($stack) - 1]['children'][] = $done;
                } elseif ($done['name'] === 'VCALENDAR') {
                    $root = $done;
                    break;
                }
                continue;
            }
            if ($stack) {
                $stack[count($stack) - 1]['props'][$p['name']][] = ['value' => $p['value'], 'params' => $p['params']];
            }
        }
        if ($root === null) {
            throw new RuntimeException($stack && $stack[0]['name'] === 'VCALENDAR'
                ? 'This calendar is cut short (it has no END:VCALENDAR).' : 'This is not an iCalendar (.ics) file.');
        }
        return $root;
    }

    /** One content line: NAME;PARAM=a;PARAM="b,c":value, or null when it is not one. */
    private static function line(string $line): ?array
    {
        if (!preg_match('/^([A-Za-z0-9-]+)/', $line, $m)) {
            return null;
        }
        $name = strtoupper($m[1]);
        $i = strlen($m[1]);
        $params = [];
        $n = strlen($line);
        while ($i < $n && $line[$i] === ';') {
            $eq = strpos($line, '=', $i);
            if ($eq === false) {
                return null;
            }
            $key = strtoupper(substr($line, $i + 1, $eq - $i - 1));
            $i = $eq + 1;
            $values = [];
            while (true) {
                if ($i < $n && $line[$i] === '"') {
                    $close = strpos($line, '"', $i + 1);
                    if ($close === false) {
                        return null;
                    }
                    $values[] = substr($line, $i + 1, $close - $i - 1);
                    $i = $close + 1;
                } else {
                    $len = strcspn($line, ',;:', $i);
                    $values[] = substr($line, $i, $len);
                    $i += $len;
                }
                if ($i < $n && $line[$i] === ',') {
                    $i++;
                    continue;
                }
                break;
            }
            $params[$key] = implode(',', $values);
        }
        if ($i >= $n || $line[$i] !== ':') {
            return null;
        }
        return ['name' => $name, 'params' => $params, 'value' => substr($line, $i + 1)];
    }

    /** The first property called $name, or null. */
    public static function first(array $component, string $name): ?array
    {
        return $component['props'][$name][0] ?? null;
    }

    /** All properties called $name. */
    public static function all(array $component, string $name): array
    {
        return $component['props'][$name] ?? [];
    }

    /** A TEXT value unescaped: \n is a line break, \, \; \\ are themselves. */
    public static function text(?array $prop): string
    {
        if ($prop === null) {
            return '';
        }
        return trim(preg_replace_callback('/\\\\(.)/s', fn($m) => in_array($m[1], ['n', 'N'], true) ? "\n" : $m[1], $prop['value']) ?? $prop['value']);
    }

    /** The children of a component called $name. */
    public static function children(array $component, string $name): array
    {
        return array_values(array_filter($component['children'], fn($c) => $c['name'] === $name));
    }

    /** A DURATION (P1W, P1DT2H, -PT15M) in seconds, or null. */
    public static function duration(string $v): ?int
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', trim($v), $m) || trim($v, '+-Pp') === '') {
            return null;
        }
        $s = (int) ($m[2] ?? 0) * 604800 + (int) ($m[3] ?? 0) * 86400 + (int) ($m[4] ?? 0) * 3600 + (int) ($m[5] ?? 0) * 60 + (int) ($m[6] ?? 0);
        return ($m[1] ?? '') === '-' ? -$s : $s;
    }
}
