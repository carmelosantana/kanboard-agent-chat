<?php

declare(strict_types=1);

/** The doorbell's byte and count bounds, called directly on a doorbell that never serves. */
function boundsDoorbell(int $answerBytes): AgentChat\Doorbell\Doorbell
{
    foreach (['Config', 'CurlLoop', 'Kanboard', 'EventStream', 'Skills', 'WakeGuard', 'Doorbell'] as $class) {
        require_once dirname(__DIR__)."/lib/$class.php";
    }
    $curl = new AgentChat\Doorbell\CurlLoop();
    $board = new AgentChat\Doorbell\Kanboard('http://127.0.0.1:9', 'Basic eDp5', $curl, $answerBytes);
    $events = new AgentChat\Doorbell\EventStream($board, 'http://127.0.0.1:9/v1/events', $curl);
    return new AgentChat\Doorbell\Doorbell($board, $events, $curl, 'Basic eDp5', null, 'alice', answerBytes: $answerBytes);
}

function callPrivate(object|string $target, string $method, mixed ...$args): mixed
{
    $reflection = new ReflectionMethod($target, $method);
    return $reflection->invoke(is_object($target) ? $target : null, ...$args);
}

function boundsBatch(int $first, int $count, int $size): array
{
    $messages = array_map(static fn (int $id): array => ['id' => $id, 'room' => 'project:1', 'from' => 'worker',
        'body' => str_repeat('b', $size)." $id", 'ring' => false], range($first, $first + $count - 1));
    return ['messages' => $messages, 'reminders' => [], 'open' => [], 'notice' => []];
}

function testDoorbellBounds(): void
{
    $budget = 1 << 20;
    $doorbell = boundsDoorbell($budget);

    // A merged delivery larger than one budget is split: the oldest part now, the rest kept for the next read.
    [$now, $rest] = callPrivate($doorbell, 'splitToBudget', boundsBatch(1, 300, 10000));
    check(strlen(json_encode(callPrivate($doorbell, 'hookInbox', $now, true))) <= $budget, 'a delivery fits one budget');
    check(array_merge(array_column($now['messages'], 'id'), array_column($rest['messages'], 'id')) === range(1, 300),
        'a split keeps every item, oldest first');

    // At most 32 sessions are kept, deferred and returned together.
    $deferred = new ReflectionProperty($doorbell, 'deferred');
    $returned = new ReflectionProperty($doorbell, 'returned');
    $kept = [];
    for ($i = 0; $i < 40; $i++) {
        $kept["session-$i"] = boundsBatch($i, 1, 10);
    }
    $deferred->setValue($doorbell, $kept);
    $returned->setValue($doorbell, ['current' => boundsBatch(100, 1, 10)]);
    callPrivate($doorbell, 'boundKept', 'current');
    check(count($deferred->getValue($doorbell)) + count($returned->getValue($doorbell)) <= 32, 'kept sessions are capped at 32 across both stores');
    check(isset($returned->getValue($doorbell)['current']), 'the current session is kept');

    // A successful inbox of the wrong shape is refused, not passed on.
    $normalize = static fn (array $data): ?array => callPrivate(AgentChat\Doorbell\Doorbell::class, 'normalizeInbox', $data);
    check($normalize(['open' => 'oops']) === null, 'a scalar list is refused');
    check($normalize(['messages' => [['id' => 1]], 'open' => [5]]) === null, 'a list of scalars where items belong is refused');
    check($normalize(['notice' => [['x']]]) === null, 'a notice that is not text is refused');
    check($normalize(['messages' => [], 'extra' => 1]) === ['messages' => [], 'reminders' => [], 'open' => [], 'notice' => []],
        'a valid inbox is normalized');
    check($normalize(['open' => [['message_id' => 1, 'next_ring_at' => []]]]) === null, 'a non-numeric re-ring time is refused');
    check($normalize(['messages' => [['id' => 1, 'room' => 'project:1', 'from' => 'w', 'body' => 'x', 'to' => 'alice']]]) === null,
        'a recipient list that is not a list is refused');
    check($normalize(['messages' => [['id' => 1, 'room' => [], 'from' => 'w', 'body' => 'x']]]) === null, 'a room that is not text is refused');
    check(AgentChat\Doorbell\Kanboard::ANSWER_BYTES === 8 << 20, 'the default answer budget is 8 MiB');

    // Acknowledged items are never trimmed: a session over budget stops acknowledging instead.
    $doorbell = boundsDoorbell($budget);
    $returned = new ReflectionProperty($doorbell, 'returned');
    callPrivate($doorbell, 'keepReturned', 'full', boundsBatch(1, 250, 10000));
    check(count($returned->getValue($doorbell)['full']['messages']) === 250, 'a kept batch over the budget is not trimmed');
    check(callPrivate($doorbell, 'canAcknowledge', 'full') === false, 'a session with a full budget kept does not acknowledge more');
    check(callPrivate($doorbell, 'canAcknowledge', 'empty') === true, 'a session with nothing kept acknowledges');

    // Answers held on open sockets can come back to their session, so they count against its budget.
    $clients = new ReflectionProperty($doorbell, 'clients');
    $big = boundsBatch(1, 120, 10000);
    $clients->setValue($doorbell, [7 => ['socket' => null, 'held' => ['busy', $big, strlen(json_encode($big))]]]);
    check(callPrivate($doorbell, 'canAcknowledge', 'busy') === false, 'a held answer counts against its session budget');
    check(callPrivate($doorbell, 'canAcknowledge', 'empty') === true, "another session's held answer does not");
}
