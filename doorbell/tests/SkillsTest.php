<?php

declare(strict_types=1);

use AgentChat\Doorbell\CurlLoop;
use AgentChat\Doorbell\Kanboard;
use AgentChat\Doorbell\Skills;

require_once __DIR__.'/../lib/CurlLoop.php';
require_once __DIR__.'/../lib/Kanboard.php';
require_once __DIR__.'/../lib/Skills.php';

function testSkillScanLimits(): void
{
    $dir = tempDirectory();
    $home = getenv('HOME');
    putenv("HOME=$dir/home");
    try {
        $cfg = "$dir/home/cfg";
        $writeSkill = static function (string $path): void {
            mkdir($path, 0700, true);
            file_put_contents("$path/SKILL.md", '');
        };

        mkdir("$cfg/entries/skills", 0700, true);
        for ($i = 0; $i < 5000; ++$i) {
            touch("$cfg/entries/skills/.entry-$i");
        }
        $writeSkill("$cfg/entries/plugins/cache/market/demo/1/skills/after-budget");
        for ($i = 0; $i <= 400; ++$i) {
            $writeSkill("$cfg/files/skills/skill-$i");
        }
        $writeSkill("$cfg/depth/skills/a/b/third");
        $writeSkill("$cfg/depth/skills/c/d/e/fourth");
        $writeSkill("$dir/outside/skills/external");
        $writeSkill("$dir/home/sibling/external");
        mkdir("$cfg/links/skills", 0700, true);
        symlink("$dir/home/sibling/external", "$cfg/links/skills/escaped");
        symlink("$dir/outside", "$dir/home/escaped-cfg");

        foreach ([
            '5000-entry budget skips even the plugin cache after exhaustion' => ["$cfg/entries", []],
            '400-file budget caps the discovered skills' => ["$cfg/files", 400],
            'depth three includes the third level and excludes the fourth' => ["$cfg/depth", ['third']],
            'cfg outside HOME is refused' => ["$dir/outside", null],
            'cfg symlink outside HOME is refused' => ["$dir/home/escaped-cfg", null],
            'skill symlink outside cfg is refused' => ["$cfg/links", []],
        ] as $name => [$path, $expected]) {
            $result = Skills::scan($path);
            check(is_int($expected) ? (is_array($result) && count($result) === $expected) : $result === $expected, $name);
        }
    } finally {
        putenv($home === false ? 'HOME' : "HOME=$home");
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($dir);
    }
}

function testSkillScanWorker(): void
{
    $dir = tempDirectory();
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $curl = new CurlLoop();
    $board = new Kanboard('http://'.stream_socket_get_name($listener, false), auth('alice'), $curl);
    $worker = <<<'PHP'
        $sockets = [];
        foreach (glob('/proc/self/fd/*') as $path) {
            $target = (string) @readlink($path);
            if (str_starts_with($target, 'socket:')) {
                $sockets[] = $target;
            }
        }
        file_put_contents($argv[2].'/started', json_encode(['pid' => getmypid(), 'sockets' => $sockets]));
        sleep(8);
        PHP;
    $skills = new Skills($board, $worker);
    $startedAt = hrtime(true) / 1e9;
    $skills->offer($dir, $startedAt);
    try {
        do {
            $now = hrtime(true) / 1e9;
            $skills->tick($now);
            if ($skills->deadline() === INF) {
                break;
            }
            usleep(10000);
        } while ($now < $startedAt + 3);

        $scan = json_decode((string) @file_get_contents("$dir/started"), true);
        check(isset($scan['pid']), 'sleeping scan worker started');
        check($skills->deadline() === INF && $now - $startedAt >= 1.9 && $now - $startedAt < 3,
            'sleeping scan worker was killed and reaped at the two-second deadline');
        if (is_dir('/proc/self/fd') && is_executable('/bin/bash')) {
            check($scan['sockets'] === [], 'scan worker inherited no doorbell sockets');
        }
    } finally {
        fclose($listener);
        @unlink("$dir/started");
        rmdir($dir);
    }
}
