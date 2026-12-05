<?php
require_once dirname(__DIR__, 3) . '/tests/php/support/server.php';
require_once dirname(__DIR__, 2) . '/rss/lib/feed.php';
require_once dirname(__DIR__) . '/lib/calendar.php';

const CAL = __DIR__ . '/fixtures';
date_default_timezone_set('Europe/Oslo');        // the notebook's clock in these tests

/** Every occurrence of every event in a calendar, as "key | start – end | title". */
function occurrences(string $text, ?int $from = null, string $to = '2027-12-31'): array
{
    $out = [];
    foreach (CalendarSeries::fromIcs(Ics::parse($text))['series'] as $s) {
        foreach (CalendarSeries::occurrences($s, $from, strtotime($to), $from !== null) as $o) {
            $at = fn($t) => $o['allDay'] ? $t : date('Y-m-d H:i', $t);
            $out[] = $at($o['start']) . ' – ' . $at($o['end']) . ' ' . ($o['cancelled'] ? 'Cancelled: ' : '') . $o['title'];
        }
    }
    return $out;
}

/** The starts of an RRULE from $start, up to $end. */
function starts(string $rule, string $start, string $end = '2030-01-01 00:00:00', int $max = 1000): array
{
    $r = Recur::parse($rule);
    $until = $r['UNTIL'] ? gmdate('Y-m-d H:i:s', strtotime($r['UNTIL'] . ' UTC')) : null;
    return array_map(fn($w) => substr($w, 0, 16), Recur::expand($r, $start, $end, $max, $until));
}

test('an .ics file is read: folded lines, escapes, quoted parameters, durations', function () {
    $cal = Ics::parse("BEGIN:VCALENDAR\r\nX-WR-CALNAME:Hjem\r\nBEGIN:VEVENT\r\nSUMMARY;LANGUAGE=nb:Middag med\r\n  Kari\\, Ola og \\\\ Per\\nkl. 18\r\n"
        . "ATTENDEE;CN=\"Nordmann, Kari\";ROLE=REQ-PARTICIPANT:mailto:kari@example.org\r\nDTSTART:20261207T170000Z\r\nDURATION:PT1H30M\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
    [$ev] = Ics::children($cal, 'VEVENT');
    eq("Middag med Kari, Ola og \\ Per\nkl. 18", Ics::text(Ics::first($ev, 'SUMMARY')));
    eq(['CN' => 'Nordmann, Kari', 'ROLE' => 'REQ-PARTICIPANT'], Ics::first($ev, 'ATTENDEE')['params']);
    eq('mailto:kari@example.org', Ics::first($ev, 'ATTENDEE')['value']);
    eq([5400, 86400 + 7200, -900, 1209600, null], array_map([Ics::class, 'duration'], ['PT1H30M', 'P1DT2H', '-PT15M', 'P2W', 'P']));
    eq(['2026-12-07 18:00 – 2026-12-07 19:30 Middag med Kari, Ola og \\ Per kl. 18'], array_map(fn($s) => str_replace("\n", ' ', $s), occurrences(
        "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nSUMMARY:Middag med Kari\\, Ola og \\\\ Per\\nkl. 18\nDTSTART:20261207T170000Z\nDURATION:PT1H30M\nEND:VEVENT\nEND:VCALENDAR")));

    throws(fn() => Ics::parse('<html>Not found</html>'), RuntimeException::class, 'not an iCalendar');
    throws(fn() => Ics::parse("BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:cut"), RuntimeException::class, 'cut short');
    eq('Kafé', Ics::text(Ics::first(Ics::children(Ics::parse("BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:Kaf\xE9\nEND:VEVENT\nEND:VCALENDAR"), 'VEVENT')[0], 'SUMMARY')), 'Windows-1252 read as such');
});

test('repeats: the examples of RFC 5545 3.8.5.3', function () {
    $s = '1997-09-02 09:00:00';
    eq(10, count(starts('FREQ=DAILY;COUNT=10', $s)));
    eq('1997-12-23 09:00', array_slice(starts('FREQ=DAILY;UNTIL=19971224T000000Z', $s), -1)[0]);
    eq(['1997-09-02 09:00', '1997-09-12 09:00', '1997-09-22 09:00'], array_slice(starts('FREQ=DAILY;INTERVAL=10;COUNT=5', $s), 0, 3));
    eq(['1997-09-02 09:00', '1997-09-04 09:00', '1997-09-16 09:00', '1997-09-18 09:00', '1997-09-30 09:00'],
        array_slice(starts('FREQ=WEEKLY;INTERVAL=2;WKST=SU;BYDAY=TU,TH', $s, '1997-12-25'), 0, 5), 'every other week on Tuesday and Thursday');
    eq(['1997-09-05 09:00', '1997-10-03 09:00', '1997-11-07 09:00'], array_slice(starts('FREQ=MONTHLY;COUNT=10;BYDAY=1FR', '1997-09-05 09:00:00'), 0, 3));
    eq(['1997-09-07 09:00', '1997-09-28 09:00', '1997-11-02 09:00', '1997-11-30 09:00'],
        starts('FREQ=MONTHLY;INTERVAL=2;COUNT=10;BYDAY=1SU,-1SU', '1997-09-07 09:00:00', '1997-12-01'));
    eq(['1997-09-28 09:00', '1997-10-29 09:00', '1997-11-28 09:00'], array_slice(starts('FREQ=MONTHLY;BYMONTHDAY=-3', '1997-09-28 09:00:00'), 0, 3));
    eq(['1998-02-13 09:00', '1998-03-13 09:00', '1998-11-13 09:00'], array_slice(starts('FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13', $s), 1, 3), 'Friday the 13th');
    eq(['1997-09-04 09:00', '1997-10-07 09:00', '1997-11-06 09:00'], array_slice(starts('FREQ=MONTHLY;COUNT=3;BYDAY=TU,WE,TH;BYSETPOS=3', '1997-09-04 09:00:00'), 0, 3));
    eq(['1997-09-30 09:00', '1997-10-31 09:00', '1997-11-28 09:00'], array_slice(starts('FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1', '1997-09-30 09:00:00'), 0, 3), 'the last working day');
    eq(['1997-05-19 09:00', '1998-05-18 09:00', '1999-05-17 09:00'], array_slice(starts('FREQ=YEARLY;BYDAY=20MO', '1997-05-19 09:00:00'), 0, 3), 'the 20th Monday of the year');
    eq(['1996-11-05 09:00', '2000-11-07 09:00', '2004-11-02 09:00'],
        array_slice(starts('FREQ=YEARLY;INTERVAL=4;BYMONTH=11;BYDAY=TU;BYMONTHDAY=2,3,4,5,6,7,8', '1996-11-05 09:00:00'), 0, 3), 'US election day');
    eq(['2028-02-29 09:00', '2032-02-29 09:00'], array_slice(starts('FREQ=YEARLY', '2024-02-29 09:00:00', '2033-01-01'), 1), '29 February only in leap years');
    eq(['2026-12-07 09:00', '2026-12-07 17:00', '2026-12-08 09:00'], array_slice(starts('FREQ=DAILY;BYHOUR=9,17', '2026-12-07 09:00:00'), 0, 3));
    eq(['2026-12-07 09:00'], starts('FREQ=HOURLY;COUNT=5', '2026-12-07 09:00:00'), 'not understood: shown once');
    eq(['2026-12-07 09:00'], starts('FREQ=YEARLY;BYWEEKNO=20;BYDAY=MO', '2026-12-07 09:00:00'));
});

test('a calendar\'s events on this notebook\'s clock: zones, summer time, moved and cancelled repeats, all-day events', function () {
    eq([
        '2026-10-19 09:15 – 2026-10-19 09:30 Standup',
        '2026-10-26 09:15 – 2026-10-26 09:30 Standup',              // still 09:15 after the clocks went back on the 25th
        '2026-10-28 10:00 – 2026-10-28 10:15 Standup (late today)', // moved (RECURRENCE-ID); the 21st was left out (EXDATE)
        '2026-11-02 09:15 – 2026-11-02 09:30 Cancelled: Standup',
        '2026-11-04 09:15 – 2026-11-04 09:30 Standup',
        '2026-11-09 09:15 – 2026-11-09 09:30 Standup',
        '2026-11-11 09:15 – 2026-11-11 09:30 Standup',              // UNTIL, in UTC: the end of the 11th here
        '2026-12-07 10:00 – 2026-12-07 11:00 Budget review, Q1',    // 09:00 UTC
        '2026-12-10 – 2026-12-12 # Conference',                       // DTEND is the day after the last
        '2026-12-24 – 2026-12-24 Christmas Eve',
    ], occurrences(file_get_contents(CAL . '/google.ics')));

    $outlook = occurrences(file_get_contents(CAL . '/outlook.ics'));      // "W. Europe Standard Time", from its VTIMEZONE
    eq(['2027-01-07 14:00 – 2027-01-07 15:00 Månedsmøte', '2027-02-04 14:00 – 2027-02-04 15:00 Månedsmøte',
        '2027-03-04 14:00 – 2027-03-04 15:00 Månedsmøte', '2027-04-01 14:00 – 2027-04-01 15:00 Månedsmøte'], $outlook);
    date_default_timezone_set('America/New_York');
    eq('2027-04-01 08:00 – 2027-04-01 09:00 Månedsmøte', occurrences(file_get_contents(CAL . '/outlook.ics'))[3], 'on another notebook\'s clock');
    date_default_timezone_set('Europe/Oslo');

    $floating = "BEGIN:VCALENDAR\nX-WR-TIMEZONE:America/New_York\nBEGIN:VEVENT\nUID:f\nSUMMARY:Call\nDTSTART:20261207T090000\nEND:VEVENT\nEND:VCALENDAR";
    eq(['2026-12-07 15:00 – 2026-12-07 15:00 Call'], occurrences($floating), 'a floating time is on the calendar\'s own clock');
    $named = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:m\nSUMMARY:Sync\nDTSTART;TZID=/mozilla.org/20050126_1/Asia/Tokyo:20261207T180000\nDTEND;TZID=/mozilla.org/20050126_1/Asia/Tokyo:20261207T190000\nEND:VEVENT\nEND:VCALENDAR";
    eq(['2026-12-07 10:00 – 2026-12-07 11:00 Sync'], occurrences($named));
});

test('zones from rules agree with the named zones, north and south of the equator', function () {
    $cases = [
        'Europe/Oslo' => CalZone::rules(3600, 7200, [3, 5, 0, 7200], [10, 5, 0, 10800]),
        'America/Los_Angeles' => CalZone::rules(-28800, -25200, [3, 2, 0, 7200], [11, 1, 0, 7200]),
        'Australia/Sydney' => CalZone::rules(36000, 39600, [10, 1, 0, 7200], [4, 1, 0, 10800]),
    ];
    foreach ($cases as $name => $rules) {
        $named = CalZone::byName($name);
        for ($t = strtotime('2026-01-01 00:30 UTC'); $t < strtotime('2027-01-01 UTC'); $t += 3600) {
            $wall = $named->wall($t);
            if ($rules->wall($t) !== $wall) {
                eq($wall, $rules->wall($t), "$name at " . gmdate('c', $t));
            }
            if ($rules->wall($rules->utc($wall)) !== $wall) {           // the hour that comes twice in autumn may be either
                eq($wall, $rules->wall($rules->utc($wall)), "$name: $wall");
            }
        }
    }
    eq(null, CalZone::byName('W. Europe Standard Time'));
    eq(-19800, CalZone::offset('-0530'));
});

/** A notebook with a page and a subscription block, and a fetcher that serves the fixtures. */
function calendar_setup(string $file = 'google.ics'): array
{
    $pdo = fresh_db();
    $page = new_id();
    $block = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $page, 'title' => 'Work'],
        ['op' => 'create', 'id' => $block, 'parent' => $page, 'text' => 'Work calendar {calendar:: webcal://example.org/work.ics}']]);
    $files = new ArrayObject(['https://example.org/work.ics' => file_get_contents(CAL . "/$file")]);
    $get = function (string $url) use ($files): string {
        if (!isset($files[$url])) {
            throw new RuntimeException('The server answered 404.');
        }
        return $files[$url];
    };
    return [$pdo, $block, $get, $files];
}

$texts = fn(PDO $pdo, string $id) => array_column(Nodes::children($pdo, $id), 'text');
$now = strtotime('2026-12-05 12:00');

test('an event as a note: title, time fields, people, a link to join, the description without boilerplate', function () {
    $series = CalendarSeries::fromIcs(Ics::parse(file_get_contents(CAL . '/google.ics')))['series'];
    $review = CalendarSeries::occurrences($series[1], null, strtotime('2027-01-01'))[0];
    eq("Budget review, Q1\n{event:: 2026-12-07 10:00} {ends:: 11:00} {location:: Room 2, Main building}\n"
        . "With Nordmann, Kari, ola@example.org (organiser: Per Hansen) · [Join online](https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0?context=x)\n"
        . "Bring the numbers.\nWe decide on (travel:: yes) and [ [travel] ].", Calendar::text($review));
    $conference = CalendarSeries::occurrences($series[2], null, strtotime('2027-01-01'))[0];
    eq("Event: # Conference\n{event:: 2026-12-10} {ends:: 2026-12-12}", Calendar::text($conference), 'an all-day event over three days; not a heading');
    $o = ['title' => 'Late', 'location' => '', 'description' => '', 'url' => '', 'organizer' => '', 'people' => [], 'cancelled' => true,
        'allDay' => false, 'start' => strtotime('2026-12-07 23:00'), 'end' => strtotime('2026-12-08 01:00')];
    eq("Cancelled: Late\n{event:: 2026-12-07 23:00} {ends:: 2026-12-08 01:00}", Calendar::text($o));
    eq('Agenda', Calendar::description("Agenda\n\n\n-::~:~::~:~:~:~:~:~::~:~::-\nJoin with Google Meet: https://meet.google.com/abc"));
    eq('https://meet.google.com/abc-defg-hij', CalendarSeries::joinLink("Join: https://meet.google.com/abc-defg-hij\nor call"));
});

test('a subscription: events go under its block once, follow the calendar until edited, and a deleted one stays away', function () use ($texts, $now) {
    [$pdo, $block, $get, $files] = calendar_setup();
    eq([$block => 'https://example.org/work.ics'], Calendar::subscriptions($pdo), 'webcal:// is https://');
    $r = Calendar::refresh($pdo, false, null, $get, 18.0, $now);
    eq(['title' => 'Work', 'added' => 3, 'updated' => 0, 'removed' => 0, 'error' => null], array_diff_key($r[0], ['id' => 1, 'url' => 1]));
    $notes = $texts($pdo, $block);           // from 7 days ago to 60 days ahead: not the October standups
    eq(['Budget review, Q1', 'Event: # Conference', 'Christmas Eve'], array_map(fn($t) => explode("\n", $t)[0], $notes));
    $review = Calendar::id($block, 'review-456@google.com');
    eq($review, Nodes::children($pdo, $block)[0]['id']);
    eq(['2026-12-07 10:00'], array_column(Query::run($pdo, 'on:2026-12-07')['nodes'], 'fields')[0]['event'], 'on its day');

    eq([], Calendar::refresh($pdo, false, null, $get, 18.0, $now), 'not due again for an hour');
    $files['https://example.org/work.ics'] = str_replace(['20261207T090000Z', '20261207T100000Z'], ['20261208T120000Z', '20261208T130000Z'], $files['https://example.org/work.ics']);
    eq(1, Calendar::refresh($pdo, true, null, $get, 18.0, $now)[0]['updated'], 'the meeting moved');
    ok(str_contains(Nodes::get($pdo, $review)['text'], '{event:: 2026-12-08 13:00} {ends:: 14:00}'));

    Ops::apply($pdo, [['op' => 'edit', 'id' => $review, 'text' => "Budget review, Q1 (bring coffee)\n{event:: 2026-12-08 13:00}"]]);
    $files['https://example.org/work.ics'] = str_replace('Budget review\, Q1', 'Budget review', $files['https://example.org/work.ics']);
    eq(0, Calendar::refresh($pdo, true, null, $get, 18.0, $now)[0]['updated'], 'an edited note is yours');
    eq("Budget review, Q1 (bring coffee)\n{event:: 2026-12-08 13:00}", Nodes::get($pdo, $review)['text']);

    Ops::apply($pdo, [['op' => 'delete', 'id' => Calendar::id($block, 'eve@google.com')]]);
    eq(0, Calendar::refresh($pdo, true, null, $get, 18.0, $now)[0]['added'], 'a deleted event is not added again');
    eq(2, count($texts($pdo, $block)));
});

test('a future meeting that leaves the calendar goes, unless its note was changed or has notes under it', function () use ($texts, $now) {
    [$pdo, $block, $get, $files] = calendar_setup();
    Ops::apply($pdo, [['op' => 'create', 'parent' => $block, 'text' => 'My own note under the subscription']]);
    Calendar::refresh($pdo, true, null, $get, 18.0, $now);
    $conference = Calendar::id($block, 'conference-789@google.com');
    Ops::apply($pdo, [['op' => 'create', 'parent' => $conference, 'text' => 'Book the train']]);
    $files['https://example.org/work.ics'] = preg_replace('/BEGIN:VEVENT\nDTSTART:20261207.*?END:VEVENT\n|BEGIN:VEVENT\nDTSTART;VALUE=DATE:20261210.*?END:VEVENT\n/s', '', $files['https://example.org/work.ics']);
    eq(1, Calendar::refresh($pdo, true, null, $get, 18.0, $now)[0]['removed']);
    eq(['My own note under the subscription', 'Event: # Conference', 'Christmas Eve'], array_map(fn($t) => explode("\n", $t)[0], $texts($pdo, $block)));

    $files['https://example.org/work.ics'] = str_replace('UID:eve@google.com', "UID:eve@google.com\nSTATUS:CANCELLED", $files['https://example.org/work.ics']);
    Calendar::refresh($pdo, true, null, $get, 18.0, $now);
    eq("Cancelled: Christmas Eve\n{event:: 2026-12-24}", Nodes::get($pdo, Calendar::id($block, 'eve@google.com'))['text'], 'a cancelled meeting says so');
});

test('a calendar that cannot be read says why, and a cut-off one changes nothing', function () use ($texts, $now) {
    [$pdo, $block, $get, $files] = calendar_setup();
    Calendar::refresh($pdo, true, null, $get, 18.0, $now);
    $files['https://example.org/work.ics'] = substr($files['https://example.org/work.ics'], 0, 1500);
    $r = Calendar::refresh($pdo, true, null, $get, 18.0, $now);
    eq('This calendar is cut short (it has no END:VCALENDAR).', $r[0]['error']);
    eq(3, count($texts($pdo, $block)), 'nothing removed');
    Ops::apply($pdo, [['op' => 'edit', 'id' => $block, 'text' => 'Work {calendar:: https://example.org/gone.ics}']]);
    eq('The server answered 404.', Calendar::refresh($pdo, false, null, $get, 18.0, $now)[0]['error'], 'a changed address is read at once');
    eq('The server answered 404.', Calendar::state($pdo, $block)['error']);
    throws(fn() => FeedReader::checkUrl(Calendar::address('webcal://127.0.0.1/cal.ics')), RuntimeException::class, 'private');
});

test('an .ics file goes under the note it was dropped on, or on the page Calendar; again, it changes nothing', function () use ($texts) {
    $pdo = fresh_db();
    $r = Calendar::import($pdo, file_get_contents(CAL . '/outlook.ics'));
    eq(['page' => 'Calendar', 'name' => '', 'events' => 4, 'added' => 4, 'updated' => 0, 'removed' => 0], $r);
    $page = Nodes::byTitle($pdo, 'Calendar');
    eq("Månedsmøte\n{event:: 2027-01-07 14:00} {ends:: 15:00} {location:: Microsoft Teams Meeting}\nWith Ola Nordmann (organiser: Kari Nordmann)\nAgenda: plan for spring.",
        $texts($pdo, $page['id'])[0]);
    eq(0, Calendar::import($pdo, file_get_contents(CAL . '/outlook.ics'))['added']);
    eq(['Calendar'], Calendar::pages($pdo));

    $day = new_id();
    $note = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $day, 'title' => '2026-12-05'], ['op' => 'create', 'id' => $note, 'parent' => $day, 'text' => 'Invitations']]);
    eq('2026-12-05', Calendar::import($pdo, file_get_contents(CAL . '/google.ics'), $note)['page']);
    Calendar::import($pdo, file_get_contents(CAL . '/outlook.ics'), $day);
    $mixed = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $mixed, 'title' => 'Trip'], ['op' => 'create', 'parent' => $mixed, 'text' => 'Packing list']]);
    Calendar::import($pdo, file_get_contents(CAL . '/outlook.ics'), $mixed);
    eq(['Calendar'], Calendar::pages($pdo), 'pages of events only, not a journal day or a page with notes of its own');
    eq(6 + 3, count($texts($pdo, $note)), 'from a file, past events too (the cancelled standup is left out)');
    $e = throws(fn() => Calendar::import($pdo, 'BEGIN:VCARD'), HttpError::class);
    eq('not_calendar', $e->codeName);
});

test('reading goes on through a job while there are subscriptions', function () {
    [$pdo, $block] = calendar_setup();
    $jobs = fn() => $pdo->query("SELECT kind, status, run_after > " . now_ms() . " AS later FROM jobs WHERE key = 'calendar.fetch'")->fetchAll(PDO::FETCH_NUM);
    $pdo->exec('DELETE FROM jobs');
    Calendar::changed($pdo, 'edit', $block);
    eq([['calendar.fetch', 'waiting', 0]], $jobs());
    $pdo->exec('DELETE FROM jobs');
    $other = new_id();
    Ops::apply($pdo, [['op' => 'create', 'id' => $other, 'parent' => $block, 'text' => 'x']]);
    $pdo->exec('DELETE FROM jobs');
    Calendar::changed($pdo, 'edit', $other);
    eq([['calendar.fetch', 'waiting', 1]], $jobs());
});
