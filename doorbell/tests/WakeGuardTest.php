<?php

declare(strict_types=1);

function testWakeGuard(): void
{
    $path = dirname(__DIR__).'/lib/WakeGuard.php';
    check(is_file($path), 'WakeGuard.php is missing');
    require_once $path;
    $guard = new \AgentChat\Doorbell\WakeGuard();
    $msg = static fn (int $id, string $room = 'project:1', string $from = 'worker', string $body = ''): array =>
        ['id' => $id, 'room' => $room, 'from' => $from, 'to' => ['alice'], 'body' => $body ?: "message $id", 'ring' => true];
    $take = static fn (array $message, array $open = [], int $now = 1000): array =>
        $guard->filter(['messages' => [$message], 'open' => $open, 'reminders' => []], $now)['messages'];

    check($take($msg(1, body: 'repeat')) !== [], 'first copy wakes');
    check($take($msg(2, body: 'repeat')) === [], 'an identical worker repeat is dropped');
    check($take($msg(3, from: 'peer')) !== [], 'a different worker can wake');
    check($take($msg(4)) === [], 'a third worker wake in a room hits the loop guard');
    check($take($msg(5, from: 'lead'), [['message_id' => 5]]) !== [], 'lead wake resets the loop guard');
    check($take($msg(6)) !== [], 'worker can wake after lead post');
    for ($i = 7; $i <= 13; ++$i) {
        check($take($msg($i, "project:$i")) !== [], "sender wake $i within limit");
    }
    check($take($msg(14, 'project:14')) !== [], 'tenth wake from worker');
    check($take($msg(15, 'project:15')) === [], 'eleventh wake from worker hits the limit');
    check($take($msg(15, 'project:15'), now: 1601) !== [], 'wake limit expires');

    $batch = $guard->filter([
        'messages' => [$msg(16), $msg(17), $msg(18, from: 'lead'), $msg(19, body: 'message 17')],
        'open' => [['message_id' => 18]],
        'reminders' => [],
    ], 1601);
    check(array_column($batch['messages'], 'id') === [16, 17, 18, 19], 'a genuine wake carries held messages with it');
}
