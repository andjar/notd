<?php
// Outlook appointments as series (series.php), from the properties Outlook keeps
// on them (MS-OXOCAL): start and end, whether it lasts all day, the clock it was
// made on (a TimeZoneStruct) and how it repeats (an AppointmentRecurrencePattern:
// daily, weekly, monthly, "the 2nd Tuesday", yearly; with the repeats that were
// deleted and those that were moved or renamed). The pst plugin reads the
// properties from an archive; this turns them into what a calendar file says.
//
//   OutlookCalendar::series(['subject' => …, 'start' => DateTimeImmutable, 'end' => …, 'allDay' => false,
//       'recur' => blob or null, 'zone' => blob or null, 'location' => …, 'body' => …, 'organizer' => …,
//       'people' => [names], 'uid' => …, 'cancelled' => false])

declare(strict_types=1);

require_once __DIR__ . '/series.php';

final class OutlookCalendar
{
    private const MINUTES_TO_1970 = 194074560;       // minutes from 1 January 1601 to 1 January 1970

    /** An appointment as a series. Throws when it has no start. */
    public static function series(array $a): array
    {
        $start = $a['start'] ?? null;
        if (!$start instanceof DateTimeImmutable) {
            throw new RuntimeException('This calendar item has no start.');
        }
        $end = $a['end'] instanceof DateTimeImmutable ? $a['end'] : $start;
        $zone = ($a['zone'] ?? null) !== null ? (self::zone($a['zone']) ?? CalZone::local()) : CalZone::local();
        $s = [
            'uid' => $a['uid'] !== '' ? $a['uid'] : sha1($a['subject'] . "\0" . $start->getTimestamp()),
            'title' => $a['subject'], 'location' => $a['location'], 'description' => $a['body'],
            'url' => CalendarSeries::joinLink($a['location'] . "\n" . $a['body']),
            'organizer' => $a['organizer'], 'people' => array_values(array_filter($a['people'], fn($p) => strcasecmp($p, $a['organizer']) !== 0)),
            'cancelled' => !empty($a['cancelled']), 'allDay' => !empty($a['allDay']), 'zone' => $zone,
            'rule' => null, 'until' => null, 'except' => [], 'extra' => [], 'changed' => [],
        ];
        if ($s['allDay']) {
            $first = substr($zone->wall($start->getTimestamp()), 0, 10);
            $s['start'] = $first;
            $s['duration'] = max(1, (int) round((CalZone::naive(substr($zone->wall($end->getTimestamp()), 0, 10)) - CalZone::naive($first)) / 86400));
        } else {
            $s['start'] = $zone->wall($start->getTimestamp());
            $s['duration'] = max(0, $end->getTimestamp() - $start->getTimestamp());
        }
        if (($a['recur'] ?? null) !== null && ($r = self::recurrence($a['recur'])) !== null) {
            self::repeat($s, $r);
        }
        return $s;
    }

    /** Puts what a recurrence pattern says into a series: the rule, its start, the deleted and the changed repeats. */
    private static function repeat(array &$s, array $r): void
    {
        $s['rule'] = Recur::parse($r['rule']);
        $s['until'] = $r['until'];
        $s['start'] = $s['allDay'] ? $r['first'] : $r['first'] . ' ' . gmdate('H:i:s', $r['startMinute'] * 60);
        if (!$s['allDay']) {
            $s['duration'] = max(0, ($r['endMinute'] - $r['startMinute']) * 60);
        }
        $key = fn(string $wall): string => $s['allDay'] ? str_replace('-', '', substr($wall, 0, 10)) : gmdate('Ymd\THis\Z', $s['zone']->utc($wall));
        $changed = [];
        foreach ($r['changes'] as $c) {
            $k = $key($c['original']);
            $changed[$k] = true;
            $s['changed'][$k] = ['uid' => $s['uid'], 'title' => $c['subject'] ?? $s['title'], 'location' => $c['location'] ?? $s['location'],
                'start' => $s['allDay'] ? substr($c['start'], 0, 10) : $c['start'],
                'duration' => $s['allDay'] ? max(1, intdiv(CalZone::naive(substr($c['end'], 0, 10)) - CalZone::naive(substr($c['start'], 0, 10)), 86400))
                    : max(0, CalZone::naive($c['end']) - CalZone::naive($c['start']))] + $s;
            unset($s['changed'][$k]['changed']);
            $s['changed'][$k]['changed'] = [];
            $s['changed'][$k]['rule'] = null;
        }
        foreach ($r['deleted'] as $day) {                    // a deleted repeat, by the day it was on (moved ones too)
            $k = $key($s['allDay'] ? $day : $day . ' ' . gmdate('H:i:s', $r['startMinute'] * 60));
            if (!isset($changed[$k])) {
                $s['except'][$k] = true;
            }
        }
    }

    /**
     * An AppointmentRecurrencePattern (MS-OXOCAL 2.2.1.44.2) as ['rule' (an RRULE), 'until' (wall-clock), 'first'
     * (the first day), 'startMinute', 'endMinute' (into that day), 'deleted' => [days], 'changes' => [['original',
     * 'start', 'end' (wall-clock), 'subject', 'location' (when changed)]]], or null when it cannot be read.
     */
    public static function recurrence(string $b): ?array
    {
        try {
            $at = 0;
            $u16 = function () use ($b, &$at): int {
                if ($at + 2 > strlen($b)) {
                    throw new RangeException();
                }
                $v = unpack('v', $b, $at)[1];
                $at += 2;
                return $v;
            };
            $u32 = function () use ($b, &$at): int {
                if ($at + 4 > strlen($b)) {
                    throw new RangeException();
                }
                $v = unpack('V', $b, $at)[1];
                $at += 4;
                return $v;
            };
            $bytes = function (int $n) use ($b, &$at): string {
                if ($n < 0 || $at + $n > strlen($b)) {
                    throw new RangeException();
                }
                $v = substr($b, $at, $n);
                $at += $n;
                return $v;
            };
            $u16();                                              // ReaderVersion
            $u16();                                              // WriterVersion
            $frequency = $u16();
            $type = $u16();
            $calendar = $u16();
            $u32();                                              // FirstDateTime
            $period = $u32();
            $u32();                                              // SlidingFlag
            $mask = $nth = $date = 0;
            if (in_array($type, [1], true)) {
                $mask = $u32();
            } elseif (in_array($type, [2, 3, 0xA, 0xC], true)) {
                $date = $u32();
            } elseif (in_array($type, [4, 0xB], true)) {
                $mask = $u32();
                $nth = $u32();
            }
            $endType = $u32();
            $count = $u32();
            $wkst = $u32();
            $deleted = [];
            for ($i = 0, $n = $u32(); $i < $n; $i++) {
                $deleted[] = self::day($u32());
            }
            for ($i = 0, $n = $u32(); $i < $n; $i++) {
                $u32();                                          // modified: their changes follow
            }
            $first = self::day($u32());
            $last = self::day($u32());
            $u32();                                              // ReaderVersion2
            $writer2 = $u32();
            $startMinute = $u32();
            $endMinute = $u32();
            $changes = [];
            $flags = [];
            for ($i = 0, $n = $u16(); $i < $n; $i++) {
                $c = ['start' => self::wall($u32()), 'end' => self::wall($u32()), 'original' => self::wall($u32())];
                $f = $flags[] = $u16();
                if ($f & 0x0001) {
                    $u16();
                    $c['subject'] = mb_convert_encoding($bytes($u16()), 'UTF-8', 'Windows-1252');
                }
                foreach ([0x0002, 0x0004, 0x0008] as $bit) {
                    if ($f & $bit) {
                        $u32();
                    }
                }
                if ($f & 0x0010) {
                    $u16();
                    $c['location'] = mb_convert_encoding($bytes($u16()), 'UTF-8', 'Windows-1252');
                }
                foreach ([0x0020, 0x0040, 0x0080, 0x0100] as $bit) {
                    if ($f & $bit) {
                        $u32();
                    }
                }
                $changes[] = $c;
            }
            try {                                                // the same changes again, in Unicode
                $bytes($u32());                                  // ReservedBlock1
                foreach ($changes as $i => &$c) {
                    if ($writer2 >= 0x3009) {
                        $bytes($u32());                          // ChangeHighlight
                    }
                    $bytes($u32());                              // ReservedBlockEE1
                    if ($flags[$i] & 0x0011) {
                        $bytes(12);
                        if ($flags[$i] & 0x0001) {
                            $c['subject'] = mb_convert_encoding($bytes(2 * $u16()), 'UTF-8', 'UTF-16LE');
                        }
                        if ($flags[$i] & 0x0010) {
                            $c['location'] = mb_convert_encoding($bytes(2 * $u16()), 'UTF-8', 'UTF-16LE');
                        }
                        $bytes($u32());                          // ReservedBlockEE2
                    }
                }
                unset($c);
            } catch (RangeException) {
            }
        } catch (RangeException) {
            return null;
        }
        if ($calendar !== 0 && $calendar !== 1) {
            return null;                                         // Hijri, Hebrew and other calendars are not worked out
        }
        $days = implode(',', array_keys(array_filter(['SU' => 1, 'MO' => 2, 'TU' => 4, 'WE' => 8, 'TH' => 16, 'FR' => 32, 'SA' => 64], fn($bit) => ($mask & $bit) !== 0)));
        $pos = $nth >= 5 ? -1 : $nth;
        $month = (int) substr($first, 5, 2);
        $monthDay = $date > 28 ? 'BYMONTHDAY=' . implode(',', range(28, min(31, $date))) . ';BYSETPOS=-1' : "BYMONTHDAY=$date";   // "the 31st": the last day in shorter months
        $yearly = $frequency === 0x200D;
        $every = $yearly ? max(1, intdiv($period, 12)) : max(1, $type === 0 ? intdiv($period, 1440) : $period);
        $rule = match (true) {
            $type === 0 => 'FREQ=DAILY',
            $type === 1 => "FREQ=WEEKLY;BYDAY=$days",
            $type === 2 || $type === 0xA => ($yearly ? "FREQ=YEARLY;BYMONTH=$month;" : 'FREQ=MONTHLY;') . $monthDay,
            $type === 3 || $type === 0xC => ($yearly ? "FREQ=YEARLY;BYMONTH=$month;" : 'FREQ=MONTHLY;') . 'BYMONTHDAY=-1',
            $type === 4 || $type === 0xB => ($yearly ? "FREQ=YEARLY;BYMONTH=$month;" : 'FREQ=MONTHLY;') . "BYDAY=$days;BYSETPOS=$pos",
            default => null,
        };
        if ($rule === null || ($type === 1 && $days === '') || (($type === 4 || $type === 0xB) && ($days === '' || $nth < 1))) {
            return null;
        }
        $rule .= ";INTERVAL=$every;WKST=" . (array_search($wkst % 7, Recur::DAYS, true) ?: 'SU');
        if ($endType === 0x2022 && $count > 0) {
            $rule .= ";COUNT=$count";
        }
        return ['rule' => $rule, 'until' => $endType === 0x2021 ? "$last 23:59:59" : null, 'first' => $first,
            'startMinute' => $startMinute, 'endMinute' => $endMinute, 'deleted' => $deleted, 'changes' => $changes];
    }

    /** A TimeZoneStruct (MS-OXOCAL 2.2.1.39) as a zone, or null. */
    public static function zone(string $b): ?CalZone
    {
        if (strlen($b) < 48) {
            return null;
        }
        $signed = fn(int $v): int => $v >= 0x80000000 ? $v - 0x100000000 : $v;
        [$bias, $stdBias, $dstBias] = array_map($signed, array_values(unpack('V3', $b)));
        $std = unpack('vyear/vmonth/vweekday/vday/vhour/vminute', $b, 14);
        $dst = unpack('vyear/vmonth/vweekday/vday/vhour/vminute', $b, 32);
        $offset = -($bias + $stdBias) * 60;
        if ($std['month'] < 1 || $std['month'] > 12 || $dst['month'] < 1 || $dst['month'] > 12) {
            return CalZone::fixed($offset);
        }
        $rule = fn(array $t): array => [$t['month'], max(1, min(5, $t['day'])), $t['weekday'] % 7, $t['hour'] * 3600 + $t['minute'] * 60];
        return CalZone::rules($offset, -($bias + $dstBias) * 60, $rule($dst), $rule($std));
    }

    private static function wall(int $minutes): string
    {
        return gmdate('Y-m-d H:i:s', ($minutes - self::MINUTES_TO_1970) * 60);
    }

    private static function day(int $minutes): string
    {
        return substr(self::wall($minutes), 0, 10);
    }
}
