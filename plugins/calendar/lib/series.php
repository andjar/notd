<?php
// Events, as a calendar describes them, and the occurrences they make. A series
// is one event as written: when it starts, on which clock, how long it lasts,
// and how it repeats (with the repeats it leaves out and those that were moved
// or changed). An occurrence is one time it happens, on this notebook's clock.
//
//   $series = CalendarSeries::fromIcs(Ics::parse($text));
//   foreach ($series as $s) foreach (CalendarSeries::occurrences($s, $from, $to) as $o) ...
//
// An occurrence: ['key' (the same every time for the same occurrence), 'title',
// 'location', 'description', 'url', 'organizer', 'people' => [names], 'cancelled',
// 'allDay', 'start' and 'end' (timestamps; for an all-day event 'Y-m-d' dates,
// the end being its last day)]. Outlook appointments become series too (outlook.php).

declare(strict_types=1);

require_once __DIR__ . '/ics.php';
require_once __DIR__ . '/zone.php';
require_once __DIR__ . '/recur.php';

final class CalendarSeries
{
    public const MAX_REPEATS = 500;     // occurrences made from one repeating event at a time

    /**
     * The events of a parsed VCALENDAR as series, plus the calendar's name: ['name' => …, 'series' => […]].
     * Changed or cancelled repeats (a VEVENT with RECURRENCE-ID) are folded into their series.
     */
    public static function fromIcs(array $cal): array
    {
        $zones = [];
        foreach (Ics::children($cal, 'VTIMEZONE') as $vtz) {
            $id = trim((string) (Ics::first($vtz, 'TZID')['value'] ?? ''));
            if ($id !== '' && ($z = CalZone::fromVtimezone($vtz))) {
                $zones[$id] = $z;
            }
        }
        $default = CalZone::byName((string) (Ics::first($cal, 'X-WR-TIMEZONE')['value'] ?? '')) ?? CalZone::local();
        $cancel = strtoupper(trim((string) (Ics::first($cal, 'METHOD')['value'] ?? ''))) === 'CANCEL';
        $masters = [];
        $changes = [];
        foreach (Ics::children($cal, 'VEVENT') as $ev) {
            $s = self::event($ev, $zones, $default);
            if ($s === null) {
                continue;
            }
            $s['cancelled'] = $s['cancelled'] || $cancel;
            if ($rid = Ics::first($ev, 'RECURRENCE-ID')) {
                $changes[$s['uid']][self::key(self::moment($rid, $zones, $default))] = $s;
            } else {
                $masters[$s['uid']] = $s;
            }
        }
        foreach ($changes as $uid => $list) {
            if (isset($masters[$uid])) {
                $masters[$uid]['changed'] = $list + $masters[$uid]['changed'];
            } else {
                foreach ($list as $key => $s) {             // a changed repeat without its series (an invitation to one occurrence)
                    $masters["$uid/$key"] = ['uid' => "$uid/$key"] + $s;
                }
            }
        }
        $name = Ics::text(Ics::first($cal, 'X-WR-CALNAME')) ?: Ics::text(Ics::first($cal, 'NAME'));
        return ['name' => $name, 'series' => array_values($masters)];
    }

    /** One VEVENT as a series, or null when it has no start. */
    private static function event(array $ev, array $zones, CalZone $default): ?array
    {
        $dtstart = Ics::first($ev, 'DTSTART');
        if ($dtstart === null) {
            return null;
        }
        $start = self::moment($dtstart, $zones, $default);
        if ($start === null) {
            return null;
        }
        $end = ($p = Ics::first($ev, 'DTEND')) ? self::moment($p, $zones, $default) : null;
        if ($start['allDay']) {
            $duration = $end !== null && $end['allDay'] ? max(1, intdiv(CalZone::naive($end['wall']) - CalZone::naive($start['wall']), 86400)) : null;
            $duration ??= ($d = Ics::duration((string) (Ics::first($ev, 'DURATION')['value'] ?? ''))) !== null ? max(1, intdiv($d, 86400)) : 1;
        } else {
            $duration = $end !== null && !$end['allDay'] ? $end['zone']->utc($end['wall']) - $start['zone']->utc($start['wall']) : null;
            $duration ??= Ics::duration((string) (Ics::first($ev, 'DURATION')['value'] ?? '')) ?? 0;
        }
        $rule = ($p = Ics::first($ev, 'RRULE')) ? Recur::parse($p['value']) : null;
        $until = null;
        if ($rule !== null && $rule['UNTIL'] !== null) {
            $u = self::moment(['value' => $rule['UNTIL'], 'params' => []], $zones, $start['zone']);
            $until = $u === null ? null : ($u['allDay'] ? $u['wall'] . ' 23:59:59' : ($u['zone'] === $start['zone'] ? $u['wall'] : $start['zone']->wall($u['zone']->utc($u['wall']))));
        }
        $except = [];
        foreach (Ics::all($ev, 'EXDATE') as $p) {
            foreach (explode(',', $p['value']) as $v) {
                if ($m = self::moment(['value' => $v, 'params' => $p['params']], $zones, $start['zone'])) {
                    $except[self::key($m)] = true;
                }
            }
        }
        $extra = [];
        foreach (Ics::all($ev, 'RDATE') as $p) {
            foreach (explode(',', $p['value']) as $v) {
                if (($m = self::moment(['value' => explode('/', $v)[0], 'params' => $p['params']], $zones, $start['zone'])) && $m['allDay'] === $start['allDay']) {
                    $extra[] = $m['allDay'] ? $m['wall'] : $start['zone']->wall($m['zone']->utc($m['wall']));
                }
            }
        }
        [$organizer, $people] = self::people($ev);
        $description = Ics::text(Ics::first($ev, 'DESCRIPTION'));
        $location = Ics::text(Ics::first($ev, 'LOCATION'));
        $url = '';
        foreach (['URL', 'X-GOOGLE-CONFERENCE', 'X-MICROSOFT-SKYPETEAMSMEETINGURL', 'X-MICROSOFT-ONLINEMEETINGCONFLINK'] as $name) {
            $v = trim(Ics::text(Ics::first($ev, $name)));
            if (preg_match('~^https?://\S+$~i', $v)) {
                $url = $v;
                break;
            }
        }
        $summary = Ics::text(Ics::first($ev, 'SUMMARY'));
        $uid = trim(Ics::text(Ics::first($ev, 'UID')));
        return [
            'uid' => $uid !== '' ? $uid : sha1($summary . "\0" . $dtstart['value']),
            'title' => $summary, 'location' => $location, 'description' => $description,
            'url' => $url ?: self::joinLink($location . "\n" . $description),
            'organizer' => $organizer, 'people' => $people,
            'cancelled' => strtoupper(trim(Ics::text(Ics::first($ev, 'STATUS')))) === 'CANCELLED',
            'allDay' => $start['allDay'], 'start' => $start['wall'], 'zone' => $start['zone'], 'duration' => $duration,
            'rule' => $rule, 'until' => $until, 'except' => $except, 'extra' => $extra, 'changed' => [],
        ];
    }

    /** Who organises an event and who else is asked, by name (or address): ['Per Hansen', ['Kari Nordmann', …]]. */
    private static function people(array $ev): array
    {
        $name = function (array $p): string {
            $cn = trim($p['params']['CN'] ?? '', " \"'");
            return $cn !== '' ? $cn : preg_replace('/^mailto:/i', '', trim($p['value'])) ?? '';
        };
        $org = ($p = Ics::first($ev, 'ORGANIZER')) ? $name($p) : '';
        $people = [];
        foreach (Ics::all($ev, 'ATTENDEE') as $p) {
            $kind = strtoupper($p['params']['CUTYPE'] ?? 'INDIVIDUAL');
            $who = $name($p);
            if ($who !== '' && strcasecmp($who, $org) !== 0 && !in_array($kind, ['ROOM', 'RESOURCE'], true)
                && strtoupper($p['params']['PARTSTAT'] ?? '') !== 'DECLINED') {
                $people[] = $who;
            }
        }
        return [$org, array_values(array_unique($people))];
    }

    /** A link to join a meeting online (Teams, Zoom, Meet, Webex, Whereby), found in its text, or ''. */
    public static function joinLink(string $text): string
    {
        $hosts = 'teams\.microsoft\.com/l/meetup-join|teams\.live\.com/meet|[a-z0-9.-]*zoom\.us/[jw]/|meet\.google\.com/|[a-z0-9.-]*webex\.com/|whereby\.com/';
        return preg_match("~https://(?:$hosts)[^\s<>\"')\]]*~i", $text, $m) ? $m[0] : '';
    }

    /**
     * A DATE-TIME or DATE value as ['wall', 'zone', 'allDay']: a wall-clock time on its own clock (TZID, or UTC
     * for a trailing Z, or $default for a "floating" time), or a date. Null when it cannot be read.
     */
    private static function moment(array $prop, array $zones, CalZone $default): ?array
    {
        $v = strtoupper(trim($prop['value']));
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ['wall' => "$m[1]-$m[2]-$m[3]", 'zone' => $default, 'allDay' => true];
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $wall = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], ($m[6] ?? '') ?: '00');
        $tzid = trim($prop['params']['TZID'] ?? '', '"');
        $zone = ($m[7] ?? '') === 'Z' ? CalZone::fixed(0) : ($tzid === '' ? $default : ($zones[$tzid] ?? CalZone::byName($tzid) ?? $default));
        return ['wall' => $wall, 'zone' => $zone, 'allDay' => false];
    }

    /** Which occurrence a moment is: its time in UTC ('20261207T090000Z'), or its date for an all-day one. */
    private static function key(?array $m): string
    {
        if ($m === null) {
            return '';
        }
        if ($m['allDay']) {
            return str_replace('-', '', $m['wall']);
        }
        return gmdate('Ymd\THis\Z', $m['zone']->utc($m['wall']));
    }

    /**
     * The occurrences of series $s that start from $from (a timestamp; null: any time) up to $to: of a repeating
     * event, the last $max of them; a one-off is included whenever it is, unless $bounded.
     */
    public static function occurrences(array $s, ?int $from, int $to, bool $bounded = true, int $max = self::MAX_REPEATS): array
    {
        $zone = $s['zone'];
        $walls = [$s['start']];
        if ($s['rule'] !== null || $s['extra']) {
            $end = $s['allDay'] ? gmdate('Y-m-d 23:59:59', $to) : $zone->wall($to);
            $start = $s['allDay'] ? $s['start'] . ' 00:00:00' : $s['start'];
            $walls = $s['rule'] !== null ? Recur::expand($s['rule'], $start, $end, 20000, $s['until']) : [$start];
            foreach ($s['extra'] as $w) {
                $walls[] = $s['allDay'] ? "$w 00:00:00" : $w;
            }
            $walls = array_values(array_unique($walls));
            sort($walls);
            if ($s['allDay']) {
                $walls = array_map(fn($w) => substr($w, 0, 10), $walls);
            }
        }
        $repeats = count($walls) > 1;
        $out = [];
        foreach ($walls as $wall) {
            $key = $s['allDay'] ? str_replace('-', '', $wall) : gmdate('Ymd\THis\Z', $zone->utc($wall));
            if (isset($s['except'][$key]) || (!$s['allDay'] && isset($s['except'][substr($key, 0, 8)]))) {
                continue;
            }
            $o = isset($s['changed'][$key]) ? self::one($s['changed'][$key], $s['changed'][$key]['start']) : self::one($s, $wall);
            $o['key'] = $repeats || $s['changed'] ? $s['uid'] . '/' . $key : $s['uid'];
            $out[$key] = $o;
        }
        foreach ($s['changed'] as $key => $c) {                 // moved here from outside the repeats worked out
            if (!isset($out[$key]) && !isset($s['except'][$key])) {
                $out[$key] = ['key' => $s['uid'] . '/' . $key] + self::one($c, $c['start']);
            }
        }
        $kept = [];
        foreach ($out as $o) {
            $at = $o['allDay'] ? (new DateTimeImmutable($o['start']))->getTimestamp() : $o['start'];
            $alone = !$repeats && !$s['changed'];
            if (($from === null || $at >= $from || ($alone && !$bounded)) && ($at <= $to || ($alone && !$bounded))) {
                $kept[] = $o;
            }
        }
        usort($kept, fn($a, $b) => strcmp((string) self::sortable($a), (string) self::sortable($b)));
        return array_slice($kept, -$max);                             // the latest, nearest to now
    }

    private static function sortable(array $o): string
    {
        return $o['allDay'] ? $o['start'] . ' 00:00' : date('Y-m-d H:i', $o['start']);
    }

    /** One occurrence of a series (or of a changed repeat) starting at wall-clock time $wall. */
    private static function one(array $s, string $wall): array
    {
        $o = array_intersect_key($s, array_flip(['title', 'location', 'description', 'url', 'organizer', 'people', 'cancelled', 'allDay']));
        if ($s['allDay']) {
            $date = substr($wall, 0, 10);
            return $o + ['start' => $date, 'end' => gmdate('Y-m-d', CalZone::naive($date) + 86400 * (max(1, (int) $s['duration']) - 1))];
        }
        $start = $s['zone']->utc($wall);
        return $o + ['start' => $start, 'end' => $start + max(0, (int) $s['duration'])];
    }
}
