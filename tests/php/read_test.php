<?php
require_once __DIR__ . '/support/server.php';

function mk(PDO $pdo, array ...$ops): void
{
    Ops::apply($pdo, $ops);
}

const PA = '01900000-0000-7000-8000-0000000000a1';
const PB = '01900000-0000-7000-8000-0000000000b1';
const B1 = '01900000-0000-7000-8000-000000000001';
const B2 = '01900000-0000-7000-8000-000000000002';
const B3 = '01900000-0000-7000-8000-000000000003';
const B4 = '01900000-0000-7000-8000-000000000004';

function sample(): PDO
{
    $pdo = fresh_db();
    mk($pdo,
        ['op' => 'create', 'kind' => 'page', 'id' => PA, 'title' => 'New York City', 'text' => '{alias:: NYC}'],
        ['op' => 'create', 'kind' => 'page', 'id' => PB, 'title' => 'Trips'],
        ['op' => 'create', 'id' => B1, 'parent' => PA, 'text' => 'first', 'sort' => 'a0'],
        ['op' => 'create', 'id' => B2, 'parent' => B1, 'text' => 'child of first', 'sort' => 'a0'],
        ['op' => 'create', 'id' => B3, 'parent' => PA, 'text' => 'second, links to [[NYC]] itself', 'sort' => 'a1'],
        ['op' => 'create', 'id' => B4, 'parent' => PB, 'text' => 'went to [[nyc]] and #[[New York City]], see ((' . B1 . '))'],
    );
    return $pdo;
}

test('a page comes with all its blocks in outline order', function () {
    $r = Read::page(sample(), 'new york city');
    eq(PA, $r['page']['id']);
    eq(null, $r['via']);
    eq(['first', 'child of first', 'second, links to [[NYC]] itself'], array_column($r['blocks'], 'text'));
});

test('a page past the limit comes without its blocks, or with the branch of the block zoomed into', function () {
    $pdo = sample();
    $r = Read::page($pdo, 'New York City', null, 2);
    eq(3, $r['size']);
    eq(null, $r['blocks']);
    eq(['first', 'child of first'], array_column(Read::page($pdo, 'New York City', null, 2, B1)['blocks'], 'text'));
    eq(['first', 'child of first'], array_column(Read::page($pdo, 'New York City', null, 2, B2)['blocks'], 'text'));
    eq([], Read::page($pdo, 'New York City', null, 2, B4)['blocks']);            // a block of another page
    eq(3, count(Read::page($pdo, 'New York City', null, 3)['blocks']));
});

test('fields in use, most used first, with what kind of values they mostly hold; and the values of one', function () {
    $pdo = fresh_db();
    $p = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $p, 'title' => 'Fields'],
        ['op' => 'create', 'parent' => $p, 'text' => 'a {status:: open} {deadline:: 2026-12-04} {rating:: 4}'],
        ['op' => 'create', 'parent' => $p, 'text' => 'b {status:: Open} {deadline:: 2026-12-05 14:00} {rating:: five}'],
        ['op' => 'create', 'parent' => $p, 'text' => 'c {Status:: closed} {rating:: 3}']]);
    eq([['rating', 3, 'number'], ['status', 3, 'text'], ['deadline', 2, 'date']],    // ties by name
        array_map(fn($f) => [$f['key'], $f['count'], $f['kind']], Read::fields($pdo, null)));
    eq([['value' => 'Open', 'count' => 2], ['value' => 'closed', 'count' => 1]], Read::fields($pdo, 'STATUS'), 'values that differ only in case are one');
});

test('outline order puts children before the next sibling, even with prefix sort keys', function () {
    $pdo = fresh_db();
    mk($pdo, ['op' => 'create', 'kind' => 'page', 'id' => PA, 'title' => 'P'],
        ['op' => 'create', 'id' => B1, 'parent' => PA, 'text' => 'x', 'sort' => 'a0'],
        ['op' => 'create', 'id' => B3, 'parent' => PA, 'text' => 'z', 'sort' => 'a0V'],
        ['op' => 'create', 'id' => B2, 'parent' => B1, 'text' => 'y', 'sort' => 'a1']);
    eq(['x', 'y', 'z'], array_column(Read::page($pdo, 'P')['blocks'], 'text'));
});

test('a page is found by alias and by id', function () {
    $pdo = sample();
    $r = Read::page($pdo, 'nyc');
    eq(PA, $r['page']['id']);
    eq('alias', $r['via']);
    eq(PB, Read::page($pdo, null, PB)['page']['id']);
});

test('an unknown page is not found, but a journal day is created', function () {
    $pdo = sample();
    eq('not_found', throws(fn() => Read::page($pdo, 'Nowhere'), HttpError::class)->codeName);
    eq('not_found', throws(fn() => Read::page($pdo, '2026-02-30'), HttpError::class)->codeName);
    $r = Read::page($pdo, '2026-11-25');
    eq('2026-11-25', $r['page']['title']);
    eq([], $r['blocks']);
    eq($r['page']['id'], Read::page($pdo, '2026-11-25')['page']['id'], 'the same page the second time');
    eq('create', $pdo->query('SELECT op FROM changes ORDER BY seq DESC LIMIT 1')->fetchColumn());
});

test('a block is not a page', function () {
    eq('not_found', throws(fn() => Read::page(sample(), null, B1), HttpError::class)->codeName);
});

test('node returns the node and its descendants', function () {
    $r = Read::node(sample(), B1);
    eq('first', $r['node']['text']);
    eq(['child of first'], array_column($r['descendants'], 'text'));
});

test('backlinks of a page include links, tags and alias links from other pages', function () {
    $groups = Read::backlinks(sample(), PA);
    eq(1, count($groups));
    eq(['id' => PB, 'title' => 'Trips'], $groups[0]['page']);
    eq([B4], array_column($groups[0]['blocks'], 'id'), 'one block, once, and not the page linking to itself');
});

test('backlinks of a block are its references', function () {
    $groups = Read::backlinks(sample(), B1);
    eq([B4], array_column($groups[0]['blocks'], 'id'));
    eq([], Read::backlinks(sample(), B2));
});

test('pages lists titles in order with aliases', function () {
    $pages = Read::pages(sample());
    eq(['New York City', 'Trips'], array_column($pages, 'title'));
    eq(['NYC'], $pages[0]['aliases']);
});

test('journal days are the days of a month whose journal has text', function () {
    $pdo = sample();
    Read::page($pdo, '2026-11-24');                 // empty: no dot
    $id = Read::page($pdo, '2026-11-25')['page']['id'];
    mk($pdo, ['op' => 'create', 'parent' => $id, 'text' => 'wrote something']);
    $id = Read::page($pdo, '2026-12-01')['page']['id'];
    mk($pdo, ['op' => 'create', 'parent' => $id, 'text' => 'next month']);
    eq(['2026-11-25'], Read::journalDays($pdo, '2026-11'));
    eq('bad_request', throws(fn() => Read::journalDays($pdo, '2026-13'), HttpError::class)->codeName);
});

test('journal days before a date, newest first, only days with text', function () {
    $pdo = sample();
    foreach (['2026-10-30', '2026-11-20', '2026-11-24', '2026-11-25'] as $day) {
        $id = Read::page($pdo, $day)['page']['id'];
        mk($pdo, ['op' => 'create', 'parent' => $id, 'text' => "on $day"]);
    }
    Read::page($pdo, '2026-11-23');                  // empty
    eq(['2026-11-24', '2026-11-20'], Read::journalDaysBefore($pdo, '2026-11-25', 2));
    eq(['2026-11-24', '2026-11-20', '2026-10-30'], Read::journalDaysBefore($pdo, '2026-11-25', 10));
    eq([], Read::journalDaysBefore($pdo, '2026-10-30', 10));
    eq('bad_request', throws(fn() => Read::journalDaysBefore($pdo, 'yesterday', 10), HttpError::class)->codeName);
});

test('a day with notes dated on it is a journal day too, without a page of its own', function () {
    $pdo = sample();
    $id = Read::page($pdo, '2026-11-24')['page']['id'];
    mk($pdo, ['op' => 'create', 'parent' => $id, 'text' => 'written on the day']);
    $notes = PB;                                    // Trips
    foreach (['Feed item {published:: 2026-11-22 08:15}', 'Report {deadline:: 2026-11-26}', 'Also {deadline:: 2026-11-24}',
        'Old mail {date:: 2001-10-22 15:06}', 'Not a date {rating:: 2026}', 'Two {start:: 2026-11-21} {done:: 2026-11-23 10:00}'] as $text) {
        mk($pdo, ['op' => 'create', 'parent' => $notes, 'text' => $text]);
    }
    eq(['2026-11-24', '2026-11-23', '2026-11-22', '2026-11-21', '2001-10-22'], Read::journalDaysBefore($pdo, '2026-11-25', 10));
    eq(['2026-11-24', '2026-11-23'], Read::journalDaysBefore($pdo, '2026-11-25', 2));
    eq(['2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24', '2026-11-26'], Read::journalDays($pdo, '2026-11'));
    eq(['2001-10-22'], Read::journalDays($pdo, '2001-10'));

    $on = fn(string $q) => array_map(fn($n) => strtok($n['text'], ' '), Query::run($pdo, $q)['nodes']);
    eq(['Also'], $on('on:2026-11-24 -page:2026-11-24'), 'notes dated that day, not the ones written on its page');
    eq(['Also', 'Feed', 'Report', 'Two'], $on('on:2026-11 sort:text'), 'a month');
    eq(['Old'], $on('on:2001'));
});

test('all-archived journal day is excluded and file nodes are not returned by Read::page', function () {
    $pdo = sample();
    $d = Read::page($pdo, '2026-11-20')['page']['id'];
    mk($pdo, ['op' => 'create', 'parent' => $d, 'text' => 'old {archived:: 2026-11-20}']);
    eq([], Read::journalDays($pdo, '2026-11'));
    $tmp = tempnam(sys_get_temp_dir(), 'notd-r');
    file_put_contents($tmp, 'x');
    $f = Files::store($pdo, $tmp, 'f.txt');
    unlink($tmp);
    eq('not_found', throws(fn() => Read::page($pdo, null, $f['id']), HttpError::class)->codeName);
});

test('tree backlinks sort newest journal first, include ancestors and non-archived descendants, and deduplicate nested matches', function () {
    $pdo = fresh_db();
    $proj = new_id();
    $d1 = Read::page($pdo, '2026-11-20')['page']['id'];
    $d2 = Read::page($pdo, '2026-12-03')['page']['id'];
    $other = new_id();
    $parent = new_id();
    $child = new_id();
    $arch = new_id();
    $wrap = new_id();
    $inner = new_id();
    Ops::apply($pdo, [
        ['op' => 'create', 'kind' => 'page', 'id' => $proj, 'title' => 'Disputas'],
        ['op' => 'create', 'kind' => 'page', 'id' => $other, 'title' => 'Notes'],
        ['op' => 'create', 'id' => $parent, 'parent' => $d2, 'text' => '[[Disputas]]'],
        ['op' => 'create', 'id' => $child, 'parent' => $parent, 'text' => 'Email about [[Disputas]] date'],
        ['op' => 'create', 'id' => $arch, 'parent' => $parent, 'text' => 'Old draft {archived:: 2026-12-03}'],
        ['op' => 'create', 'parent' => $d1, 'text' => 'Earlier [[Disputas]] note'],
        ['op' => 'create', 'id' => $wrap, 'parent' => $other, 'text' => 'Meetings'],
        ['op' => 'create', 'id' => $inner, 'parent' => $wrap, 'text' => 'Discussed [[Disputas]]'],
    ]);
    $groups = Read::backlinks($pdo, $proj, true);
    eq(['2026-12-03', '2026-11-20', 'Notes'], array_map(fn($g) => $g['page']['title'], $groups), 'newest journal first, then pages');
    eq([$parent], array_column($groups[0]['blocks'], 'id'), 'nested match under already-matched parent is deduplicated');
    eq([$child], array_column($groups[0]['blocks'][0]['descendants'], 'id'), 'non-archived descendants only');
    eq(['Meetings'], array_column($groups[2]['blocks'][0]['ancestors'], 'text'), 'ancestor breadcrumbs included');
});
