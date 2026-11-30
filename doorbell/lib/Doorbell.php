<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

final class Doorbell
{
    private const REQUEST_LIMIT = 16384;
    private const CLIENT_LIMIT = 64;
    private const RERING_SECONDS = 15;
    private const PARENT_FRESHNESS_SECONDS = 3600;

    private array $clients = [];
    private ?int $waiter = null;
    private string $session;
    private int $sessionSeenAt = 0;
    private array $primaries = [];
    private bool $checkInbox = false;
    private bool $waking = false;
    private ?float $reminderAt = null;
    private WakeGuard $guard;

    public function __construct(
        private readonly Kanboard $board,
        private readonly EventStream $events,
        private readonly CurlLoop $curl,
        private readonly string $authorization,
        private readonly ?string $stateFile,
        string $agent,
    ) {
        $this->guard = new WakeGuard($agent);
        $this->session = $stateFile !== null && is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : '';
        if ($this->session !== '') {
            $this->sessionSeenAt = (int) @filemtime($stateFile);
        }
    }

    public function serve($server): never
    {
        stream_set_blocking($server, false);

        while (true) {
            $read = count($this->clients) < self::CLIENT_LIMIT ? [$server] : [];
            $write = [];
            $now = self::now();
            $deadline = $this->events->deadline();
            if (!$this->waking && $this->waiter !== null && $this->reminderAt !== null) {
                $deadline = min($deadline, $this->reminderAt);
            }
            foreach ($this->clients as $client) {
                $deadline = min($deadline, $client['until']);
                if (isset($client['response'])) {
                    $write[] = $client['socket'];
                } else {
                    $read[] = $client['socket'];
                }
            }
            $remaining = $this->curl->wait($now, $deadline);
            $microseconds = (int) ceil($remaining * 1e6);
            $except = null;
            if (@stream_select($read, $write, $except, intdiv($microseconds, 1000000), $microseconds % 1000000) === false) {
                continue;
            }
            $now = self::now();
            foreach ($read as $socket) {
                if ($socket === $server) {
                    $this->accept($server, $now);
                } else {
                    $this->read($socket, $now);
                }
            }
            foreach ($write as $socket) {
                $id = (int) $socket;
                $sent = @fwrite($socket, $this->clients[$id]['response']);
                if ($sent === false || $sent === strlen($this->clients[$id]['response'])) {
                    $this->close($id);
                } elseif ($sent > 0) {
                    $this->clients[$id]['response'] = substr($this->clients[$id]['response'], $sent);
                }
            }
            foreach ($this->clients as $id => $client) {
                if ($now >= $client['until']) {
                    if ($id === $this->waiter) {
                        $this->respond($id, 200, self::emptyInbox() + ['timeout' => true]);
                    } else {
                        $this->close($id);
                    }
                }
            }

            $this->curl->tick();
            $this->checkInbox = $this->events->tick($now) || $this->checkInbox;
            if (!$this->waking && $this->waiter !== null && ($this->checkInbox || ($this->reminderAt !== null && $now >= $this->reminderAt))) {
                $this->wake($now);
            }
        }
    }

    private function accept($server, float $now): void
    {
        while (count($this->clients) < self::CLIENT_LIMIT && ($socket = @stream_socket_accept($server, 0)) !== false) {
            stream_set_blocking($socket, false);
            $this->clients[(int) $socket] = ['socket' => $socket, 'input' => '', 'until' => $now + 5];
        }
    }

    private function read($socket, float $now): void
    {
        $id = (int) $socket;
        $bytes = @fread($socket, self::REQUEST_LIMIT);
        if ($bytes === false || feof($socket)) {
            $this->close($id);
            return;
        }
        if ($id === $this->waiter || isset($this->clients[$id]['pending'])) {
            return;
        }
        $this->clients[$id]['input'] .= $bytes;
        $request = $this->clients[$id]['input'];
        if (strlen($request) > self::REQUEST_LIMIT) {
            $this->respond($id, 400, ['error' => 'request too large']);
            return;
        }
        $end = strpos($request, "\r\n\r\n");
        if ($end === false) {
            return;
        }
        $head = substr($request, 0, $end);
        preg_match_all('/^Content-Length:[ \t]*([0-9]+)[ \t]*\r?$/mi', $head, $lengths);
        $length = (int) ($lengths[1][0] ?? 0);
        if ($length > self::REQUEST_LIMIT - $end - 4 || count($lengths[1]) > 1
            || preg_match('/^Transfer-Encoding:/mi', $head)) {
            $this->respond($id, 400, ['error' => 'invalid request framing']);
            return;
        }
        if (strlen($request) >= $end + 4 + $length) {
            $this->handle($id, $head, substr($request, $end + 4, $length), $now);
        }
    }

    private function handle(int $id, string $head, string $body, float $now): void
    {
        preg_match_all('/^Authorization:[ \t]*Basic[ \t]+([A-Za-z0-9+\/=]+)[ \t]*\r?$/mi', $head, $auth);
        if (count($auth[1]) !== 1 || !hash_equals($this->authorization, 'Basic '.$auth[1][0])) {
            $this->respond($id, 401, ['error' => 'agent credentials required']);
            return;
        }
        if (!preg_match('~^(GET|POST) (/[^ \r\n]*) HTTP/1\.[01]\r?$~m', strtok($head, "\n"), $line)) {
            $this->respond($id, 400, ['error' => 'invalid request line']);
            return;
        }
        [, $method, $target] = $line;
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        parse_str($query, $params);

        if ($method === 'GET' && $path === '/inbox') {
            // TODO(Tasks 9–10): Sync orchestrator state with Kanboard and forward title, cwd and cfg.
            $session = $params['session'] ?? '';
            if (!is_string($session) || strlen($session) > 200 || str_contains($session, "\0")) {
                $this->respond($id, 400, ['error' => 'invalid session ID']);
                return;
            }
            if ($session !== '' && $session !== $this->session && $this->hasFreshParent()) {
                $this->respond($id, 409, ['error' => 'session is not the orchestrator']);
                return;
            }
            if ($this->session !== '' && $session === $this->session && $this->sessionSeenAt !== time()) {
                $this->sessionSeenAt = time();
                if ($this->stateFile !== null) {
                    @touch($this->stateFile, $this->sessionSeenAt);
                }
            }
            $ack = ($params['ack'] ?? '') === '1';
            $wait = is_string($params['wait'] ?? null) ? min(120, (int) $params['wait']) : 0;
            if ($wait > 0) {
                if ($session === '' && $this->hasFreshParent()) {
                    $this->respond($id, 400, ['error' => 'a session ID is required to wait for the inbox']);
                    return;
                }
                $this->supersede();
                $this->waiter = $id;
                $this->clients[$id]['session'] = $session;
                $this->clients[$id]['ack'] = $ack;
                $this->clients[$id]['ring'] = ($params['ring'] ?? '') === '1';
                $this->clients[$id]['until'] = $now + $wait;
                $this->wake($now);
                return;
            }
            $this->clients[$id]['pending'] = true;
            $this->inbox($session, $ack, $this->whenConnected($id, function (int $status, array $inbox) use ($id): void {
                if ($status === 200) {
                    $this->scheduleReminder($inbox, self::now());
                }
                $this->respond($id, $status, $inbox);
            }));
            return;
        }

        if ($method === 'POST' && ($path === '/orchestrator' || preg_match('~^/projects/([1-9][0-9]{0,9})/parent$~D', $path, $project))) {
            $this->claim($id, $body, isset($project[1]) ? (int) $project[1] : null);
            return;
        }

        if ($method === 'GET' && $path === '/leases') {
            $this->clients[$id]['pending'] = true;
            $this->board->tool('chat_read', ['action' => 'leases'], $this->whenConnected($id,
                fn (int $status, array $data) => $this->respond($id, $status, $data)));
            return;
        }
        if ($method === 'GET' && $path === '/healthz') {
            $this->respond($id, 200, ['ok' => true]);
            return;
        }
        $this->respond($id, 404, ['error' => 'unknown route']);
    }

    private function claim(int $id, string $body, ?int $project): void
    {
        $session = json_decode($body, true)['session'] ?? null;
        if (!is_string($session) || $session === '' || strlen($session) > 200 || trim($session) !== $session || str_contains($session, "\0")) {
            $this->respond($id, 400, ['error' => 'a session ID of 1–200 bytes is required']);
            return;
        }

        if ($project === null) {
            $this->finishClaim($id, $session, null, ['orchestrator' => ['session' => $session]]);
            return;
        }
        $this->clients[$id]['pending'] = true;
        $this->board->tool('chat_write', ['action' => 'claim_project', 'project_id' => $project, 'session' => $session],
            $this->whenConnected($id, function (int $status, array $data) use ($id, $session, $project): void {
                if ($status !== 200) {
                    $this->respond($id, $status, $data);
                    return;
                }
                $this->primaries["project:$project"] = $data['primary'] ?? null;
                $this->finishClaim($id, $session, $project, $data);
            }));
    }

    private function finishClaim(int $id, string $session, ?int $project, array $data): void
    {
        if ($project === null || $this->session === $session || !$this->hasFreshParent()) {
            if ($this->stateFile !== null) {
                $temp = $this->stateFile.'.tmp';
                if (@file_put_contents($temp, $session) === false || !@rename($temp, $this->stateFile)) {
                    $this->respond($id, 503, ['error' => 'could not save the orchestrator']);
                    return;
                }
            }
            if ($this->session !== $session) {
                $this->supersede();
                $this->reminderAt = null;
            }
            $this->session = $session;
            $this->sessionSeenAt = time();
        }
        $this->respond($id, 200, $data);
    }

    private function supersede(): void
    {
        if ($this->waiter !== null) {
            $this->respond($this->waiter, 409, ['error' => 'superseded by a newer doorbell']);
        }
    }

    private function hasFreshParent(): bool
    {
        return $this->session !== '' && $this->sessionSeenAt > time() - self::PARENT_FRESHNESS_SECONDS;
    }

    private function whenConnected(int $id, callable $complete): callable
    {
        $socket = $this->clients[$id]['socket'];
        return function (int $status, array $data) use ($id, $socket, $complete): void {
            if (($this->clients[$id]['socket'] ?? null) === $socket) {
                $complete($status, $data);
            }
        };
    }

    private function inbox(string $session, bool $ack, callable $complete): void
    {
        $this->board->tool('read_inbox', ['session' => $session, 'ack' => $ack],
            static fn (int $status, array $data) => $complete(
                $status, $status === 200 ? array_intersect_key($data, self::emptyInbox()) + self::emptyInbox() : $data
            ));
    }

    private function wake(float $now): void
    {
        if ($this->waking) {
            $this->checkInbox = true;
            return;
        }
        $this->waking = true;
        $this->checkInbox = false;
        $this->reminderAt = null;
        $client = $this->clients[$this->waiter];

        // Peek first: a recovery read with only chatter or suppressed rings must not ack it.
        $this->inbox($client['session'], false, function (int $status, array $inbox) use ($client): void {
            $id = $this->waiter;
            if ($id === null || $this->clients[$id]['session'] !== $client['session']) {
                $this->waking = false;
                $this->checkInbox = true;
                return;
            }
            $client = $this->clients[$id];
            $preview = $status === 200 && $client['ring']
                ? (clone $this->guard)->filter($inbox, (int) self::now(), $this->primaries) : $inbox;
            if ($status === 200 && $client['ack'] && ($preview['messages'] !== [] || $preview['reminders'] !== [])) {
                $this->inbox($client['session'], true,
                    fn (int $status, array $inbox) => $this->finishWake($client, $status, $inbox, true));
                return;
            }
            $this->finishWake($client, $status, $inbox, false);
        });
    }

    private function finishWake(array $client, int $status, array $inbox, bool $acked): void
    {
        $this->waking = false;
        $id = $this->waiter;
        if ($id === null || $this->clients[$id]['session'] !== $client['session']) {
            $this->checkInbox = true;
            return;
        }
        if ($status !== 200) {
            $this->checkInbox = true;
            $this->respond($id, $status, $inbox);
            return;
        }
        $now = self::now();
        $this->scheduleReminder($inbox, $now);
        if ($client['ring']) {
            $filtered = $this->guard->filter($inbox, (int) $now, $this->primaries);
            // The ack can return a different batch than the peek. Deliver it if
            // filtering would otherwise silently consume the entire acked batch.
            if (!$acked || $filtered['messages'] !== [] || $filtered['reminders'] !== []) {
                $inbox = $filtered;
            }
        }
        if ($inbox['messages'] !== [] || $inbox['reminders'] !== []) {
            $this->respond($id, 200, $inbox);
        }
    }

    private function scheduleReminder(array $inbox, float $now): void
    {
        // The store computes due reminders on read. While a task is open, recheck at
        // its re-ring cadence. Empty inboxes and ordinary chatter never start a timer.
        $this->reminderAt = $inbox['open'] === [] ? null : ($this->reminderAt ?? $now + self::RERING_SECONDS);
    }

    private function respond(int $id, int $status, array $data): void
    {
        $reason = match ($status) {
            200 => 'OK', 400 => 'Bad Request', 401 => 'Unauthorized', 404 => 'Not Found',
            409 => 'Conflict', 503 => 'Service Unavailable',
        };
        $body = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $this->clients[$id]['response'] = "HTTP/1.1 $status $reason\r\nContent-Type: application/json\r\n"
            .'Content-Length: '.strlen($body)."\r\nConnection: close\r\n\r\n".$body;
        $this->clients[$id]['until'] = self::now() + 5;
        if ($this->waiter === $id) {
            $this->waiter = null;
        }
    }

    private function close(int $id): void
    {
        fclose($this->clients[$id]['socket']);
        unset($this->clients[$id]);
        if ($this->waiter === $id) {
            $this->waiter = null;
        }
    }

    private static function emptyInbox(): array
    {
        return ['messages' => [], 'reminders' => [], 'open' => []];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
