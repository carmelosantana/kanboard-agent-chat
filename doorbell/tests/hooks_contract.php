<?php

declare(strict_types=1);

/*
 * Start the disposable local stack with php doorbell/tests/scenarios.php up first.
 * Use the same SCENARIO_WORK and SCENARIO_PORT here. This test starts its own
 * PHP doorbell on 127.0.0.1:4177 and uses the stack's fixture credentials.
 * After the test, stop the stack with php doorbell/tests/scenarios.php down.
 */
putenv('SCENARIO_LIB=1');
require __DIR__.'/scenarios.php';

const CONTRACT_URL = 'http://127.0.0.1:4177';

function expectContract(string $name, bool $ok, mixed $detail = ''): void
{
    if (!check($name, $ok, $detail)) {
        throw new RuntimeException("Hook contract failed: $name");
    }
}

function contractHook(string $name, array $input = [], array $extra = [], array $args = []): array
{
    global $HOOKS, $scratch, $BASE;
    $user = who('b');
    $env = $extra + [
        'PATH' => getenv('PATH'), 'HOME' => $scratch, 'CHAT_URL' => CONTRACT_URL,
        'KB_EP' => "$BASE/jsonrpc.php", 'KB_USER' => $user['username'], 'KB_KEY' => $user['token'],
        'CHAT_DOORBELL_WAIT' => '25', 'CHAT_DOORBELL_BUDGET' => '30',
    ];
    $process = proc_open(['setsid', 'bash', "$HOOKS/$name", ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $scratch, $env);
    fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return ['p' => $process, 'pid' => proc_get_status($process)['pid'], 'pipes' => $pipes, 'out' => '', 'err' => ''];
}

function contractResult(array $hook, float $timeout = 5): array
{
    try {
        [$code, , $out, $err] = hookWait($hook, $timeout);
        return [$code, $out, $err];
    } finally {
        hookKill($hook);
    }
}

function expectQuiet(string $name, array $result): void
{
    expectContract($name, $result === [0, '', ''], $result);
}

function contractRequest(string $method, string $path, ?array $body = null): array
{
    $user = who('b');
    [$status, $reply] = http($method, CONTRACT_URL.$path, [
        basic($user['username'], $user['token']), 'Content-Type: application/json',
    ], $body === null ? null : json_encode($body), 2);
    return [$status, json_decode($reply, true) ?? $reply];
}

function contractTool(string $role, string $name, array $args): array
{
    [$error, $result] = tool($role, $name, $args);
    if ($error || !is_array($result)) {
        throw new RuntimeException("$name failed: ".json_encode($result));
    }
    return $result;
}

umask(0077);
$scratch = sys_get_temp_dir().'/agentchat-hook-contract-'.bin2hex(random_bytes(6));
$doorbell = null;
$polls = [];
$project = null;
$lease = null;
$exit = 0;
try {
    if (!isset($C['users']['b']['token']) || !is_file("$W/logs/access.log")) {
        throw new RuntimeException("No disposable scenario stack at $W. Run php doorbell/tests/scenarios.php up first.");
    }
    if (!mkdir($scratch, 0700)) {
        throw new RuntimeException('Could not create hook contract scratch directory');
    }
    foreach (['chat-inbox-hook.sh', 'chat-stop-hook.sh', 'chat-doorbell-hook.sh', 'chat-claim.sh', 'lease-guard.sh'] as $hook) {
        if (!is_readable("$HOOKS/$hook")) {
            throw new RuntimeException("Cannot read $HOOKS/$hook");
        }
    }
    $user = who('b');
    $sender = who('human')['username'];
    $session = 'contract-'.basename($scratch);
    $other = 'side-session';
    $offset = logSize();
    file_put_contents("$scratch/token", $user['token']."\n");
    $doorbell = proc_open([PHP_BINARY, dirname(__DIR__).'/doorbell.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$scratch/doorbell.log", 'a'], 2 => ['file', "$scratch/doorbell.log", 'a']],
        $pipes, null, [
            'DOORBELL_AGENT' => $user['username'], 'DOORBELL_TOKEN_FILE' => "$scratch/token",
            'DOORBELL_KANBOARD' => $BASE, 'STATE_DIRECTORY' => $scratch,
        ]);
    $ticket = 'POST /realtime/ticket 200 '.$user['username'];
    if (!waitFor(fn () => proc_get_status($doorbell)['running'] && contractRequest('GET', '/healthz')[0] === 200
        && in_array($ticket, array_column(kanboardRequests($offset), 'key'), true), 8, 0.05)) {
        throw new RuntimeException('Contract doorbell unavailable: '.trim(file_get_contents("$scratch/doorbell.log")));
    }

    $project = newProject('hook contract');
    $room = "project:$project";
    $claimEnv = ['CHAT_SESSION_ID' => $session];
    $claim = contractResult(contractHook('chat-claim.sh', extra: $claimEnv));
    expectContract('claim prints the orchestrator and exits 0',
        $claim[0] === 0 && (json_decode($claim[1], true)['orchestrator']['session'] ?? null) === $session && $claim[2] === '', $claim);
    $claimArgs = ['--project', (string) $project];
    $claim = contractResult(contractHook('chat-claim.sh', extra: $claimEnv, args: $claimArgs));
    expectContract('project claim prints the parent and exits 0',
        $claim[0] === 0 && (json_decode($claim[1], true)['parent']['session'] ?? null) === $session && $claim[2] === '', $claim);
    $conflict = contractResult(contractHook('chat-claim.sh', extra: ['CHAT_SESSION_ID' => $other], args: $claimArgs));
    expectContract('a second project claim prints the slot conflict and exits 1',
        $conflict[0] === 1 && str_starts_with(json_decode($conflict[1], true)['error'] ?? '', 'slot held') && $conflict[2] === '', $conflict);

    $prompt = ['session_id' => $session, 'hook_event_name' => 'UserPromptSubmit'];
    $stop = ['session_id' => $session, 'hook_event_name' => 'Stop'];
    $ask = ['room' => $room, 'to' => [$user['username']]];
    $replyHint = "reply: send_message room:\"$room\" to:[\"$sender\"] sender_session:\"$session\"";
    contractTool('human', 'send_message', $ask + ['body' => 'please run the gates']);

    [$status, $body] = contractRequest('GET', "/inbox?ack=1&session=$other");
    expectContract('a non-orchestrator inbox is HTTP 409', $status === 409, [$status, $body]);
    foreach (['chat-inbox-hook.sh' => $prompt, 'chat-stop-hook.sh' => $stop, 'chat-doorbell-hook.sh' => $stop] as $hook => $input) {
        expectQuiet("$hook stays silent for the non-orchestrator",
            contractResult(contractHook($hook, ['session_id' => $other] + $input)));
    }

    $received = contractResult(contractHook('chat-inbox-hook.sh', $prompt));
    $output = json_decode($received[1], true)['hookSpecificOutput'] ?? [];
    $context = $output['additionalContext'] ?? '';
    expectContract('prompt inbox injects the unread message and room reply guidance',
        $received[0] === 0 && $received[2] === '' && ($output['hookEventName'] ?? null) === 'UserPromptSubmit'
        && str_contains($context, 'unread message(s)') && str_contains($context, "[$room] $sender")
        && str_contains($context, "please run the gates — $replyHint")
        && str_contains($context, "Don't send ACK, thanks or no-reply-needed messages. If you must post something that needs no answer, pass task:false."), $received);
    $again = contractResult(contractHook('chat-inbox-hook.sh', $prompt));
    $context = json_decode($again[1], true)['hookSpecificOutput']['additionalContext'] ?? '';
    expectContract('the second inbox has the open task and no unread message',
        $again[0] === 0 && $again[2] === '' && !str_contains($context, 'unread')
        && str_contains($context, 'open tasks awaiting your reply') && str_contains($context, 'please run the gates'), $again);
    contractTool('b', 'send_message', ['room' => $room, 'body' => 'gates complete', 'sender_session' => $session]);

    $chatterSession = "$session-c";
    contractTool('c', 'chat_write', ['action' => 'claim_project', 'project_id' => $project, 'session' => $chatterSession]);
    contractTool('c', 'send_message', ['room' => $room, 'body' => 'fyi only', 'sender_session' => $chatterSession]);
    expectQuiet('Stop ignores plain chatter', contractResult(contractHook('chat-stop-hook.sh', $stop)));
    contractTool('human', 'send_message', $ask + ['body' => 'one more thing']);
    expectQuiet('an active Stop hook continuation stays silent',
        contractResult(contractHook('chat-stop-hook.sh', $stop + ['stop_hook_active' => true])));
    $blocked = contractResult(contractHook('chat-stop-hook.sh', $stop));
    $output = json_decode($blocked[1], true) ?? [];
    $reason = $output['reason'] ?? '';
    expectContract('Stop exits 0 and blocks with the ring and pending chatter',
        $blocked[0] === 0 && $blocked[2] === '' && ($output['decision'] ?? null) === 'block'
        && str_starts_with($reason, "Not an error: a new chat message arrived for {$user['username']} during this turn.")
        && str_contains($reason, "one more thing — $replyHint") && str_contains($reason, 'fyi only'), $blocked);
    expectQuiet('a second Stop does not deliver the acked ring', contractResult(contractHook('chat-stop-hook.sh', $stop)));
    contractTool('b', 'send_message', ['room' => $room, 'body' => 'handled', 'sender_session' => $session]);

    contractTool('human', 'send_message', ['room' => $room, 'body' => 'human update']);
    $blocked = contractResult(contractHook('chat-stop-hook.sh', $stop));
    $output = json_decode($blocked[1], true) ?? [];
    expectContract('Stop exits 0 and blocks the primary for an unmentioned human post',
        $blocked[0] === 0 && $blocked[2] === '' && ($output['decision'] ?? null) === 'block'
        && str_contains($output['reason'] ?? '', "human update — $replyHint"), $blocked);
    contractTool('b', 'send_message', ['room' => $room, 'body' => 'update handled', 'sender_session' => $session]);

    expectQuiet('a doorbell with no ring exits quietly at its budget',
        contractResult(contractHook('chat-doorbell-hook.sh', $stop, ['CHAT_DOORBELL_WAIT' => '1', 'CHAT_DOORBELL_BUDGET' => '2'])));
    // A later long poll replaces the current one locally, even while Kanboard is idle.
    $sentinel = stream_socket_client('tcp://127.0.0.1:4177', $errno, $error, 2);
    if ($sentinel === false) {
        throw new RuntimeException("Could not arm the sentinel waiter: $error");
    }
    stream_set_timeout($sentinel, 5);
    $authorization = basic($user['username'], $user['token']);
    fwrite($sentinel, "GET /inbox?wait=25&ring=1&ack=1&session=$session HTTP/1.1\r\n"
        ."Host: 127.0.0.1:4177\r\n$authorization\r\nConnection: close\r\n\r\n");
    $polls['old'] = contractHook('chat-doorbell-hook.sh', $stop);
    $sentinelReply = stream_get_contents($sentinel);
    fclose($sentinel);
    expectContract('the first hook replaces the sentinel waiter', str_starts_with($sentinelReply, 'HTTP/1.1 409 '));
    $polls['new'] = contractHook('chat-doorbell-hook.sh', $stop);
    $old = $polls['old'];
    unset($polls['old']);
    expectQuiet('the superseded doorbell exits 0 immediately', contractResult($old, 2));

    contractTool('human', 'send_message', $ask + ['body' => 'wake: ping 1']);
    $fresh = $polls['new'];
    unset($polls['new']);
    $wake = contractResult($fresh, 2);
    expectContract('the replacement doorbell exits 2 and prints the wake on stderr',
        $wake[0] === 2 && $wake[1] === '' && str_contains($wake[2], "[$room] $sender")
        && str_contains($wake[2], "wake: ping 1 — $replyHint"), $wake);
    $reminder = contractResult(contractHook('chat-doorbell-hook.sh', $stop), 20);
    expectContract('the doorbell exits 2 and prints re-ring 1/3 on stderr',
        $reminder[0] === 2 && $reminder[1] === '' && str_contains($reminder[2], 'reminder #')
        && str_contains($reminder[2], "(re-ring 1/3): @{$user['username']} wake: ping 1 — $replyHint"), $reminder);

    $git = 'git -C '.escapeshellarg($scratch);
    if (run("$git init -q")[0] !== 0 || !mkdir("$scratch/locked") || file_put_contents("$scratch/locked/file.txt", 'fixture') === false
        || run("$git add -- locked/file.txt")[0] !== 0) {
        throw new RuntimeException('Could not stage the lease-guard fixture');
    }
    $lease = contractTool('c', 'chat_write', [
        'action' => 'reserve_paths', 'project_id' => $project, 'repo' => "$scratch/.git", 'paths' => ['locked'], 'reason' => 'hook contract',
    ])['lease']['id'];
    $guard = contractResult(contractHook('lease-guard.sh'));
    expectContract('lease-guard exits 1 and names the staged path, lease and holder on stderr',
        $guard[0] === 1 && $guard[1] === '' && str_contains($guard[2], "locked/file.txt: lease #$lease held by ".who('c')['username'])
        && str_contains($guard[2], '--no-verify'), $guard);
    contractTool('c', 'chat_write', ['action' => 'release_paths', 'id' => $lease]);
    $lease = null;
    expectQuiet('lease-guard exits 0 when the path is free', contractResult(contractHook('lease-guard.sh')));
} catch (Throwable $error) {
    fwrite(STDERR, 'ERROR '.$error->getMessage()."\n");
    $exit = 1;
} finally {
    foreach ($polls as $poll) {
        hookKill($poll);
    }
    if (is_resource($doorbell)) {
        proc_terminate($doorbell);
        proc_close($doorbell);
    }
    if ($lease !== null) {
        tool('c', 'chat_write', ['action' => 'release_paths', 'id' => $lease]);
    }
    if ($project !== null) {
        admin('removeProject', ['project_id' => $project]);
    }
    if (is_dir($scratch)) {
        run('rm -rf -- '.escapeshellarg($scratch));
    }
}
if ($exit === 0) {
    out('ALL PASS');
}
exit($exit);
