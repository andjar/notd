<?php
// Calendar events as notes. Each occurrence of an event is a note, on the day it
// happens because it says so:
//
//   Budget review, Q1
//   {event:: 2026-12-07 10:00} {ends:: 11:00} {location:: Room 2}
//   With Kari Nordmann, Ola (organiser: Per Hansen) · [Join online](https://…)
//   Bring the numbers.
//
// A journal day lists the notes dated that day, so a meeting shows on its day
// with nothing more (and the browser side puts a "Meeting notes" button by a
// timed {event::}, see main.js). Events come from a subscription (a block with {calendar::
// https://…}, read when it is saved and then every hour, like a feed), from an
// .ics file dropped onto a note, or from an Outlook archive (the pst plugin).
//
// An event's note follows the calendar until you change it: a meeting that moves
// moves, one that is renamed is renamed. Once you have edited the note it is
// yours, and the calendar leaves it alone. A note you delete stays away. A future
// meeting that disappears from a subscription goes too, unless you have changed
// its note or written under it. What was written is kept per place in the
// notebook (meta "calendar:<block or page id>"): a short hash of each note's text.

declare(strict_types=1);

require_once __DIR__ . '/series.php';

final class Calendar
{
    public const DESCRIPTION = 500;   // characters of an event's description kept
    public const PEOPLE = 8;          // names listed before "and 3 more"

    /** Minutes between reads of a subscription (calendar_every; default 60). */
    public static function every(): int
    {
        return max(5, (int) Config::get('calendar_every', '60')) * 60;
    }

    /** The days a subscription keeps: from calendar_past days ago (default 7) to calendar_ahead days ahead (default 60). */
    public static function window(?int $now = null): array
    {
        $today = strtotime('today', $now ?? time());
        return [strtotime('-' . max(0, (int) Config::get('calendar_past', '7')) . ' days', $today),
            strtotime('+' . max(1, (int) Config::get('calendar_ahead', '60')) . ' days', $today) + 86399];
    }

    /** The active subscriptions: [block id => address], oldest block first. */
    public static function subscriptions(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query("SELECT f.node_id, f.value FROM fields f JOIN nodes n ON n.id = f.node_id WHERE f.key = 'calendar' AND " . NOT_ARCHIVED . ' ORDER BY n.created') as $r) {
            $out[$r['node_id']] ??= self::address($r['value']);
        }
        return $out;
    }

    /** webcal:// and webcals:// addresses (what calendar apps hand out) are https://. */
    public static function address(string $url): string
    {
        return preg_replace('~^webcals?://~i', 'https://', trim($url)) ?? trim($url);
    }

    /**
     * Reads the subscriptions that are due (all with $force; one block's with $only) and brings their notes up to date.
     * Returns ['id', 'url', 'title', 'added', 'updated', 'removed', 'error'] for each one read.
     */
    public static function refresh(PDO $pdo, bool $force = false, ?string $only = null, ?callable $get = null, float $budgetSeconds = 18.0, ?int $now = null): array
    {
        $get ??= [FeedReader::class, 'get'];
        $deadline = microtime(true) + $budgetSeconds;
        $results = [];
        foreach (self::subscriptions($pdo) as $id => $url) {
            if (($only !== null && $id !== $only) || ($only === null && $results !== [] && microtime(true) >= $deadline)) {
                continue;
            }
            $state = self::state($pdo, $id);
            if (!$force && $state['url'] === $url && $state['fetched'] > now_ms() - (self::every() - 60) * 1000) {
                continue;
            }
            try {
                $cal = CalendarSeries::fromIcs(Ics::parse($get($url)));
                [$from, $to] = self::window($now);
                $events = [];
                foreach ($cal['series'] as $s) {
                    array_push($events, ...CalendarSeries::occurrences($s, $from, $to));
                }
                $r = self::put($pdo, $id, $events, [$now ?? time(), $to]);
                self::remember($pdo, $id, ['url' => $url, 'fetched' => now_ms(), 'title' => $cal['name'], 'error' => null]);
                $results[] = ['id' => $id, 'url' => $url, 'title' => $cal['name']] + $r + ['error' => null];
            } catch (Throwable $e) {
                if (Nodes::get($pdo, $id) !== null) {
                    self::remember($pdo, $id, ['url' => $url, 'fetched' => now_ms(), 'error' => $e->getMessage()]);
                }
                $results[] = ['id' => $id, 'url' => $url, 'title' => $state['title'], 'added' => 0, 'updated' => 0, 'removed' => 0, 'error' => $e->getMessage()];
            }
        }
        return $results;
    }

    /**
     * Adds the events of an .ics file under $parent (a block or a page), or else on the page $page ("Calendar" if
     * null, made if missing). One-off events are added whenever they are; repeating ones from two years ago to a
     * year ahead (or calendar_ahead days, if longer). Returns ['page', 'name', 'events', 'added', 'updated', 'removed'].
     */
    public static function import(PDO $pdo, string $text, ?string $parent = null, ?string $page = null): array
    {
        try {
            $cal = CalendarSeries::fromIcs(Ics::parse($text));
        } catch (RuntimeException $e) {
            throw new HttpError(422, 'not_calendar', $e->getMessage());
        }
        $to = max(self::window()[1], strtotime('+1 year'));          // a file is read once: a year of its repeats
        $events = [];
        foreach ($cal['series'] as $s) {
            array_push($events, ...CalendarSeries::occurrences($s, strtotime('-2 years'), $to, false));
        }
        fail_if($cal['series'] === [], 422, 'not_calendar', 'This calendar has no events.');
        [$parent, $title] = self::place($pdo, $parent, $page ?? 'Calendar');
        return ['page' => $title, 'name' => $cal['name'], 'events' => count($events)] + self::put($pdo, $parent, $events);
    }

    /** Where events go: the block or page $parent, or the page called $title (made if missing). [id, page title]. */
    public static function place(PDO $pdo, ?string $parent, string $title): array
    {
        if ($parent !== null) {
            $at = Nodes::get($pdo, $parent);
            fail_if($at === null, 404, 'not_found', 'The note to put the events under is not there any more.');
            return [$parent, $at['kind'] === 'block' ? (string) (Nodes::get($pdo, (string) $at['page'])['title'] ?? '') : (string) $at['title']];
        }
        $page = Nodes::byTitle($pdo, $title);
        if ($page === null) {
            $id = new_id();
            Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $id, 'title' => $title]]);
            return [$id, $title];
        }
        return [$page['id'], (string) $page['title']];
    }

    /**
     * Brings the notes under $parent in line with $events (occurrences, see series.php): new ones are added (unless
     * cancelled, or deleted before), those still as written are changed to match, edited ones are left alone. With
     * $gone = [from, to], a note written for that stretch whose event is no longer there is removed (when it is
     * still as written and has nothing under it). Returns ['added', 'updated', 'removed'].
     */
    public static function put(PDO $pdo, string $parent, array $events, ?array $gone = null): array
    {
        return Db::write($pdo, function (PDO $pdo) use ($parent, $events, $gone): array {
            $count = ['added' => 0, 'updated' => 0, 'removed' => 0];
            if (Nodes::get($pdo, $parent) === null) {
                return $count;
            }
            $notes = self::state($pdo, $parent)['notes'];
            $ops = [];
            $seen = [];
            foreach ($events as $o) {
                $id = self::id($parent, $o['key']);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $text = self::text($o);
                $day = $o['allDay'] ? $o['start'] : date('Y-m-d', $o['start']);
                $node = Nodes::get($pdo, $id);
                $was = $notes[$id] ?? null;
                if ($node === null) {
                    if ($was === null && !$o['cancelled']) {
                        $ops[] = ['op' => 'create', 'id' => $id, 'parent' => $parent, 'text' => $text];
                        $notes[$id] = [self::hash($text), $day];
                        $count['added']++;
                    }
                } elseif ($was !== null && self::hash((string) $node['text']) === $was[0]) {
                    if ($node['text'] !== $text) {
                        $ops[] = ['op' => 'edit', 'id' => $id, 'text' => $text];
                        $count['updated']++;
                    }
                    $notes[$id] = [self::hash($text), $day];
                }
            }
            if ($gone !== null) {
                [$from, $to] = [date('Y-m-d', $gone[0]), date('Y-m-d', $gone[1])];
                $kids = $pdo->prepare('SELECT 1 FROM nodes WHERE parent_id = ? LIMIT 1');
                foreach ($notes as $id => [$hash, $day]) {
                    if (isset($seen[$id]) || $day < $from || $day > $to) {
                        continue;
                    }
                    $node = Nodes::get($pdo, $id);
                    $kids->execute([$id]);
                    if ($node !== null && self::hash((string) $node['text']) === $hash && $kids->fetchColumn() === false) {
                        $ops[] = ['op' => 'delete', 'id' => $id];
                        $count['removed']++;
                    }
                    unset($notes[$id]);
                }
                $past = date('Y-m-d', $gone[0] - 400 * 86400);
                $notes = array_filter($notes, fn($n) => $n[1] >= $past);      // long past: never read again
            }
            $ops && Ops::apply($pdo, $ops);
            self::remember($pdo, $parent, ['notes' => $notes]);
            return $count;
        });
    }

    /** An occurrence as a note's text (see the top). */
    public static function text(array $o): string
    {
        $title = self::safe(trim(preg_replace('/\s+/u', ' ', $o['title']) ?? '')) ?: '(no title)';
        if (preg_match('/^(#{1,6}\s|>|[-+*]\s|\d+[.)]\s|(TODO|DOING|DONE|WAITING|LATER|NOW|CANCELLED)\b)/', $title)) {
            $title = "Event: $title";                         // not a heading, a quote, a list or a task
        }
        if ($o['allDay']) {
            $fields = "{event:: {$o['start']}}" . ($o['end'] !== $o['start'] ? " {ends:: {$o['end']}}" : '');
        } else {
            $start = date('Y-m-d H:i', $o['start']);
            $end = date('Y-m-d H:i', $o['end']);
            $fields = "{event:: $start}" . ($o['end'] > $o['start'] ? ' {ends:: ' . (substr($end, 0, 10) === substr($start, 0, 10) ? substr($end, 11) : $end) . '}' : '');
        }
        if (trim($o['location']) !== '') {
            $fields .= ' {location:: ' . self::safe(self::value($o['location'])) . '}';
        }
        $line = [];
        $people = array_map(fn($p) => self::safe(self::value($p)), $o['people']);
        if ($people) {
            $more = count($people) - self::PEOPLE;
            $line[] = 'With ' . implode(', ', array_slice($people, 0, self::PEOPLE)) . ($more > 0 ? " and $more more" : '')
                . ($o['organizer'] !== '' ? ' (organiser: ' . self::safe(self::value($o['organizer'])) . ')' : '');
        } elseif ($o['organizer'] !== '') {
            $line[] = 'Organiser: ' . self::safe(self::value($o['organizer']));
        }
        $text = ($o['cancelled'] ? 'Cancelled: ' : '') . $title . "\n" . $fields;
        if ($o['url'] !== '') {
            $line[] = '[Join online](' . str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $o['url']) . ')';
        }
        if ($line) {
            $text .= "\n" . implode(' · ', $line);
        }
        $about = self::description($o['description']);
        return $about === '' ? $text : "$text\n$about";
    }

    /** An event's description as note text: without the meeting service's boilerplate, at most DESCRIPTION characters. */
    public static function description(string $s): string
    {
        $s = preg_split('/^\s*(?:_{10,}|-::~[:~]*::-)\s*$/m', str_replace("\r", '', $s))[0] ?? '';   // Teams/Outlook and Google Meet add theirs below such a line
        $s = trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]+$/m', '', $s) ?? $s) ?? $s);
        if (mb_strlen($s) > self::DESCRIPTION) {
            $s = rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($s, 0, self::DESCRIPTION)) ?? '', ' ,.;:') . '…';
        }
        return self::safe($s);
    }

    /** The same id every time for the same occurrence in the same place, in the UUID layout (version 8). */
    public static function id(string $parent, string $key): string
    {
        $h = sha1("calendar\0$parent\0$key");
        $h[12] = '8';
        $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    /** The titles of pages whose notes are all events (an imported calendar, an Outlook calendar folder), not journal days. */
    public static function pages(PDO $pdo): array
    {
        $titles = $pdo->query("SELECT DISTINCT p.title FROM fields f JOIN nodes n ON n.id = f.node_id JOIN nodes p ON p.id = n.parent_id
            WHERE f.key = 'event' AND p.kind = 'page' AND p.title IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM nodes o WHERE o.parent_id = p.id AND NOT EXISTS (SELECT 1 FROM fields e WHERE e.node_id = o.id AND e.key = 'event'))
            ORDER BY p.title")->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter($titles, fn($t) => !Read::isJournalTitle((string) $t)));
    }

    /** What is known about a place with events: ['url', 'fetched' (ms), 'title', 'error', 'notes' => [id => [hash, day]]]. */
    public static function state(PDO $pdo, string $id): array
    {
        $st = $pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $st->execute(["calendar:$id"]);
        $s = json_decode((string) $st->fetchColumn(), true);
        return (is_array($s) ? $s : []) + ['url' => null, 'fetched' => 0, 'title' => '', 'error' => null, 'notes' => []];
    }

    private static function remember(PDO $pdo, string $id, array $changes): void
    {
        Db::write($pdo, function (PDO $pdo) use ($id, $changes): void {
            $state = $changes + self::state($pdo, $id);
            $pdo->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)')
                ->execute(["calendar:$id", json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        });
    }

    /** After a change: a new or changed subscription is read straight away; otherwise make sure reading goes on. */
    public static function changed(PDO $pdo, string $op, string $id): void
    {
        if ($op === 'delete') {
            $pdo->prepare('DELETE FROM meta WHERE key = ?')->execute(["calendar:$id"]);
        } else {
            $st = $pdo->prepare("SELECT 1 FROM fields f JOIN nodes n ON n.id = f.node_id WHERE f.node_id = ? AND f.key = 'calendar' AND " . NOT_ARCHIVED . ' LIMIT 1');
            $st->execute([$id]);
            if ($st->fetchColumn()) {
                Jobs::queue($pdo, 'calendar.fetch', [], 'calendar.fetch');
                return;
            }
        }
        $waiting = $pdo->query("SELECT 1 FROM jobs WHERE key = 'calendar.fetch' AND status IN ('waiting', 'running') LIMIT 1")->fetchColumn();
        if (!$waiting && $pdo->query("SELECT 1 FROM fields f JOIN nodes n ON n.id = f.node_id WHERE f.key = 'calendar' AND " . NOT_ARCHIVED . ' LIMIT 1')->fetchColumn()) {
            Jobs::queue($pdo, 'calendar.fetch', [], 'calendar.fetch', 60);
        }
    }

    /** The job: read what is due, then come back later while there are subscriptions. */
    public static function job(): string
    {
        $pdo = Db::get();
        $results = self::refresh($pdo);
        if (self::subscriptions($pdo)) {
            Jobs::queue($pdo, 'calendar.fetch', [], 'calendar.fetch', self::every());
        }
        return implode('; ', array_map(fn($r) => $r['url'] . ': ' . ($r['error'] ?? "{$r['added']} new, {$r['updated']} changed, {$r['removed']} gone"), $results)) ?: 'No calendar was due.';
    }

    private static function hash(string $text): string
    {
        return substr(sha1($text), 0, 12);
    }

    /** Untrusted text with notd's syntax (fields, {{…}}, [[links]], ((references))) made harmless. */
    private static function safe(string $s): string
    {
        $s = preg_replace('/\{([A-Za-z0-9_.-]+::[^}\n]*)\}/', '($1)', $s) ?? $s;
        $s = preg_replace('/\{(?=[A-Za-z0-9_.-]+::|\{)/', '(', str_replace('}}', '))', $s)) ?? $s;
        return str_replace(['[[', ']]', '(('], ['[ [', '] ]', '( ('], $s);
    }

    /** A field value: one line, no braces. */
    private static function value(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(['{', '}'], ['(', ')'], $s)) ?? '');
    }
}
