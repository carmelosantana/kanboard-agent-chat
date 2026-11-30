<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

final class Skills
{
    private const SCAN_INTERVAL = 300;
    private const SCAN_TIMEOUT = 2;

    private $process = null;
    private $output = null;
    private float $pollAt = INF;
    private float $stopAt = INF;
    private ?string $queued = null;
    private ?string $lastCfg = null;
    private float $scanAfter = 0;
    private ?array $reported = null;
    private bool $posting = false;

    public function __construct(
        private readonly Kanboard $board,
        private readonly ?string $workerCode = null,
    ) {}

    public function offer(mixed $cfg, float $now): void
    {
        if (is_string($cfg) && str_starts_with($cfg, '/') && strlen($cfg) <= 4096 && !str_contains($cfg, "\0")
            && ($cfg !== $this->lastCfg || $now >= $this->scanAfter)) {
            $this->queued = $cfg;
        }
    }

    public function deadline(): float
    {
        return $this->pollAt;
    }

    public function tick(float $now): void
    {
        if ($this->process !== null && $now >= $this->pollAt) {
            if (proc_get_status($this->process)['running']) {
                if ($now >= $this->stopAt) {
                    proc_terminate($this->process, 9);
                }
                $this->pollAt = $now + 0.05;
                return;
            }
            proc_close($this->process);
            $this->process = null;
            $this->pollAt = INF;
            rewind($this->output);
            $names = json_decode((string) stream_get_contents($this->output, 65536), true);
            fclose($this->output);
            $this->output = null;
            if (is_array($names) && $names !== $this->reported) {
                $this->posting = true;
                $this->board->reportSkills($names, function (int $status, ?array $data) use ($names): void {
                    $this->posting = false;
                    if ($status === 200 && ($data['ok'] ?? null) === true) {
                        $this->reported = $names;
                    } else {
                        $this->scanAfter = hrtime(true) / 1e9 + 5;
                    }
                });
            }
        }

        if ($this->process === null && !$this->posting && $this->queued !== null) {
            $cfg = $this->queued;
            $this->queued = null;
            $this->startScan($cfg, $now);
        }
    }

    private function startScan(string $cfg, float $now): void
    {
        $this->lastCfg = $cfg;
        $this->scanAfter = $now + self::SCAN_INTERVAL;
        $output = tmpfile();
        if ($output === false) {
            return;
        }
        // Filesystem lookups run in a child so a slow config directory cannot delay a wake.
        $worker = $this->workerCode ?? 'require $argv[1]; echo json_encode(\AgentChat\Doorbell\Skills::scan($argv[2]));';
        $command = [PHP_BINARY, '-r', $worker, '--', __FILE__, $cfg];
        // proc_open inherits unlisted descriptors. Close them before executing the PHP worker.
        if (is_dir('/proc/self/fd') && is_executable('/bin/bash')) {
            $closeDescriptors = <<<'BASH'
                for path in /proc/self/fd/[0-9]*; do
                    fd=${path##*/}
                    if (( fd > 2 )); then
                        exec {fd}>&-
                    fi
                done
                exec "$@"
                BASH;
            $command = ['/bin/bash', '-p', '-c', $closeDescriptors, 'doorbell-skill-scan', ...$command];
        }
        $process = proc_open($command,
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            fclose($output);
            return;
        }
        $this->output = $output;
        $this->process = $process;
        $this->pollAt = $now + 0.05;
        $this->stopAt = $now + self::SCAN_TIMEOUT;
    }

    public static function scan(string $cfg): ?array
    {
        $homeDir = getenv('HOME');
        $home = $homeDir ? realpath($homeDir) : false;
        $base = realpath($cfg);
        if ($home === false || $base === false || !is_dir($base) || !str_starts_with($base, rtrim($home, '/').'/')) {
            return null;
        }

        return (new SkillFiles($base))->names();
    }
}

/** Only skill names from a bounded walk within the hook's configuration directory. */
final class SkillFiles
{
    private int $entries = 5000;
    private int $files = 400;
    private array $found = [];

    public function __construct(private readonly string $base) {}

    public function names(): array
    {
        $this->walk($this->base.'/skills', 0, '');
        $cache = $this->base.'/plugins/cache';
        foreach ($this->entries($cache) as $market) {
            foreach ($this->entries("$cache/$market") as $plugin) {
                $newest = null;
                $path = "$cache/$market/$plugin";
                foreach ($this->entries($path) as $version) {
                    $dir = $this->inside("$path/$version");
                    if ($dir !== null && is_dir($dir) && ($newest === null || strnatcmp($version, $newest) > 0)) {
                        $newest = $version;
                    }
                }
                if ($newest !== null) {
                    $this->walk("$path/$newest/skills", 0, "$plugin:");
                }
            }
        }
        $names = array_map('strval', array_keys($this->found));
        sort($names, SORT_STRING);
        return $names;
    }

    private function inside(string $path): ?string
    {
        $real = realpath($path);
        return $real !== false && str_starts_with($real, $this->base.'/') ? $real : null;
    }

    private function entries(string $path): \Generator
    {
        $dir = $this->entries > 0 ? $this->inside($path) : null;
        $handle = $dir === null ? false : @opendir($dir);
        if ($handle === false) {
            return;
        }
        try {
            while ($this->entries > 0 && ($name = readdir($handle)) !== false) {
                --$this->entries;
                if (!str_starts_with($name, '.')) {
                    yield $name;
                }
            }
        } finally {
            closedir($handle);
        }
    }

    private function walk(string $dir, int $depth, string $prefix): void
    {
        if ($this->files === 0 || $this->entries === 0) {
            return;
        }
        $file = $this->inside("$dir/SKILL.md");
        if ($file !== null && basename($file) === 'SKILL.md' && is_file($file)) {
            --$this->files;
            $text = @file_get_contents($file, false, null, 0, 16384);
            if ($text === false) {
                return;
            }
            $name = basename($dir);
            if (preg_match('/\A(?:\xEF\xBB\xBF)?---[ \t]*\r?\n(.*?)^---[ \t]*\r?$/ms', $text, $frontmatter)
                && preg_match('/^name:[ \t]*([^\r\n]+)/m', $frontmatter[1], $field)) {
                $value = trim(trim($field[1]), "'\"");
                if (preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/', $value)) {
                    $name = $value;
                }
            }
            if (preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $prefix.$name)) {
                $this->found[$prefix.$name] = true;
            }
            return;
        }
        if ($depth < 3) {
            foreach ($this->entries($dir) as $name) {
                $this->walk("$dir/$name", $depth + 1, $prefix);
            }
        }
    }
}
