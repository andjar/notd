<?php
// The plugin host. A plugin is a folder with a plugin.json:
//
//   { "name": "tasks", "version": "1.0.0", "api": 1, "description": "...",
//     "browser": "main.js", "server": "server.php", "styles": ["tasks.css"] }
//
// Plugins live in plugins/ (and any other folder in plugin_dirs). All found
// plugins are on unless switched off; the list of switched-off ones is kept in
// the notebook. In safe mode (the X-Notd-Safe header, or safe_mode in the
// config) no plugin code runs on the server.

declare(strict_types=1);

const PLUGIN_API = 1;

/** What a plugin's server.php gets to register with. */
final class PluginApi
{
    public function __construct(public readonly string $name)
    {
    }

    /** Fields read from a block's text, indexed like {key::value}: fn(string $text): list of [key, value]. */
    public function indexer(callable $fn): void
    {
        Indexer::$extra[$this->name . ':' . count(Indexer::$extra)] = $fn;
    }

    /** A query filter, as in "task:open": fn(string $operator, string $value): [sql, params] on the nodes table n. */
    public function filter(string $key, callable $fn): void
    {
        Query::$filters[strtolower($key)] = $fn;
    }

    /** A job handler: fn(array $payload): string, run after the change by the job queue. */
    public function jobHandler(string $kind, callable $fn): void
    {
        Jobs::$handlers[$kind] = $fn;
    }

    /** An endpoint at /api/v1/<plugin>.<name>: ['GET' => fn(Request $r): array, 'POST' => ...]. */
    public function endpoint(string $name, array $handlers): void
    {
        Plugins::$endpoints[$this->name . '.' . $name] = $handlers;
    }

    /** Called after every change: fn(PDO $pdo, string $op, string $nodeId). */
    public function onChange(callable $fn): void
    {
        $name = $this->name;
        Ops::$listeners["plugin:$name:" . count(Ops::$listeners)] = $fn;
    }

    /** Registers an accepted upload extension: fileType('ics', ['text/calendar', 'text/plain']). */
    public function fileType(string $ext, array $mimes): void
    {
        Files::$extraTypes[strtolower(ltrim($ext, '.'))] = $mimes;
    }

    /** Runs core operations through Ops::apply(). */
    public function ops(array $ops, ?PDO $pdo = null): array
    {
        return Ops::apply($pdo ?? Db::get(), $ops);
    }

    /** Runs a query through Query::run(). */
    public function query(string $q, ?PDO $pdo = null): array
    {
        return Query::run($pdo ?? Db::get(), $q);
    }

    /** Loads one node by id, or null. */
    public function node(string $id, ?PDO $pdo = null): ?array
    {
        return Nodes::get($pdo ?? Db::get(), $id);
    }

    /** Stores a file and returns its file node. */
    public function storeFile(string $tmpPath, string $name, ?PDO $pdo = null): array
    {
        return Files::store($pdo ?? Db::get(), $tmpPath, $name);
    }

    /** Reads a plugin-scoped key from the meta table (stored under "<plugin>:<key>"). */
    public function metaGet(string $key, ?PDO $pdo = null): ?string
    {
        $st = ($pdo ?? Db::get())->prepare('SELECT value FROM meta WHERE key = ?');
        $st->execute(["{$this->name}:$key"]);
        $v = $st->fetchColumn();
        return is_string($v) ? $v : null;
    }

    /** Writes or deletes (when $value is null) a plugin-scoped meta key. */
    public function metaSet(string $key, ?string $value, ?PDO $pdo = null): void
    {
        $full = "{$this->name}:$key";
        Db::write($pdo ?? Db::get(), function (PDO $p) use ($full, $value): void {
            if ($value === null) {
                $p->prepare('DELETE FROM meta WHERE key = ?')->execute([$full]);
            } else {
                $p->prepare('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)')->execute([$full, $value]);
            }
        });
    }

    /** The plugin's private folder under the notebook's data directory. */
    public function dataDir(): string
    {
        return Config::dataDir() . '/' . $this->name;
    }

    /** Reads a setting from config.php / environment. */
    public function config(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }

    /** Queues a background job. */
    public function schedule(string $kind, array $payload = [], ?string $key = null, int $delaySeconds = 0, ?PDO $pdo = null): void
    {
        Jobs::queue($pdo ?? Db::get(), $kind, $payload, $key, $delaySeconds);
    }
}

final class Plugins
{
    /** Endpoints plugins added, by "plugin.name": ['GET' => fn(Request $r), ...]. */
    public static array $endpoints = [];

    /** @var array<string, string> name => failure message, for plugins whose server code failed to load */
    public static array $failed = [];
    private static bool $loaded = false;

    /** @return list<string> */
    public static function dirs(): array
    {
        $dirs = Config::get('plugin_dirs', dirname(__DIR__) . '/plugins');
        return array_values(array_filter(array_map('trim', explode(PATH_SEPARATOR, (string) $dirs)), 'is_dir'));
    }

    /** Every plugin found, by name: its manifest plus 'dir' and 'problem' (null when it can be used). */
    public static function all(): array
    {
        $found = [];
        foreach (self::dirs() as $dir) {
            foreach (glob("$dir/*/plugin.json") ?: [] as $file) {
                $folder = basename(dirname($file));
                if (isset($found[$folder])) {
                    continue; // the first folder in plugin_dirs wins
                }
                $m = json_decode((string) file_get_contents($file), true);
                $problem = null;
                if (!is_array($m)) {
                    $m = [];
                    $problem = 'plugin.json is not valid JSON';
                } elseif (($m['name'] ?? null) !== $folder) {
                    $problem = "its name must be its folder name, \"$folder\"";
                } elseif (($m['api'] ?? null) !== PLUGIN_API) {
                    $problem = 'it needs plugin API ' . json_encode($m['api'] ?? null) . '; this notd offers ' . PLUGIN_API;
                } elseif (isset($m['requires']) && (!is_array($m['requires']) || array_filter($m['requires'], fn($r) => !is_string($r) || $r === ''))) {
                    $problem = '"requires" must be a list of plugin names';
                }
                $found[$folder] = ['name' => $folder] + $m + ['dir' => dirname($file), 'problem' => $problem];
            }
        }
        ksort($found);
        // Validate "requires" and order dependencies before dependents.
        $ordered = [];
        $state = []; // 1 = visiting, 2 = done
        $visit = function (string $name) use (&$visit, &$found, &$ordered, &$state): void {
            if (($state[$name] ?? 0) === 2) {
                return;
            }
            if (($state[$name] ?? 0) === 1) {
                $found[$name]['problem'] ??= 'circular plugin dependency';
                return;
            }
            $state[$name] = 1;
            $reqs = is_array($found[$name]['requires'] ?? null) ? $found[$name]['requires'] : [];
            foreach ($reqs as $req) {
                if (!is_string($req) || !isset($found[$req])) {
                    $found[$name]['problem'] ??= "it requires plugin \"$req\"";
                    continue;
                }
                $visit($req);
                if ($found[$req]['problem'] !== null) {
                    $found[$name]['problem'] ??= "it requires plugin \"$req\"";
                }
            }
            $state[$name] = 2;
            $ordered[$name] = $found[$name];
        };
        foreach (array_keys($found) as $name) {
            $visit($name);
        }
        return $ordered;
    }

    public static function disabled(PDO $pdo): array
    {
        $v = $pdo->query("SELECT value FROM meta WHERE key = 'plugins_disabled'")->fetchColumn();
        $list = is_string($v) ? json_decode($v, true) : [];
        return is_array($list) ? $list : [];
    }

    public static function setEnabled(PDO $pdo, string $name, bool $enabled): void
    {
        if (!isset(self::all()[$name])) {
            throw new HttpError(404, 'not_found', "No plugin \"$name\".");
        }
        $off = array_values(array_diff(self::disabled($pdo), [$name]));
        if (!$enabled) {
            $off[] = $name;
            sort($off);
        }
        Db::write($pdo, fn(PDO $p) => $p->prepare("INSERT OR REPLACE INTO meta (key, value) VALUES ('plugins_disabled', ?)")->execute([json_encode($off)]));
    }

    public static function safe(): bool
    {
        return ($_SERVER['HTTP_X_NOTD_SAFE'] ?? '') === '1' || Config::get('safe_mode') === '1';
    }

    /** Dependency problem when a required plugin is disabled or failed. */
    private static function depProblem(array $p, array $off): ?string
    {
        foreach (is_array($p['requires'] ?? null) ? $p['requires'] : [] as $req) {
            if (!is_string($req)) {
                continue;
            }
            if (in_array($req, $off, true)) {
                return "it requires plugin \"$req\", which is disabled";
            }
            if (isset(self::$failed[$req])) {
                return "it requires plugin \"$req\", which failed to load";
            }
        }
        return null;
    }

    /** The list for the browser: what each plugin is, whether it is on, and what to load. */
    public static function listing(PDO $pdo): array
    {
        $off = self::disabled($pdo);
        $out = [];
        foreach (self::all() as $name => $p) {
            $enabled = !in_array($name, $off, true);
            $out[] = [
                'name' => $name, 'version' => (string) ($p['version'] ?? ''), 'description' => (string) ($p['description'] ?? ''),
                'enabled' => $enabled, 'problem' => $p['problem'] ?? self::$failed[$name] ?? ($enabled ? self::depProblem($p, $off) : null),
                'browser' => isset($p['browser']) ? "plugins/$name/" . $p['browser'] : null,
                'styles' => array_map(fn($s) => "plugins/$name/$s", (array) ($p['styles'] ?? [])),
            ];
        }
        return $out;
    }

    /** Runs the server code of every usable, enabled plugin, once per request. A plugin that throws is left out. */
    public static function load(PDO $pdo): void
    {
        if (self::$loaded || self::safe()) {
            return;
        }
        self::$loaded = true;
        $off = self::disabled($pdo);
        $all = self::all();
        $actionDirs = ['actions' => (string) Config::get('actions_dir', dirname(__DIR__) . '/actions')];
        foreach ($all as $name => $p) {
            if ($p['problem'] === null && !in_array($name, $off, true) && self::depProblem($p, $off) === null && is_dir($p['dir'] . '/actions')) {
                $actionDirs[$name] = $p['dir'] . '/actions';
            }
        }
        foreach ($all as $name => $p) {
            if ($p['problem'] !== null || in_array($name, $off, true) || !isset($p['server'])) {
                continue;
            }
            if (($dep = self::depProblem($p, $off)) !== null) {
                self::$failed[$name] = $dep;
                continue;
            }
            try {
                if (!is_string($p['server'])) {
                    throw new RuntimeException('plugin.json "server" must be a relative path string');
                }
                $dirReal = realpath($p['dir']);
                $serverReal = realpath($p['dir'] . '/' . $p['server']);
                if ($dirReal === false || $serverReal === false || !str_starts_with($serverReal, $dirReal . DIRECTORY_SEPARATOR) || !is_file($serverReal)) {
                    throw new RuntimeException('server entry must be a file inside the plugin folder');
                }
                $setup = require $serverReal;
                if (!is_callable($setup)) {
                    throw new RuntimeException('server.php must return a function');
                }
                $setup(new PluginApi($name));
            } catch (Throwable $e) {
                self::$failed[$name] = $e->getMessage();     // shown in the Plugins panel
                error_log("notd: plugin $name failed: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})");
            }
        }
        Actions::load(array_filter($actionDirs, 'is_dir'));
    }

    /** Serves a file from a plugin's folder (browser code, styles, pictures); never PHP, tests, or plugin.json. */
    public static function file(string $name, string $path): FileResponse
    {
        $p = self::all()[$name] ?? null;
        $types = ['js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json',
            'svg' => 'image/svg+xml', 'png' => 'image/png', 'woff2' => 'font/woff2'];
        if (!$p || str_contains($path, "\0")) {
            throw new HttpError(404, 'not_found', "No such file: plugins/$name/$path");
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $dirReal = realpath($p['dir']);
        $abs = realpath($p['dir'] . '/' . $path);
        $rel = $dirReal !== false && $abs !== false && str_starts_with($abs, $dirReal . DIRECTORY_SEPARATOR)
            ? str_replace('\\', '/', substr($abs, strlen($dirReal) + 1)) : null;
        if ($rel === null || !isset($types[$ext]) || strtolower($rel) === 'plugin.json' || str_starts_with(strtolower($rel), 'tests/') || !is_file($abs)) {
            throw new HttpError(404, 'not_found', "No such file: plugins/$name/$path");
        }
        // SVGs are never served as unsandboxed inline code on the app origin.
        return new FileResponse($abs, $types[$ext], basename($abs), md5_file($abs), $ext !== 'svg');
    }
}
