<?php
// Jobs: effects outside notd (running a program, committing to git) happen
// after the change is saved, never inside it. A job is queued in the change's
// transaction, so it exists exactly when the change does, and runs after the
// response (or from `php tools/jobs.php`, for cron). Each job has a time
// limit, its output is kept, and a failed one is tried again, up to 3 times.
// A waiting job with the same key is replaced, so ten quick edits give one
// git commit, not ten.

declare(strict_types=1);

const JOBS_ATTEMPTS = 3;
const JOBS_KEEP = 200;          // finished jobs kept in the log
const JOBS_LEASE_MS = 300000;   // a 'running' job older than 5 minutes is treated as crashed and recovered

final class Jobs
{
    /** Plugins' job handlers by name: fn(array $payload): string (what to log). */
    public static array $handlers = [];
    /** Retry backoff base in ms (default 30s in web requests; 0 in CLI tests when retrying immediately). */
    public static int $retryBackoffMs = 30000;
    private static bool $queued = false;

    /** Queues a program to run, as an argument list (no shell): ['git', 'commit', '-m', 'notes']. */
    public static function run(PDO $pdo, array $argv, ?string $key = null, int $timeout = 30, ?string $cwd = null): void
    {
        if (!$argv || !array_is_list($argv)) {
            throw new InvalidArgumentException('A program to run is a list: [program, argument, ...].');
        }
        self::queue($pdo, 'run', ['argv' => array_map('strval', $argv), 'timeout' => $timeout, 'cwd' => $cwd], $key);
    }

    /** Queues a job for a plugin's handler; with $delay, not before that many seconds of quiet. */
    public static function queue(PDO $pdo, string $kind, array $payload, ?string $key = null, int $delay = 0): void
    {
        Db::write($pdo, function (PDO $pdo) use ($kind, $payload, $key, $delay): void {
            if ($key !== null) {
                $pdo->prepare("DELETE FROM jobs WHERE key = ? AND status = 'waiting'")->execute([$key]);
            }
            $pdo->prepare('INSERT INTO jobs (key, kind, payload, created, run_after) VALUES (?, ?, ?, ?, ?)')
                ->execute([$key, $kind, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), now_ms(), now_ms() + $delay * 1000]);
        });
        self::$queued = $delay === 0 || self::$queued;
    }

    /** Is a waiting job due (or a stuck running job ready to recover)? */
    public static function due(PDO $pdo): bool
    {
        $now = now_ms();
        $st = $pdo->prepare("SELECT 1 FROM jobs WHERE (status = 'waiting' AND run_after <= ?) OR (status = 'running' AND started < ?) LIMIT 1");
        $st->execute([$now, $now - JOBS_LEASE_MS]);
        return (bool) $st->fetchColumn();
    }

    /** True when this request queued a job (so the server runs the queue once it has answered). */
    public static function queuedNow(): bool
    {
        return self::$queued;
    }

    /** Runs waiting jobs, oldest first, for at most $seconds. Returns how many ran. */
    public static function work(PDO $pdo, float $seconds = 20.0): int
    {
        $until = microtime(true) + $seconds;
        $ran = 0;
        self::recoverStuck($pdo);
        while (microtime(true) < $until) {
            $job = Db::write($pdo, function (PDO $pdo): ?array {
                // Skip keyed jobs that already have another instance running concurrently.
                $st = $pdo->prepare("SELECT * FROM jobs WHERE status = 'waiting' AND run_after <= ?
                    AND (key IS NULL OR key NOT IN (SELECT key FROM jobs WHERE status = 'running' AND key IS NOT NULL))
                    ORDER BY id LIMIT 1");
                $st->execute([now_ms()]);
                $job = $st->fetch();
                if (!$job) {
                    return null;
                }
                $pdo->prepare("UPDATE jobs SET status = 'running', started = ?, attempts = attempts + 1 WHERE id = ?")->execute([now_ms(), $job['id']]);
                return $job;
            });
            if ($job === null) {
                break;
            }
            [$ok, $output] = self::perform($job);
            $attempts = (int) $job['attempts'] + 1;
            $status = $ok ? 'done' : ($attempts < JOBS_ATTEMPTS ? 'waiting' : 'failed');
            $backoff = PHP_SAPI === 'cli' ? 0 : self::$retryBackoffMs * (1 << min(4, $attempts - 1));
            $nextRun = $ok ? (int) $job['run_after'] : now_ms() + $backoff;
            $tail = self::utf8Tail($output, 4000);
            Db::write($pdo, function (PDO $pdo) use ($job, $status, $tail, $nextRun): void {
                if ($status === 'waiting' && $job['key'] !== null) {   // a newer job with this key wins over a retry
                    $st = $pdo->prepare("SELECT 1 FROM jobs WHERE key = ? AND status = 'waiting' AND id <> ?");
                    $st->execute([$job['key'], $job['id']]);
                    if ($st->fetchColumn()) {
                        $status = 'failed';
                    }
                }
                $pdo->prepare('UPDATE jobs SET status = ?, finished = ?, run_after = ?, output = ? WHERE id = ?')
                    ->execute([$status, now_ms(), $nextRun, $tail, $job['id']]);
                $pdo->prepare("DELETE FROM jobs WHERE status IN ('done', 'failed') AND id NOT IN (SELECT id FROM jobs WHERE status IN ('done', 'failed') ORDER BY id DESC LIMIT " . JOBS_KEEP . ')')->execute();
            });
            $ran++;
            if (!$ok && $backoff === 0) {
                break; // in immediate-retry mode (CLI), avoid burning all attempts in one work() call
            }
        }
        if ($ran > 0) {
            self::pruneHistory($pdo);
        }
        return $ran;
    }

    /** Recovers jobs abandoned in 'running' state after a PHP crash or timeout. */
    private static function recoverStuck(PDO $pdo): void
    {
        $stale = now_ms() - JOBS_LEASE_MS;
        Db::write($pdo, function (PDO $pdo) use ($stale): void {
            $st = $pdo->prepare("SELECT id, key, attempts FROM jobs WHERE status = 'running' AND started < ?");
            $st->execute([$stale]);
            foreach ($st->fetchAll() as $j) {
                $retry = (int) $j['attempts'] < JOBS_ATTEMPTS;
                if ($retry && $j['key'] !== null) {
                    $hasNewer = $pdo->prepare("SELECT 1 FROM jobs WHERE key = ? AND status = 'waiting'");
                    $hasNewer->execute([$j['key']]);
                    if ($hasNewer->fetchColumn()) {
                        $retry = false;
                    }
                }
                $pdo->prepare("UPDATE jobs SET status = ?, finished = ?, output = ? WHERE id = ?")
                    ->execute([$retry ? 'waiting' : 'failed', now_ms(), 'Recovered after worker crash or timeout.', $j['id']]);
            }
        });
    }

    /** Keeps applied_ops (30 days) and changes (last 50,000 rows) bounded over decades of use. */
    private static function pruneHistory(PDO $pdo): void
    {
        $now = now_ms();
        $last = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'last_prune'")->fetchColumn() ?: 0);
        if ($now - $last < 86400 * 1000) {
            return;
        }
        Db::write($pdo, function (PDO $pdo) use ($now): void {
            $pdo->prepare('DELETE FROM applied_ops WHERE at < ?')->execute([$now - 30 * 86400 * 1000]);
            $keep = $pdo->query('SELECT seq FROM changes ORDER BY seq DESC LIMIT 1 OFFSET 50000')->fetchColumn();
            if ($keep !== false) {
                $pdo->prepare('DELETE FROM changes WHERE seq <= ?')->execute([(int) $keep]);
                $pdo->prepare("INSERT OR REPLACE INTO meta (key, value) VALUES ('changes_min_seq', ?)")->execute([(string) ((int) $keep + 1)]);
            }
            $pdo->prepare("INSERT OR REPLACE INTO meta (key, value) VALUES ('last_prune', ?)")->execute([(string) $now]);
        });
    }

    /** Last $maxBytes of $text without splitting a multi-byte UTF-8 sequence. */
    private static function utf8Tail(string $text, int $maxBytes): string
    {
        if (strlen($text) > $maxBytes) {
            $text = substr($text, -$maxBytes);
            // Strip any leading UTF-8 continuation bytes (10xxxxxx).
            $i = 0;
            while ($i < strlen($text) && (ord($text[$i]) & 0xC0) === 0x80) {
                $i++;
            }
            $text = substr($text, $i);
        }
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /** The job log, newest first. */
    public static function recent(PDO $pdo, int $limit = 50): array
    {
        $st = $pdo->prepare('SELECT id, key, kind, status, attempts, created, started, finished, output FROM jobs ORDER BY id DESC LIMIT ?');
        $st->execute([max(1, min($limit, JOBS_KEEP))]);
        return array_map(fn($j) => ['id' => (int) $j['id'], 'attempts' => (int) $j['attempts'], 'created' => (int) $j['created'],
            'started' => $j['started'] === null ? null : (int) $j['started'], 'finished' => $j['finished'] === null ? null : (int) $j['finished']] + $j, $st->fetchAll());
    }

    /** [ok, output] */
    private static function perform(array $job): array
    {
        $payload = json_decode($job['payload'], true) ?: [];
        try {
            if ($job['kind'] === 'run') {
                return self::exec($payload['argv'], (int) ($payload['timeout'] ?? 30), $payload['cwd'] ?? null);
            }
            $handler = self::$handlers[$job['kind']] ?? null;
            if ($handler === null) {
                return [false, "No handler for \"{$job['kind']}\" (is its plugin switched off?)"];
            }
            return [true, (string) $handler($payload)];
        } catch (Throwable $e) {
            return [false, get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /** Runs a program without a shell, with a real time limit on both Unix and Windows. */
    public static function exec(array $argv, int $timeout = 30, ?string $cwd = null): array
    {
        $maxBuf = 16384;
        if (DIRECTORY_SEPARATOR === '\\') {
            // On Windows, stream_set_blocking on pipes is a no-op; redirect stdout/stderr to temp files so polling never blocks.
            $tmpOut = tempnam(sys_get_temp_dir(), 'notd-out-');
            $tmpErr = tempnam(sys_get_temp_dir(), 'notd-err-');
            $proc = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', $tmpOut, 'w'], 2 => ['file', $tmpErr, 'w']], $pipes, $cwd);
            if (!is_resource($proc)) {
                @unlink($tmpOut);
                @unlink($tmpErr);
                return [false, 'Could not start ' . $argv[0]];
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + $timeout;
            $timedOut = false;
            $exit = 0;
            while (true) {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    $exit = (int) $st['exitcode'];
                    break;
                }
                if (microtime(true) > $deadline) {
                    $timedOut = true;
                    proc_terminate($proc);
                    break;
                }
                usleep(20000);
            }
            proc_close($proc);
            $out = (is_file($tmpOut) ? self::readTail($tmpOut, $maxBuf) : '') . (is_file($tmpErr) ? self::readTail($tmpErr, $maxBuf) : '');
            @unlink($tmpOut);
            @unlink($tmpErr);
            if ($timedOut) {
                return [false, $out . "\n(stopped after $timeout s)"];
            }
            return [$exit === 0, $out . ($exit === 0 ? '' : "\n(exit code $exit)")];
        }
        $proc = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
        if (!is_resource($proc)) {
            return [false, 'Could not start ' . $argv[0]];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $out = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $chunk = (string) fread($pipes[1], 8192);
            if ($chunk !== '') {
                $out .= $chunk;
                if (strlen($out) > $maxBuf * 2) {
                    $out = substr($out, -$maxBuf);
                }
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                while (!feof($pipes[1])) {
                    $chunk = (string) fread($pipes[1], 8192);
                    if ($chunk === '') {
                        break;
                    }
                    $out .= $chunk;
                    if (strlen($out) > $maxBuf * 2) {
                        $out = substr($out, -$maxBuf);
                    }
                }
                fclose($pipes[1]);
                proc_close($proc);
                return [$st['exitcode'] === 0, $out . ($st['exitcode'] === 0 ? '' : "\n(exit code {$st['exitcode']})")];
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                proc_close($proc);
                return [false, $out . "\n(stopped after $timeout s)"];
            }
            usleep(20000);
        }
    }

    private static function readTail(string $file, int $maxBytes): string
    {
        $size = filesize($file);
        if ($size === false || $size === 0) {
            return '';
        }
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return '';
        }
        try {
            if ($size > $maxBytes) {
                fseek($h, -$maxBytes, SEEK_END);
            }
            return (string) stream_get_contents($h);
        } finally {
            fclose($h);
        }
    }
}
