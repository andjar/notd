<?php
require_once dirname(__DIR__, 3) . '/tests/php/support/server.php';
require_once dirname(__DIR__) . '/lib/zotero.php';

const ZOTERO_FIXTURES = __DIR__ . '/fixtures';

/** A fake Zotero: answers from the fixtures (a map of URL path => file or [status, body]), and logs what was asked. */
function fake_zotero(array $extra = [], ?ArrayObject $log = null): array
{
    $routes = new ArrayObject($extra + [
        '/api/users/0/items/ABCD2345' => 'item-ABCD2345.json',
        '/api/users/0/items/SMTH2019' => 'item-SMTH2019.json',
        '/api/users/0/items/ABCD2345/children' => 'children-ABCD2345.json',
        '/api/users/0/items/PDF23456/children' => 'children-PDF23456.json',
        '/api/users/0/items/top' => 'search.json',
        '/better-bibtex/json-rpc' => [404, 'No endpoint found'],
    ]);
    $log ??= new ArrayObject();
    $http = function (string $method, string $url, ?string $body) use ($routes, $log): array {
        $path = parse_url($url, PHP_URL_PATH);
        $log[] = "$method $path" . (($q = parse_url($url, PHP_URL_QUERY)) ? "?$q" : '');
        $r = $routes[$path] ?? [404, 'No endpoint found'];
        if ($r instanceof Throwable) {
            throw $r;
        }
        if (is_callable($r)) {
            return $r($body);
        }
        return is_array($r) ? $r : [200, file_get_contents(ZOTERO_FIXTURES . '/' . $r)];
    };
    return [new ZoteroClient($http, 'http://127.0.0.1:23119', 'users/0'), $routes, $log];
}

/** The texts on a page, as an outline: two spaces per level. */
function outline(PDO $pdo, string $parent, int $depth = 0): array
{
    $out = [];
    foreach (Nodes::children($pdo, $parent) as $n) {
        $out[] = str_repeat('  ', $depth) . explode("\n", $n['text'])[0];
        array_push($out, ...outline($pdo, $n['id'], $depth + 1));
    }
    return $out;
}

/** Changes a fixture as Zotero would after an edit there. */
function zotero_changed(ArrayObject $routes, string $path, callable $change): void
{
    $file = $routes[$path];
    $data = is_array($file) ? json_decode($file[1], true) : json_decode(file_get_contents(ZOTERO_FIXTURES . '/' . $file), true);
    $routes[$path] = [200, json_encode($change($data))];
}

test('an item becomes the text of a reference: title, fields, a link back to Zotero', function () {
    $a = json_decode(file_get_contents(ZOTERO_FIXTURES . '/item-ABCD2345.json'), true);
    eq("Cytokines in *preeclampsia*: a {review}\n{authors:: [[Kari Ånes]], [[Anders Hagen Jarmund]]}\n{year:: 2021}\n{item-type:: journalArticle}\n"
        . "{publication:: Frontiers in Immunology}\n{doi:: 10.3389/fimmu.2021.123}\n{url:: https://example.org/article%201}\n{tags:: preeclampsia, [[two words]]}\n{zotero:: ABCD2345}",
        ZoteroItem::metaText($a), 'editors left out when there are authors; only the tags given by hand');
    eq(['key' => 'ABCD2345', 'title' => 'Cytokines in preeclampsia: a {review}', 'creators' => 'Ånes and Jarmund', 'year' => '2021',
        'type' => 'journalArticle', 'publication' => 'Frontiers in Immunology', 'citekey' => null], ZoteroItem::summary($a));
    eq('anes2021', ZoteroItem::madeKey($a['data'], $a['meta']));
    $b = json_decode(file_get_contents(ZOTERO_FIXTURES . '/item-SMTH2019.json'), true);
    eq('smith2019pla', ZoteroItem::storedKey($b['data']), 'Better BibTeX\'s pinned key, in Extra');
    eq('native', ZoteroItem::storedKey(['citationKey' => 'native', 'extra' => 'Citation Key: other']), 'Zotero\'s own field first');
    eq('whoconsortium2019', ZoteroItem::madeKey($b['data'], $b['meta']));
    eq("Placentas\n{authors:: [[WHO Consortium]]}\n{year:: 2019}\n{item-type:: book}\n{publisher:: Oxford University Press}\n{zotero:: SMTH2019}", ZoteroItem::metaText($b));
    eq('2019', ZoteroItem::year(['date' => 'Spring 2019']));
    eq('A *B* C<sub>2</sub>', ZoteroItem::richTitle('A <i>B</i> C&lt;sub&gt;2&lt;/sub&gt;'));
});

test('a Zotero note is Markdown, and syntax in it is shown as written, not read', function () {
    $c = json_decode(file_get_contents(ZOTERO_FIXTURES . '/children-ABCD2345.json'), true);
    eq("# My reading notes\nThis is **important** and *new*, see [the paper](https://doi.org/10.1/x).\n- first point\n- second {key\\:: value}\n> A quoted line",
        ZoteroItem::noteText($c[0]['data']['note']));
    eq('a {k\\:: v} \\{\\{query x}} \\[\\[P]]', ZoteroItem::noSyntax('a {k:: v} {{query x}} [[P]]'));
    eq([], parse_text('a {k\\:: v} \\{\\{embed [[P]]}} \\[\\[P]]')['fields'], 'not indexed as a field');
    eq("1. one\n2. two\n   more\nA | B", ZoteroItem::noteText('<ol><li>one</li><li><p>two</p><p>more</p></li></ol><table><tr><td>A</td><td>B</td></tr></table>'));
    eq('', ZoteroItem::noteText(''));
});

test('an annotation is its text in quotes, a link to its page in the PDF, the comment, tags and colour', function () {
    $anns = json_decode(file_get_contents(ZOTERO_FIXTURES . '/children-PDF23456.json'), true);
    $text = fn(int $i) => ZoteroItem::annotationText($anns[$i]['data'], 'library', 'PDF23456');
    eq("{highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)\nKey definition #definition #[[to read]]", $text(1));
    eq('{highlight:: red} Check this against Smith. [p. 7](zotero://open-pdf/library/items/PDF23456?page=7&annotation=ANN23452)', $text(0), 'a sticky note: its text first');
    eq('{highlight:: green} Image, [p. 10](zotero://open-pdf/library/items/PDF23456?page=10&annotation=ANN23453)', $text(2), 'no page label: the page number');
    eq('[open](zotero://open-pdf/groups/7/items/PDF23456)', ZoteroItem::annotationText(['annotationType' => 'highlight'], 'groups/7', 'PDF23456'));
});

test('citing an item makes its page @citekey with fields, abstract, notes and highlights', function () {
    $pdo = fresh_db();
    [$z, , $log] = fake_zotero();
    $r = Zotero::cite($pdo, $z, 'ABCD2345');
    eq(['title' => '@anes2021', 'created' => true, 'added' => 9, 'updated' => 0, 'warnings' => []], array_diff_key($r, ['page' => 1]));
    eq([
        'Cytokines in *preeclampsia*: a {review}',
        'Abstract',
        '  Preeclampsia is a {disorder\\:: of pregnancy}.',
        'Notes from Zotero',
        '  # My reading notes',
        'Highlights [open](zotero://open-pdf/library/items/PDF23456)',
        '  {highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)',
        '  {highlight:: red} Check this against Smith. [p. 7](zotero://open-pdf/library/items/PDF23456?page=7&annotation=ANN23452)',
        '  {highlight:: green} Image, [p. 10](zotero://open-pdf/library/items/PDF23456?page=10&annotation=ANN23453)',
    ], outline($pdo, $r['page']), 'highlights in the order they are in the PDF; the web link has no annotations to ask for');
    $abstract = Nodes::get($pdo, Zotero::id('users/0', 'ABCD2345', 'abstract'));
    ok($abstract['collapsed'], 'the abstract starts folded');
    eq("Preeclampsia is a {disorder\\:: of pregnancy}.\nWe review cytokines.", Nodes::get($pdo, Zotero::id('users/0', 'ABCD2345', 'abstract.text'))['text']);
    ok(!in_array('GET /api/users/0/items/LNK23456/children', (array) $log, true), 'a link without children is not asked about');
    ok(in_array('POST /better-bibtex/json-rpc', (array) $log, true), 'Better BibTeX asked for a key when Zotero has none');

    $q = Query::run($pdo, 'has:zotero year>=2020');
    eq(['@anes2021'], array_map(fn($n) => Nodes::get($pdo, $n['page'])['title'], $q['nodes']), 'the reference can be queried by its fields');
    eq(1, count(Query::run($pdo, 'highlight:yellow')['nodes']));
    eq(['ABCD2345'], Zotero::known($pdo, $z));

    $again = Zotero::cite($pdo, $z, 'ABCD2345');
    eq([$r['page'], false, 0, 0], [$again['page'], $again['created'], $again['added'], $again['updated']], 'citing again finds the page and adds nothing');
});

test('the citation key comes from Zotero, Extra or Better BibTeX; a title in use by another item gets a letter', function () {
    $pdo = fresh_db();
    [$z, $routes] = fake_zotero();
    eq('@smith2019pla', Zotero::cite($pdo, $z, 'SMTH2019')['title']);
    $routes['/better-bibtex/json-rpc'] = fn(?string $body) => [200, json_encode(['jsonrpc' => '2.0', 'result' => ['ABCD2345' => 'anesCytokines2021'], 'id' => 1])];
    eq('@anesCytokines2021', Zotero::cite($pdo, $z, 'ABCD2345')['title']);

    $pdo = fresh_db();
    [$z, $routes] = fake_zotero();
    zotero_changed($routes, '/api/users/0/items/SMTH2019', fn($i) => ['data' => ['extra' => '', 'creators' => [['creatorType' => 'author', 'lastName' => 'Ånes']], 'date' => '2021'] + $i['data'], 'meta' => ['parsedDate' => '2021', 'numChildren' => 0]] + $i);
    eq('@anes2021', Zotero::cite($pdo, $z, 'ABCD2345')['title']);
    eq('@anes2021a', Zotero::cite($pdo, $z, 'SMTH2019')['title'], 'a made-up key that another item has');
});

test('a page you already have for the item is used: by its {zotero::}, a Logseq link, or its @citekey', function () {
    $pdo = fresh_db();
    [$z] = fake_zotero();
    $page = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $page, 'title' => 'Cytokines in preeclampsia',
        'text' => '{item-type:: [[journalArticle]]} {links:: [Local library](zotero://select/library/items/ABCD2345), [Web library](https://www.zotero.org/users/1/items/ABCD2345)}'],
        ['op' => 'create', 'parent' => $page, 'text' => 'What I thought of it']]);
    $r = Zotero::cite($pdo, $z, 'ABCD2345');
    eq([$page, 'Cytokines in preeclampsia', false], [$r['page'], $r['title'], $r['created']], 'the page imported from Logseq');
    eq(['Cytokines in *preeclampsia*: a {review}', 'Abstract', 'Notes from Zotero', 'Highlights [open](zotero://open-pdf/library/items/PDF23456)', 'What I thought of it'],
        array_values(array_filter(outline($pdo, $page), fn($l) => $l[0] !== ' ')), 'Zotero\'s notes first, yours after');

    $mine = new_id();
    Ops::apply($pdo, [['op' => 'create', 'kind' => 'page', 'id' => $mine, 'title' => '@smith2019pla']]);
    eq([$mine, false], array_values(array_intersect_key(Zotero::cite($pdo, $z, 'SMTH2019'), ['page' => 1, 'created' => 1])), 'a page named for the key');

    Ops::apply($pdo, [['op' => 'edit', 'id' => $page, 'title' => 'Renamed']]);
    eq('Renamed', Zotero::cite($pdo, $z, 'ABCD2345')['title'], 'renaming the page is fine');
});

test('updating brings in what is new, changes only what you have not edited, and leaves deleted notes out', function () {
    $pdo = fresh_db();
    [$z, $routes] = fake_zotero();
    $page = Zotero::cite($pdo, $z, 'ABCD2345')['page'];
    $id = fn(string $part) => Zotero::id('users/0', 'ABCD2345', $part);

    Ops::apply($pdo, [['op' => 'edit', 'id' => $id('note:NOTE2345'), 'text' => '# My reading notes, edited in notd'],
        ['op' => 'delete', 'id' => $id('ann:ANN23453')]]);
    zotero_changed($routes, '/api/users/0/items/ABCD2345/children', function ($c) {
        $c[0]['data']['note'] = '<h1>Changed in Zotero</h1>';
        return $c;
    });
    zotero_changed($routes, '/api/users/0/items/PDF23456/children', function ($anns) {
        $anns[1]['data']['annotationComment'] = 'A better comment';
        $anns[] = ['key' => 'ANN23454', 'data' => ['itemType' => 'annotation', 'annotationType' => 'highlight', 'annotationText' => 'Between the two',
            'annotationPageLabel' => '6', 'annotationSortIndex' => '00005|000000|00000', 'annotationColor' => '#2ea8e5']];
        return $anns;
    });
    zotero_changed($routes, '/api/users/0/items/ABCD2345', fn($i) => ['data' => ['title' => 'A new title'] + $i['data']] + $i);

    $r = Zotero::refresh($pdo, $z, $page, true);
    eq([['key' => 'ABCD2345', 'title' => '@anes2021', 'added' => 1, 'updated' => 2, 'error' => null, 'warnings' => []]], $r['references']);
    eq([
        'A new title',
        'Abstract',
        '  Preeclampsia is a {disorder\\:: of pregnancy}.',
        'Notes from Zotero',
        '  # My reading notes, edited in notd',
        'Highlights [open](zotero://open-pdf/library/items/PDF23456)',
        '  {highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)',
        '  {highlight:: blue} “Between the two” [p. 6](zotero://open-pdf/library/items/PDF23456?annotation=ANN23454)',
        '  {highlight:: red} Check this against Smith. [p. 7](zotero://open-pdf/library/items/PDF23456?page=7&annotation=ANN23452)',
    ], outline($pdo, $page), 'the new highlight in its place; your edit kept; the deleted image not back');
    eq("{highlight:: yellow} “Cytokines are signalling proteins.” [p. 5](zotero://open-pdf/library/items/PDF23456?page=5&annotation=ANN23451)\nA better comment #definition #[[to read]]",
        Nodes::get($pdo, $id('ann:ANN23451'))['text']);

    Ops::apply($pdo, [['op' => 'delete', 'id' => $id('file:PDF23456')]]);
    eq(0, Zotero::refresh($pdo, $z, $page, true)['references'][0]['added'], 'a deleted group stays away');
    zotero_changed($routes, '/api/users/0/items/PDF23456/children', function ($anns) {
        $anns[] = ['key' => 'ANN23455', 'data' => ['itemType' => 'annotation', 'annotationType' => 'highlight', 'annotationText' => 'Newest', 'annotationSortIndex' => '00010|000000|00000']];
        return $anns;
    });
    Zotero::refresh($pdo, $z, $page, true);
    eq(['Highlights [open](zotero://open-pdf/library/items/PDF23456)', '  “Newest” [open](zotero://open-pdf/library/items/PDF23456?annotation=ANN23455)'],
        array_slice(outline($pdo, $page), -2), '…until there is something new for it, alone');
});

test('updating all references goes a few at a time, skips fresh ones, and stops when Zotero is not there', function () {
    $pdo = fresh_db();
    [$z, $routes] = fake_zotero();
    Zotero::cite($pdo, $z, 'ABCD2345');
    Zotero::cite($pdo, $z, 'SMTH2019');
    eq([[], 0], array_values(array_intersect_key(Zotero::refresh($pdo, $z), ['references' => 1, 'left' => 1])), 'both were just read');
    eq(2, count(Zotero::refresh($pdo, $z, null, true)['references']));
    usleep(3000);                                    // a later millisecond than that update
    $r = Zotero::refresh($pdo, $z, null, true, 0.0);
    eq([['ABCD2345'], 1], [array_column($r['references'], 'key'), $r['left']], 'one at least, then the time is up');
    $next = Zotero::refresh($pdo, $z, null, true, 0.0, $r['since']);
    eq([['SMTH2019'], 0], [array_column($next['references'], 'key'), $next['left']], 'and on from there');

    $routes['/api/users/0/items/ABCD2345'] = new RuntimeException('connection refused');
    $r = Zotero::refresh($pdo, $z, null, true);
    eq([ZoteroClient::OFF, 1], [$r['references'][0]['error'], $r['left']], 'the others are not tried');
});

test('Zotero\'s answers become messages that say what to do', function () {
    [$z, $routes] = fake_zotero();
    $routes['/api/users/0/items/top'] = new RuntimeException('refused');
    throws(fn() => $z->search('x'), ZoteroError::class, 'Is it open on this computer');
    $routes['/api/users/0/items/top'] = [403, 'Request not allowed'];
    throws(fn() => $z->search('x'), ZoteroError::class, 'turn on “Allow other applications');
    throws(fn() => $z->item('NOPE0000'), ZoteroError::class, 'Zotero has no item NOPE0000');
    throws(fn() => $z->item('../x'), ZoteroError::class, 'not a Zotero item key');
    $routes['/api/users/0/items/PDF23456/children'] = [400, '/children cannot be called on attachment items'];
    eq(['This Zotero does not give out annotations; a newer Zotero does.'], Zotero::tree($z, $z->item('ABCD2345'))[1]);
    throws(fn() => new ZoteroClient(null, 'http://example.org:23119', 'users/0'), ZoteroError::class, 'Zotero on this computer');
    throws(fn() => new ZoteroClient(null, 'http://127.0.0.1:23119', '../users/0'), ZoteroError::class, 'zotero_library');
});

test('the picker\'s search leaves out notes and attachments and asks for titles, creators and years', function () {
    [$z, , $log] = fake_zotero();
    eq(['ABCD2345', 'SMTH2019'], array_column($z->search('cytokines 2021'), 'key'));
    ok(str_contains($log[0], 'q=cytokines%202021&qmode=titleCreatorYear'), $log[0]);
});

test('only Zotero\'s own links are opened, and only for a browser on this computer', function () {
    ok(!Zotero::open('zotero://select/library/items/ABCD2345', false));
    ok(!Zotero::open('zotero://select/library/items/ABCD2345 & calc', true));
    ok(!Zotero::open('https://example.org', true));
    ok(!Zotero::open('zotero://open-pdf/library/items/PDF23456?page=1;rm', true));
});
