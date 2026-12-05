<?php
require_once dirname(__DIR__, 3) . '/tests/php/support/server.php';
require_once dirname(__DIR__) . '/lib/import.php';
require_once dirname(__DIR__, 2) . '/calendar/lib/outlook.php';
require_once dirname(__DIR__, 2) . '/calendar/lib/calendar.php';

// dist-list.pst comes with the code (java-libpst's test file, see fixtures/NOTICE). enron.pst (14 MB,
// pst-extractor's) is fetched by CI; locally: sh plugins/pst/tests/fetch-enron.sh. Without it, its tests say so.
const PST = __DIR__ . '/fixtures';
const ENRON = PST . '/enron.pst';
date_default_timezone_set('America/Chicago');     // Enron's clock, so days are as they were there

test('folders and items of an archive; what is not an archive is refused', function () {
    $pst = new Pst(PST . '/dist-list.pst');
    $folders = array_column($pst->folders(), 'count', 'path');
    eq(['Deleted Items', 'Inbox', 'Outbox', 'Sent Items', 'Calendar', 'Contacts'], array_slice(array_keys($folders), 0, 6));
    eq([1, 2], [$folders['Calendar'], $folders['Contacts']]);
    $calendar = array_values(array_filter($pst->folders(), fn($f) => $f['path'] === 'Calendar'))[0];
    [$appointment] = $pst->messages($calendar['nid']);
    eq('IPM.Appointment', $pst->messageClass($appointment));
    eq('Test appointment', $pst->message($appointment)['subject']);
    eq('calendar items', PstImport::kind('IPM.Appointment'));
    eq(null, PstImport::kind('IPM.Note.SMIME'));
    eq(null, PstImport::kind('IPM.Schedule.Meeting.Request'));

    $tmp = tempnam(sys_get_temp_dir(), 'notd-pst');
    register_shutdown_function(fn() => @unlink($tmp));
    foreach ([
        'not an archive' => ['hello', 'not an Outlook data file'],
        'Outlook 97' => ['!BDN' . str_repeat("\0", 4) . 'SM' . pack('v', 14) . str_repeat("\0", 600), 'Outlook 97–2002'],
        'cut short' => [substr((string) file_get_contents(PST . '/dist-list.pst'), 0, 300), 'not an Outlook data file'],
    ] as $what => [$bytes, $says]) {
        file_put_contents($tmp, $bytes);
        $e = throws(fn() => new Pst($tmp), RuntimeException::class);
        ok(str_contains($e->getMessage(), $says) || str_contains($e->getMessage(), 'cut short'), "$what: {$e->getMessage()}");
    }
});

test('Enron: nested folders, senders, recipients and attachments as Outlook kept them', function () {
    if (!is_file(ENRON)) {
        echo "  (enron.pst is not here: sh plugins/pst/tests/fetch-enron.sh)\n";
        return;
    }
    $pst = new Pst(ENRON);
    $folders = array_column($pst->folders(), 'count', 'path');
    eq(14, $folders['lokay-m/MLOKAY (Non-Privileged)/TW-Commercial Group']);
    eq(47, $folders['lokay-m/MLOKAY (Non-Privileged)/Personal']);
    eq(71, array_sum($folders));
    $group = array_values(array_filter($pst->folders(), fn($f) => str_ends_with($f['path'], 'TW-Commercial Group')))[0];
    $m = $pst->message($pst->messages($group['nid'])[0]);
    eq(["New OBA's", 'Dennis.Lee@ENRON.com', 'Mon, 22 Oct 2001 13:06:22 -0700', 'I2OY5JK033YULHIIZG14FWPGKODJHROVB@zlsvr22'],
        [$m['subject'], $m['from']['email'], $m['date'], $m['message_id']]);
    eq([2, 1], [count($m['to']), count($m['cc'])]);
    eq(11, count($m['attachments']));
    eq('OBA_27602_Citizens.doc', $m['attachments'][0]['name']);
    eq(53760, strlen($m['attachments'][0]['data']), 'as pst-extractor gets it');
    eq("\xD0\xCF\x11\xE0", substr($m['attachments'][0]['data'], 0, 4), 'a Word file, decoded');
});

test('an import goes in by steps, each e-mail on the page of its folder (and dated the day it was sent), once', function () {
    if (!is_file(ENRON)) {
        echo "  (enron.pst is not here: sh plugins/pst/tests/fetch-enron.sh)\n";
        return;
    }
    $pdo = fresh_db();
    $data = sys_get_temp_dir() . '/notd-pst-' . bin2hex(random_bytes(4));
    mkdir($data);
    putenv("NOTD_DATA_DIR=$data");
    register_shutdown_function(function () use ($data) { putenv('NOTD_DATA_DIR'); remove_tree($data); });

    $s = PstImport::plan(ENRON, 'enron.pst');
    eq([71, 0, false], [$s['total'], $s['done'], $s['finished']]);
    eq(json_encode([$s]), json_encode(PstImport::unfinished()));
    $steps = 0;
    while (!$s['finished']) {
        $s = PstImport::step($pdo, $s['id'], 0.05);               // short steps, so it has to pick up where it stopped
        $steps++;
    }
    ok($steps > 2, "took $steps steps");
    eq([71, 71, 0], [$s['done'], $s['added'], $s['there']]);
    eq([], PstImport::unfinished());

    $folder = Read::page($pdo, 'Outlook archive/lokay-m/MLOKAY (Non-Privileged)/TW-Commercial Group');
    $oba = array_values(array_filter($folder['blocks'], fn($b) => str_starts_with($b['text'], "Email: New OBA's")))[0];
    eq("Email: New OBA's #mail\n{from:: Dennis.Lee@ENRON.com} {date:: 2001-10-22 15:06}", $oba['text']);
    eq($folder['page']['id'], $oba['parent'], 'at the top of the folder\'s page');
    $files = array_values(array_filter($folder['blocks'], fn($b) => $b['parent'] === $oba['id'] && str_contains($b['text'], '(file:')))[0];
    eq(11, substr_count($files['text'], '.doc](file:'), 'the Word attachments are stored');
    ok(in_array($oba['id'], array_column(Query::run($pdo, 'on:2001-10-22')['nodes'], 'id')), 'dated the day it was sent');
    eq(47, count(Query::run($pdo, 'tag:mail page:"Outlook archive/lokay-m/MLOKAY (Non-Privileged)/Personal" limit:500')['nodes']));
    foreach (['Outlook archive', 'Outlook archive/lokay-m', 'Outlook archive/lokay-m/MLOKAY (Non-Privileged)'] as $above) {
        ok(Nodes::byTitle($pdo, $above) !== null, "the page $above, above the folders");
    }

    $again = PstImport::plan(ENRON, 'enron.pst');                // the same archive again: nothing twice
    while (!$again['finished']) {
        $again = PstImport::step($pdo, $again['id'], 5);
    }
    eq([0, 71], [$again['added'], $again['there']]);
});

test('the command-line tool lists folders and imports', function () {
    $data = sys_get_temp_dir() . '/notd-pstcli-' . bin2hex(random_bytes(4));
    mkdir($data);
    register_shutdown_function(fn() => remove_tree($data));
    $run = function (string $args) use ($data): array {
        $p = proc_open(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/pst.php') . " $args", [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['NOTD_DATA_DIR' => $data] + getenv());
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    };
    [$code, $out] = $run('--list ' . escapeshellarg(PST . '/dist-list.pst'));
    eq(0, $code, $out);
    ok(preg_match('/^\s+2\s+Contacts$/m', $out) === 1, $out);
    [$code, $out] = $run(escapeshellarg(PST . '/dist-list.pst'));
    eq(0, $code, $out);
    ok(str_contains($out, 'Added 0 e-mails') && preg_match('/Added \d{3} calendar events/', $out) && str_contains($out, 'Left out: 2 contacts'), $out);
    eq(1, $run(escapeshellarg(__FILE__))[0], 'not an archive');
});

test('calendar items become events on their folder\'s page, each time on its day; without the calendar plugin they are left out', function () {
    $pdo = fresh_db();
    $status = PstImport::plan(PST . '/dist-list.pst', 'dist-list.pst');
    while (!$status['finished']) {
        $status = PstImport::step($pdo, $status['id'], 5);
    }
    ok($status['events'] > 500, 'every Tuesday from August 2016 up to today: ' . $status['events']);
    eq(['contacts' => 2], (array) $status['left']);
    $page = Nodes::byTitle($pdo, 'Outlook archive/Calendar');
    ok($page !== null);
    $on = fn(string $day) => array_map(fn($n) => explode("\n", $n['text'])[1], Query::run($pdo, "on:$day")['nodes']);
    eq(['{event:: 2016-08-02 10:00} {ends:: 10:30}'], $on('2016-08-02'), '08:00 in Redmond, on this notebook\'s clock (Chicago)');
    eq([], $on('2016-08-09'), 'deleted from the series');
    eq(['{event:: 2016-08-23 11:00} {ends:: 11:30}'], $on('2016-08-23'), 'moved to 09:00');
    eq(['{event:: 2016-08-30 12:00} {ends:: 12:30}'], $on('2016-08-30'), 'moved to 10:00');
    eq("Test appointment\n{event:: 2016-09-06 10:00} {ends:: 10:30}\nThis is a complete test", Query::run($pdo, 'on:2016-09-06')['nodes'][0]['text']);

    $again = PstImport::plan(PST . '/dist-list.pst', 'dist-list.pst');
    while (!$again['finished']) {
        $again = PstImport::step($pdo, $again['id'], 5);
    }
    eq(0, $again['events'], 'importing again adds nothing');

    $off = fresh_db();
    Plugins::setEnabled($off, 'calendar', false);
    $status = PstImport::plan(PST . '/dist-list.pst', 'dist-list.pst');
    $status = PstImport::step($off, $status['id'], 5);
    eq(['calendar items' => 1, 'contacts' => 2], (array) $status['left']);
});

/** An AppointmentRecurrencePattern with no deleted or changed repeats. */
function recurrence_blob(int $frequency, int $type, int $period, array $specific, int $endType, int $count, string $first, int $startMinute, int $endMinute): string
{
    $day = fn(string $d) => intdiv(strtotime("$d UTC"), 60) + 194074560;
    return pack('vvvvvVVV', 0x3004, 0x3004, $frequency, $type, 0, 0, $period, 0) . pack('V*', ...$specific)
        . pack('VVVVVVV', $endType, $count, 0, 0, 0, $day($first), 0x5AE980DF) . pack('VVVVv', 0x3006, 0x3009, $startMinute, $endMinute, 0) . pack('VV', 0, 0);
}

test('Outlook\'s ways of repeating as rules: the last Friday, the 31st, yearly, every other day', function () {
    $r = OutlookCalendarProbe::rule(recurrence_blob(0x200C, 4, 2, [0x20, 5], 0x2022, 3, '2026-12-25', 600, 660));
    eq('FREQ=MONTHLY;BYDAY=FR;BYSETPOS=-1;INTERVAL=2;WKST=SU;COUNT=3', $r);
    eq('FREQ=MONTHLY;BYMONTHDAY=28,29,30,31;BYSETPOS=-1;INTERVAL=1;WKST=SU', OutlookCalendarProbe::rule(recurrence_blob(0x200C, 2, 1, [31], 0x2023, 10, '2027-01-31', 0, 30)));
    eq('FREQ=YEARLY;BYMONTH=5;BYMONTHDAY=17;INTERVAL=1;WKST=SU', OutlookCalendarProbe::rule(recurrence_blob(0x200D, 2, 12, [17], 0x2023, 10, '2027-05-17', 0, 1440)));
    eq('FREQ=DAILY;INTERVAL=2;WKST=SU', OutlookCalendarProbe::rule(recurrence_blob(0x200A, 0, 2880, [], 0x2023, 10, '2027-01-01', 480, 510)));
    eq(null, OutlookCalendar::recurrence('nonsense'));
    $s = OutlookCalendar::series(['subject' => 'Rent', 'body' => '', 'location' => '', 'organizer' => '', 'people' => [], 'uid' => 'rent', 'allDay' => true,
        'start' => new DateTimeImmutable('2027-01-31 00:00'), 'end' => new DateTimeImmutable('2027-02-01 00:00'), 'zone' => null,
        'recur' => recurrence_blob(0x200C, 2, 1, [31], 0x2022, 3, '2027-01-31', 0, 1440)]);
    eq(['2027-01-31', '2027-02-28', '2027-03-31'], array_column(CalendarSeries::occurrences($s, null, strtotime('2028-01-01'), false), 'start'));
});

final class OutlookCalendarProbe
{
    public static function rule(string $blob): ?string
    {
        return OutlookCalendar::recurrence($blob)['rule'] ?? null;
    }
}
