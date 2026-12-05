<?php
// Repeating events: an RRULE (RFC 5545, 3.3.10) worked out into the wall-clock
// times it repeats at. Times are wall-clock times on the event's own clock
// ("every Monday at 10:00" stays at 10:00 across a change to summer time); the
// caller turns them into moments with the event's zone (zone.php).
//
// Understood: FREQ DAILY, WEEKLY, MONTHLY and YEARLY with INTERVAL, COUNT, UNTIL,
// BYDAY (with "2nd"/"last" numbers for months and years), BYMONTHDAY (also from
// the end), BYMONTH, BYYEARDAY, BYSETPOS, BYHOUR, BYMINUTE, BYSECOND and WKST.
// Not understood (rare in calendars people share): HOURLY and finer, BYWEEKNO;
// such an event is shown once, at its start.

declare(strict_types=1);

final class Recur
{
    public const DAYS = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];
    private const LISTS = ['BYMONTH', 'BYMONTHDAY', 'BYYEARDAY', 'BYSETPOS', 'BYHOUR', 'BYMINUTE', 'BYSECOND', 'BYWEEKNO'];

    /** An RRULE value as parts: FREQ, INTERVAL, COUNT, UNTIL (as written), WKST (0 = Sunday), BYDAY ([[number, weekday]]) and lists of numbers. */
    public static function parse(string $rule): array
    {
        $r = ['FREQ' => '', 'INTERVAL' => 1, 'COUNT' => null, 'UNTIL' => null, 'WKST' => 1, 'BYDAY' => []] + array_fill_keys(self::LISTS, []);
        foreach (explode(';', trim($rule)) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $k = strtoupper(trim($k));
            $v = trim($v);
            match (true) {
                $k === 'FREQ' => $r['FREQ'] = strtoupper($v),
                $k === 'INTERVAL' => $r['INTERVAL'] = max(1, (int) $v),
                $k === 'COUNT' => $r['COUNT'] = max(1, (int) $v),
                $k === 'UNTIL' => $r['UNTIL'] = $v,
                $k === 'WKST' => $r['WKST'] = self::DAYS[strtoupper($v)] ?? 1,
                $k === 'BYDAY' => $r['BYDAY'] = array_values(array_filter(array_map(function (string $d): ?array {
                    return preg_match('/^([+-]?\d{1,2})?(SU|MO|TU|WE|TH|FR|SA)$/i', trim($d), $m) ? [(int) ($m[1] ?? 0), self::DAYS[strtoupper($m[2])]] : null;
                }, explode(',', $v)))),
                in_array($k, self::LISTS, true) => $r[$k] = array_values(array_filter(array_map('intval', explode(',', $v)), fn($n) => $n !== 0 || $k === 'BYHOUR' || $k === 'BYMINUTE' || $k === 'BYSECOND')),
                default => null,
            };
        }
        return $r;
    }

    /** Whether expand() understands the rule; when not, the event is shown once. */
    public static function supported(array $r): bool
    {
        return in_array($r['FREQ'], ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) && empty($r['BYWEEKNO']);
    }

    /**
     * The wall-clock starts ('Y-m-d H:i:s') of a repeating event: $start first (it always counts, as RFC 5545
     * says), then each repeat, until $until (a wall-clock time, from UNTIL) or COUNT, none after $end, at most $max.
     */
    public static function expand(array $r, string $start, string $end, int $max = 1000, ?string $until = null): array
    {
        $startTs = CalZone::naive($start);
        $out = [gmdate('Y-m-d H:i:s', $startTs)];
        $limit = CalZone::naive($end);
        if ($until !== null) {
            $limit = min($limit, CalZone::naive($until));
        }
        if (!self::supported($r) || ($r['COUNT'] !== null && $r['COUNT'] <= 1) || $startTs > $limit) {
            return $out;
        }
        $startDay = intdiv($startTs - self::mod($startTs, 86400), 86400);
        $times = self::times($r, $startTs - $startDay * 86400);
        [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-n-j', $startTs)));
        $interval = $r['INTERVAL'];
        for ($k = 0; $k < 200000; $k++) {
            [$first, $days] = match ($r['FREQ']) {
                'DAILY' => self::daily($r, $startDay + $k * $interval),
                'WEEKLY' => self::weekly($r, $startDay, $k * $interval),
                'MONTHLY' => self::monthly($r, $y * 12 + $m - 1 + $k * $interval, $d),
                'YEARLY' => self::yearly($r, $y + $k * $interval, $m, $d),
            };
            if ($first * 86400 > $limit) {
                break;
            }
            $at = [];
            foreach ($days as $day) {
                foreach ($times as $sec) {
                    $at[] = $day * 86400 + $sec;
                }
            }
            sort($at);
            $at = array_values(array_unique($at));
            if (!empty($r['BYSETPOS'])) {
                $picked = [];
                foreach ($r['BYSETPOS'] as $pos) {
                    $i = $pos > 0 ? $pos - 1 : count($at) + $pos;
                    if (isset($at[$i])) {
                        $picked[] = $at[$i];
                    }
                }
                sort($picked);
                $at = array_values(array_unique($picked));
            }
            foreach ($at as $ts) {
                if ($ts <= $startTs) {
                    continue;
                }
                if ($ts > $limit) {
                    return $out;
                }
                $out[] = gmdate('Y-m-d H:i:s', $ts);
                if (($r['COUNT'] !== null && count($out) >= $r['COUNT']) || count($out) >= $max) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /** The times of day, in seconds, an event repeats at on each of its days. */
    private static function times(array $r, int $startSec): array
    {
        if (empty($r['BYHOUR']) && empty($r['BYMINUTE']) && empty($r['BYSECOND'])) {
            return [$startSec];
        }
        $out = [];
        foreach ($r['BYHOUR'] ?: [intdiv($startSec, 3600)] as $h) {
            foreach ($r['BYMINUTE'] ?: [intdiv($startSec % 3600, 60)] as $mi) {
                foreach ($r['BYSECOND'] ?: [$startSec % 60] as $s) {
                    if ($h >= 0 && $h < 24 && $mi >= 0 && $mi < 60 && $s >= 0 && $s < 61) {
                        $out[] = $h * 3600 + $mi * 60 + min($s, 59);
                    }
                }
            }
        }
        sort($out);
        return array_values(array_unique($out)) ?: [$startSec];
    }

    private static function daily(array $r, int $day): array
    {
        [$y, $m, $d] = self::ymd($day);
        $len = (int) gmdate('t', $day * 86400);
        $ok = (empty($r['BYMONTH']) || in_array($m, $r['BYMONTH'], true))
            && (empty($r['BYMONTHDAY']) || in_array($d, self::monthDayList($r['BYMONTHDAY'], $len), true))
            && (empty($r['BYDAY']) || in_array(self::weekday($day), array_column($r['BYDAY'], 1), true));
        return [$day, $ok ? [$day] : []];
    }

    private static function weekly(array $r, int $startDay, int $weeks): array
    {
        $first = $startDay - self::mod(self::weekday($startDay) - $r['WKST'], 7) + 7 * $weeks;
        $weekdays = $r['BYDAY'] ? array_column($r['BYDAY'], 1) : [self::weekday($startDay)];
        $days = [];
        foreach ($weekdays as $wd) {
            $day = $first + self::mod($wd - $r['WKST'], 7);
            if (empty($r['BYMONTH']) || in_array(self::ymd($day)[1], $r['BYMONTH'], true)) {
                $days[] = $day;
            }
        }
        return [$first, $days];
    }

    private static function monthly(array $r, int $index, int $startDate): array
    {
        $y = intdiv($index, 12);
        $m = $index % 12 + 1;
        $first = self::day($y, $m, 1);
        if (!empty($r['BYMONTH']) && !in_array($m, $r['BYMONTH'], true)) {
            return [$first, []];
        }
        return [$first, self::monthDays($r, $y, $m, $startDate)];
    }

    private static function yearly(array $r, int $y, int $startMonth, int $startDate): array
    {
        $first = self::day($y, 1, 1);
        $days = [];
        if (!empty($r['BYMONTH'])) {
            foreach ($r['BYMONTH'] as $m) {
                if ($m >= 1 && $m <= 12) {
                    array_push($days, ...self::monthDays($r, $y, $m, $startDate));
                }
            }
        } elseif (!empty($r['BYYEARDAY'])) {
            $len = self::day($y + 1, 1, 1) - $first;
            foreach ($r['BYYEARDAY'] as $n) {
                $i = $n > 0 ? $n - 1 : $len + $n;
                if ($i >= 0 && $i < $len && (empty($r['BYDAY']) || in_array(self::weekday($first + $i), array_column($r['BYDAY'], 1), true))) {
                    $days[] = $first + $i;
                }
            }
        } elseif (!empty($r['BYDAY']) && empty($r['BYMONTHDAY'])) {
            $days = self::nth($r['BYDAY'], $first, self::day($y + 1, 1, 1) - $first);      // "the 20th Monday of the year"
        } elseif (!empty($r['BYMONTHDAY'])) {
            for ($m = 1; $m <= 12; $m++) {
                array_push($days, ...self::monthDays($r, $y, $m, $startDate));
            }
        } elseif (checkdate($startMonth, $startDate, $y)) {
            $days[] = self::day($y, $startMonth, $startDate);                               // 29 February only in leap years
        }
        return [$first, $days];
    }

    /** The days of month $m of year $y that BYMONTHDAY and BYDAY pick, or the start's date. */
    private static function monthDays(array $r, int $y, int $m, int $startDate): array
    {
        $first = self::day($y, $m, 1);
        $len = (int) gmdate('t', $first * 86400);
        if (!empty($r['BYMONTHDAY'])) {
            $days = array_map(fn($d) => $first + $d - 1, self::monthDayList($r['BYMONTHDAY'], $len));
            if (!empty($r['BYDAY'])) {
                $days = array_values(array_intersect($days, self::nth($r['BYDAY'], $first, $len)));   // "the second-last Monday", if it is the 20th
            }
            return $days;
        }
        if (!empty($r['BYDAY'])) {
            return self::nth($r['BYDAY'], $first, $len);
        }
        return $startDate <= $len ? [$first + $startDate - 1] : [];
    }

    /** BYDAY within $len days from day $first: every such weekday (number 0), the nth, or the nth from the end. */
    private static function nth(array $byday, int $first, int $len): array
    {
        $out = [];
        foreach ($byday as [$n, $wd]) {
            $all = [];
            for ($day = $first + self::mod($wd - self::weekday($first), 7); $day < $first + $len; $day += 7) {
                $all[] = $day;
            }
            if ($n === 0) {
                array_push($out, ...$all);
            } elseif (isset($all[$n > 0 ? $n - 1 : count($all) + $n])) {
                $out[] = $all[$n > 0 ? $n - 1 : count($all) + $n];
            }
        }
        return $out;
    }

    /** BYMONTHDAY in a month of $len days: 1-based dates, counting -1 as the last. */
    private static function monthDayList(array $list, int $len): array
    {
        $out = [];
        foreach ($list as $d) {
            $date = $d > 0 ? $d : $len + 1 + $d;
            if ($date >= 1 && $date <= $len) {
                $out[] = $date;
            }
        }
        return $out;
    }

    private static function day(int $y, int $m, int $d): int
    {
        return intdiv(gmmktime(0, 0, 0, $m, $d, $y) - self::mod(gmmktime(0, 0, 0, $m, $d, $y), 86400), 86400);
    }

    private static function ymd(int $day): array
    {
        return array_map('intval', explode('-', gmdate('Y-n-j', $day * 86400)));
    }

    /** 0 = Sunday; 1 January 1970 was a Thursday. */
    private static function weekday(int $day): int
    {
        return self::mod($day + 4, 7);
    }

    private static function mod(int $a, int $b): int
    {
        return (($a % $b) + $b) % $b;
    }
}
