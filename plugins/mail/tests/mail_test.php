<?php
require_once dirname(__DIR__, 3) . '/tests/php/support/server.php';
require_once dirname(__DIR__) . '/lib/mail.php';

const MAIL = __DIR__ . '/fixtures';
date_default_timezone_set('Europe/Oslo');     // times are shown on the notebook's clock

test('the parser reads encoded words, quoted-printable, several recipients and names with commas', function () {
    $m = MailMessage::parse(file_get_contents(MAIL . '/plain.eml'));
    eq('Blabærsyltetøy for møte', $m['subject']);
    eq(['name' => 'Kari Nordmann', 'email' => 'kari@example.no'], $m['from']);
    eq(['Anders', 'Doe, John'], array_column($m['to'], 'name'));
    eq('abc123@example.no', $m['message_id']);
    ok(str_contains($m['text'], 'Møtet er flyttet til fredag'), $m['text']);
});

test('an HTML-only message in Latin-1 becomes Markdown; a multipart one gives its plain text and attachments', function () {
    $h = MailMessage::parse(file_get_contents(MAIL . '/html.eml'));
    eq("## Update\n\nRead [the article](https://example.com/a) about **blåbær**.\n\n- One\n- Two", $h['text']);
    $m = MailMessage::parse(file_get_contents(MAIL . '/mixed.eml'));
    eq('Here is the list, and a chart.', $m['text']);
    eq(['biobank list.pdf', 'chart.png', 'tool.exe'], array_column($m['attachments'], 'name'));
});

test('a message becomes a folded note on the page "Mail", with its attachments stored, once', function () {
    $pdo = fresh_db();
    $r = Mail::add($pdo, file_get_contents(MAIL . '/mixed.eml'));
    eq([true, 'Mail', 'Biobank list'], [$r['added'], $r['page'], $r['subject']]);
    eq(['tool.exe: Files of type .exe are not accepted.'], $r['warnings']);
    $blocks = Read::page($pdo, 'Mail')['blocks'];
    eq("Email: Biobank list #mail\n{from:: signe@example.no} {date:: 2026-11-27 09:30}", $blocks[0]['text']);
    ok($blocks[0]['collapsed'], 'folded');
    eq("**From:** Signe <signe@example.no>\n**To:** <anders@example.no>\n**Date:** 2026-11-27 09:30\n\nHere is the list, and a chart.", $blocks[1]['text']);
    eq(1, preg_match('/^\[biobank list\.pdf\]\(file:[0-9a-f-]{36}\) !\[chart\.png\]\(file:[0-9a-f-]{36}\)\nNot stored: tool\.exe: /', $blocks[2]['text']), $blocks[2]['text']);
    eq($r['id'], $blocks[1]['parent']);

    $again = Mail::add($pdo, file_get_contents(MAIL . '/mixed.eml'));
    eq([false, $r['id']], [$again['added'], $again['id']]);
    eq(3, count(Read::page($pdo, 'Mail')['blocks']), 'nothing added the second time');
    eq([$r['id']], array_column(Query::run($pdo, 'on:2026-11-27')['nodes'], 'id'), 'dated the day it was sent');

    $tagged = Query::run($pdo, 'tag:mail from:signe@example.no');
    eq([$r['id']], array_column($tagged['nodes'], 'id'), 'found by tag and sender');
});

test('another page can be given, or the note to put it under; something that is not mail is refused', function () {
    $pdo = fresh_db();
    eq('Inbox', Mail::add($pdo, file_get_contents(MAIL . '/plain.eml'), 'Inbox')['page']);
    eq(2, count(Read::page($pdo, 'Inbox')['blocks']));
    $p = new_id();
    $b = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $p, 'title' => 'Project'], ['op' => 'create', 'id' => $b, 'parent' => $p, 'text' => 'Talk to Signe']]);
    $r = Mail::add($pdo, file_get_contents(MAIL . '/mixed.eml'), null, $b);
    eq('Project', $r['page']);
    eq($b, Nodes::get($pdo, $r['id'])['parent'], 'under the block it was dropped onto');
    eq('Project', Mail::add($pdo, file_get_contents(MAIL . '/html.eml'), null, $p)['page']);
    eq(404, throws(fn() => Mail::add($pdo, file_get_contents(MAIL . '/attachments.msg'), null, new_id()), HttpError::class)->status);
    $e = throws(fn() => Mail::add($pdo, file_get_contents(MAIL . '/not-mail.eml')), HttpError::class);
    eq([422, 'not_mail'], [$e->status, $e->codeName]);
});

test('Outlook .msg files: sender, recipients, time, text and attachments', function () {
    $m = Mail::read(file_get_contents(MAIL . '/attachments.msg'));
    eq(['IPM.Note', 'attachmentFiles', ['name' => 'hmailuser', 'email' => 'hmailuser@hmailserver.test']], [$m['class'], $m['subject'], $m['from']]);
    eq(['hmailuser@hmailserver.test'], array_column($m['to'], 'email'));
    eq(['Wed, 1 Nov 2023 09:48:31 +0900', '000001da0c5d$22ab1460$68013d20$@hmailserver.test', 'attachmentFiles'], [$m['date'], $m['message_id'], $m['text']]);
    eq(['jpg.jpg', 'png.png', 'tif.tif'], array_column($m['attachments'], 'name'));
    eq([726, 134, 664], array_map(fn($a) => strlen($a['data']), $m['attachments']));
    eq("\x89PNG", substr($m['attachments'][1]['data'], 0, 4));

    $j = Mail::read(file_get_contents(MAIL . '/cp932.msg'));                  // 8-bit strings in the locale's code page
    eq(['日本語 Non Unicode タイトル', '日本語 Non Unicode 本文'], [$j['subject'], $j['text']]);
    eq('2021-11-05', substr((new DateTimeImmutable($j['date']))->format('Y-m-d'), 0, 10));

    $e = throws(fn() => Mail::read(file_get_contents(MAIL . '/damaged.msg')), HttpError::class);
    eq([422, 'not_mail'], [$e->status, $e->codeName]);
    ok(str_contains($e->getMessage(), 'damaged'), $e->getMessage());
});

test('a .msg becomes a note like an .eml; an attached e-mail becomes a note under it', function () {
    $pdo = fresh_db();
    $r = Mail::add($pdo, file_get_contents(MAIL . '/attachments.msg'), 'Inbox');
    $blocks = Read::page($pdo, 'Inbox')['blocks'];
    eq("Email: attachmentFiles #mail\n{from:: hmailuser@hmailserver.test} {date:: 2023-11-01 01:48}", $blocks[0]['text']);
    eq("**From:** hmailuser <hmailuser@hmailserver.test>\n**To:** <hmailuser@hmailserver.test>\n**Date:** 2023-11-01 01:48\n\nattachmentFiles", $blocks[1]['text']);
    eq(1, preg_match('/^!\[jpg\.jpg\]\(file:[0-9a-f-]{36}\) !\[png\.png\]\(file:[0-9a-f-]{36}\) !\[tif\.tif\]\(file:[0-9a-f-]{36}\)$/', $blocks[2]['text']), $blocks[2]['text']);
    eq([], $r['warnings']);
    eq(false, Mail::add($pdo, file_get_contents(MAIL . '/attachments.msg'), 'Inbox')['added'], 'once');

    $outer = Mail::add($pdo, file_get_contents(MAIL . '/attached-email.msg'), 'Inbox');
    $inner = array_values(array_filter(Read::page($pdo, 'Inbox')['blocks'], fn($b) => $b['parent'] === $outer['id'] && str_starts_with($b['text'], 'Attached')));
    eq(1, count($inner));
    eq("Attached e-mail: sample\n{from:: hmailuser@hmailserver.test} {date:: 2025-12-04 05:36}", $inner[0]['text']);
    eq(2, count(Query::run($pdo, 'tag:mail')['nodes']), 'only the top messages are tagged');
});

test('the command line tool: exit codes a mail server understands', function () {
    $data = sys_get_temp_dir() . '/notd-mailcli-' . bin2hex(random_bytes(4));
    mkdir($data);
    register_shutdown_function(fn() => remove_tree($data));
    $run = function (string $args, ?string $stdin = null) use ($data): array {
        $p = proc_open(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/mail.php') . " $args", [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['NOTD_DATA_DIR' => $data] + getenv());
        fwrite($pipes[0], $stdin ?? '');
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    };
    [$code, $out] = $run('', file_get_contents(MAIL . '/plain.eml'));
    eq(0, $code, $out);
    ok(str_contains($out, 'Added: Blabærsyltetøy'), $out);
    eq(0, $run(escapeshellarg(MAIL . '/plain.eml'))[0], 'there already is fine');
    eq(65, $run(escapeshellarg(MAIL . '/not-mail.eml'))[0]);
    eq(1, $run(escapeshellarg(MAIL . '/missing.eml'))[0]);
});

test('untrusted email fields/widgets are neutralized and MIME epilogues are dropped', function () {
    $pdo = fresh_db();
    $eml = "From: Eve <eve@example.com>\r\nSubject: Hi {feed:: http://127.0.0.1/}\r\nDate: Fri, 27 Nov 2026 10:00:00 +0000\r\n"
        . "Content-Type: multipart/alternative; boundary=\"b1\"\r\n\r\n"
        . "--b1\r\nContent-Type: text/plain\r\n\r\n   \r\n"
        . "--b1\r\nContent-Type: text/html\r\n\r\n<p>Hello {{query kind:page}} and <a href=\"javascript:alert(1)\">click</a></p>\r\n"
        . "--b1--\r\nEpilogue should never appear\r\n";
    $r = Mail::add($pdo, $eml, 'Inbox');
    $top = Nodes::get($pdo, $r['id']);
    $body = Nodes::children($pdo, $r['id'])[0]['text'];
    ok(!str_contains($top['text'], '{feed::'), 'injected field neutralized');
    ok(!str_contains($body, '{{query'), 'injected widget neutralized');
    ok(!str_contains($body, 'javascript:'), 'javascript href stripped');
    ok(!str_contains($body, 'Epilogue'), 'MIME epilogue dropped');
    ok(str_contains($body, 'Hello'), 'HTML used when plain text is whitespace');
});
