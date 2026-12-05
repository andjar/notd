<?php
// Imports an Outlook archive (.pst) into notd from the command line, on the
// computer notd runs on: quicker than uploading a big archive, and the file
// stays where it is.
//
//   php plugins/pst/pst.php archive.pst
//   php plugins/pst/pst.php --list archive.pst     only shows its folders and how many items each holds
//
// In phpdesktop:  php\php.exe www\plugins\pst\pst.php C:\Users\you\Documents\archive.pst
//
// Each e-mail becomes a note on the page of its folder, "Outlook archive/Inbox";
// see lib/import.php. Stopped half-way, run it again: what is in notd already
// is left alone.

declare(strict_types=1);
PHP_SAPI === 'cli' || exit("Run this from the command line.\n");   // not over the web (phpdesktop serves every .php)

require dirname(__DIR__, 2) . '/server/core.php';
require_once __DIR__ . '/lib/import.php';

$args = array_slice($argv, 1);
$list = in_array('--list', $args, true);
$args = array_values(array_diff($args, ['--list']));
if (count($args) !== 1 || !is_file($args[0])) {
    fwrite(STDERR, "Usage: php plugins/pst/pst.php [--list] archive.pst\n");
    exit(1);
}
try {
    if ($list) {
        $pst = new Pst($args[0]);
        foreach ($pst->folders() as $f) {
            printf("%6d  %s\n", count($pst->messages($f['nid'])), $f['path']);
        }
        exit(0);
    }
    Plugins::load(Db::get());   // other plugins' indexers and actions take part
    $status = PstImport::plan(realpath($args[0]), basename($args[0]));
    echo "{$status['name']}: {$status['total']} items\n";
    $last = 0.0;
    while (!$status['finished']) {
        $status = PstImport::step(Db::get(), $status['id'], 60, function (array $s) use (&$last): void {
            if (microtime(true) - $last > 1) {
                $last = microtime(true);
                fwrite(STDOUT, "\r  {$s['done']} of {$s['total']}");
            }
        });
    }
    echo "\r  {$status['done']} of {$status['total']}\n";
    echo "Added {$status['added']} e-mails" . ($status['there'] ? ", {$status['there']} were there already" : '') . ".\n";
    if ($status['events']) {
        echo "Added {$status['events']} calendar events.\n";
    }
    foreach ($status['left'] as $kind => $n) {
        echo "Left out: $n $kind.\n";
    }
    foreach ($status['problems'] as $p) {
        echo "  $p\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "pst: {$e->getMessage()}\n");
    exit(1);
}
