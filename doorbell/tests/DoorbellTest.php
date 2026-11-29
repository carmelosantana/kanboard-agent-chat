<?php

declare(strict_types=1);

const EMPTY_INBOX = ['messages' => [], 'reminders' => [], 'open' => []];

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function auth(string $user): string
{
    return 'Basic '.base64_encode("$user:$user-token");
}

if (PHP_SAPI === 'cli-server') {
    $dir = getenv('TEST_DIR');
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $user = array_search($authorization, ['alice' => auth('alice'), 'bob' => auth('bob')], true);
    $path = $_SERVER['REQUEST_URI'];
    if (!$user) {
        http_response_code(401);
        return;
    }
    header('Content-Type: application/json');
    if ($path === '/realtime/ticket') {
        $ticket = $user.'-'.bin2hex(random_bytes(8));
        file_put_contents("$dir/log", json_encode(['ticket', $user, $ticket])."\n", FILE_APPEND);
        echo json_encode(['ticket' => $ticket, 'topics' => []]);
        return;
    }
    $params = json_decode(file_get_contents('php://input'), true)['params'];
    $args = $params['arguments'];
    file_put_contents("$dir/log", json_encode([$params['name'], $user, $args])."\n", FILE_APPEND);
    $data = match ($params['name']) {
        'read_inbox' => json_decode((string) @file_get_contents("$dir/$user-inbox"), true) ?? EMPTY_INBOX,
        'chat_read' => ['leases' => []],
        'chat_write' => ['parent' => ['session' => $args['session']], 'primary' => $user],
    };
    if ($params['name'] === 'read_inbox' && $args['ack']) {
        unlink("$dir/$user-inbox");
    }
    echo json_encode(['result' => ['isError' => false, 'content' => [['type' => 'text', 'text' => json_encode($data)]]]]);
    return;
}

function tempDirectory(): string
{
    $dir = sys_get_temp_dir().'/doorbell-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    return $dir;
}

function request(string $address, string $path, ?string $auth = null, ?array $body = null)
{
    $socket = stream_socket_client("tcp://$address", $errno, $error, 0.2);
    check(is_resource($socket), "connect to $address: $error");
    stream_set_timeout($socket, 2);
    $headers = $auth === null ? '' : "Authorization: $auth\r\n";
    $method = $body === null ? 'GET' : 'POST';
    $json = $body === null ? '' : json_encode($body);
    fwrite($socket, "$method $path HTTP/1.1\r\nHost: $address\r\n".$headers.'Content-Length: '.strlen($json)."\r\n\r\n".$json);
    return $socket;
}

function answer($socket, int $expected): array
{
    $response = stream_get_contents($socket);
    fclose($socket);
    check(str_starts_with($response, "HTTP/1.1 $expected "), "expected HTTP $expected, received ".substr($response, 0, 100));
    return json_decode(explode("\r\n\r\n", $response, 2)[1], true, flags: JSON_THROW_ON_ERROR);
}

function sseClient($listener, string $ticketPrefix, ?string $after = null)
{
    $socket = stream_socket_accept($listener, 3);
    check(is_resource($socket), 'doorbell opened an SSE connection');
    stream_set_timeout($socket, 2);
    $request = fgets($socket);
    parse_str((string) parse_url(explode(' ', $request)[1], PHP_URL_QUERY), $params);
    check(str_starts_with($params['ticket'], $ticketPrefix.'-'), "ticket minted for $ticketPrefix");
    $headers = stream_get_line($socket, 8192, "\r\n\r\n");
    check(!str_contains(strtolower($headers), 'authorization:'), 'agent token stays on the board');
    check(($params['after'] ?? null) === $after, 'SSE resumes with the last complete event ID');
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
    return $socket;
}

function event($socket, string $id, string $type, array $data = []): void
{
    $json = json_encode(['id' => $id, 'type' => $type, 'data' => $data]);
    fwrite($socket, "id: $id\r\nevent: $type\r\ndata: $json\r\n\r\n");
}

function startHook(string $dir, string $url, string $session, array &$processes)
{
    $hooks = getenv('DOORBELL_TEST_HOOKS') ?: getenv('HOME').'/MCP/kanboard-mcp/chat/hooks';
    $log = "$dir/hook-".count($processes);
    $process = proc_open(['bash', "$hooks/chat-doorbell-hook.sh"], [0 => ['pipe', 'r'], 1 => ['file', "$log.out", 'w'], 2 => ['file', "$log.err", 'w']], $pipes, null, [
        'PATH' => getenv('PATH'), 'HOME' => $dir, 'CHAT_URL' => "http://$url", 'KB_USER' => 'alice',
        'KB_KEY' => 'alice-token', 'KB_EP' => "http://$url/jsonrpc.php",
        'CHAT_DOORBELL_WAIT' => '2', 'CHAT_DOORBELL_BUDGET' => '2',
    ]);
    $processes[] = $process;
    fwrite($pipes[0], json_encode(['session_id' => $session, 'cwd' => $dir]));
    fclose($pipes[0]);
    return [$process, "$log.err"];
}

function hookResult(array $hook, int $expected, float $seconds): string
{
    [$process, $log] = $hook;
    $end = microtime(true) + $seconds;
    do {
        $state = proc_get_status($process);
        if (!$state['running']) {
            check($state['exitcode'] === $expected, "expected hook exit $expected, got {$state['exitcode']}");
            return file_get_contents($log);
        }
        usleep(1000);
    } while (microtime(true) < $end);
    throw new RuntimeException("hook did not exit within {$seconds}s");
}

function testDoorbell(): void
{
    $entry = dirname(__DIR__).'/doorbell.php';
    check(is_file($entry), 'doorbell.php is missing');
    $dir = tempDirectory();
    $processes = [];
    try {
        $port = static function (): string {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            return $address;
        };
        $board = $port();
        $hub = stream_socket_server('tcp://127.0.0.1:0');
        $hubUrl = stream_socket_get_name($hub, false);
        $processes[] = proc_open([PHP_BINARY, '-S', $board, __FILE__], [2 => ['file', "$dir/board.err", 'w']], $pipes, null, ['TEST_DIR' => $dir]);
        $localPort = explode(':', $port())[1];
        foreach (['alice' => '127.0.0.1', 'bob' => '127.0.0.2'] as $user => $host) {
            $addresses[$user] = "$host:$localPort";
            file_put_contents("$dir/$user", "$user-token\n");
            $processes[] = proc_open([PHP_BINARY, $entry], [2 => ['file', "$dir/$user.err", 'w']], $pipes, null, [
                'DOORBELL_AGENT' => $user, 'DOORBELL_TOKEN_FILE' => "$dir/$user", 'DOORBELL_KANBOARD' => "http://$board",
                'DOORBELL_STREAM_URL' => "http://$hubUrl/v1/events", 'DOORBELL_HOST' => $host, 'DOORBELL_PORT' => $localPort,
            ]);
            $streams[$user] = sseClient($hub, $user);
        }

        $alice = $addresses['alice'];
        answer(request($alice, '/healthz'), 401);
        answer(request($alice, '/inbox?session=parent', auth('bob')), 401);
        answer(request($addresses['bob'], '/inbox?session=parent', auth('alice')), 401);
        answer(request($alice, '/healthz', auth('alice')), 200);
        $claim = answer(request($alice, '/projects/1/parent', auth('alice'), ['session' => 'parent']), 200);
        check($claim['parent']['session'] === 'parent', 'project claim returned the parent');
        check(answer(request($alice, '/leases', auth('alice')), 200) === ['leases' => []], 'lease hook response');
        answer(request($alice, '/inbox?session=worker&title=Build&cwd=%2Ftmp&cfg=%2Ftmp', auth('alice')), 409);
        hookResult(startHook($dir, $alice, 'worker', $processes), 0, 1);

        $old = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        $olderHook = startHook($dir, $alice, 'parent', $processes);
        answer($old, 409);
        $hook = startHook($dir, $alice, 'parent', $processes);
        hookResult($olderHook, 0, 1);
        $message = ['id' => 1, 'room' => 'project:1', 'from' => 'worker', 'to' => ['alice'], 'body' => 'wake up test', 'ring' => true];
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$message]] + EMPTY_INBOX));
        $sent = microtime(true);
        event($streams['alice'], 'epoch-1', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        $stderr = hookResult($hook, 2, 0.2);
        printf("  local SSE-to-hook wake %.1f ms\n", (microtime(true) - $sent) * 1000);
        check(str_contains($stderr, 'wake up test') && str_contains($stderr, 'room:"project:1"') && str_contains($stderr, 'sender_session:"parent"'), 'wake text and reply hint');

        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [array_replace($message, ['id' => 2, 'ring' => false, 'body' => 'fyi only'])]] + EMPTY_INBOX));
        $before = count(file("$dir/log"));
        event($streams['alice'], 'epoch-1', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        stream_socket_shutdown($streams["alice"], STREAM_SHUT_RDWR);
        fclose($streams['alice']);
        $stream = sseClient($hub, 'alice', 'epoch-1');
        event($stream, 'epoch-2', 'reset');
        usleep(2300000);
        $calls = array_map(static fn (string $line): array => json_decode($line, true), array_slice(file("$dir/log"), $before));
        $reads = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'read_inbox'));
        check($reads === [['read_inbox', 'alice', ['session' => 'parent', 'ack' => false]]], 'one authenticated recovery read with no idle polling or duplicate read');
        $read = [$waiter];
        $write = $except = null;
        check(stream_select($read, $write, $except, 0) === 0, 'plain chatter did not wake the hook');
        fclose($waiter);
        $inbox = answer(request($alice, '/inbox?ack=1&session=parent', auth('alice')), 200);
        check($inbox['messages'][0]['body'] === 'fyi only', 'ordinary chatter remains for the inbox hook');
        answer(request($alice, '/inbox?wait=1&ring=1&session=parent', auth('alice')), 200);
    } finally {
        foreach (array_reverse($processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}

function testInstall(): void
{
    $installer = dirname(__DIR__).'/install.sh';
    check(is_executable($installer), 'install.sh is missing or not executable');
    $dir = tempDirectory();
    try {
        foreach (['alice' => '127.0.0.1', 'bob' => '127.0.0.2'] as $agent => $host) {
            $tokenFile = "$dir/$agent-token";
            file_put_contents($tokenFile, "$agent-secret");
            $process = proc_open([$installer, $agent, $tokenFile, 'http://127.0.0.1:8196', $host], [], $pipes, null, [
                'PATH' => getenv('PATH'), 'HOME' => $dir, 'XDG_CONFIG_HOME' => $dir,
            ]);
            check(proc_close($process) === 0, "install $agent");
            $unit = file_get_contents("$dir/systemd/user/agentchat-doorbell@$agent.service");
            check(str_contains($unit, "DOORBELL_TOKEN_FILE=$tokenFile") && str_contains($unit, "DOORBELL_HOST=$host"), 'unit uses its own token file and loopback address');
            check(!str_contains($unit, "$agent-secret"), 'unit contains only the token path');
            unlink("$dir/systemd/user/agentchat-doorbell@$agent.service");
            unlink($tokenFile);
        }
    } finally {
        @rmdir("$dir/systemd/user");
        @rmdir("$dir/systemd");
        @rmdir($dir);
    }
}
