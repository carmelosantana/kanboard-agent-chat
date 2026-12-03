<?php

declare(strict_types=1);

const EMPTY_INBOX = ['messages' => [], 'reminders' => [], 'open' => []];
// The tests run the doorbell with an 8 MiB answer budget, so the byte limits are reachable.
const ANSWER_BYTES = 8 << 20;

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
    if ($path === '/agentchat/orchestrator' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        file_put_contents("$dir/log", json_encode(['orchestrator', $user])."\n", FILE_APPEND);
        if (is_file("$dir/$user-orchestrator-offline")) {
            http_response_code(503);
            return;
        }
        echo json_encode(['session' => @file_get_contents("$dir/$user-selected") ?: null]);
        return;
    }
    if ($path === '/agentchat/skills' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $payload = json_decode(file_get_contents('php://input'), true);
        file_put_contents("$dir/log", json_encode(['skills', $user, $payload])."\n", FILE_APPEND);
        echo '{"ok":true}';
        return;
    }
    if ($path === '/realtime/ticket') {
        if ($user === 'bob') {
            usleep(1100000);
        }
        $ticket = $user.'-'.bin2hex(random_bytes(8));
        file_put_contents("$dir/log", json_encode(['ticket', $user, $ticket])."\n", FILE_APPEND);
        echo json_encode(['ticket' => $ticket, 'topics' => []]);
        return;
    }
    $params = json_decode(file_get_contents('php://input'), true)['params'];
    $args = $params['arguments'];
    $record = static fn () => file_put_contents("$dir/log", json_encode([$params['name'], $user, $args, microtime(true)])."\n", FILE_APPEND);
    if ($params['name'] === 'read_inbox') {
        if (is_file("$dir/$user-delay")) {
            touch("$dir/$user-read-started");
            usleep(500000);
        }
        if (@unlink("$dir/$user-fail")) {
            $record();
            http_response_code(503);
            return;
        }
        if ($args['ack'] && is_file("$dir/$user-ack")) {
            rename("$dir/$user-ack", "$dir/$user-inbox");
        }
    }
    $data = match ($params['name']) {
        // Like the board, a moved parent slot hides its project's messages from the old session.
        'read_inbox' => is_file("$dir/$user-slot") && file_get_contents("$dir/$user-slot") !== ($args['session'] ?? '')
            ? EMPTY_INBOX : json_decode((string) @file_get_contents("$dir/$user-inbox"), true) ?? EMPTY_INBOX,
        'chat_read' => ['leases' => []],
        'chat_write' => ['parent' => ['session' => $args['session']], 'primary' => $user],
    };
    if ($params['name'] === 'read_inbox') {
        $boardTime = time() - (is_file("$dir/$user-skew") ? 10 : 0);
        foreach ($data['open'] as $task) {
            if (($task['next_ring_at'] ?? PHP_INT_MAX) <= $boardTime) {
                $data['reminders'][] = $task + ['rerings' => 1];
            }
        }
        if ($data['reminders'] !== []) {
            $data['open'] = [];
        }
    }
    $hidden = is_file("$dir/$user-slot") && file_get_contents("$dir/$user-slot") !== ($args['session'] ?? '');
    if ($params['name'] === 'read_inbox' && $args['ack'] && !$hidden && !is_file("$dir/$user-skew")) {
        @unlink("$dir/$user-inbox");
    }
    $record();
    echo json_encode(['result' => ['isError' => false, 'content' => [['type' => 'text', 'text' => json_encode($data)]]]]);
    return;
}

if (PHP_SAPI === 'cli' && isset($argv[1]) && $argv[1] === 'clock-fixture') {
    [, , $dir, $board, $hub, $address] = $argv;
    foreach (['CurlLoop', 'Kanboard', 'EventStream', 'Skills', 'WakeGuard', 'Doorbell'] as $class) {
        require __DIR__."/../lib/$class.php";
    }
    $curl = new AgentChat\Doorbell\CurlLoop();
    $api = new AgentChat\Doorbell\Kanboard("http://$board", auth('alice'), $curl, (int) getenv('DOORBELL_ANSWER_BYTES'));
    $events = new AgentChat\Doorbell\EventStream($api, "http://$hub/v1/events", $curl);
    $clock = static fn (): float => hrtime(true) / 1e9 + (int) file_get_contents("$dir/clock-offset");
    $parentClock = static fn (): int => (int) file_get_contents("$dir/parent-time");
    $doorbell = new AgentChat\Doorbell\Doorbell($api, $events, $curl, auth('alice'), "$dir/alice-state/orchestrator", 'alice', $clock, $parentClock,
        (int) getenv('DOORBELL_ANSWER_BYTES'));
    $doorbell->serve(stream_socket_server("tcp://$address"));
}

function tempDirectory(): string
{
    $dir = sys_get_temp_dir().'/doorbell-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    return $dir;
}

function request(string $address, string $path, ?string $auth = null, array|string|null $body = null)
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

function startHook(string $dir, string $url, string $session, array &$processes, ?string $cfg = null)
{
    $hooks = getenv('DOORBELL_TEST_HOOKS') ?: getenv('HOME').'/MCP/kanboard-mcp/chat/hooks';
    $log = "$dir/hook-".count($processes);
    $process = proc_open(['bash', "$hooks/chat-doorbell-hook.sh"], [0 => ['pipe', 'r'], 1 => ['file', "$log.out", 'w'], 2 => ['file', "$log.err", 'w']], $pipes, null, [
        'PATH' => getenv('PATH'), 'HOME' => $dir, 'CHAT_URL' => "http://$url", 'KB_USER' => 'alice',
        'KB_KEY' => 'alice-token', 'KB_EP' => "http://$url/jsonrpc.php",
        'CHAT_DOORBELL_WAIT' => '2', 'CHAT_DOORBELL_BUDGET' => '2',
    ] + ($cfg === null ? [] : ['CLAUDE_CONFIG_DIR' => $cfg]));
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

function countReads(string $dir, string $user): int
{
    return count(inboxReadTimes($dir, $user));
}

function inboxReadTimes(string $dir, string $user): array
{
    return array_column(boardCalls($dir, $user, 'read_inbox'), 3);
}

function boardCalls(string $dir, string $user, string $name): array
{
    $calls = array_map(static fn (string $line): array => json_decode($line, true), file("$dir/log"));
    return array_values(array_filter($calls, static fn (array $call): bool => $call[0] === $name && $call[1] === $user));
}

function awaitReads(string $dir, string $user, int $before, int $expected, float $timeout = 1): void
{
    $end = microtime(true) + $timeout;
    do {
        if (countReads($dir, $user) >= $before + $expected) {
            return;
        }
        usleep(1000);
    } while (microtime(true) < $end);
    throw new RuntimeException("expected $expected new inbox reads for $user");
}

function stillWaiting($socket, string $description): void
{
    $read = [$socket];
    $write = $except = null;
    check(stream_select($read, $write, $except, 0, 50000) === 0, $description);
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
        $deadline = microtime(true) + 1;
        while (!str_contains(file_get_contents("$dir/board.err"), 'started') && microtime(true) < $deadline) {
            usleep(1000);
        }
        check(str_contains(file_get_contents("$dir/board.err"), 'started'), 'fake board started');
        $localPort = explode(':', $port())[1];
        file_put_contents("$dir/clock-offset", '0');
        file_put_contents("$dir/parent-time", (string) time());
        foreach (['alice' => '127.0.0.1', 'bob' => '127.0.0.2'] as $user => $host) {
            mkdir("$dir/$user-state");
            $addresses[$user] = "$host:$localPort";
            file_put_contents("$dir/$user", "$user-token\n");
            chmod("$dir/$user", 0600);
            if ($user === 'bob') {
                file_put_contents("$dir/$user-state/orchestrator", 'old-parent');
                touch("$dir/$user-state/orchestrator", time() - 3601);
            }
            $command = $user === 'alice'
                ? [PHP_BINARY, __FILE__, 'clock-fixture', $dir, $board, $hubUrl, $addresses[$user]]
                : [PHP_BINARY, $entry];
            $processes[] = proc_open($command, [2 => ['file', "$dir/$user.err", 'w']], $pipes, null, [
                'HOME' => $dir,
                'STATE_DIRECTORY' => "$dir/$user-state", 'DOORBELL_AGENT' => $user, 'DOORBELL_TOKEN_FILE' => "$dir/$user", 'DOORBELL_KANBOARD' => "http://$board",
                'DOORBELL_STREAM_URL' => "http://$hubUrl/v1/events", 'DOORBELL_HOST' => $host, 'DOORBELL_PORT' => $localPort,
                'DOORBELL_ANSWER_BYTES' => (string) ANSWER_BYTES,
            ]);
            $streams[$user] = sseClient($hub, $user);
            $doorbells[$user] = $processes[array_key_last($processes)];
        }

        $alice = $addresses['alice'];
        check(count(boardCalls($dir, 'alice', 'orchestrator')) === 1, 'doorbell fetched the board orchestrator at startup');
        $invalidClaim = answer(request($alice, '/orchestrator', auth('alice'), 'parent'), 400);
        check($invalidClaim === ['error' => 'expected a JSON object'], 'scalar claim is rejected before reading session fields');
        check(file_get_contents("$dir/alice.err") === '', 'scalar claim emitted no PHP diagnostics');
        answer(request($alice, '/healthz'), 401);
        answer(request($alice, '/inbox?session=parent', auth('bob')), 401);
        answer(request($addresses['bob'], '/inbox?session=parent', auth('alice')), 401);
        answer(request($alice, '/healthz', auth('alice')), 200);
        answer(request($alice, '/inbox?session=unclaimed', auth('alice')), 200);
        answer(request($addresses['bob'], '/inbox?session=unclaimed', auth('bob')), 200);
        $claim = answer(request($alice, '/projects/1/parent', auth('alice'), ['session' => 'parent']), 200);
        check($claim['parent']['session'] === 'parent', 'project claim returned the parent');
        check(answer(request($alice, '/leases', auth('alice')), 200) === ['leases' => []], 'lease hook response');
        answer(request($alice, '/inbox', auth('alice')), 200);
        answer(request($alice, '/inbox?session=worker&title=Build&cwd=%2Ftmp&cfg=%2Ftmp', auth('alice')), 409);
        hookResult(startHook($dir, $alice, 'worker', $processes), 0, 1);

        $before = countReads($dir, 'alice');
        $old = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        awaitReads($dir, 'alice', $before, 1);
        $before = countReads($dir, 'alice');
        fwrite($streams['alice'], ": connected\n\n");
        awaitReads($dir, 'alice', $before, 1);
        $before = countReads($dir, 'alice');
        answer(request($alice, '/inbox?wait=1&ring=1&ack=1', auth('alice')), 400);
        stillWaiting($old, 'session-less wait leaves the parent armed');
        for ($i = 0; $i < 10; ++$i) {
            $next = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
            answer($old, 409);
            $old = $next;
        }
        $olderHook = startHook($dir, $alice, 'parent', $processes);
        answer($old, 409);
        $hook = startHook($dir, $alice, 'parent', $processes);
        hookResult($olderHook, 0, 1);
        check(countReads($dir, 'alice') === $before, 'ten idle re-arms made no Kanboard reads');
        $message = ['id' => 1, 'room' => 'project:1', 'from' => 'worker', 'to' => ['alice'], 'body' => 'wake up test', 'ring' => true];
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$message]] + EMPTY_INBOX));
        $logBefore = count(file("$dir/log"));
        $sent = microtime(true);
        event($streams['alice'], 'epoch-1', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        $stderr = hookResult($hook, 2, 0.2);
        $afterHint = array_values(array_filter(array_map(static fn (string $line): array => json_decode($line, true),
            array_slice(file("$dir/log"), $logBefore)), static fn (array $call): bool => $call[1] === 'alice'));
        check(($afterHint[0][0] ?? null) === 'read_inbox', 'a wake reads the inbox before the board selection');
        printf("  local SSE-to-hook wake %.1f ms\n", (microtime(true) - $sent) * 1000);
        check(str_contains($stderr, 'wake up test') && str_contains($stderr, 'room:"project:1"') && str_contains($stderr, 'sender_session:"parent"'), 'wake text and reply hint');

        check(countReads($dir, 'alice') === $before + 1, 'one Kanboard read for the wake');
        check(!is_file("$dir/alice-inbox"), 'the wake read also acknowledged the inbox');
        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($waiter, 'waiter armed for chatter and reconnect');
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [array_replace($message, ['id' => 2, 'ring' => false, 'body' => 'fyi only'])]] + EMPTY_INBOX));
        $before = countReads($dir, 'alice');
        event($streams['alice'], 'epoch-2', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        awaitReads($dir, 'alice', $before, 1);
        stillWaiting($waiter, 'plain chatter did not wake on a live hint');

        stream_socket_shutdown($streams['alice'], STREAM_SHUT_RDWR);
        fclose($streams['alice']);
        $stream = sseClient($hub, 'alice', 'epoch-2');
        $before = countReads($dir, 'alice');
        $beforeSync = count(boardCalls($dir, 'alice', 'orchestrator'));
        event($stream, 'epoch-3', 'reset');
        awaitReads($dir, 'alice', $before, 1);
        usleep(500000);
        check(countReads($dir, 'alice') === $before + 1, 'one authenticated recovery read and no idle polling');
        check(count(boardCalls($dir, 'alice', 'orchestrator')) === $beforeSync + 1, 'reconnect refreshed the board selection once');
        stillWaiting($waiter, 'plain chatter did not wake on reconnect');
        fclose($waiter);
        $inbox = answer(request($alice, '/inbox?ack=1&session=parent', auth('alice')), 200);
        check($inbox['messages'][0]['body'] === 'fyi only', 'ordinary chatter remains for the inbox hook');

        $pending = array_replace($message, ['id' => 3, 'body' => 'already waiting']);
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$pending]] + EMPTY_INBOX));
        file_put_contents("$dir/clock-offset", '1801');
        $beforeSync = count(boardCalls($dir, 'alice', 'orchestrator'));
        touch("$dir/alice-delay");
        $slowWaiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        $deadline = microtime(true) + 1;
        while (!is_file("$dir/alice-read-started") && microtime(true) < $deadline) {
            usleep(1000);
        }
        check(is_file("$dir/alice-read-started"), 'the slow read is in flight');
        $started = microtime(true);
        answer(request($alice, '/healthz', auth('alice')), 200);
        $elapsed = (microtime(true) - $started) * 1000;
        check($elapsed < 200, sprintf('healthz took %.1f ms during a board read', $elapsed));
        printf("  healthz during a slow board read %.1f ms\n", $elapsed);
        $inbox = answer($slowWaiter, 200);
        unlink("$dir/alice-delay");
        check($inbox['messages'] === [$pending], 'arm delivers a pending ring even with a slow board and no hint');
        check(count(boardCalls($dir, 'alice', 'orchestrator')) === $beforeSync + 1, 'safety read refreshed the board selection');

        $before = countReads($dir, 'bob');
        $bob = $addresses['bob'];
        answer(request($bob, '/projects/1/parent', auth('bob'), ['session' => 'parent']), 200);
        answer(request($bob, '/inbox?session=old-parent', auth('bob')), 409);
        $waiter = request($bob, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('bob'));
        awaitReads($dir, 'bob', $before, 1);
        $queued = array_replace($message, ['to' => ['bob']]);
        file_put_contents("$dir/bob-inbox", json_encode(['messages' => [$queued]] + EMPTY_INBOX));
        fwrite($streams['bob'], ": connected\n\n");
        check(answer($waiter, 200)['messages'] === [$queued], 'first stream connection recovers a queued ring without a rang hint');

        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($waiter, 'waiter armed before the failed read');
        $retry = array_replace($message, ['id' => 4, 'body' => 'retry after 503']);
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$retry]] + EMPTY_INBOX));
        touch("$dir/alice-fail");
        event($stream, 'epoch-4', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        answer($waiter, 503);
        $inbox = answer(request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice')), 200);
        check($inbox['messages'] === [$retry], 'hook retry delivers the pending ring without another hint');

        $lead = array_replace($message, ['id' => 5, 'from' => 'alice']);
        $chatter = array_replace($message, ['id' => 6, 'body' => 'acked chatter', 'ring' => false]);
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$lead]] + EMPTY_INBOX));
        $before = countReads($dir, 'alice');
        event($stream, 'epoch-5', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        awaitReads($dir, 'alice', $before, 1);
        file_put_contents("$dir/alice-ack", json_encode(['messages' => [$chatter]] + EMPTY_INBOX));
        $inbox = answer(request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice')), 200);
        check($inbox['messages'] === [$chatter], 'surface acked messages when the ack batch contains no eligible ring');
        $open = ['message_id' => 5, 'room' => 'project:1', 'from' => 'alice', 'body' => 'pending reminder'];
        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($waiter, 'waiter armed before the skew test');
        touch("$dir/alice-skew");
        file_put_contents("$dir/alice-inbox", json_encode(['open' => [$open + ['next_ring_at' => time() - 1]]] + EMPTY_INBOX));
        $before = countReads($dir, 'alice');
        event($stream, 'epoch-6', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        awaitReads($dir, 'alice', $before, 2);
        answer(request($alice, '/inbox?session=parent', auth('alice')), 200);
        awaitReads($dir, 'alice', $before, 4, 2);
        stillWaiting($waiter, 'skewed board has no reminder due');
        $times = inboxReadTimes($dir, 'alice');
        check($times[$before + 3] - $times[$before + 1] >= 1, 'an explicit inbox read did not bypass reminder backoff');
        fclose($waiter);
        unlink("$dir/alice-skew");

        $due = time() + 2;
        file_put_contents("$dir/alice-inbox", json_encode(['open' => [$open + ['next_ring_at' => $due]]] + EMPTY_INBOX));
        $before = countReads($dir, 'alice');
        event($stream, 'epoch-7', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        awaitReads($dir, 'alice', $before, 1);
        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($waiter, 'reminder did not wake early');
        check(countReads($dir, 'alice') === $before + 1, 'arming before the due time made no read');
        stream_set_timeout($waiter, 4);
        $inbox = answer($waiter, 200);
        check(($inbox['reminders'][0]['message_id'] ?? null) === 5 && time() >= $due, 'reminder woke at its due time');
        check(countReads($dir, 'alice') === $before + 2, 'the due reminder used one board read');
        check(answer(request($alice, '/inbox?wait=1&ring=1&session=parent', auth('alice')), 200)['timeout'], 'idle waiter times out');

        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($waiter, 'waiter armed before deferred chatter');
        foreach ([1000, 1110] as $batch => $firstId) {
            $chatter = array_map(static fn (int $id): array => array_replace($message, [
                'id' => $id, 'body' => "update $id", 'ring' => false,
            ]), range($firstId, $firstId + 109));
            file_put_contents("$dir/alice-inbox", json_encode(['messages' => $chatter] + EMPTY_INBOX));
            $before = countReads($dir, 'alice');
            event($stream, 'epoch-'.(8 + $batch), 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
            awaitReads($dir, 'alice', $before, 1);
            stillWaiting($waiter, 'acked chatter did not wake');
        }
        $inbox = answer(request($alice, '/inbox?ack=1&session=parent', auth('alice')), 200);
        check(array_column($inbox['messages'], 'id') === range(1000, 1219), 'deferred acknowledged messages are all kept');
        check(!str_contains(file_get_contents("$dir/alice.err"), 'deferred messages'), 'nothing deferred is dropped');
        fclose($waiter);
        $before = countReads($dir, 'alice');
        $old = request($alice, '/inbox?wait=5&ring=1&ack=1&session=parent', auth('alice'));
        stillWaiting($old, 'old orchestrator was armed before the selection changed');
        file_put_contents("$dir/alice-selected", 'new-parent');
        file_put_contents("$dir/alice-slot", 'new-parent');
        $switchMessage = array_replace($message, ['id' => 1300, 'body' => 'wake the new parent']);
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$switchMessage]] + EMPTY_INBOX));
        event($stream, 'epoch-10', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        answer($old, 409);
        awaitReads($dir, 'alice', $before, 1);
        $afterSwitch = boardCalls($dir, 'alice', 'read_inbox');
        check(count($afterSwitch) === $before + 1 && $afterSwitch[$before][2] === ['session' => 'parent', 'ack' => true],
            'the hint read the armed session once, then the new selection superseded it');
        check(is_file("$dir/alice-inbox"), 'the old session acknowledged nothing of the new parent\'s');
        unlink("$dir/alice-slot");
        answer(request($alice, '/orchestrator', auth('alice'), ['session' => 'parent']), 409);
        answer(request($alice, '/inbox?session=parent', auth('alice')), 409);
        file_put_contents("$dir/parent-time", (string) ((int) file_get_contents("$dir/parent-time") + 120));
        $stderr = hookResult(startHook($dir, $alice, 'new-parent', $processes), 2, 0.3);
        check(str_contains($stderr, 'wake the new parent'), 'new orchestrator hook got the wake');

        touch("$dir/alice-orchestrator-offline");
        $waiter = request($alice, '/inbox?wait=5&ring=1&ack=1&session=new-parent', auth('alice'));
        stillWaiting($waiter, 'cached orchestrator can arm');
        $before = countReads($dir, 'alice');
        $outageMessage = array_replace($message, ['id' => 1301, 'body' => 'wake using the cache']);
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$outageMessage]] + EMPTY_INBOX));
        event($stream, 'epoch-11', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        check(answer($waiter, 200)['messages'] === [$outageMessage], 'failed lookup falls back to the cached session');
        check(countReads($dir, 'alice') === $before + 1, 'failed lookup still uses one inbox read');

        unlink("$dir/alice-orchestrator-offline");
        testLostAnswer($dir, $alice, $stream, $message);
        testWaiterGeneration($dir, $alice, $stream, $message);
        testSessionSwitchKeepsAnswer($dir, $alice, $stream, $message);
        testSlotFlood($alice);
        testOneAcknowledgingRead($dir, $alice, $message);
        testHeldBackpressure($dir, $alice, $message);
        testQueueNotices($dir, $alice, $stream, $processes);
        testBoardParentExpiry($dir, $alice, $stream, $message);
        unlink("$dir/alice-selected");
        $before = countReads($dir, 'alice');
        event($stream, 'epoch-16', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
        awaitReads($dir, 'alice', $before, 1);
        answer(request($alice, '/orchestrator', auth('alice'), ['session' => 'parent']), 200);
        testHookSkills($dir, $alice, $processes);
        checkIdleAtCapacity($alice, $doorbells['alice']);
    } finally {
        foreach (array_reverse($processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach (glob("$dir/*-state") as $stateDir) {
            @unlink("$stateDir/orchestrator");
            rmdir($stateDir);
        }
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}

function testLostAnswer(string $dir, string $alice, $stream, array $message): void
{
    $url = '/inbox?wait=5&ring=1&ack=1&session=new-parent';
    $hint = ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1'];
    // A hook whose curl gave up while the session slept closes with the answer unread.
    $lost = array_replace($message, ['id' => 1400, 'body' => 'answer the sleeper missed']);
    $waiter = request($alice, $url, auth('alice'));
    stillWaiting($waiter, 'waiter armed before the lost answer');
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$lost]] + EMPTY_INBOX));
    $before = countReads($dir, 'alice');
    event($stream, 'epoch-201', 'rang', $hint);
    awaitReads($dir, 'alice', $before, 1);
    $read = [$waiter];
    $write = $except = null;
    check(stream_select($read, $write, $except, 1) === 1, 'the doorbell answered the armed waiter');
    usleep(50000);
    fclose($waiter);
    usleep(50000);
    $inbox = answer(request($alice, $url, auth('alice')), 200);
    check(array_column($inbox['messages'], 'body') === ['answer the sleeper missed'], 'the next arm gets the answer its client never read');
    check(countReads($dir, 'alice') === $before + 1, 'the redelivery made no board read');

    // A plain acknowledging read that is reset unread is held the same way.
    $plain = array_replace($message, ['id' => 1402, 'body' => 'plain read lost']);
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$plain]] + EMPTY_INBOX));
    $reader = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
    $read = [$reader];
    check(stream_select($read, $write, $except, 2) === 1, 'the plain read was answered');
    usleep(50000);
    fclose($reader);
    usleep(50000);
    $inbox = answer(request($alice, $url, auth('alice')), 200);
    check(array_column($inbox['messages'], 'body') === ['plain read lost'], 'a reset plain read is redelivered on the next arm');

    // The board acknowledges up to 200 messages per project, so a session with two projects can get more.
    $many = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'body' => "batch $id"]), range(2000, 2249));
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => $many] + EMPTY_INBOX));
    $reader = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
    $read = [$reader];
    check(stream_select($read, $write, $except, 2) === 1, 'the 250-message read was answered');
    usleep(50000);
    fclose($reader);
    usleep(50000);
    $inbox = answer(request($alice, $url, auth('alice')), 200);
    check(count($inbox['messages']) === 250, 'a returned answer is never truncated');

    // A client that stops draining a large answer: the write times out and the answer is kept.
    $big = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'from' => 'bulk', 'body' => str_repeat('x', 40000)." $id"]), range(1500, 1649));
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => $big] + EMPTY_INBOX));
    // A 4 KB receive window: the doorbell cannot finish the write, so its 5 s write timeout fires.
    [$host, $port] = explode(':', $alice);
    $stalled = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    socket_set_option($stalled, SOL_SOCKET, SO_RCVBUF, 4096);
    check(socket_connect($stalled, $host, (int) $port), 'stalled client connected');
    socket_write($stalled, "GET $url HTTP/1.1\r\nHost: $alice\r\nAuthorization: ".auth('alice')."\r\nContent-Length: 0\r\n\r\n");
    usleep(100000);
    event($stream, 'epoch-203', 'rang', $hint);
    usleep(6500000);
    socket_close($stalled);
    $socket = request($alice, $url, auth('alice'));
    stream_set_timeout($socket, 10);
    $started = microtime(true);
    $inbox = answer($socket, 200);
    check(microtime(true) - $started < 5, 'a held answer ends at EOF, so a client reading to the end does not wait');
    check(count($inbox['messages']) === 150, 'an answer whose write timed out is redelivered whole');

    // Two unread answers for one session merge, but the session keeps at most the answer budget: the newest items.
    $lostReads = static function (int $first) use ($alice, $dir, $message): void {
        $batch = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'body' => str_repeat('y', 50000)." $id"]), range($first, $first + 99));
        file_put_contents("$dir/alice-inbox", json_encode(['messages' => $batch] + EMPTY_INBOX));
        $reader = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
        $read = [$reader];
        $write = $except = null;
        check(stream_select($read, $write, $except, 5) === 1, 'the large plain read was answered');
        usleep(100000);
        fclose($reader);
        usleep(100000);
    };
    $lostReads(3000);
    $lostReads(3100);
    // What is kept comes back in parts of at most one budget each.
    $kept = [];
    for ($part = 0; $part < 3; $part++) {
        $socket = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
        stream_set_timeout($socket, 10);
        $kept = array_merge($kept, array_column(answer($socket, 200)['messages'], 'id'));
    }
    sort($kept);
    check($kept === range(3000, 3199), 'every acknowledged item comes back once, in parts of at most one budget');

    // A peek larger than the budget is refused, not buffered: the board marked nothing read.
    $huge = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'body' => str_repeat('z', 100000)." $id"]), range(4000, 4099));
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => $huge] + EMPTY_INBOX));
    $socket = request($alice, '/inbox?session=new-parent', auth('alice'));
    stream_set_timeout($socket, 10);
    answer($socket, 503);
    check(str_contains(file_get_contents("$dir/alice.err"), 'Kanboard response over the answer budget'), 'an oversized Kanboard response is logged');
    // An acknowledging read is received whole however large, since the board has already marked it read.
    $socket = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
    stream_set_timeout($socket, 10);
    $got = array_column(answer($socket, 200)['messages'], 'id');
    unlink("$dir/alice-inbox");
    for ($i = 0; $i < 4; $i++) {
        $socket = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
        stream_set_timeout($socket, 10);
        $got = array_merge($got, array_column(answer($socket, 200)['messages'], 'id'));
    }
    sort($got);
    check($got === range(4000, 4099), 'an oversized acknowledged response loses nothing');

    // A hook that read its answer gets it once.
    $read = array_replace($message, ['id' => 1401, 'body' => 'answer read in time']);
    $waiter = request($alice, $url, auth('alice'));
    stillWaiting($waiter, 'waiter armed before the read answer');
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$read]] + EMPTY_INBOX));
    event($stream, 'epoch-202', 'rang', $hint);
    check(array_column(answer($waiter, 200)['messages'], 'body') === ['answer read in time'], 'the waiter read its answer');
    usleep(50000);
    $waiter = request($alice, $url, auth('alice'));
    stillWaiting($waiter, 'a read answer is not delivered again');
    fclose($waiter);
}

function testWaiterGeneration(string $dir, string $alice, $stream, array $message): void
{
    // An acknowledging read started for one waiter must not answer a newer peek-only waiter.
    $acked = array_replace($message, ['id' => 5000, 'from' => 'generation', 'body' => 'acked for the first waiter']);
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$acked]] + EMPTY_INBOX));
    @unlink("$dir/alice-read-started");
    touch("$dir/alice-delay");
    $first = request($alice, '/inbox?wait=5&ring=1&ack=1&session=new-parent', auth('alice'));
    stillWaiting($first, 'first waiter armed');
    event($stream, 'epoch-301', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
    $deadline = microtime(true) + 1;
    while (!is_file("$dir/alice-read-started") && microtime(true) < $deadline) {
        usleep(1000);
    }
    check(is_file("$dir/alice-read-started"), 'the first waiter\'s acknowledging read is in flight');
    $peek = request($alice, '/inbox?wait=2&ring=1&session=new-parent', auth('alice'));
    answer($first, 409);
    stream_set_timeout($peek, 4);
    $seen = answer($peek, 200);
    unlink("$dir/alice-delay");
    check(!in_array('acked for the first waiter', array_column($seen['messages'], 'body'), true),
        'a peek-only waiter does not receive a batch acknowledged for an earlier waiter');
    $inbox = answer(request($alice, '/inbox?ack=1&session=new-parent', auth('alice')), 200);
    check(in_array('acked for the first waiter', array_column($inbox['messages'], 'body'), true),
        'the acknowledged batch goes to the next acknowledging read');
}

function testSessionSwitchKeepsAnswer(string $dir, string $alice, $stream, array $message): void
{
    // A wake read in flight when another session takes over keeps its whole acknowledged batch for the old session.
    $batch = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'from' => 'switch', 'body' => "switch $id", 'ring' => false]), range(6000, 6249));
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => $batch] + EMPTY_INBOX));
    @unlink("$dir/alice-read-started");
    touch("$dir/alice-delay");
    $old = request($alice, '/inbox?wait=5&ack=1&session=new-parent', auth('alice'));
    stillWaiting($old, 'the old session is armed');
    event($stream, 'epoch-401', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
    $deadline = microtime(true) + 1;
    while (!is_file("$dir/alice-read-started") && microtime(true) < $deadline) {
        usleep(1000);
    }
    check(is_file("$dir/alice-read-started"), 'the old session\'s read is in flight');
    $parentTime = (int) file_get_contents("$dir/parent-time");
    file_put_contents("$dir/parent-time", (string) ($parentTime + 3601));
    $other = request($alice, '/inbox?wait=1&ack=1&session=switch-other', auth('alice'));
    answer($old, 409);
    stream_set_timeout($other, 4);
    answer($other, 200);
    unlink("$dir/alice-delay");
    file_put_contents("$dir/parent-time", (string) ($parentTime + 7202));
    $inbox = answer(request($alice, '/inbox?wait=1&ack=1&session=new-parent', auth('alice')), 200);
    check(count($inbox['messages']) === 250, 'the old session gets its whole batch back, got '.count($inbox['messages']));
}

function testOneAcknowledgingRead(string $dir, string $alice, array $message): void
{
    // Only one acknowledging board read runs per session; a second one at the same time is told to retry.
    $once = array_replace($message, ['id' => 7000, 'from' => 'concurrent', 'body' => 'read once']);
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$once]] + EMPTY_INBOX));
    @unlink("$dir/alice-read-started");
    touch("$dir/alice-delay");
    $first = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
    $deadline = microtime(true) + 1;
    while (!is_file("$dir/alice-read-started") && microtime(true) < $deadline) {
        usleep(1000);
    }
    $second = answer(request($alice, '/inbox?ack=1&session=new-parent', auth('alice')), 503);
    unlink("$dir/alice-delay");
    check(($second['error'] ?? '') === 'another inbox read is in progress', 'the concurrent read is refused with a retryable error');
    stream_set_timeout($first, 4);
    check(array_column(answer($first, 200)['messages'], 'body') === ['read once'], 'the first read gets the message');
}

function testHeldBackpressure(string $dir, string $alice, array $message): void
{
    // Answers still held on open sockets count against the session: with a full budget held and
    // nothing else kept, an acknowledging read is told to retry and the board is not read.
    $big = array_map(static fn (int $id): array => array_replace($message, ['id' => $id, 'from' => 'held', 'body' => str_repeat('h', 100000)." $id"]), range(8000, 8099));
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => $big] + EMPTY_INBOX));
    $open = [];
    for ($i = 0; $i < 2; $i++) {
        $socket = request($alice, '/inbox?ack=1&session=new-parent', auth('alice'));
        stream_set_timeout($socket, 10);
        check(str_starts_with((string) stream_get_contents($socket), 'HTTP/1.1 200 '), 'a held part is answered');
        $open[] = $socket; // read but not closed: the doorbell still holds it
    }
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [array_replace($message, ['id' => 8100, 'from' => 'held', 'body' => 'after the held parts'])]] + EMPTY_INBOX));
    $reads = substr_count(file_get_contents("$dir/log"), '"read_inbox"');
    $refused = answer(request($alice, '/inbox?ack=1&session=new-parent', auth('alice')), 503);
    check(substr_count(file_get_contents("$dir/log"), '"read_inbox"') === $reads, 'a full held budget stops the board read');
    check(str_contains($refused['error'] ?? '', 'retry'), 'the refused read says to retry');
    array_map('fclose', $open);
    usleep(100000);
    check(array_column(answer(request($alice, '/inbox?ack=1&session=new-parent', auth('alice')), 200)['messages'], 'body') === ['after the held parts'],
        'once the held answers are read, the next read reaches the board');
}

function testSlotFlood(string $alice): void
{
    // Idle connections that never send a request cannot keep an authenticated hook out.
    $flood = [];
    for ($i = 0; $i < 70; $i++) {
        $socket = @stream_socket_client("tcp://$alice", $errno, $error, 0.2);
        if (is_resource($socket)) {
            $flood[] = $socket;
        }
    }
    usleep(100000);
    $started = microtime(true);
    $socket = request($alice, '/healthz', auth('alice'));
    stream_set_timeout($socket, 4);
    answer($socket, 200);
    check(microtime(true) - $started < 1, sprintf('a hook got in past 70 idle connections in %.1f s', microtime(true) - $started));
    foreach ($flood as $socket) {
        fclose($socket);
    }
}

function testQueueNotices(string $dir, string $alice, $stream, array &$processes): void
{
    $url = '/inbox?session=new-parent';
    $notice = '1 older post not shown — read_room project:1';
    $hook = startHook($dir, $alice, 'new-parent', $processes);
    usleep(50000);
    file_put_contents("$dir/alice-inbox", json_encode(['notice' => [$notice]] + EMPTY_INBOX));
    event($stream, 'epoch-101', 'rang', ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1']);
    check(substr_count(hookResult($hook, 2, 1), $notice) === 1, 'a notice alone wakes the hook and is printed once');
    check(hookResult(startHook($dir, $alice, 'new-parent', $processes), 0, 3) === '', 'the next hook is silent');

    file_put_contents("$dir/alice-inbox", json_encode(['notice' => [$notice]] + EMPTY_INBOX));
    touch("$dir/alice-delay");
    @unlink("$dir/alice-read-started");
    $request = request($alice, $url.'&ack=1', auth('alice'));
    $deadline = microtime(true) + 1;
    while (!is_file("$dir/alice-read-started") && microtime(true) < $deadline) {
        usleep(1000);
    }
    check(is_file("$dir/alice-read-started"), 'acknowledging read started');
    fclose($request);
    unlink("$dir/alice-delay");
    $peek = answer(request($alice, $url, auth('alice')), 200);
    check($peek['notice'] === [$notice] && $peek['messages'] === [], 'a peek preserves the deferred notice without printing it');
    $delivery = answer(request($alice, $url.'&ack=1', auth('alice')), 200);
    check($delivery['notice'] === [$notice] && array_column($delivery['messages'], 'body') === [$notice],
        'the next explicit acknowledging read prints the deferred notice');
    $later = answer(request($alice, $url.'&ack=1', auth('alice')), 200);
    check($later['notice'] === [] && $later['messages'] === [], 'an acknowledged deferred notice is cleared');
}

function testBoardParentExpiry(string $dir, string $address, $stream, array $message): void
{
    $armedAt = (int) file_get_contents("$dir/parent-time");
    file_put_contents("$dir/parent-time", (string) ($armedAt + 3599));
    $before = countReads($dir, 'alice');
    $hint = ['type' => 'rang', 'user_id' => 1, 'room' => 'project:1'];
    event($stream, 'epoch-12', 'rang', $hint);
    awaitReads($dir, 'alice', $before, 1);
    answer(request($address, '/inbox?wait=5&session=replacement', auth('alice')), 409);
    answer(request($address, '/orchestrator', auth('alice'), ['session' => 'replacement']), 409);

    file_put_contents("$dir/parent-time", (string) ($armedAt + 3601));
    $before = countReads($dir, 'alice');
    $replacement = request($address, '/inbox?wait=5&ring=1&ack=1&session=replacement', auth('alice'));
    stillWaiting($replacement, 'replacement armed after the board selection went stale');
    awaitReads($dir, 'alice', $before, 1);
    answer(request($address, '/inbox?session=new-parent', auth('alice')), 409);
    answer(request($address, '/orchestrator', auth('alice'), ['session' => 'new-parent']), 409);
    $delivery = array_replace($message, ['id' => 1302, 'body' => 'wake the local replacement']);
    file_put_contents("$dir/alice-inbox", json_encode(['messages' => [$delivery]] + EMPTY_INBOX));
    event($stream, 'epoch-13', 'rang', $hint);
    check(answer($replacement, 200)['messages'] === [$delivery], 'an unchanged board selection preserves the local replacement');
    $reads = boardCalls($dir, 'alice', 'read_inbox');
    check(end($reads)[2] === ['session' => 'replacement', 'ack' => true], 'the hint acknowledges for the replacement');

    file_put_contents("$dir/alice-selected", 'board-again');
    $before = countReads($dir, 'alice');
    event($stream, 'epoch-14', 'rang', $hint);
    awaitReads($dir, 'alice', $before, 1);
    answer(request($address, '/inbox?session=replacement', auth('alice')), 409);
    answer(request($address, '/inbox?session=board-again', auth('alice')), 200);
    file_put_contents("$dir/parent-time", (string) ($armedAt + 7202));
    answer(request($address, '/orchestrator', auth('alice'), ['session' => 'local-claim']), 200);
    $before = countReads($dir, 'alice');
    event($stream, 'epoch-15', 'rang', $hint);
    awaitReads($dir, 'alice', $before, 1);
    answer(request($address, '/inbox?session=board-again', auth('alice')), 409);
}

function testCachedOrchestrator(): void
{
    $dir = tempDirectory();
    $offlineBoard = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    $boardUrl = 'http://'.stream_socket_get_name($offlineBoard, false);
    file_put_contents("$dir/token", "alice-token\n");
    chmod("$dir/token", 0600);
    try {
        $cases = [
            'board selection with an old mtime' => ["\nparent", 'parent', time() - 3601],
            'legacy local claim' => ['parent', 'parent', time()],
            'local replacement for a stale board selection' => [
                "\n\n".json_encode(['board' => 'old-parent', 'local' => 'parent']), 'parent', time(),
            ],
        ];
        foreach ($cases as $name => [$cache, $session, $mtime]) {
            file_put_contents("$dir/orchestrator", $cache);
            touch("$dir/orchestrator", $mtime);
            $listener = stream_socket_server('tcp://127.0.0.1:0');
            $address = stream_socket_get_name($listener, false);
            fclose($listener);
            $process = proc_open([PHP_BINARY, dirname(__DIR__).'/doorbell.php'], [2 => ['file', "$dir/error", 'w']], $pipes, null, [
                'DOORBELL_AGENT' => 'alice', 'DOORBELL_TOKEN_FILE' => "$dir/token", 'STATE_DIRECTORY' => $dir,
                'DOORBELL_KANBOARD' => $boardUrl, 'DOORBELL_PORT' => explode(':', $address)[1],
            ]);
            check(is_resource($process), "$name: start doorbell process");
            try {
                $deadline = microtime(true) + 1;
                do {
                    $ready = @stream_socket_client("tcp://$address", $errno, $error, 0.01);
                    if (is_resource($ready)) {
                        fclose($ready);
                        break;
                    }
                    usleep(1000);
                } while (microtime(true) < $deadline);
                check($ready !== false, "$name: doorbell started with the board unavailable");
                answer(request($address, '/inbox?wait=1&session=worker', auth('alice')), 409);
                answer(request($address, '/orchestrator', auth('alice'), ['session' => $session]), 200);
            } finally {
                proc_terminate($process);
                proc_close($process);
            }
        }
    } finally {
        fclose($offlineBoard);
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}

function testHookSkills(string $dir, string $address, array &$processes): void
{
    $cfg = "$dir/skills-config";
    $plugin = "$cfg/plugins/cache/market/demo";
    $fixtures = [
        "$cfg/skills/local/SKILL.md" => "---\nname: my-skill\n---\n",
        "$plugin/0.1.9/skills/old/SKILL.md" => "---\nname: old\n---\n",
        "$plugin/0.1.10/skills/new/SKILL.md" => "---\nname: new\n---\n",
        "$dir/outside/SKILL.md" => "---\nname: outside\n---\n",
    ];
    try {
        foreach ($fixtures as $path => $contents) {
            mkdir(dirname($path), 0700, true);
            file_put_contents($path, $contents);
        }
        symlink("$dir/outside", "$cfg/skills/outside");
        $oldHook = startHook($dir, $address, 'parent', $processes, $cfg);
        $deadline = microtime(true) + 1;
        while (boardCalls($dir, 'alice', 'skills') === [] && microtime(true) < $deadline) {
            usleep(1000);
        }
        $newHook = startHook($dir, $address, 'parent', $processes, $cfg);
        hookResult($oldHook, 0, 1);
        hookResult($newHook, 0, 3);
        check(boardCalls($dir, 'alice', 'skills') === [
            ['skills', 'alice', ['skills' => ['demo:new', 'my-skill']]],
        ], 'hooks report the installed skill names exactly once');
    } finally {
        @unlink("$cfg/skills/outside");
        foreach (array_keys($fixtures) as $path) {
            unlink($path);
            for ($folder = dirname($path); $folder !== $dir && @rmdir($folder); $folder = dirname($folder)) {
            }
        }
    }
}

function checkIdleAtCapacity(string $address, $process): void
{
    $stat = '/proc/'.proc_get_status($process)['pid'].'/stat';
    if (!is_readable($stat)) {
        return;
    }
    $ticks = static function () use ($stat): int {
        $fields = explode(' ', substr(strrchr(file_get_contents($stat), ')'), 2));
        return (int) $fields[11] + (int) $fields[12];
    };
    $sockets = [];
    try {
        // Fill all 64 slots and leave an additional connection waiting in the accept queue.
        for ($i = 0; $i < 65; ++$i) {
            $socket = stream_socket_client("tcp://$address", $errno, $error, 1);
            check(is_resource($socket), "open idle client $i: $error");
            $sockets[] = $socket;
            if (count($sockets) % 16 === 0) {
                usleep(35000);
            }
        }
        usleep(100000);
        $before = $ticks();
        usleep(400000);
        $used = $ticks() - $before;
        check($used < 20, "full doorbell busy-loops ($used CPU ticks in 400 ms)");
        printf("  full listener used %d CPU ticks in 400 ms\n", $used);
    } finally {
        foreach ($sockets as $socket) {
            fclose($socket);
        }
    }
    answer(request($address, '/healthz', auth('alice')), 200);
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
            chmod($tokenFile, 0600);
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

function testUnsafeConfig(): void
{
    $dir = tempDirectory();
    $entry = dirname(__DIR__).'/doorbell.php';
    $installer = dirname(__DIR__).'/install.sh';
    $token = "$dir/token";
    file_put_contents($token, 'agent-secret');
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $port = explode(':', stream_socket_get_name($listener, false))[1];
    $defaults = [
        'DOORBELL_AGENT' => 'alice', 'DOORBELL_TOKEN_FILE' => $token, 'DOORBELL_PORT' => $port,
        'DOORBELL_KANBOARD' => 'http://127.0.0.2:8196', 'DOORBELL_STREAM_URL' => 'https://hub.example.test/v1/events',
    ];
    try {
        foreach ([
            ['board cleartext', ['DOORBELL_KANBOARD' => 'http://board.example.test']],
            ['stream cleartext', ['DOORBELL_STREAM_URL' => 'http://hub.example.test/v1/events']],
            ['group-readable token', []],
            ['group-writable token', []],
            ['world-readable token', []],
        ] as [$name, $overrides]) {
            chmod($token, match ($name) {
                'group-readable token' => 0640,
                'group-writable token' => 0620,
                'world-readable token' => 0604,
                default => 0600,
            });
            $config = $overrides + $defaults;
            $process = proc_open([PHP_BINARY, $entry], [2 => ['file', "$dir/error", 'w']], $pipes, null, $config);
            try {
                $error = hookResult([$process, "$dir/error"], 1, 0.4);
                check(!str_contains($error, 'cannot listen'), 'rejected only because the fixture occupied the port');
            } catch (RuntimeException $error) {
                throw new RuntimeException("$name accepted by the doorbell: ".$error->getMessage(), previous: $error);
            } finally {
                proc_terminate($process);
                proc_close($process);
            }

            if ($name !== 'stream cleartext') {
                $process = proc_open([$installer, 'alice', $token, $config['DOORBELL_KANBOARD']],
                    [1 => ['file', "$dir/unit", 'w'], 2 => ['file', "$dir/error", 'w']], $pipes, null,
                    ['PATH' => getenv('PATH'), 'HOME' => $dir, 'XDG_CONFIG_HOME' => $dir]);
                check(proc_close($process) === 2, "$name accepted by the installer");
                check(!is_dir("$dir/systemd"), 'rejected install wrote no unit');
            }
        }
    } finally {
        fclose($listener);
        foreach (glob("$dir/systemd/user/*.service") as $unit) {
            unlink($unit);
        }
        @rmdir("$dir/systemd/user");
        @rmdir("$dir/systemd");
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}
