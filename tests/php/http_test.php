<?php
require_once __DIR__ . '/support/server.php';

test('the PHP that runs the tests has every extension notd needs', function () {
    Http::requireExtensions();
    eq(['pdo_sqlite', 'mbstring', 'intl', 'fileinfo'], NOTD_EXTENSIONS);
});

test('missing PHP extensions are named, with the php.ini lines that add them', function () {
    $e = throws(fn() => Http::requireExtensions(['mbstring', 'no_such_ext', 'json', 'nor_this']), HttpError::class);
    eq(500, $e->status);
    eq('php_extensions', $e->codeName);
    eq('PHP lacks extensions notd needs: no_such_ext, nor_this. Add extension=no_such_ext, extension=nor_this to php.ini and start notd again.',
        $e->getMessage());
});

test('plugin manifests respect requires order and report disabled dependencies', function () {
    $pdo = fresh_db();
    $names = array_keys(Plugins::all());
    ok(array_search('mail', $names, true) < array_search('pst', $names, true), 'mail loads before pst');
    Plugins::setEnabled($pdo, 'mail', false);
    $byName = array_column(Plugins::listing($pdo), null, 'name');
    ok(str_contains((string) $byName['pst']['problem'], 'requires plugin "mail"'), 'pst flags disabled mail');
});

test('Plugins::file blocks plugin.json, case variants, and tests/ files', function () {
    eq('not_found', throws(fn() => Plugins::file('tasks', 'plugin.json'), HttpError::class)->codeName);
    eq('not_found', throws(fn() => Plugins::file('tasks', 'PLUGIN.JSON'), HttpError::class)->codeName);
    eq('not_found', throws(fn() => Plugins::file('tasks', 'tests/tasks.test.mjs'), HttpError::class)->codeName);
    eq('not_found', throws(fn() => Plugins::file('tasks', 'server.php'), HttpError::class)->codeName);
    eq('text/javascript', Plugins::file('tasks', 'main.js')->mime);
});

test('Auth::check rejects Origin: null and cross-origin writes', function () {
    Db::$shared = fresh_db();
    $orig = $_SERVER;
    try {
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_ORIGIN' => 'null'];
        eq('cross_origin', throws(fn() => Auth::check('POST', 'ops'), HttpError::class)->codeName);
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_ORIGIN' => 'https://evil.example'];
        eq('cross_origin', throws(fn() => Auth::check('DELETE', 'ops'), HttpError::class)->codeName);
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_ORIGIN' => 'http://localhost:8080'];
        Auth::check('POST', 'ops');
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_SEC_FETCH_SITE' => 'cross-site'];
        eq('cross_origin', throws(fn() => Auth::check('POST', 'ops'), HttpError::class)->codeName);
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        Auth::check('POST', 'ops');
    } finally {
        $_SERVER = $orig;
    }
});
