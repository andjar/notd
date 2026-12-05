<?php
// Archiving: {archived:: day} on a note leaves it, and every block under it, out of
// queries, linked references and journal days, until a query asks for archived notes.
require_once __DIR__ . '/support/server.php';

const AP = '01900000-0000-7000-8000-0000000000c1';
const AQ = '01900000-0000-7000-8000-0000000000c2';
const MAIL1 = '01900000-0000-7000-8000-0000000000c3';
const BODY = '01900000-0000-7000-8000-0000000000c4';
const ATTACHED = '01900000-0000-7000-8000-0000000000c5';
const OTHER = '01900000-0000-7000-8000-0000000000c6';

function archive_sample(): PDO
{
    $pdo = fresh_db();
    Ops::apply($pdo, [
        ['op' => 'create', 'kind' => 'page', 'id' => AP, 'title' => 'Mail'],
        ['op' => 'create', 'kind' => 'page', 'id' => AQ, 'title' => 'Kari'],
        ['op' => 'create', 'id' => MAIL1, 'parent' => AP, 'text' => 'Email: Budget #mail {date:: 2025-03-04 09:00} [[Kari]]'],
        ['op' => 'create', 'id' => BODY, 'parent' => MAIL1, 'text' => ''],
        ['op' => 'create', 'id' => ATTACHED, 'parent' => BODY, 'text' => 'Email: Forwarded #mail {date:: 2025-03-01 12:00}'],
        ['op' => 'create', 'id' => OTHER, 'parent' => AP, 'text' => 'Email: Venue #mail {date:: 2025-03-05 10:00} [[Kari]]'],
    ]);
    return $pdo;
}

function archived_texts(PDO $pdo, string $q): array
{
    $words = fn($n) => implode(' ', array_slice(explode(' ', $n['text']), 0, 2));   // "Email: Budget"
    return array_values(array_map($words, array_filter(Query::run($pdo, $q)['nodes'], fn($n) => $n['text'] !== '')));
}

function archive_edit(PDO $pdo, string $id, string $text): void
{
    Ops::apply($pdo, [['op' => 'edit', 'id' => $id, 'text' => $text]]);
}

test('an archived note and everything under it leave queries, until a query asks for them', function () {
    $pdo = archive_sample();
    eq(3, count(Query::run($pdo, 'tag:mail')['nodes']));
    archive_edit($pdo, MAIL1, 'Email: Budget #mail {date:: 2025-03-04 09:00} [[Kari]] {archived:: 2026-11-29}');
    eq(['Email: Venue'], archived_texts($pdo, 'tag:mail'), 'the attached e-mail two levels down goes too');
    eq(['Email: Budget', 'Email: Forwarded'], archived_texts($pdo, 'has:archived sort:-date'));
    eq(['2026-11-29'], array_unique(array_map(fn($n) => $n['fields']['archived'][0] ?? null, Query::run($pdo, 'has:archived')['nodes'])), 'the empty block between them too');
    eq(4, count(Query::run($pdo, 'tag:mail OR has:archived')['nodes']), 'a query that mentions archived sees them all (the empty block between them too)');
});

test('linked references and journal days leave archived notes out', function () {
    $pdo = archive_sample();
    eq(2, count(Read::backlinks($pdo, AQ)[0]['blocks']));
    eq(['2025-03-05', '2025-03-04', '2025-03-01'], array_values(array_intersect(Read::journalDaysBefore($pdo, '2025-03-31', 10), ['2025-03-05', '2025-03-04', '2025-03-01'])));
    archive_edit($pdo, MAIL1, 'Email: Budget #mail {date:: 2025-03-04 09:00} [[Kari]] {archived:: 2026-11-29}');
    eq(1, count(Read::backlinks($pdo, AQ)[0]['blocks']));
    $days = Read::journalDaysBefore($pdo, '2026-12-31', 10);
    ok(in_array('2025-03-05', $days, true), 'a day with a note that is not archived stays');
    ok(!in_array('2025-03-04', $days, true) && !in_array('2025-03-01', $days, true), 'days with only archived notes go');
    ok(!in_array('2026-11-29', $days, true), 'the day of archiving is not a dated day');
});

test('unarchiving, moving and new blocks keep the branch right', function () {
    $pdo = archive_sample();
    archive_edit($pdo, MAIL1, 'Email: Budget #mail {archived:: 2026-11-29}');
    archive_edit($pdo, ATTACHED, 'Email: Forwarded #mail {date:: 2025-03-01 12:00} {archived:: 2026-10-01}');
    archive_edit($pdo, MAIL1, 'Email: Budget #mail');                       // unarchived: its own archived child stays archived
    eq(['Email: Forwarded'], archived_texts($pdo, 'has:archived'));
    eq('2026-10-01', Query::run($pdo, 'has:archived Forwarded')['nodes'][0]['fields']['archived'][0] ?? null);
    archive_edit($pdo, ATTACHED, 'Email: Forwarded #mail {date:: 2025-03-01 12:00}');
    archive_edit($pdo, OTHER, 'Email: Venue #mail {archived:: 2026-11-29}');
    Ops::apply($pdo, [['op' => 'move', 'id' => BODY, 'parent' => OTHER]]);   // moved under an archived note: archived with it
    eq(['Email: Forwarded', 'Email: Venue'], archived_texts($pdo, 'has:archived sort:text'));
    $new = new_id();
    Ops::apply($pdo, [['op' => 'create', 'id' => $new, 'parent' => BODY, 'text' => 'a note added later']]);
    eq(0, count(Query::run($pdo, 'later')['nodes']), 'a block added under an archived one is archived too');
    Ops::apply($pdo, [['op' => 'move', 'id' => BODY, 'parent' => MAIL1]]);
    eq(['Email: Venue'], archived_texts($pdo, 'has:archived'));
    eq(1, count(Query::run($pdo, 'later')['nodes']));
});

test('a rebuilt index archives the same branches', function () {
    $pdo = archive_sample();
    archive_edit($pdo, MAIL1, 'Email: Budget #mail {date:: 2025-03-04 09:00} {archived:: 2026-11-29}');
    $before = archived_texts($pdo, 'has:archived sort:text');
    Indexer::reindex($pdo);
    eq($before, archived_texts($pdo, 'has:archived sort:text'));
    eq(['Email: Venue'], archived_texts($pdo, 'tag:mail'));
});
