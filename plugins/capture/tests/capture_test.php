<?php
require_once dirname(__DIR__, 3) . '/tests/php/support/server.php';
require_once dirname(__DIR__) . '/lib/capture.php';

$texts = fn(PDO $pdo, string $id) => array_column(Nodes::children($pdo, $id), 'text');

test('a page becomes a link with when it was captured, the note under it, and the selection as a quote', function () {
    eq("[A (good) read](https://example.org/a_%28c%29) {captured:: 2026-12-05 00:56}\nTODO read it #reading",
        Capture::text('https://example.org/a_(c)', 'A [good] read', 'TODO read it #reading', '2026-12-05 00:56'));
    eq('[example.org/notes/2026](https://www.example.org/notes/2026/) {captured:: t}', Capture::text('https://www.example.org/notes/2026/', '', '', 't'), 'no title: the address');
    eq('`file:///home/me/x.html` {captured:: t}', Capture::text('file:///home/me/x.html', '', '', 't'), 'only http(s) is linked');
    eq('Clipping: # Not a heading {captured:: t}', Capture::text('javascript:alert(1)', '# Not a heading', '', 't'));
    eq('Clipping {captured:: t}', Capture::text('', '', '', 't'));
    eq('[Sneaky ( (Page) ) { {x} } (a:: b)](https://e.org) {captured:: t}', Capture::text('https://e.org', 'Sneaky [[Page]] {{x}} {a:: b}', '', 't'),
        'no links, widgets or fields from the page\'s title');
});

test('the selection is quoted line by line, made harmless and shortened', function () {
    eq("> First line\n>\n> After a gap (status:: done) [ [Link] ] { {x} }", Capture::quote("First line\r\n\r\n\r\n\r\nAfter a gap {status:: done} [[Link]] {{x}}"));
    $long = Capture::quote(str_repeat('ø', Capture::MAX_QUOTE + 50));
    eq(Capture::MAX_QUOTE + 3, mb_strlen($long), '"> " and an ellipsis');
});

test('captures go to the end of the inbox, made when missing, or of today\'s journal page', function () use ($texts) {
    $pdo = fresh_db();
    $r = Capture::add($pdo, ['url' => 'https://example.org/one', 'title' => 'One', 'text' => 'Quoted', 'note' => 'Mine']);
    eq(['page' => 'Inbox', 'added' => true], array_diff_key($r, ['id' => 1]));
    $inbox = Nodes::byTitle($pdo, 'Inbox');
    $first = $texts($pdo, $inbox['id'])[0];
    ok(preg_match('/^\[One\]\(https:\/\/example\.org\/one\) \{captured:: \d{4}-\d\d-\d\d \d\d:\d\d\}\nMine$/', $first) === 1, $first);
    eq(['> Quoted'], $texts($pdo, $r['id']));
    eq([$r['id']], array_column(Query::run($pdo, 'has:captured')['nodes'], 'id'), 'the captured field is indexed');

    Capture::add($pdo, ['url' => 'https://example.org/two', 'title' => 'Two']);
    eq(2, count($texts($pdo, $inbox['id'])), 'at the end of the same page');

    $r = Capture::add($pdo, ['url' => 'https://example.org/three', 'to' => 'today', 'day' => '2026-12-05'], 'Reading list');
    eq('2026-12-05', $r['page']);
    $r = Capture::add($pdo, ['note' => 'Just a thought', 'to' => 'today', 'day' => '2026-02-30']);
    eq(date('Y-m-d'), $r['page'], 'a date that is no date: the server\'s today');
    eq('Reading list', Capture::add($pdo, ['url' => 'https://example.org/four'], 'Reading list')['page'], 'capture_page names the inbox');
});

test('the same key adds a capture once; nothing to capture, or a wrong place, is refused', function () use ($texts) {
    $pdo = fresh_db();
    $a = Capture::add($pdo, ['url' => 'https://example.org/one', 'key' => 'k1', 'text' => 'Q']);
    $b = Capture::add($pdo, ['url' => 'https://example.org/one', 'key' => 'k1', 'text' => 'Q']);
    eq([$a['id'], false, 'Inbox'], [$b['id'], $b['added'], $b['page']]);
    eq(1, count($texts($pdo, Nodes::byTitle($pdo, 'Inbox')['id'])));
    throws(fn() => Capture::add($pdo, ['url' => ' ', 'text' => '']), HttpError::class, 'Nothing to capture');
    throws(fn() => Capture::add($pdo, ['url' => 'https://e.org', 'to' => 'elsewhere']), HttpError::class, '"to" must be');
});
