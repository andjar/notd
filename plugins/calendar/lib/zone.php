<?php
// The clock an event's times are written on. Times in a calendar are wall-clock
// times ("10:00 on 7 December") on some zone's clock; a zone turns them into
// moments and back. A zone is one of:
//
//   - a named zone (Europe/Oslo), with all its history, from PHP;
//   - rules: a standard offset, and maybe a summer offset with the yearly days
//     it starts and ends ("the last Sunday of March at 02:00"), as an .ics file's
//     VTIMEZONE gives them (Outlook writes "W. Europe Standard Time") and as
//     Outlook keeps them on an appointment;
//   - a fixed offset (UTC is one).
//
// Wall-clock times are 'Y-m-d H:i:s' strings; moments are Unix timestamps.

declare(strict_types=1);

final class CalZone
{
    private ?DateTimeZone $named = null;
    private int $std = 0;
    private ?int $dst = null;
    /** [month, week (1-4, or 5 for the last), weekday (0 = Sunday), seconds into the day] */
    private array $toDst = [];
    private array $toStd = [];

    public static function named(DateTimeZone $tz): self
    {
        $z = new self();
        $z->named = $tz;
        return $z;
    }

    public static function fixed(int $offsetSeconds): self
    {
        $z = new self();
        $z->std = $offsetSeconds;
        return $z;
    }

    /** Standard and summer offsets in seconds east of UTC, and when summer time starts and ends (see $toDst). */
    public static function rules(int $std, int $dst, array $toDst, array $toStd): self
    {
        $z = self::fixed($std);
        $z->dst = $dst;
        $z->toDst = $toDst;
        $z->toStd = $toStd;
        return $z;
    }

    /** This notebook's clock (the timezone setting). */
    public static function local(): self
    {
        return self::named(new DateTimeZone(date_default_timezone_get()));
    }

    /** A named zone from a TZID, if PHP knows it (also inside "/mozilla.org/20050126_1/Europe/Oslo"); else null. */
    public static function byName(string $tzid): ?self
    {
        $tzid = trim($tzid, " \"/");
        if ($tzid === '') {
            return null;
        }
        if (in_array(strtoupper($tzid), ['UTC', 'GMT', 'Z', 'ETC/UTC', 'ETC/GMT'], true)) {
            return self::fixed(0);
        }
        foreach ([$tzid, preg_replace('~^.*?/([A-Za-z_]+/[A-Za-z_+-]+(?:/[A-Za-z_+-]+)?)$~', '$1', $tzid)] as $name) {
            if (is_string($name) && preg_match('~^[A-Za-z_]+/[A-Za-z0-9_+\-/]+$~', $name)) {
                try {
                    return self::named(new DateTimeZone($name));
                } catch (Exception) {
                }
            }
        }
        return null;
    }

    /** The moment of a wall-clock time on this zone's clock. */
    public function utc(string $wall): int
    {
        if ($this->named !== null) {
            return (new DateTimeImmutable($wall, $this->named))->getTimestamp();
        }
        $t = self::naive($wall);
        return $t - $this->offsetAtWall($t);
    }

    /** The wall-clock time of a moment on this zone's clock. */
    public function wall(int $ts): string
    {
        if ($this->named !== null) {
            return (new DateTimeImmutable('@' . $ts))->setTimezone($this->named)->format('Y-m-d H:i:s');
        }
        $offset = $this->std;
        if ($this->dst !== null) {
            $year = (int) gmdate('Y', $ts + $this->std);
            $on = self::onset($year, $this->toDst) - $this->std;           // the moments the clocks change
            $off = self::onset($year, $this->toStd) - $this->dst;
            if ($on < $off ? ($ts >= $on && $ts < $off) : ($ts >= $on || $ts < $off)) {
                $offset = $this->dst;
            }
        }
        return gmdate('Y-m-d H:i:s', $ts + $offset);
    }

    /** A wall-clock time read as if it were UTC: lets dates be counted without any zone's help. */
    public static function naive(string $wall): int
    {
        $t = strtotime($wall . (strlen($wall) === 10 ? ' 00:00:00' : '') . ' UTC');
        if ($t === false) {
            throw new RuntimeException("Not a date and time: $wall");
        }
        return $t;
    }

    private function offsetAtWall(int $t): int
    {
        if ($this->dst === null) {
            return $this->std;
        }
        $year = (int) gmdate('Y', $t);
        $on = self::onset($year, $this->toDst);              // on the standard clock
        $off = self::onset($year, $this->toStd);             // on the summer clock
        $summer = $on < $off ? ($t >= $on && $t < $off) : ($t >= $on || $t < $off);   // south of the equator, summer spans New Year
        return $summer ? $this->dst : $this->std;
    }

    /** When a yearly change happens in $year, as a naive wall-clock timestamp. */
    private static function onset(int $year, array $rule): int
    {
        [$month, $week, $weekday, $seconds] = $rule;
        $first = gmmktime(0, 0, 0, $month, 1, $year);
        $day = 1 + (($weekday - (int) gmdate('w', $first) + 7) % 7) + 7 * (min($week, 5) - 1);
        $days = (int) gmdate('t', $first);
        while ($day > $days) {
            $day -= 7;                                        // week 5: the last one in the month
        }
        return gmmktime(0, 0, 0, $month, $day, $year) + $seconds;
    }

    /**
     * A VTIMEZONE as a zone: the newest STANDARD and DAYLIGHT parts that repeat yearly
     * (FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU, or the old BYMONTHDAY=8,…,14;BYDAY=SU), or else a fixed offset.
     */
    public static function fromVtimezone(array $vtz): ?self
    {
        $latest = [];
        foreach ($vtz['children'] as $part) {
            if (!in_array($part['name'], ['STANDARD', 'DAYLIGHT'], true)) {
                continue;
            }
            $to = self::offset((string) (Ics::first($part, 'TZOFFSETTO')['value'] ?? ''));
            $start = (string) (Ics::first($part, 'DTSTART')['value'] ?? '19700101T000000');
            if ($to === null) {
                continue;
            }
            $rule = null;
            if ($rrule = Ics::first($part, 'RRULE')) {
                $r = Recur::parse($rrule['value']);
                $month = (int) ($r['BYMONTH'][0] ?? 0);
                $byday = $r['BYDAY'][0] ?? null;
                if ($month >= 1 && $month <= 12 && $byday !== null) {
                    $week = $byday[0] !== 0 ? ($byday[0] < 0 ? 5 : $byday[0])
                        : (isset($r['BYMONTHDAY'][0]) ? self::weekOf(min(array_map('intval', $r['BYMONTHDAY']))) : 1);
                    $rule = [$month, $week, $byday[1], ((int) substr($start, 9, 2)) * 3600 + ((int) substr($start, 11, 2)) * 60];
                }
            }
            if (!isset($latest[$part['name']]) || strcmp($start, $latest[$part['name']]['start']) > 0) {
                $latest[$part['name']] = ['start' => $start, 'to' => $to, 'rule' => $rule];
            }
        }
        $std = $latest['STANDARD'] ?? null;
        $dst = $latest['DAYLIGHT'] ?? null;
        if ($std && $dst && $std['rule'] && $dst['rule']) {
            return self::rules($std['to'], $dst['to'], $dst['rule'], $std['rule']);
        }
        $only = $std ?? $dst;
        return $only === null ? null : self::fixed($only['to']);
    }

    /** Which week of the month a run of seven days starting on $first is: 8 → 2; 24 or 25 → 5 (the last). */
    private static function weekOf(int $first): int
    {
        return $first >= 24 ? 5 : intdiv(max(1, $first) - 1, 7) + 1;
    }

    /** "+0100", "-0530", "+013000" in seconds, or null. */
    public static function offset(string $v): ?int
    {
        if (!preg_match('/^([+-])(\d{2})(\d{2})(\d{2})?$/', trim($v), $m)) {
            return null;
        }
        $s = (int) $m[2] * 3600 + (int) $m[3] * 60 + (int) ($m[4] ?? 0);
        return $m[1] === '-' ? -$s : $s;
    }
}
