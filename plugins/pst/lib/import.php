<?php
// Importing an Outlook archive into the notebook, a step at a time, so that an
// archive of many thousands of e-mails goes in over many short requests (or
// one long run of the command-line tool) and picks up where it stopped.
//
// First a plan: every folder and item, written to <id>.json in the pst folder
// of the data folder. Then steps: each takes the next items for a few seconds.
// An e-mail becomes the same note a dropped one does (the mail plugin's
// Mail::addParsed), on the page of the folder it was in: "Outlook
// archive/Inbox/Projects" (a page under "Outlook archive/Inbox"), where the
// plugin shows them by month. Its {date:: …} shows it on the day it was sent in
// the journal, too. The id comes from the Message-ID, so importing the same
// archive twice adds nothing twice.
//
// Calendar items become events on their folder's page, "Outlook archive/Calendar",
// each on its day, when the calendar plugin is on (see its lib/outlook.php):
// a repeating meeting once for each time it happened, up to today. Contacts,
// tasks and the like are counted and left out (so are calendar items, without
// the calendar plugin).

declare(strict_types=1);

require_once __DIR__ . '/pst.php';
require_once dirname(__DIR__, 2) . '/mail/lib/mail.php';

/** The calendar plugin's code, which turns calendar items into events. */
const PST_CALENDAR = __DIR__ . '/../../calendar/lib/outlook.php';

/** The page an archive's folders are pages under: "Outlook archive/Inbox". */
const PST_PAGE = 'Outlook archive';

final class PstImport
{
    public const STEP_SECONDS = 8.0;

    /** Where plans and uploaded archives are kept: pst/ in the data folder. */
    public static function dir(): string
    {
        $dir = Config::dataDir() . '/pst';
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
        return $dir;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16}$/', $id) === 1;
    }

    /** Plans the import of the archive at $path (shown as $name): reads its folders and items. Returns its status. */
    public static function plan(string $path, string $name, ?string $id = null, bool $owned = false): array
    {
        $pst = new Pst($path);
        $items = [];
        foreach ($pst->folders() as $f) {
            foreach ($pst->messages($f['nid']) as $nid) {
                $items[] = [$f['path'], $nid];
            }
        }
        $plan = ['id' => $id ?? bin2hex(random_bytes(8)), 'name' => $name, 'path' => $path, 'owned' => $owned, 'items' => $items,
            'total' => count($items), 'done' => 0, 'added' => 0, 'there' => 0, 'events' => 0, 'left' => [], 'problems' => [], 'finished' => $items === []];
        self::save($plan);
        if ($plan['finished']) {
            self::finish($plan);
        }
        return self::status($plan);
    }

    /** Imports the next items of plan $id for at most $seconds. $tick(status) is told after each item. */
    public static function step(PDO $pdo, string $id, float $seconds = self::STEP_SECONDS, ?callable $tick = null): array
    {
        if (!self::validId($id) || !is_file(self::dir() . "/$id.json")) {
            throw new HttpError(404, 'not_found', 'There is no such import (it may have finished).');
        }
        $lockPath = self::dir() . "/$id.lock";
        $lock = fopen($lockPath, 'c');            // the plan itself is replaced on every save
        if ($lock === false) {
            throw new RuntimeException('Cannot lock the import.');
        }
        $finished = false;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return ['busy' => true] + self::status(self::load($id));      // another step is at it
            }
            if (!is_file(self::dir() . "/$id.json")) {
                throw new HttpError(404, 'not_found', 'There is no such import (it may have been cancelled).');
            }
            $plan = self::load($id);
            if ($plan['finished']) {
                $finished = true;
                return self::status($plan);
            }
            $pst = new Pst($plan['path']);
            $until = microtime(true) + $seconds;
            $total = count($plan['items']);
            while ($plan['done'] < $total && microtime(true) < $until) {
                [$folder, $nid] = $plan['items'][$plan['done']];
                try {
                    self::one($pdo, $pst, $plan, $folder, (int) $nid);
                } catch (PDOException $e) {
                    throw $e;                                       // the database is busy: try this item again next time
                } catch (Throwable $e) {
                    self::problem($plan, "$folder: " . $e->getMessage());
                }
                $plan['done']++;
                if ($tick) {
                    $tick(self::status($plan));
                }
            }
            $plan['finished'] = $plan['done'] >= $total;
            self::save($plan);
            if ($plan['finished']) {
                self::finish($plan);
                $finished = true;
            }
            return self::status($plan);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            if ($finished) {
                @unlink($lockPath);
            }
        }
    }

    private static function one(PDO $pdo, Pst $pst, array &$plan, string $folder, int $nid): void
    {
        $class = $pst->messageClass($nid);
        $kind = self::kind($class);
        if ($kind === 'calendar items' && self::calendar($pdo)) {
            self::appointment($pdo, $pst, $plan, $folder, $nid);
            return;
        }
        if ($kind !== null) {
            $plan['left'][$kind] = ($plan['left'][$kind] ?? 0) + 1;
            return;
        }
        $m = $pst->message($nid);
        $seed = $m['message_id'] !== '' ? "<{$m['message_id']}>" : 'pst' . json_encode([$m['subject'], $m['from'], $m['date'], mb_substr($m['text'], 0, 200)]);
        self::folderPage($pdo, $plan, $folder);
        $r = Mail::addParsed($pdo, $m, $seed, PST_PAGE . "/$folder");
        $r['added'] ? $plan['added']++ : $plan['there']++;
        foreach ($r['warnings'] as $w) {
            self::problem($plan, "“{$r['subject']}”: not stored: $w");
        }
    }

    /** A calendar item as events on its folder's page: each time it happens, up to today (an archive is history). */
    private static function appointment(PDO $pdo, Pst $pst, array &$plan, string $folder, int $nid): void
    {
        require_once PST_CALENDAR;
        require_once dirname(PST_CALENDAR) . '/calendar.php';
        $events = CalendarSeries::occurrences(OutlookCalendar::series($pst->appointment($nid)), null, time(), false, 1000);
        self::folderPage($pdo, $plan, $folder);
        [$page] = Calendar::place($pdo, null, PST_PAGE . "/$folder");
        $plan['events'] = ($plan['events'] ?? 0) + Calendar::put($pdo, $page, $events)['added'];
    }

    /** Whether calendar items can become events: the calendar plugin is here and on. */
    private static function calendar(PDO $pdo): bool
    {
        static $on = null;
        $on ??= new WeakMap();
        if (!isset($on[$pdo])) {
            $listed = array_column(Plugins::listing($pdo), null, 'name')['calendar'] ?? null;
            $on[$pdo] = is_file(PST_CALENDAR) && $listed !== null && $listed['enabled'] && $listed['problem'] === null;
        }
        return $on[$pdo];
    }

    /** "Outlook archive" lists the folders, each its subfolders: makes the pages above a folder's page, once. */
    private static function folderPage(PDO $pdo, array &$plan, string $folder): void
    {
        if (!isset($plan['made'][$folder])) {
            self::pagesAbove($pdo, PST_PAGE . "/$folder");
            $plan['made'][$folder] = true;
        }
    }

    /** Makes the pages above the page $title that are not there yet: "Outlook archive", "Outlook archive/Inbox" for "Outlook archive/Inbox/Projects". */
    private static function pagesAbove(PDO $pdo, string $title): void
    {
        $parts = explode('/', $title);
        $ops = [];
        for ($i = 1; $i < count($parts); $i++) {
            $above = implode('/', array_slice($parts, 0, $i));
            if (Nodes::byTitle($pdo, $above) === null) {
                $ops[] = ['op' => 'create', 'kind' => 'page', 'id' => new_id(), 'title' => $above];
            }
        }
        $ops && Ops::apply($pdo, $ops);
    }

    /** What is left out, for an item that is not an e-mail ("calendar items"); null for an e-mail. */
    public static function kind(string $class): ?string
    {
        $c = strtolower($class);
        return match (true) {
            $c === '' || str_starts_with($c, 'ipm.note') || str_starts_with($c, 'ipm.schedule.meeting') || $c === 'ipm' => null,
            str_starts_with($c, 'ipm.appointment') => 'calendar items',
            str_starts_with($c, 'ipm.contact') || str_starts_with($c, 'ipm.distlist') => 'contacts',
            str_starts_with($c, 'ipm.task') => 'tasks',
            str_starts_with($c, 'ipm.stickynote') => 'notes',
            str_starts_with($c, 'ipm.activity') => 'journal entries',
            str_starts_with($c, 'report.') => 'delivery reports',
            default => 'other items',
        };
    }

    /** The imports that have not finished. */
    public static function unfinished(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
            $plan = json_decode((string) file_get_contents($f), true);
            if (is_array($plan) && !($plan['finished'] ?? true)) {
                $out[] = self::status($plan);
            }
        }
        return $out;
    }

    /** Stops an import and removes what it keeps (an uploaded archive too). */
    public static function cancel(string $id): void
    {
        if (!self::validId($id)) {
            return;
        }
        $lockPath = self::dir() . "/$id.lock";
        $lock = @fopen($lockPath, 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $plan = is_file(self::dir() . "/$id.json") ? self::load($id) : ['owned' => true, 'path' => self::dir() . "/$id.pst"];
            @unlink(self::dir() . "/$id.json");
            $realBase = realpath(self::dir());
            $realPath = realpath((string) ($plan['path'] ?? ''));
            if (!empty($plan['owned']) && $realBase !== false && $realPath !== false
                && str_starts_with($realPath, $realBase . DIRECTORY_SEPARATOR)) {
                @unlink($realPath);
            }
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            @unlink($lockPath);
        }
    }

    public static function status(array $plan): array
    {
        $total = isset($plan['total']) ? (int) $plan['total'] : count($plan['items'] ?? []);
        return ['id' => $plan['id'], 'name' => $plan['name'], 'total' => $total, 'done' => $plan['done'],
            'added' => $plan['added'], 'there' => $plan['there'], 'events' => (int) ($plan['events'] ?? 0), 'left' => (object) $plan['left'],
            'problems' => array_slice($plan['problems'], -20), 'finished' => $plan['finished']];
    }

    private static function problem(array &$plan, string $what): void
    {
        $plan['problems'][] = $what;
        $plan['problems'] = array_slice($plan['problems'], -200);
    }

    /** After the last item: an uploaded archive is not needed any more; the plan stays tiny as a record. */
    private static function finish(array &$plan): void
    {
        if (!empty($plan['owned'])) {
            @unlink($plan['path']);
        }
        $plan['total'] = isset($plan['total']) ? (int) $plan['total'] : count($plan['items'] ?? []);
        $plan['items'] = [];
        self::save($plan);
    }

    private static function load(string $id): array
    {
        $plan = json_decode((string) @file_get_contents(self::dir() . "/$id.json"), true);
        if (!is_array($plan)) {
            throw new HttpError(404, 'not_found', 'There is no such import.');
        }
        return $plan;
    }

    private static function save(array $plan): void
    {
        $file = self::dir() . "/{$plan['id']}.json";
        $tmp = "$file.tmp." . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new RuntimeException("Cannot write $file");
        }
        if (!@rename($tmp, $file)) {
            if (!@copy($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException("Cannot replace $file");
            }
            @unlink($tmp);
        }
    }
}
