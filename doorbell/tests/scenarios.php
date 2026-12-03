<?php

declare(strict_types=1);

/*
 * End-to-end wake scenarios (plan Task 7), ported from the chat bake-off's scripts/scenarios.php and
 * failure.php. They run against a throwaway stack: Kanboard v1.2.49 with AgentChat, McpServer, Realtime
 * and Agents mounted read-only, a joist-events hub on private unix sockets, and an nginx in front that
 * sends /realtime/v1/* to the hub and everything else to Kanboard (the production split). One PHP
 * doorbell runs per agent identity on its own 127/8 address at port 4177. The unchanged hooks from
 * CHAT_HOOKS drive the doorbells.
 *
 *   php doorbell/tests/scenarios.php            up, s1–s7, down (s5 idles for S5_SECONDS, default 600)
 *   php doorbell/tests/scenarios.php up         build and seed the stack, start the doorbells
 *   php doorbell/tests/scenarios.php s1 … s7    one scenario against a running stack
 *   php doorbell/tests/scenarios.php real       throwaway `claude -p` and `codex exec` sessions on the hooks
 *   php doorbell/tests/scenarios.php down       stop the doorbells, remove the containers, volumes and work dir
 *   php doorbell/tests/scenarios.php attach     seed an existing stack (SCENARIO_ATTACH) and start the doorbells;
 *                                               `down` then stops the doorbells and removes the work dir only
 *
 * Environment: SCENARIO_PORT (8196), SCENARIO_WORK (work dir, default under the system temp dir),
 * JOIST_SRC (~/Projects/Kanboard/floorboard-proto-events/joist), CHAT_HOOKS (~/MCP/kanboard-mcp/chat/hooks),
 * S1_N (20 wakes per session), S5_SECONDS (600), S6_SECONDS (60), S7_SECONDS (60; past the hook's curl --max-time
 * of 65 s the doorbell redelivers the answer the sleeping session's curl dropped).
 * Attaching to an existing stack with the same split (the McpServer staging copy, scripts/staging-up.sh):
 * SCENARIO_ATTACH (its base URL), SCENARIO_KANBOARD (the Kanboard container, which s6 stops and pauses),
 * SCENARIO_DB (its SQLite path inside that container) and SCENARIO_LOGS (the directory of the front's access.log,
 * written in the `wakes` format below). Attach seeds its own throwaway users through a fresh API token it gives
 * the stack's first active administrator.
 * Tokens stay in the work dir (mode 0600) and the hooks' environment; nothing prints them.
 */

const AGENTS = ['a' => ['claude', '127.0.0.11'], 'b' => ['claude', '127.0.0.12'], 'c' => ['codex', '127.0.0.13']];

$PORT = (int) (getenv('SCENARIO_PORT') ?: 8196);
$W = rtrim(getenv('SCENARIO_WORK') ?: sys_get_temp_dir().'/agentchat-wakes-'.$PORT, '/');
$ATTACH = getenv('SCENARIO_ATTACH') ?: null;
$BASE = $ATTACH ? rtrim($ATTACH, '/') : "http://127.0.0.1:$PORT";
$NAME = "agentchat-wakes-$PORT";
$KB = getenv('SCENARIO_KANBOARD') ?: "$NAME-kanboard";
$DB = getenv('SCENARIO_DB') ?: '/var/www/app/data/db.sqlite';
$LOGS = rtrim(getenv('SCENARIO_LOGS') ?: "$W/logs", '/');
$HOOKS = getenv('CHAT_HOOKS') ?: getenv('HOME').'/MCP/kanboard-mcp/chat/hooks';
$FAIL = 0;
$C = is_file("$W/creds.json") ? json_decode(file_get_contents("$W/creds.json"), true) : null;

// ---------------------------------------------------------------- helpers

function out(string $line): void
{
    echo $line, "\n";
    @ob_flush();
}

function check(string $name, bool $ok, mixed $detail = ''): bool
{
    global $FAIL;
    $FAIL += $ok ? 0 : 1;
    out(($ok ? 'PASS ' : 'FAIL ').$name.($ok ? '' : ' -- '.(is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_SLASHES))));
    return $ok;
}

function pct(array $xs, float $p): float
{
    sort($xs);
    return $xs ? $xs[(int) min(count($xs) - 1, floor($p * (count($xs) - 1) + 0.5))] : NAN;
}

function run(string $cmd, bool $quiet = true): array
{
    exec($cmd.($quiet ? ' 2>&1' : ''), $lines, $rc);
    return [$rc, implode("\n", $lines)];
}

/** @return array{int, string, float} status (0 = no answer), body, milliseconds */
function http(string $method, string $url, array $headers = [], ?string $body = null, float $timeout = 15): array
{
    $h = curl_init($url);
    curl_setopt_array($h, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000), CURLOPT_CONNECTTIMEOUT_MS => 2000,
    ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
    $t = microtime(true);
    $res = curl_exec($h);
    return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), is_string($res) ? $res : '', (microtime(true) - $t) * 1000];
}

function basic(string $user, string $token): string
{
    return 'Authorization: Basic '.base64_encode("$user:$token");
}

function admin(string $method, array $params): mixed
{
    global $BASE, $W;
    // An attached stack has no known admin password: attach() gives one administrator a fresh API token instead.
    $auth = is_file("$W/admin-auth") ? basic(...json_decode(file_get_contents("$W/admin-auth"), true)) : basic('admin', 'admin');
    [, $b] = http('POST', "$BASE/jsonrpc.php", ['Content-Type: application/json', $auth],
        json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]));
    $r = json_decode($b, true);
    if (!is_array($r) || isset($r['error'])) {
        throw new RuntimeException("$method: ".substr($b, 0, 300));
    }
    return $r['result'];
}

function who(string $role): array
{
    global $C;
    return $C['users'][$role];
}

/** tools/call on McpServer's /mcp as a seeded user: [isError, decoded result or text, ms] */
function tool(string $role, string $name, array $args = []): array
{
    global $BASE;
    $u = who($role);
    [$s, $b, $ms] = http('POST', "$BASE/mcp", ['Content-Type: application/json', 'Accept: application/json, text/event-stream', basic($u['username'], $u['token'])],
        json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), 10);
    $r = json_decode($b, true);
    if ($s !== 200 || !isset($r['result'])) {
        return [true, "HTTP $s ".substr($b, 0, 200), $ms];
    }
    $text = $r['result']['content'][0]['text'] ?? '';
    return [(bool) ($r['result']['isError'] ?? false), $r['result']['structuredContent'] ?? json_decode($text, true) ?? $text, $ms];
}

function post(string $role, int $pid, array $to, string $body, ?string $session): array
{
    $args = ['room' => "project:$pid", 'body' => $body, 'to' => array_map(fn ($r) => who($r)['username'], $to)];
    if ($session !== null) {
        $args['sender_session'] = $session;
    }
    [$e, $r, $ms] = tool($role, 'send_message', $args);
    return [!$e, $r, $ms];
}

function inbox(string $role, string $session, bool $ack = false): array
{
    $r = tool($role, 'read_inbox', ['session' => $session, 'ack' => $ack])[1];
    return is_array($r) ? $r : ['error' => $r];
}

function doorbellUrl(string $role): string
{
    return 'http://'.AGENTS[$role][1].':4177';
}

/** A request to an agent's own doorbell: [status, decoded body, ms] */
function bell(string $role, string $method, string $path, ?array $body = null, float $timeout = 10): array
{
    $u = who($role);
    [$s, $b, $ms] = http($method, doorbellUrl($role).$path, [basic($u['username'], $u['token']), 'Content-Type: application/json'],
        $body === null ? null : json_encode($body), $timeout);
    return [$s, json_decode($b, true) ?? $b, $ms];
}

function claim(string $role, int $pid, string $session): array
{
    return bell($role, 'POST', "/projects/$pid/parent", ['session' => $session]);
}

function hookEnv(string $role, array $env = []): array
{
    global $BASE;
    $u = who($role);
    return ['PATH' => getenv('PATH'), 'HOME' => getenv('HOME'), 'CHAT_URL' => doorbellUrl($role), 'KB_USER' => $u['username'],
        'KB_KEY' => $u['token'], 'KB_EP' => "$BASE/jsonrpc.php"] + $env;
}

/** Runs one of the unchanged hooks in its own process group (so a scenario can SIGSTOP the hook and its curl). */
function hookStart(string $hook, string $role, string $session, array $env = [], ?array $stdin = null): array
{
    global $HOOKS;
    $p = proc_open(['setsid', 'bash', "$HOOKS/$hook"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, hookEnv($role, $env));
    fwrite($pipes[0], json_encode($stdin ?? ['session_id' => $session, 'cwd' => '/tmp/wakes', 'hook_event_name' => 'Stop', 'transcript_path' => '']));
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return ['p' => $p, 'pid' => proc_get_status($p)['pid'], 'pipes' => $pipes, 'out' => '', 'err' => '', 't' => microtime(true)];
}

function codexStdin(string $thread, string $event = 'Stop'): array
{
    return ['session_id' => $thread, 'turn_id' => 't1', 'transcript_path' => null, 'cwd' => '/tmp/wakes', 'hook_event_name' => $event];
}

/** @return array{?int, float, string, string} exit code (null while running), end time, stdout, stderr */
function hookWait(array &$h, float $timeout): array
{
    $end = microtime(true) + $timeout;
    while (true) {
        $h['out'] .= stream_get_contents($h['pipes'][1]);
        $h['err'] .= stream_get_contents($h['pipes'][2]);
        $st = proc_get_status($h['p']);
        if (!$st['running']) {
            $h['out'] .= stream_get_contents($h['pipes'][1]);
            $h['err'] .= stream_get_contents($h['pipes'][2]);
            $h['rc'] ??= $st['exitcode'];
            return [$h['rc'], microtime(true), $h['out'], $h['err']];
        }
        if (microtime(true) >= $end) {
            return [null, microtime(true), $h['out'], $h['err']];
        }
        usleep(1000);
    }
}

function hookKill(array $h): void
{
    if (proc_get_status($h['p'])['running']) {
        posix_kill(-$h['pid'], SIGCONT);
        posix_kill(-$h['pid'], SIGKILL);
    }
    proc_close($h['p']);
}

/** The "unread message(s)" section of a doorbell wake (not reminders or the open-task listing). */
function delivered(string $wake, string $tag): array
{
    $part = preg_replace('/\n\d+ (reminder\(s\)|open tasks).*$/s', '', $wake);
    preg_match_all('/\b([A-Z]+\d*)-'.$tag.'\b/', $part, $m);
    return array_values(array_unique($m[1]));
}

function kbsql(string $sql): string
{
    global $KB, $DB;
    $php = '$p=new PDO("sqlite:'.$DB.'"); $r=$p->query('.var_export($sql, true).'); echo $r ? (string) $r->fetchColumn() : "";';
    return trim((string) shell_exec('docker exec '.escapeshellarg($KB).' php -r '.escapeshellarg($php)));
}

/** Requests that reached Kanboard (everything the proxy logged outside /realtime/v1/) since byte $from. */
function kanboardRequests(int $from): array
{
    global $LOGS;
    $f = "$LOGS/access.log";
    clearstatcache();
    $rows = [];
    $text = (string) @file_get_contents($f, false, null, $from);
    foreach (array_filter(explode("\n", $text)) as $l) {
        [$t, $rt, $status, $m, $uri, $user] = array_pad(explode(' ', $l), 6, '');
        if (!str_starts_with($uri, '/realtime/v1/')) {
            $rows[] = ['t' => (float) $t, 'rt' => (float) $rt, 'status' => $status, 'key' => "$m $uri $status $user"];
        }
    }
    return $rows;
}

function logSize(): int
{
    global $LOGS;
    clearstatcache();
    return (int) @filesize("$LOGS/access.log");
}

function waitFor(callable $ok, float $seconds, float $step = 0.1): bool
{
    $end = microtime(true) + $seconds;
    do {
        if ($ok()) {
            return true;
        }
        usleep((int) ($step * 1e6));
    } while (microtime(true) < $end);
    return false;
}

function newProject(string $label): int
{
    global $C;
    $pid = (int) admin('createProject', ['name' => "wakes $label ".bin2hex(random_bytes(2))]);
    foreach ($C['users'] as $role => $u) {
        admin('addProjectUser', ['project_id' => $pid, 'user_id' => $u['id'], 'role' => $role === 'human' ? 'project-manager' : 'project-member']);
    }
    return $pid;
}

// ---------------------------------------------------------------- stack

function up(): void
{
    global $W, $BASE, $NAME, $PORT, $C;
    $root = realpath(__DIR__.'/../../..');
    $plugins = [];
    foreach (['AgentChat', 'McpServer', 'Realtime', 'Agents'] as $p) {
        $plugins[$p] = realpath("$root/$p") ?: throw new RuntimeException("missing plugin $root/$p");
    }
    $inner = $PORT + 10000;
    foreach ([$PORT, $inner] as $port) {
        if (@fsockopen('127.0.0.1', $port, $e, $s, 0.3)) {
            throw new RuntimeException("port $port is busy: set SCENARIO_PORT");
        }
    }
    foreach (AGENTS as [, $host]) {
        if (@fsockopen($host, 4177, $e, $s, 0.3)) {
            throw new RuntimeException("$host:4177 is busy");
        }
    }
    umask(0077);
    foreach (['', '/hub', '/sock', '/logs', '/state'] as $d) {
        @mkdir("$W$d", 0700, true);
    }
    chmod("$W/sock", 0777); // the hub and Kanboard run as the image's nginx user (uid 100)
    chmod("$W/logs", 0777);
    chmod("$W/hub", 0755);
    chmod($W, 0711);
    $src = getenv('JOIST_SRC') ?: getenv('HOME').'/Projects/Kanboard/floorboard-proto-events/joist';
    [$rc, $o] = run('cd '.escapeshellarg($src).' && CGO_ENABLED=0 GOFLAGS=-mod=readonly go build -o '.escapeshellarg("$W/hub/joist-events").' ./cmd/joist-events');
    if ($rc !== 0) {
        throw new RuntimeException("joist-events build failed: $o");
    }
    chmod("$W/hub/joist-events", 0755);

    $mounts = '';
    foreach ($plugins as $p => $path) {
        $mounts .= "      - $path:/var/www/app/plugins/$p:ro\n";
    }
    $boot = '[ -f /etc/nginx/ssl/kanboard.key ] || openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key'
        .' -out /etc/nginx/ssl/kanboard.crt -subj /CN=localhost >/dev/null 2>&1; chown -R nginx:nginx /var/www/app/data; exec /usr/bin/s6-svscan /etc/services.d';
    file_put_contents("$W/compose.yml", <<<YML
        # Throwaway stack for doorbell/tests/scenarios.php. Removed by `scenarios.php down`.
        name: $NAME
        services:
          hub:
            image: alpine:3.22
            container_name: $NAME-hub
            user: "100:101"
            network_mode: none
            command: ["/hub/joist-events", "-control", "/run/joist/control.sock", "-stream", "/run/joist/stream.sock"]
            volumes:
              - $W/hub:/hub:ro
              - $W/sock:/run/joist
          kanboard:
            image: kanboard/kanboard:v1.2.49
            container_name: $NAME-kanboard
            entrypoint: ["/bin/sh", "-c", "$boot"]
            network_mode: bridge
            ports:
              - "127.0.0.1:$inner:80"
            tmpfs:
              - /var/www/app/plugins:mode=0755
            volumes:
              - data:/var/www/app/data
              - $W/sock:/run/joist
        $mounts
          proxy:
            image: kanboard/kanboard:v1.2.49
            container_name: $NAME-proxy
            entrypoint: ["nginx", "-g", "daemon off;", "-c", "/etc/nginx/proxy.conf"]
            network_mode: host
            volumes:
              - $W/proxy.conf:/etc/nginx/proxy.conf:ro
              - $W/sock:/run/joist
              - $W/logs:/logs
        volumes:
          data:
        YML);
    // Every service names its network mode, so compose creates no network: the proxy listens on the host's
    // loopback and reaches Kanboard at its published loopback port, which survives a container restart.
    file_put_contents("$W/proxy.conf", str_replace(['@PORT@', '@INNER@'], [$PORT, $inner], <<<'CONF'
        user nginx;
        worker_processes 1;
        pid /tmp/proxy.pid;
        error_log /dev/stderr warn;
        events { worker_connections 1024; }
        http {
            # One line per request that the proxy finishes: Kanboard requests are counted from here.
            log_format wakes '$msec $request_time $status $request_method $uri $remote_user';
            access_log /logs/access.log wakes;
            upstream hub { server unix:/run/joist/stream.sock; }
            server {
                listen 127.0.0.1:@PORT@;
                client_max_body_size 8m;
                location /realtime/v1/ {
                    proxy_pass http://hub/v1/;
                    proxy_http_version 1.1;
                    proxy_set_header Connection "";
                    proxy_buffering off;
                    proxy_read_timeout 3600s;
                }
                location / {
                    proxy_pass http://127.0.0.1:@INNER@;
                    proxy_set_header Host $host;
                    proxy_connect_timeout 2s;
                    proxy_read_timeout 60s;
                }
            }
        }
        CONF));
    chmod("$W/proxy.conf", 0644);
    chmod("$W/compose.yml", 0600);
    [$rc, $o] = run('docker compose -f '.escapeshellarg("$W/compose.yml").' up -d');
    if ($rc !== 0) {
        throw new RuntimeException("compose up failed: $o");
    }
    if (!waitFor(fn () => str_contains(http('POST', "$BASE/jsonrpc.php", ['Content-Type: application/json', basic('admin', 'admin')], '{"jsonrpc":"2.0","id":1,"method":"getVersion"}', 3)[1], 'result'), 60, 0.5)) {
        throw new RuntimeException('Kanboard did not come up on '.$BASE);
    }
    seed();
    startDoorbells();
    out("stack up on $BASE (work dir $W)");
}

/** Seeds an already-running stack (SCENARIO_ATTACH) and starts the doorbells; it never builds or removes containers. */
function attach(): void
{
    global $W, $BASE, $ATTACH, $C;
    if (!$ATTACH) {
        throw new RuntimeException('attach needs SCENARIO_ATTACH (the base URL of the running stack)');
    }
    foreach (AGENTS as [, $host]) {
        if (@fsockopen($host, 4177, $e, $s, 0.3)) {
            throw new RuntimeException("$host:4177 is busy");
        }
    }
    umask(0077);
    foreach (['', '/state'] as $d) {
        @mkdir("$W$d", 0700, true);
    }
    // Agents' createAgent needs a signed-in administrator, so the stack's first active admin gets a fresh API token.
    $admin = (int) kbsql("SELECT id FROM users WHERE role = 'app-admin' AND is_active = 1 ORDER BY id LIMIT 1");
    $name = kbsql("SELECT username FROM users WHERE id = $admin");
    if ($admin < 1 || $name === '') {
        throw new RuntimeException("no active administrator on $BASE");
    }
    $token = bin2hex(random_bytes(20));
    kbsql("UPDATE users SET api_access_token = '$token' WHERE id = $admin");
    file_put_contents("$W/admin-auth", json_encode([$name, $token])."\n");
    chmod("$W/admin-auth", 0600);
    if (!str_contains(admin('getMe', [])['username'] ?? '', $name)) {
        throw new RuntimeException("the administrator's API token does not work on $BASE");
    }
    seed();
    startDoorbells();
    out("attached to $BASE (work dir $W)");
}

function seed(): void
{
    global $W, $C, $ATTACH;
    kbsql("INSERT OR REPLACE INTO settings (option, value) VALUES ('agentchat_hub_url', 'unix:///run/joist/control.sock')");
    // An attached stack outlives one run (gate C attaches again for the hook contract): unique names there.
    $human = $ATTACH ? 'wakes-human-'.bin2hex(random_bytes(3)) : 'wakes-human';
    $hid = (int) admin('createUser', ['username' => $human, 'password' => bin2hex(random_bytes(12)), 'name' => 'Wakes Human', 'role' => 'app-user']);
    $token = bin2hex(random_bytes(20));
    kbsql("UPDATE users SET api_access_token = '$token' WHERE id = $hid");
    $C = ['users' => ['human' => ['id' => $hid, 'username' => $human, 'token' => $token]]];
    foreach (AGENTS as $role => [$kind]) {
        $a = admin('createAgent', ['owner_user_id' => $hid, 'kind' => $kind, 'label' => "wakes $role"]);
        $C['users'][$role] = ['id' => (int) $a['agent_user_id'], 'username' => $a['username'], 'token' => $a['token']];
    }
    file_put_contents("$W/creds.json", json_encode($C, JSON_PRETTY_PRINT));
    chmod("$W/creds.json", 0600);
    foreach (AGENTS as $role => $_) {
        file_put_contents("$W/token-$role", who($role)['token']."\n");
        chmod("$W/token-$role", 0600);
    }
    out('seeded: '.implode(', ', array_map(fn ($r, $u) => "$r={$u['username']}#{$u['id']}", array_keys($C['users']), $C['users'])));
}

function doorbellPid(string $role): int
{
    global $W;
    return (int) @file_get_contents("$W/doorbell-$role.pid");
}

/** Fresh doorbells: no remembered orchestrator and fresh wake guards, so scenarios do not leak into each other. */
function startDoorbells(): void
{
    global $W, $BASE;
    stopDoorbells();
    $from = logSize();
    foreach (AGENTS as $role => [, $host]) {
        $state = "$W/state/$role";
        @unlink("$state/orchestrator");
        @mkdir($state, 0700, true);
        $env = ['DOORBELL_AGENT' => who($role)['username'], 'DOORBELL_TOKEN_FILE' => "$W/token-$role", 'DOORBELL_KANBOARD' => $BASE,
            'DOORBELL_HOST' => $host, 'DOORBELL_PORT' => '4177', 'STATE_DIRECTORY' => $state, 'PATH' => getenv('PATH')];
        $p = proc_open(['setsid', PHP_BINARY, dirname(__DIR__).'/doorbell.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$W/doorbell-$role.log", 'a'], 2 => ['file', "$W/doorbell-$role.log", 'a']], $pipes, null, $env);
        file_put_contents("$W/doorbell-$role.pid", (string) proc_get_status($p)['pid']);
    }
    // Ready once each answers locally and has fetched its stream ticket.
    foreach (AGENTS as $role => $_) {
        $user = who($role)['username'];
        $ok = waitFor(fn () => bell($role, 'GET', '/healthz', null, 1)[0] === 200, 10)
            && waitFor(function () use ($from, $user) {
                foreach (kanboardRequests($from) as $r) {
                    if (str_contains($r['key'], "/realtime/ticket 200 $user")) {
                        return true;
                    }
                }
                return false;
            }, 10);
        if (!$ok) {
            throw new RuntimeException("doorbell $role did not start: ".substr((string) @file_get_contents("$W/doorbell-$role.log"), -400));
        }
    }
    usleep(300000);
}

/**
 * True once a client's request to this agent's doorbell is in and read: an established connection whose bytes all
 * left the client (tx_queue 0) and that the doorbell has drained (its side's rx_queue 0). The doorbell handles a
 * request in the same loop turn it reads it, so an /inbox?wait hook is armed by then.
 */
function hookConnected(string $role): bool
{
    [$a, $b, $c, $d] = array_map('intval', explode('.', AGENTS[$role][1]));
    $bell = sprintf('%02X%02X%02X%02X:%04X', $d, $c, $b, $a, 4177);
    $rows = [];
    foreach (array_slice(file('/proc/net/tcp', FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
        $f = preg_split('/\s+/', trim($line));
        if (($f[3] ?? '') === '01') {
            $rows[] = [$f[1], $f[2], ...explode(':', $f[4])];
        }
    }
    foreach ($rows as [$local, $remote, $tx]) {
        if ($remote !== $bell || $tx !== '00000000') {
            continue;
        }
        foreach ($rows as [$l, $r, , $rx]) {
            if ($l === $bell && $r === $local && $rx === '00000000') {
                return true;
            }
        }
    }
    return false;
}

function stopDoorbells(): void
{
    foreach (AGENTS as $role => $_) {
        $pid = doorbellPid($role);
        if ($pid > 0 && posix_kill($pid, 0) && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'doorbell.php')) {
            posix_kill($pid, SIGCONT);
            posix_kill($pid, SIGTERM);
            waitFor(fn () => !posix_kill($pid, 0) || str_contains((string) @file_get_contents("/proc/$pid/stat"), ') Z'), 3);
        }
    }
}

function down(): void
{
    global $W;
    if (!is_dir($W)) {
        out("nothing to remove at $W");
        return;
    }
    stopDoorbells();
    if (is_file("$W/compose.yml")) {
        run('docker compose -f '.escapeshellarg("$W/compose.yml").' down -v --remove-orphans');
    }
    run('rm -rf '.escapeshellarg($W));
    out("stack removed ($W)");
}

// ---------------------------------------------------------------- scenarios

/** S1: post → doorbell hook exit 2, for a Claude Code session (b) and a Codex session (c). */
function s1(): void
{
    out('== s1 post-to-wake');
    startDoorbells();
    $pid = newProject('s1');
    $run = bin2hex(random_bytes(3));
    $n = (int) (getenv('S1_N') ?: 20);
    check('agent a claims first (the project primary)', claim('a', $pid, "sA-$run")[0] === 200);
    $targets = ['b' => ["sB-$run", null], 'c' => ["thr-$run", codexStdin("thr-$run")]];
    foreach ($targets as $role => [$session, $stdin]) {
        check("agent $role claims", claim($role, $pid, $session)[0] === 200);
        inbox($role, $session, true); // the room's earlier traffic is unread chatter for this agent: clear it first
        $lat = $postMs = $afterReply = $bellMs = [];
        for ($i = 0; $i < $n; $i++) {
            // The wake guard allows 10 rings per sender per 10 minutes: alternate the primary agent and the person.
            [$sender, $senderSession] = $i % 2 ? ['human', null] : ['a', "sA-$run"];
            $h = hookStart('chat-doorbell-hook.sh', $role, $session, ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => '60'], $stdin);
            usleep(random_int(400000, 1200000));
            $t0 = microtime(true);
            [$ok, , $ms] = post($sender, $pid, [$role], "PING$i-$run from $sender", $senderSession);
            $postMs[] = $ms;
            [$rc, $t1, , $err] = hookWait($h, 15);
            hookKill($h);
            if ($rc !== 2 || delivered($err, $run) !== ["PING$i"]) {
                check("$role wake $i", false, [$ok, $rc, substr($err, -300)]);
                continue;
            }
            $lat[] = ($t1 - $t0) * 1000;
            $afterReply[] = ($t1 - $t0) * 1000 - $ms;
            // Answer like an agent does: the post closes the open task, so no re-ring lands in the next round.
            post($role, $pid, [], "ok $i", $session);
            usleep(300000);
        }
        // The doorbell alone: a bare long-poll answered, without the hook's bash and jq (no ring=1: the wake guard
        // already counted this round's 20 rings, and the guard is an in-memory filter that costs no extra read).
        $u = who($role);
        for ($i = 0; $i < $n; $i++) {
            [$sender, $senderSession] = $i % 2 ? ['human', null] : ['a', "sA-$run"];
            $lp = proc_open(['curl', '-sS', '--max-time', '20', '-K', '-', doorbellUrl($role)."/inbox?wait=15&ack=1&session=$session"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
            fwrite($pp[0], 'header = "'.basic($u['username'], $u['token']).'"'."\n");
            fclose($pp[0]);
            usleep(random_int(400000, 1200000));
            $t0 = microtime(true);
            post($sender, $pid, [$role], "BELL$i-$run from $sender", $senderSession);
            $body = stream_get_contents($pp[1]);
            $bellMs[] = (microtime(true) - $t0) * 1000;
            proc_close($lp);
            if (!str_contains($body, "BELL$i-$run")) {
                check("$role bare long-poll $i", false, substr($body, 0, 200));
            }
            post($role, $pid, [], "ok bell $i", $session);
            usleep(300000);
        }
        check("$role: all $n woke", count($lat) === $n, count($lat));
        out(sprintf('RESULT s1 %s (%s) n=%d post-to-wake p50=%.0f ms p95=%.0f ms max=%.0f ms | send_message call p50=%.0f ms | after the send returned p50=%.0f ms',
            $role, AGENTS[$role][0], count($lat), pct($lat, .5), pct($lat, .95), max($lat ?: [0]), pct($postMs, .5), pct($afterReply, .5)));
        check("s1 $role: wake p50 within the 100 ms target", pct($lat, .5) <= 100, sprintf('p50 %.0f ms', pct($lat, .5)));
        out(sprintf('RESULT s1 %s doorbell answer (bare long-poll, post start to answer) n=%d p50=%.0f ms p95=%.0f ms', $role, count($bellMs), pct($bellMs, .5), pct($bellMs, .95)));
    }
}

/** S2: a person's ask is delivered and acked once, then re-rings at 15 s up to 3 times, then stops; a reply closes it. */
function s2(): void
{
    out('== s2 ack and re-ring');
    startDoorbells();
    $pid = newProject('s2');
    $run = bin2hex(random_bytes(3));
    $sb = "sB-$run";
    claim('a', $pid, "sA-$run");
    claim('b', $pid, $sb);
    $env = ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => '60'];
    $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, $env);
    usleep(600000);
    $t0 = microtime(true);
    check('person asks agent b', post('human', $pid, ['b'], "ASK-$run status?", null)[0]);
    [$rc, $t1, , $err] = hookWait($h, 10);
    hookKill($h);
    check('first wake delivers the ask', $rc === 2 && delivered($err, $run) === ['ASK'], [$rc, $err]);
    $in = inbox('b', $sb);
    check('acked: the message is not unread again', ($in['messages'] ?? null) === [], $in);
    check('the task is open', count($in['open'] ?? []) === 1, $in);
    $times = [];
    for ($k = 1; $k <= 3; $k++) {
        $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, $env);
        [$rc, $tk, , $err] = hookWait($h, 40);
        hookKill($h);
        check("re-ring $k/3 wakes the hook", $rc === 2 && str_contains($err, "re-ring $k/3") && str_contains($err, "ASK-$run"), [$rc, substr($err, -300)]);
        $times[] = $tk - $t0;
        $in = inbox('b', $sb);
        check("re-ring $k is not delivered twice", ($in['reminders'] ?? null) === [], $in);
    }
    $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, ['CHAT_DOORBELL_WAIT' => '25', 'CHAT_DOORBELL_BUDGET' => '25']);
    [$rc] = hookWait($h, 32);
    hookKill($h);
    check('no fourth re-ring (the task turns unanswered)', $rc === 0, $rc);
    $in = inbox('b', $sb);
    check('unanswered task leaves the open list', ($in['open'] ?? null) === [], $in);
    out(sprintf('RESULT s2 first wake %.0f ms; re-rings at %s s after the post', ($t1 - $t0) * 1000, implode(', ', array_map(fn ($t) => sprintf('%.1f', $t), $times))));

    // A reply in the room closes a fresh task at once.
    post('human', $pid, ['b'], "ASK2-$run again?", null);
    usleep(300000);
    check('second ask is open', count(inbox('b', $sb, true)['open'] ?? []) === 1);
    post('b', $pid, [], "answer $run", $sb);
    check('a reply in the room closes the task', (inbox('b', $sb)['open'] ?? null) === []);
}

/** S3: a lease conflict in one repo, release, and the lease-guard path through the doorbell. */
function s3(): void
{
    out('== s3 lease conflict');
    startDoorbells();
    $run = bin2hex(random_bytes(3));
    $repo = "/tmp/wakes-$run/.git";
    $pid = newProject('s3');
    $reserve = fn (string $r, array $paths, string $repo) => tool($r, 'chat_write', ['action' => 'reserve_paths', 'project_id' => $pid, 'repo' => $repo, 'paths' => $paths, 'ttl_s' => 600]);
    $ms = [];
    for ($i = 0; $i < 20; $i++) {
        [$e, $r, $t] = $reserve('a', ["src/f$i.php"], $repo);
        $ms[] = $t;
        if ($e) {
            check("reserve $i", false, $r);
        }
        // Each holder may keep 20 live leases, so the timing loop gives each one back.
        tool('a', 'chat_write', ['action' => 'release_paths', 'id' => (int) ($r['lease']['id'] ?? 0)]);
    }
    [$e1, $la] = $reserve('a', ['lib/x.php'], $repo);
    [$e2, $conf] = $reserve('b', ['lib'], $repo);
    check('b conflicts with a on lib (the refusal names the holder)', !$e1 && $e2 && str_contains((string) $conf, who('a')['username']), $conf);
    check('another repo is free', !$reserve('b', ['lib'], "/tmp/other-$run/.git")[0]);
    $id = (int) ($la['lease']['id'] ?? 0);
    check('b cannot release a\'s lease', tool('b', 'chat_write', ['action' => 'release_paths', 'id' => $id])[0]);
    check('a releases', !tool('a', 'chat_write', ['action' => 'release_paths', 'id' => $id])[0]);
    check('b now gets lib', !$reserve('b', ['lib'], $repo)[0]);
    $guard = [];
    for ($i = 0; $i < 20; $i++) {
        [$s, $r, $t] = bell('b', 'GET', '/leases');
        $guard[] = $t;
        if ($s !== 200 || !isset($r['leases'])) {
            check("doorbell /leases $i", false, [$s, $r]);
        }
    }
    out(sprintf('RESULT s3 reserve p50=%.1f ms p95=%.1f ms | doorbell GET /leases (lease-guard) p50=%.1f ms p95=%.1f ms', pct($ms, .5), pct($ms, .95), pct($guard, .5), pct($guard, .95)));
}

/** S4: only the parent session gets the project room; a Codex session claims through CODEX_THREAD_ID. */
function s4(): void
{
    global $HOOKS;
    out('== s4 parent slot');
    startDoorbells();
    $pid = newProject('s4');
    $run = bin2hex(random_bytes(3));
    [$sa, $sb, $sb2] = ["sA-$run", "sB-$run", "sB2-$run"];
    claim('a', $pid, $sa);
    claim('b', $pid, $sb);
    [$s, $r] = claim('b', $pid, $sb2);
    check('a second session of b is refused the slot', $s === 409 && str_contains(json_encode($r), 'slot held'), [$s, $r]);
    $h1 = hookStart('chat-doorbell-hook.sh', 'b', $sb, ['CHAT_DOORBELL_WAIT' => '20', 'CHAT_DOORBELL_BUDGET' => '20']);
    usleep(300000);
    $h2 = hookStart('chat-doorbell-hook.sh', 'b', $sb2, ['CHAT_DOORBELL_WAIT' => '20', 'CHAT_DOORBELL_BUDGET' => '20']);
    [$rc2, $t2] = hookWait($h2, 5);
    check('the other session\'s doorbell is refused at once (409, exit 0)', $rc2 === 0 && $t2 - $h2['t'] < 2, $rc2);
    usleep(300000);
    post('a', $pid, ['b'], "PARENT-$run for the parent", $sa);
    [$rc1, , , $e1] = hookWait($h1, 10);
    check('the parent session wakes', $rc1 === 2 && delivered($e1, $run) === ['PARENT'], [$rc1, $e1]);
    hookKill($h1);
    hookKill($h2);
    check('the other session\'s inbox has no project message', (inbox('b', $sb2, true)['messages'] ?? null) === []);
    check('a post from a non-parent session is refused', !post('b', $pid, ['a'], 'from the non-parent', $sb2)[0]);

    // The session-less waiter (Task 6 review carry-over): does it supersede the orchestrator's armed hook?
    $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, ['CHAT_DOORBELL_WAIT' => '20', 'CHAT_DOORBELL_BUDGET' => '20']);
    usleep(500000);
    $u = who('b');
    $lp = proc_open(['curl', '-sS', '--max-time', '6', '-K', '-', doorbellUrl('b').'/inbox?wait=3&ring=1&ack=1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    fwrite($pp[0], 'header = "'.substr(basic($u['username'], $u['token']), 0).'"'."\n");
    fclose($pp[0]);
    [$rc] = hookWait($h, 2);
    proc_close($lp);
    hookKill($h);
    out('RESULT s4 session-less /inbox?wait superseded the orchestrator\'s armed hook: '.($rc === 0 ? 'yes (the hook got 409 and exited 0, so the session is no longer armed)' : 'no (rc '.json_encode($rc).')'));

    // A Codex session: chat-claim.sh via CODEX_THREAD_ID, told apart by its hook stdin, gets chat on its next turn.
    $thr = "codex-thr-$run";
    $env = hookEnv('c', ['CODEX_THREAD_ID' => $thr]);
    $p = proc_open(['bash', "$HOOKS/chat-claim.sh", '--project', (string) $pid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, $env);
    $o = stream_get_contents($pp[1]).stream_get_contents($pp[2]);
    check('codex: chat-claim.sh claims through CODEX_THREAD_ID', proc_close($p) === 0, $o);
    post('a', $pid, ['c'], "CODEX-$run for codex", $sa);
    $h = hookStart('chat-inbox-hook.sh', 'c', $thr, [], codexStdin($thr, 'UserPromptSubmit'));
    [$rc, , $out] = hookWait($h, 10);
    hookKill($h);
    check('codex: the next turn\'s inbox hook delivers it with the reply hint', $rc === 0 && str_contains($out, "CODEX-$run") && str_contains($out, "sender_session:\\\"$thr"), [$rc, $out]);
}

/** S5: 3 agents × 2 sessions armed, nobody posts. Counts every request that reaches Kanboard. */
function s5(): void
{
    global $W;
    $secs = (int) (getenv('S5_SECONDS') ?: 600);
    out("== s5 idle $secs s, 3 agents x 2 sessions");
    startDoorbells();
    $pid = newProject('s5');
    $run = bin2hex(random_bytes(3));
    $hooks = [];
    foreach (AGENTS as $role => [$kind]) {
        claim($role, $pid, "$role-s1-$run");
        foreach (['s1', 's2'] as $s) {
            $sid = "$role-$s-$run";
            $hooks["$role-$s"] = hookStart('chat-doorbell-hook.sh', $role, $sid, ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => (string) ($secs + 60)], $kind === 'codex' ? codexStdin($sid) : null);
        }
    }
    sleep(5); // arms, 409s and first reads land before the window
    $ended = [];
    foreach ($hooks as $k => &$h) {
        if (($rc = hookWait($h, 0)[0]) !== null) {
            $ended[] = "$k exit $rc";
        }
    }
    unset($h);
    $from = logSize();
    $ticks = fn (int $p) => array_sum(array_slice(explode(' ', substr(strrchr((string) @file_get_contents("/proc/$p/stat"), ')'), 2)), 11, 2));
    $rss = fn (int $p) => preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/$p/status"), $m) ? (int) $m[1] : 0;
    $t0 = microtime(true);
    $tick0 = array_map(fn ($r) => $ticks(doorbellPid($r)), array_combine(array_keys(AGENTS), array_keys(AGENTS)));
    $perMinute = [];
    while (($el = microtime(true) - $t0) < $secs) {
        sleep(min(10, max(1, (int) ($secs - $el))));
        $perMinute[(int) floor((microtime(true) - $t0 - 0.001) / 60)] = count(kanboardRequests($from));
    }
    $wall = microtime(true) - $t0;
    $rows = kanboardRequests($from);
    $byKey = array_count_values(array_column($rows, 'key'));
    arsort($byKey);
    foreach ($hooks as $k => $h) {
        if (!in_array($k, array_map(fn ($e) => explode(' ', $e)[0], $ended), true) && ($rc = hookWait($h, 0)[0]) !== null) {
            $ended[] = "$k exit $rc (during the window)";
        }
        hookKill($h);
    }
    $hz = (int) shell_exec('getconf CLK_TCK');
    $cpu = [];
    foreach (AGENTS as $r => $_) {
        $p = doorbellPid($r);
        $cpu[] = sprintf('%s %.2f s CPU (%.3f%%), RSS %d KB', $r, ($ticks($p) - $tick0[$r]) / $hz, 100 * ($ticks($p) - $tick0[$r]) / $hz / $wall, $rss($p));
    }
    out('  hooks that ended before or during the window: '.($ended ? implode('; ', $ended) : 'none'));
    out(sprintf('RESULT s5 window %.0f s: %d Kanboard requests = %.2f/min (%.2f/min per agent) %s', $wall, count($rows), count($rows) / ($wall / 60), count($rows) / ($wall / 60) / 3, json_encode($byKey, JSON_UNESCAPED_SLASHES)));
    out('  doorbells: '.implode('; ', $cpu));
    check('s5: no Kanboard polls while idle', $rows === [], count($rows).' requests');
    out('  cumulative Kanboard requests by minute: '.json_encode(array_values($perMinute)));
}

/** A probe child that times /healthz on a doorbell every 50 ms; returns the proc. */
function probeStart(string $role, string $file): array
{
    $u = who($role);
    $code = '$end = microtime(true) + (float) $argv[3]; $h = ["Authorization: Basic ".base64_encode(getenv("PROBE_AUTH"))];'
        .' while (microtime(true) < $end) { $c = curl_init($argv[1]."/healthz"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => ""]);'
        .' $t = microtime(true); curl_exec($c); file_put_contents($argv[2], sprintf("%.3f %.1f %d\n", $t, (microtime(true) - $t) * 1000, curl_getinfo($c, CURLINFO_RESPONSE_CODE)), FILE_APPEND); usleep(50000); }';
    $p = proc_open([PHP_BINARY, '-r', $code, doorbellUrl($role), $file, '400'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PROBE_AUTH' => $u['username'].':'.$u['token']]);
    return ['p' => $p, 'file' => $file];
}

/** Longest /healthz answer and the total time the probe saw it over 200 ms, between two instants. */
function probeStall(array $probe, float $from, float $to): string
{
    $max = 0.0;
    $slow = 0.0;
    $n = 0;
    foreach (file($probe['file'], FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        [$t, $ms] = array_map('floatval', explode(' ', $l));
        if ($t >= $from && $t <= $to) {
            $n++;
            $max = max($max, $ms);
            $slow += $ms > 200 ? $ms : 0;
        }
    }
    return sprintf('max %.0f ms, %.1f s spent in answers over 200 ms (%d probes)', $max, $slow / 1000, $n);
}

/** Posts from a child process and retries every 5 s until Kanboard takes it, as an agent retries a tool error. */
function postRetry(string $role, int $pid, string $body, ?string $session): array
{
    $code = 'require '.var_export(__FILE__, true).'; $t0 = microtime(true); $n = 0;'
        .' do { $n++; [$ok, $r] = post('.var_export($role, true).', '.$pid.', ["b"], '.var_export($body, true).', '.var_export($session, true).'); if ($ok) break; sleep(5); } while (microtime(true) - $t0 < 150);'
        .' echo json_encode(["ok" => $ok, "attempts" => $n, "after_s" => round(microtime(true) - $t0, 1)]);';
    $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SCENARIO_LIB' => '1'] + getenv());
    stream_set_blocking($pipes[1], false);
    return ['p' => $p, 'pipes' => $pipes, 'out' => ''];
}

function postDone(array &$a): ?string
{
    $a['out'] .= stream_get_contents($a['pipes'][1]);
    return proc_get_status($a['p'])['running'] ? null : $a['out'].stream_get_contents($a['pipes'][1]);
}

/**
 * S6: the board is down for S6_SECONDS (docker stop: the proxy answers 502 at once), then a shorter hung-board run
 * (docker pause: connections open and hang) to measure how long the doorbell's loop stalls on its synchronous reads.
 */
function s6(): void
{
    global $KB, $W, $BASE;
    $down = (int) (getenv('S6_SECONDS') ?: 60);
    foreach (['stopped' => $down, 'hung' => 30] as $kind => $secs) {
        out("== s6 board $kind for $secs s");
        startDoorbells();
        $pid = newProject("s6 $kind");
        $run = bin2hex(random_bytes(3));
        [$sa, $sb] = ["sA-$run", "sB-$run"];
        claim('a', $pid, $sa);
        claim('b', $pid, $sb);
        $T0 = microtime(true);
        $ev = function (string $what) use ($T0) { out(sprintf('  %6.1f s  %s', microtime(true) - $T0, $what)); };
        $env = ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => '400'];
        $hook = hookStart('chat-doorbell-hook.sh', 'b', $sb, $env);
        $probes = ['b' => probeStart('b', "$W/probe-b-$run"), 'a' => probeStart('a', "$W/probe-a-$run")];
        sleep(1);
        $wakes = [];
        $posts = ['M1' => postRetry('a', $pid, "M1-$run before the fault", $sa)];
        usleep(150000);
        run('docker '.($kind === 'stopped' ? 'stop -t 5 ' : 'pause ').escapeshellarg($KB));
        $faultStart = microtime(true);
        $ev("board $kind");
        sleep(3);
        $posts['M2'] = postRetry('a', $pid, "M2-$run from an agent during the fault", $sa);
        $posts['M3'] = postRetry('human', $pid, "M3-$run from a person during the fault", null);
        $faultEnd = $faultStart + $secs;
        $restored = null;
        $done = [];
        while (microtime(true) - $T0 < 300) {
            foreach ($posts as $k => &$p) {
                if (!isset($done[$k]) && ($o = postDone($p)) !== null) {
                    $done[$k] = json_decode(trim($o), true);
                    $ev("$k post finished: ".trim($o));
                }
            }
            unset($p);
            if ($restored === null && microtime(true) >= $faultEnd) {
                run('docker '.($kind === 'stopped' ? 'start ' : 'unpause ').escapeshellarg($KB));
                waitFor(fn () => http('GET', "$BASE/", [], null, 2)[0] > 0 && http('GET', "$BASE/", [], null, 2)[0] < 500, 60, 0.1);
                $restored = microtime(true);
                $ev('board back (HTTP answering)');
            }
            [$rc, , , $err] = hookWait($hook, 0.2);
            if ($rc !== null) {
                $ids = $rc === 2 ? delivered($err, $run) : [];
                $ev("hook exit $rc".($ids ? ' woke with '.implode(',', $ids) : ''));
                array_push($wakes, ...$ids);
                hookKill($hook);
                if ($ids) {
                    post('b', $pid, [], 'on it '.implode(',', $ids), $sb); // the agent answers, which closes the tasks
                }
                $hook = hookStart('chat-doorbell-hook.sh', 'b', $sb, $env);
            }
            if ($restored !== null && count($done) === 3 && microtime(true) - $restored > 20) {
                break;
            }
        }
        hookKill($hook);
        foreach ($probes as $p) {
            proc_terminate($p['p']);
            proc_close($p['p']);
        }
        $left = [];
        foreach ((inbox('b', $sb, true)['messages'] ?? []) as $m) {
            if (preg_match('/\b(M\d)-'.$run.'/', $m['body'], $mm)) {
                $left[] = $mm[1];
            }
        }
        $counts = array_count_values($wakes);
        ksort($counts);
        $all = array_merge(array_keys($counts), $left);
        sort($all);
        $posted = array_keys(array_filter($done, fn ($d) => $d['ok'] ?? false));
        sort($posted);
        out(sprintf('RESULT s6 %s: wakes=%s still-unread=%s posts=%s', $kind, json_encode($counts), json_encode($left), json_encode($done)));
        check("s6 $kind: every post landed once Kanboard was back", $posted === ['M1', 'M2', 'M3'], $done);
        check("s6 $kind: nothing lost, nothing duplicated", $all === $posted && max($counts ?: [0]) <= 1, [$counts, $left]);
        $end = $restored ?? microtime(true);
        out("RESULT s6 $kind loop stall while the board was down: doorbell b (armed hook, synchronous read_inbox per arm) ".probeStall($probes['b'], $faultStart, $end)
            .'; doorbell a (no waiter) '.probeStall($probes['a'], $faultStart, $end));
    }
}

/**
 * S7: the session sleeps (SIGSTOP of the hook and its curl) after the doorbell acked but before the wake.
 * 7a resumes after S7_SECONDS; 7b dies instead, and the agent recovers by paging chat_read room.
 */
function s7(): void
{
    global $HOOKS;
    $sleep = (int) (getenv('S7_SECONDS') ?: 60);
    foreach (['resumed' => 'a', 'killed' => 'b'] as $variant => $tagPrefix) {
        out("== s7$tagPrefix SIGSTOP between ack and wake, then $variant");
        startDoorbells();
        $pid = newProject("s7 $variant");
        $run = bin2hex(random_bytes(3));
        [$sa, $sb, $sc] = ["sA-$run", "sB-$run", "sC-$run"];
        claim('a', $pid, $sa);
        claim('b', $pid, $sb);
        claim('c', $pid, $sc);
        $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => '300']);
        // Stop the session only once its hook is armed on the doorbell. A fixed delay raced a slow hook start
        // (a loaded host): the doorbell then had no waiter, only peeked, and the person's ask spent its re-rings
        // before the hook armed after SIGCONT.
        if (!waitFor(fn () => hookConnected('b'), 10, 0.02)) {
            throw new RuntimeException('s7: the hook did not reach doorbell b within 10 s');
        }
        posix_kill(-$h['pid'], SIGSTOP);
        $stopped = $t0 = microtime(true);
        post('human', $pid, ['b'], "LOST-$run asked by a person", null);
        post('c', $pid, ['b'], "LOST2-$run from a worker agent", $sc);
        // Since the one-read-per-wake doorbell (Task 6), the doorbell may hold acked messages for the
        // session instead of leaving them unread on the board; either way nothing may be lost.
        $acked = waitFor(fn () => (inbox('b', $sb)['messages'] ?? null) === [], 5);
        out('RESULT s7 board inbox empty while the session slept: '.($acked ? 'yes (doorbell holds them)' : 'no (still unread on the board)'));
        if ($variant === 'resumed') {
            // The session sleeps S7_SECONDS in all, counted from the SIGSTOP. Slow posts and the 5 s check above
            // must not stretch it past the hook curl's --max-time (wait + 10 s): a curl that times out on resume
            // drops the doorbell's buffered answer, which the board already counts as read.
            usleep((int) max(0, ($stopped + $sleep - microtime(true)) * 1e6));
            posix_kill(-$h['pid'], SIGCONT);
            [$rc, $t1, , $err] = hookWait($h, 15);
            hookKill($h);
            $ids = $rc === 2 ? delivered($err, $run) : [];
            sort($ids);
            // One read per wake: if the second post rang after the doorbell answered the armed hook, it waits
            // unread on the board for the next wake. Either place counts; nothing may be lost.
            $unread = [];
            foreach ((inbox('b', $sb)['messages'] ?? []) as $m) {
                if (preg_match('/\b(LOST2?)-'.$run.'/', $m['body'], $mm)) {
                    $unread[] = $mm[1];
                }
            }
            $all = array_unique(array_merge($ids, $unread));
            sort($all);
            out(sprintf('RESULT s7a resumed after %d s: hook exit %s, %.1f s after the post, delivered %s, still unread %s', $sleep, json_encode($rc), $t1 - $t0, json_encode($ids), json_encode($unread)));
            check('s7a: the wake survives the sleep (answer buffered in the socket)', $rc === 2 && in_array('LOST', $ids, true) && $all === ['LOST', 'LOST2'], [$rc, $unread, substr($err, -300)]);
            continue;
        }
        sleep(2);
        hookKill($h); // the session died between the ack and the wake
        $h = hookStart('chat-doorbell-hook.sh', 'b', $sb, ['CHAT_DOORBELL_WAIT' => '8', 'CHAT_DOORBELL_BUDGET' => '8']);
        [$rc, , , $err] = hookWait($h, 15);
        hookKill($h);
        $redelivered = $rc === 2 ? delivered($err, $run) : [];
        sort($redelivered);
        out('RESULT s7b next doorbell after the kill: exit '.json_encode($rc).', redelivered '.json_encode($redelivered));
        // Acked-but-unwoken deliveries stay in the doorbell's memory (docs/chat-wakes.md); the gate is
        // that nothing is lost: the open task survives and chat_read room paging finds both below.
        $h = hookStart('chat-inbox-hook.sh', 'b', $sb, [], ['session_id' => $sb, 'cwd' => '/tmp/wakes', 'hook_event_name' => 'UserPromptSubmit', 'transcript_path' => '']);
        [, , $o] = hookWait($h, 10);
        hookKill($h);
        $ask = str_contains($o, "LOST-$run");
        $worker = str_contains($o, "LOST2-$run");
        // Newer chatter pushes them off the first page, so recovery has to page.
        for ($i = 0; $i < 6; $i++) {
            post('a', $pid, [], "chatter $i", $sa);
        }
        $found = [];
        $pages = 0;
        $before = null;
        do {
            $pages++;
            [$e, $r] = tool('b', 'chat_read', ['action' => 'room', 'room' => "project:$pid", 'limit' => 3] + ($before ? ['before' => $before] : []));
            foreach (($e ? [] : $r['messages']) as $m) {
                if (preg_match('/\b(LOST2?)-'.$run.'/', $m['preview'], $mm)) {
                    $found[$mm[1]] = $m['id'];
                }
            }
            $before = $r['next_before'] ?? null;
        } while (!$e && $before && count($found) < 2 && $pages < 10);
        ksort($found);
        out(sprintf('RESULT s7b killed: next prompt\'s inbox hook shows the person\'s ask %s, the worker\'s message %s; chat_read room paging found %s in %d pages of 3',
            $ask ? 'yes (open task)' : 'no', $worker ? 'yes' : 'no', json_encode(array_keys($found)), $pages));
        check('s7b: recovered by paging chat_read room', array_keys($found) === ['LOST', 'LOST2'], $found);
    }
}

/**
 * Throwaway real sessions on the same hooks: `claude -p` with only these hooks (--restricted ignores the user's
 * settings and plugins) and `codex exec` with a private CODEX_HOME. Both point at this stack's doorbells only.
 */
function real(): void
{
    global $W, $HOOKS;
    out('== real sessions');
    startDoorbells();
    $pid = newProject('real');
    $run = bin2hex(random_bytes(3));
    claim('a', $pid, "sA-$run");

    // Claude Code: the doorbell hook as an asyncRewake Stop hook, through a wrapper that timestamps it.
    $sid = sprintf('%s-%s-4%s-a%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6)));
    check('claude session claims b\'s slot', claim('b', $pid, $sid)[0] === 200);
    @mkdir("$W/claude-cwd", 0700);
    $log = "$W/claude-hook.log";
    file_put_contents("$W/claude-doorbell.sh", "#!/usr/bin/env bash\nin=\$(cat)\nprintf 'armed %s %s\\n' \"\$(date +%s.%N)\" \"\$(jq -r .session_id <<<\"\$in\")\" >> ".escapeshellarg($log)
        ."\nprintf '%s' \"\$in\" | bash ".escapeshellarg("$HOOKS/chat-doorbell-hook.sh")."\nrc=\$?\nprintf 'exit %s %s\\n' \"\$rc\" \"\$(date +%s.%N)\" >> ".escapeshellarg($log)."\nexit \$rc\n");
    chmod("$W/claude-doorbell.sh", 0700);
    file_put_contents("$W/claude-settings.json", json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => "$W/claude-doorbell.sh", 'asyncRewake' => true, 'timeout' => 150]]]]]], JSON_UNESCAPED_SLASHES));
    $cmd = ['claude', '-p', 'Reply with only the word READY. If a later message asks you for a word, reply with only that word.', '--session-id', $sid,
        '--restricted', '--strict-mcp-config', '--settings', "$W/claude-settings.json", '--no-session-persistence', '--output-format', 'stream-json', '--verbose'];
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$W/claude.out", 'w'], 2 => ['file', "$W/claude.err", 'w']], $pipes, "$W/claude-cwd",
        hookEnv('b', ['CHAT_DOORBELL_WAIT' => '55', 'CHAT_DOORBELL_BUDGET' => '120']) + ['CLAUDE_CONFIG_DIR' => getenv('CLAUDE_CONFIG_DIR') ?: getenv('HOME').'/.claude']);
    $armed = waitFor(fn () => str_contains((string) @file_get_contents($log), 'armed') || !proc_get_status($p)['running'], 120, 0.2)
        && str_contains((string) @file_get_contents($log), 'armed');
    if (!$armed && str_contains((string) @file_get_contents("$W/claude.out"), 'Failed to authenticate')) {
        // A host-managed login (e.g. the desktop app's) does not carry over to a standalone `claude -p`.
        out('SKIP real claude: `claude -p` could not authenticate in this environment; s1 drives the same hook through the harness');
        $armed = null;
    }
    $armed === null || check('claude -p ran the doorbell Stop hook with its session', $armed && str_contains((string) file_get_contents($log), $sid), @file_get_contents("$W/claude.err"));
    if ($armed) {
        usleep(1500000);
        $t0 = microtime(true);
        post('a', $pid, ['b'], "WAKE-$run: reply with only the word PONG$run", "sA-$run");
        $fired = waitFor(fn () => preg_match('/^exit 2 /m', (string) @file_get_contents($log)) === 1, 20, 0.005);
        preg_match('/^exit (\d+) ([\d.]+)/m', (string) file_get_contents($log), $m);
        $alive = proc_get_status($p)['running'];
        $replied = waitFor(fn () => str_contains((string) @file_get_contents("$W/claude.out"), "PONG$run") && preg_match('/"type":"result".*"type":"result"/s', (string) file_get_contents("$W/claude.out")), 120, 0.5);
        $first = ($m[2] ?? 0) ? ((float) $m[2] - $t0) * 1000 : NAN;
        out(sprintf('RESULT real claude: doorbell hook exit %s %.0f ms after the post; claude -p still running at the wake: %s; second turn answered PONG: %s',
            $m[1] ?? 'none', $first, $alive ? 'yes' : 'no', $replied ? 'yes' : 'no'));
        check('real claude: asyncRewake woke the session and it answered', $fired && $replied, substr((string) @file_get_contents("$W/claude.out"), -600));
    }
    if (proc_get_status($p)['running']) {
        proc_terminate($p);
    }
    proc_close($p);

    // Codex: no idle wake (Codex hooks run at turn boundaries), so the message is posted first and the next turn's
    // UserPromptSubmit inbox hook delivers it. A SessionStart hook claims the slot with the thread's session_id.
    $home = "$W/codex-home";
    @mkdir($home, 0700);
    $codexAuth = (getenv('CODEX_HOME') ?: getenv('HOME').'/.codex').'/auth.json';
    @symlink($codexAuth, "$home/auth.json"); // a link, not a copy: the credential stays where it is
    $clog = "$W/codex-hook.log";
    $u = who('c');
    file_put_contents("$W/codex-claim.sh", "#!/usr/bin/env bash\nin=\$(cat)\ns=\$(jq -r .session_id <<<\"\$in\")\nprintf 'claim %s %s\\n' \"\$(date +%s.%N)\" \"\$s\" >> ".escapeshellarg($clog)
        ."\ncurl -sS --max-time 10 -K <(printf 'header = \"Authorization: Basic %s\"\\n' \"\$(printf '%s:%s' \"\$KB_USER\" \"\$KB_KEY\" | base64 -w0)\") -H 'content-type: application/json'"
        ." -d \"\$(jq -nc --arg s \"\$s\" '{session:\$s}')\" ".escapeshellarg(doorbellUrl('c')."/projects/$pid/parent")." >> ".escapeshellarg($clog)." 2>&1\necho >> ".escapeshellarg($clog)."\nexit 0\n");
    file_put_contents("$W/codex-inbox.sh", "#!/usr/bin/env bash\nin=\$(cat)\nprintf 'inbox-start %s\\n' \"\$(date +%s.%N)\" >> ".escapeshellarg($clog)
        ."\nprintf '%s' \"\$in\" | bash ".escapeshellarg("$HOOKS/chat-inbox-hook.sh")."\nrc=\$?\nprintf 'inbox-exit %s %s\\n' \"\$rc\" \"\$(date +%s.%N)\" >> ".escapeshellarg($clog)."\nexit \$rc\n");
    chmod("$W/codex-claim.sh", 0700);
    chmod("$W/codex-inbox.sh", 0700);
    file_put_contents("$home/config.toml", "[[hooks.SessionStart]]\n\n[[hooks.SessionStart.hooks]]\ntype = \"command\"\ncommand = '$W/codex-claim.sh'\ntimeout = 30\n\n"
        ."[[hooks.UserPromptSubmit]]\n\n[[hooks.UserPromptSubmit.hooks]]\ntype = \"command\"\ncommand = '$W/codex-inbox.sh'\ntimeout = 30\n");
    @mkdir("$W/codex-cwd", 0700);
    $t0 = microtime(true);
    post('a', $pid, ['c'], "CODEXMSG-$run: reply with only the word PONG$run", "sA-$run");
    $p = proc_open(['codex', 'exec', '--skip-git-repo-check', '--ephemeral', '--dangerously-bypass-hook-trust', '-s', 'read-only', '-C', "$W/codex-cwd",
        'If the conversation context contains a chat message asking you for a word, reply with only that word; otherwise reply NONE.'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$W/codex.out", 'w'], 2 => ['file', "$W/codex.err", 'w']], $pipes, "$W/codex-cwd",
        hookEnv('c') + ['CODEX_HOME' => $home]);
    $end = microtime(true) + 240;
    while (proc_get_status($p)['running'] && microtime(true) < $end) {
        usleep(200000);
    }
    if (proc_get_status($p)['running']) {
        proc_terminate($p);
    }
    $rc = proc_close($p);
    $hl = (string) @file_get_contents($clog);
    preg_match('/^inbox-exit (\d+) ([\d.]+)/m', $hl, $m);
    $outText = (string) @file_get_contents("$W/codex.out");
    $errText = (string) @file_get_contents("$W/codex.err");
    if (preg_match('/model.{0,40}(not (found|supported|available)|does not exist)/i', $errText)) {
        out('STOP real codex reported a model error (not retried with another model): '.substr($errText, -400));
    }
    out(sprintf('RESULT real codex: exit %d; SessionStart claim ran: %s; inbox hook exit %s, %.1f s after the post (codex start-up included); answer has PONG: %s',
        $rc, str_contains($hl, 'claim ') ? 'yes' : 'no', $m[1] ?? 'none', ($m[2] ?? 0) ? (float) $m[2] - $t0 : NAN, str_contains($outText, "PONG$run") ? 'yes' : 'no'));
    check('real codex: the next turn received the chat message', str_contains($outText, "PONG$run"), substr($outText.$errText, -800));
    @unlink("$home/auth.json");
}

// ---------------------------------------------------------------- main

if (getenv('SCENARIO_LIB')) {
    return; // loaded by a child process for its helpers
}
$cmd = $argv[1] ?? 'all';
$scenarios = ['s1', 's2', 's3', 's4', 's5', 's6', 's7'];
try {
    match (true) {
        $cmd === 'up' => $ATTACH ? throw new RuntimeException('SCENARIO_ATTACH is set: use attach') : up(),
        $cmd === 'attach' => attach(),
        $cmd === 'down' => down(),
        in_array($cmd, [...$scenarios, 'real'], true) => $C !== null ? $cmd() : throw new RuntimeException("no stack at $W: run `up` first"),
        $cmd === 'all' => (function () use ($scenarios, $ATTACH) {
            $ATTACH ? attach() : up();
            try {
                foreach ($scenarios as $s) {
                    $s();
                }
            } finally {
                down();
            }
        })(),
        default => throw new RuntimeException("unknown command $cmd"),
    };
} catch (Throwable $e) {
    out('ERROR '.$e->getMessage());
    exit(1);
}
out($FAIL ? "$FAIL FAILED" : 'ALL PASS');
exit($FAIL ? 1 : 0);
