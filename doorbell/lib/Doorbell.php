<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

final class Doorbell
{
    private const REQUEST_LIMIT = 16384;
    private const CLIENT_LIMIT = 64;
    private const PARENT_FRESHNESS_SECONDS = 3600;
    private const INBOX_FRESHNESS_SECONDS = 1800;
    private const HOLD_SECONDS = 86400;
    private const HELD_LIMIT = 8;
    private const RETURNED_SESSIONS = 32;

    private array $clients = [];
    private ?int $waiter = null;
    private string $session;
    private array $sessionsSeenAt = [];
    private ?string $boardSession = null;
    private bool $refreshOrchestrator = true;
    private bool $syncingOrchestrator = false;
    private bool $orchestratorAfterWake = false;
    private array $primaries = [];
    private string $inboxSession;
    private bool $checkInbox = true;
    private ?float $lastInboxRead = null;
    private bool $refreshInbox;
    private bool $pendingDelivery = false;
    private bool $pendingRing = false;
    private array $deferred = [];
    /** Acknowledged wake answers whose client closed without reading them, by session. */
    private array $returned = [];
    private bool $waking = false;
    /** Sessions with an acknowledging board read in flight. One at a time keeps backpressure exact. */
    private array $acking = [];
    private ?float $reminderAt = null;
    private float $reminderRetryAt = 0;
    private WakeGuard $guard;
    private readonly Skills $skills;

    public function __construct(
        private readonly Kanboard $board,
        private readonly EventStream $events,
        private readonly CurlLoop $curl,
        private readonly string $authorization,
        private readonly ?string $stateFile,
        string $agent,
        private readonly ?\Closure $inboxClock = null,
        private readonly ?\Closure $parentClock = null,
        private readonly int $answerBytes = Kanboard::ANSWER_BYTES,
    ) {
        $this->guard = new WakeGuard($agent);
        $this->skills = new Skills($board);
        $cached = $stateFile !== null && is_file($stateFile) ? (string) file_get_contents($stateFile) : '';
        $this->session = trim($cached);
        if (str_starts_with($cached, "\n\n")) {
            // Keep the last board selection alongside its local replacement across restarts.
            $override = json_decode($cached, true);
            $this->session = is_string($override['local'] ?? null) ? $override['local'] : '';
            $this->boardSession = is_string($override['board'] ?? null) ? $override['board'] : null;
        } elseif (str_starts_with($cached, "\n")) {
            $this->boardSession = $this->session === '' ? null : $this->session;
        }
        $this->inboxSession = $this->session;
        $this->refreshInbox = $this->session !== '';
        if ($this->session !== '') {
            $this->sessionsSeenAt[$this->session] = $this->usesBoardSession() ? $this->parentTime() : (int) @filemtime($stateFile);
        }
    }

    public function serve($server): never
    {
        stream_set_blocking($server, false);
        $this->syncOrchestrator();

        while (true) {
            $read = [$server];
            $write = [];
            $now = self::now();
            $deadline = min($this->events->deadline(), $this->skills->deadline());
            if (!$this->waking && !$this->syncingOrchestrator && $this->waiter !== null && $this->reminderAt !== null) {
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
                } elseif (isset($this->clients[(int) $socket])) {
                    // A client closed earlier in this round (evicted to make room) is skipped.
                    $this->read($socket, $now);
                }
            }
            foreach ($write as $socket) {
                $id = (int) $socket;
                if (!isset($this->clients[$id]['response'])) {
                    continue;
                }
                $sent = @fwrite($socket, $this->clients[$id]['response']);
                if ($sent === false) {
                    $this->close($id, true);
                } elseif ($sent === strlen($this->clients[$id]['response'])) {
                    if (isset($this->clients[$id]['held'])) {
                        // Send EOF but keep the socket until the client closes it: a reset then
                        // means it closed with the answer unread.
                        stream_socket_shutdown($socket, STREAM_SHUT_WR);
                        unset($this->clients[$id]['response']);
                        $this->clients[$id]['until'] = $now + self::HOLD_SECONDS;
                    } else {
                        $this->close($id);
                    }
                } elseif ($sent > 0) {
                    $this->clients[$id]['response'] = substr($this->clients[$id]['response'], $sent);
                }
            }
            foreach ($this->clients as $id => $client) {
                if ($now >= $client['until']) {
                    if ($id === $this->waiter) {
                        $this->respond($id, 200, self::emptyInbox() + ['timeout' => true]);
                    } else {
                        // A held answer whose write did not finish was not read.
                        $this->close($id, isset($client['response']));
                    }
                }
            }

            $this->curl->tick();
            if ($this->events->tick($now)) {
                $this->refreshInbox = $this->orchestratorAfterWake = true;
            }
            $this->syncOrchestrator();
            if (!$this->syncingOrchestrator) {
                $this->checkForWake($now);
            }
            if ($this->orchestratorAfterWake && !$this->waking && !$this->refreshInbox) {
                // A hint can also mean the board changed the selection. Check it after
                // the wake's inbox read so the wake does not wait on a second request.
                $this->orchestratorAfterWake = false;
                $this->refreshOrchestrator = true;
                $this->syncOrchestrator();
            }
            $this->skills->tick($now);
        }
    }

    private function accept($server, float $now): void
    {
        // At most 16 accepts per round, so a flood cannot starve the board and stream work.
        for ($accepted = 0; $accepted < 16 && ($socket = @stream_socket_accept($server, 0)) !== false; ++$accepted) {
            if (count($this->clients) >= self::CLIENT_LIMIT) {
                // Full: make room by closing the oldest connection that has not sent a whole request.
                $idle = array_keys(array_filter($this->clients, fn (array $client, int $id): bool => $id !== $this->waiter
                    && !isset($client['pending']) && !isset($client['response']) && !isset($client['held']), ARRAY_FILTER_USE_BOTH));
                if ($idle === []) {
                    fclose($socket);
                    continue;
                }
                $this->close($idle[0]);
            }
            stream_set_blocking($socket, false);
            $this->clients[(int) $socket] = ['socket' => $socket, 'input' => '', 'until' => $now + 5];
        }
    }

    private function read($socket, float $now): void
    {
        $id = (int) $socket;
        $bytes = @fread($socket, self::REQUEST_LIMIT);
        if ($bytes === false || feof($socket)) {
            // A reset means the client closed with the answer still unread (its curl gave up).
            $this->close($id, $bytes === false);
            return;
        }
        if (isset($this->clients[$id]['held'])) {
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
            $session = $params['session'] ?? '';
            if (!is_string($session) || !self::validSession($session)) {
                $this->respond($id, 400, ['error' => 'invalid session ID']);
                return;
            }
            $this->skills->offer($params['cfg'] ?? null, $now);
            if ($session !== '' && $session !== $this->session && $this->hasFreshParent()) {
                $this->respond($id, 409, ['error' => 'session is not the orchestrator']);
                return;
            }
            $this->seeSession($session);
            $ack = ($params['ack'] ?? '') === '1';
            $wait = is_string($params['wait'] ?? null) ? min(120, (int) $params['wait']) : 0;
            if ($wait > 0) {
                if ($session === '' && $this->hasFreshParent()) {
                    $this->respond($id, 400, ['error' => 'a session ID is required to wait for the inbox']);
                    return;
                }
                if ($session !== '' && $this->session !== '' && $session !== $this->session && !$this->adoptLocal($session)) {
                    $this->respond($id, 503, ['error' => 'could not save the orchestrator']);
                    return;
                }
                $this->supersede();
                $this->selectInbox($session);
                if ($ack && (isset($this->returned[$session]) || !$this->canAcknowledge($session)) && $this->serveBacklog($id, $session)) {
                    return;
                }
                if ($this->lastInboxRead === null || $this->inboxTime() - $this->lastInboxRead >= self::INBOX_FRESHNESS_SECONDS) {
                    $this->checkInbox = true;
                    if ($this->lastInboxRead !== null && !$this->syncingOrchestrator) {
                        $this->refreshOrchestrator = true;
                    }
                }
                $this->waiter = $id;
                $this->clients[$id]['ack'] = $ack;
                $this->clients[$id]['ring'] = ($params['ring'] ?? '') === '1';
                $this->clients[$id]['until'] = $now + $wait;
                return;
            }
            if ($ack && !$this->canAcknowledge($session)) {
                if (!$this->serveBacklog($id, $session)) {
                    // A full budget is still held on open sockets: nothing more is acknowledged until they close.
                    $this->respond($id, 503, ['error' => 'earlier answers are still being delivered; retry']);
                }
                return;
            }
            if ($ack && isset($this->acking[$session])) {
                $this->respond($id, 503, ['error' => 'another inbox read is in progress']);
                return;
            }
            $this->clients[$id]['pending'] = true;
            $socket = $this->clients[$id]['socket'];
            if ($ack) {
                $this->acking[$session] = true;
            }
            $this->inbox($session, $ack, function (int $status, array $inbox) use ($id, $socket, $session, $ack): void {
                if ($ack) {
                    unset($this->acking[$session]);
                }
                if ($status === 200 && $session === $this->inboxSession) {
                    $this->remember($inbox, $ack);
                }
                if ($status === 200 && $ack && isset($this->returned[$session])) {
                    $inbox = $this->merge($this->takeReturned($session), $inbox);
                }
                if (($this->clients[$id]['socket'] ?? null) === $socket) {
                    $delivery = $status === 200 ? $this->withDeferred($session, $inbox, $ack) : $inbox;
                    $this->respond($id, $status, $status !== 200 ? $inbox
                        : ($ack && $this->hasDelivery($delivery) ? $this->hold($id, $session, $delivery) : $this->hookInbox($delivery, $ack)));
                } elseif ($status === 200 && $ack) {
                    $this->defer($session, $inbox);
                }
            });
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
        $claim = json_decode($body, true);
        if (!is_array($claim) || array_is_list($claim)) {
            $this->respond($id, 400, ['error' => 'expected a JSON object']);
            return;
        }
        $session = $claim['session'] ?? null;
        if (!is_string($session) || $session === '' || !self::validSession($session)) {
            $this->respond($id, 400, ['error' => 'a session ID of 1–200 bytes is required']);
            return;
        }

        if ($project === null) {
            // The board's write action requires an operator browser session and CSRF token.
            if ($this->boardSession !== null && $session !== $this->session && $this->hasFreshParent()) {
                $this->respond($id, 409, ['error' => 'another orchestrator is active']);
                return;
            }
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
        if ($this->usesBoardSession() && $session === $this->session) {
            $this->seeSession($session);
        } elseif ($project === null || $this->session === $session || !$this->hasFreshParent()) {
            if (!$this->adoptLocal($session)) {
                $this->respond($id, 503, ['error' => 'could not save the orchestrator']);
                return;
            }
        }
        if ($project !== null && $session === $this->session) {
            // A new slot can expose messages that were already queued.
            $this->checkInbox = true;
        }
        $this->respond($id, 200, $data);
    }

    private function syncOrchestrator(): void
    {
        if (!$this->refreshOrchestrator || $this->syncingOrchestrator) {
            return;
        }
        $this->refreshOrchestrator = false;
        $this->syncingOrchestrator = true;
        $this->board->orchestrator(function (int $status, ?array $data): void {
            $this->syncingOrchestrator = false;
            if ($status !== 200 || $data === null || !array_key_exists('session', $data)) {
                return;
            }
            $session = $data['session'];
            if ($session !== null && (!is_string($session) || $session === '' || !self::validSession($session))) {
                return;
            }
            if ($session === $this->boardSession) {
                return;
            }
            $this->session = $session ?? ($this->usesBoardSession() ? '' : $this->session);
            $this->boardSession = $session;
            if ($this->session !== $this->inboxSession) {
                $this->supersede();
                $this->selectInbox($this->session);
            }
            if (!$this->saveSession($session === null ? $this->session : "\n".$session)) {
                fwrite(STDERR, "doorbell: could not cache Kanboard's orchestrator\n");
            }
            if ($session !== null) {
                $this->sessionsSeenAt[$session] ??= $this->parentTime();
            }
        });
    }

    private function adoptLocal(string $session): bool
    {
        $cached = $this->boardSession === null ? $session : "\n\n".json_encode([
            'board' => $this->boardSession, 'local' => $session,
        ], JSON_THROW_ON_ERROR);
        if (!$this->saveSession($cached)) {
            return false;
        }
        if ($this->session !== $session) {
            $this->supersede();
        }
        $this->selectInbox($session);
        $this->session = $session;
        $this->sessionsSeenAt[$session] = $this->parentTime();
        return true;
    }

    private function usesBoardSession(): bool
    {
        return $this->session === $this->boardSession;
    }

    private function seeSession(string $session): void
    {
        if ($session === '' || $session !== $this->session) {
            return;
        }
        $now = $this->parentTime();
        if (($this->sessionsSeenAt[$session] ?? null) === $now) {
            return;
        }
        $this->sessionsSeenAt[$session] = $now;
        if (!$this->usesBoardSession() && $this->stateFile !== null) {
            @touch($this->stateFile, $now);
        }
    }

    private function saveSession(string $contents): bool
    {
        if ($this->stateFile === null) {
            return true;
        }
        $temp = $this->stateFile.'.tmp';
        return @file_put_contents($temp, $contents) !== false && @rename($temp, $this->stateFile);
    }

    private function supersede(): void
    {
        if ($this->waiter !== null) {
            $this->respond($this->waiter, 409, ['error' => 'superseded by a newer doorbell']);
        }
    }

    private function hasFreshParent(): bool
    {
        return $this->session !== ''
            && $this->sessionsSeenAt[$this->session] > $this->parentTime() - self::PARENT_FRESHNESS_SECONDS;
    }

    private static function validSession(string $session): bool
    {
        return strlen($session) <= 200 && trim($session) === $session
            && !str_contains($session, "\0") && preg_match('//u', $session) === 1;
    }

    private function parentTime(): int
    {
        return $this->parentClock !== null ? ($this->parentClock)() : time();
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
            static function (int $status, array $data) use ($complete): void {
                $inbox = $status === 200 ? self::normalizeInbox($data) : null;
                if ($status === 200 && $inbox === null) {
                    fwrite(STDERR, "doorbell: Kanboard returned an inbox of the wrong shape\n");
                    $complete(503, ['error' => 'Invalid Kanboard inbox']);
                    return;
                }
                $complete($status, $inbox ?? $data);
            }, !$ack);
    }

    /** The fields the doorbell and its wake guard read must have the types they expect. */
    private static function validItem(array $item): bool
    {
        foreach (['room', 'from', 'body'] as $text) {
            if (isset($item[$text]) && !is_string($item[$text])) {
                return false;
            }
        }
        foreach (['id', 'message_id'] as $key) {
            if (isset($item[$key]) && !is_int($item[$key]) && !is_string($item[$key])) {
                return false;
            }
        }
        if (isset($item['next_ring_at']) && !is_int($item['next_ring_at']) && !is_float($item['next_ring_at'])) {
            return false;
        }
        return !isset($item['to']) || (is_array($item['to']) && array_is_list($item['to'])
            && array_filter($item['to'], static fn ($name): bool => !is_string($name)) === []);
    }

    /** The inbox's four lists, or null when Kanboard returned something else. */
    private static function normalizeInbox(array $data): ?array
    {
        $inbox = array_intersect_key($data, self::emptyInbox()) + self::emptyInbox();
        foreach ($inbox as $kind => $items) {
            if (!is_array($items) || !array_is_list($items)) {
                return null;
            }
            foreach ($items as $item) {
                if ($kind === 'notice' ? !is_string($item) : !is_array($item) || !self::validItem($item)) {
                    return null;
                }
            }
        }
        return $inbox;
    }

    private function selectInbox(string $session): void
    {
        if ($session !== $this->inboxSession) {
            $this->inboxSession = $session;
            $this->checkInbox = true;
            $this->lastInboxRead = null;
            $this->pendingDelivery = false;
            $this->pendingRing = false;
            $this->reminderAt = null;
            $this->reminderRetryAt = 0;
        }
    }

    private function checkForWake(float $now): void
    {
        $client = $this->waiter === null ? null : $this->clients[$this->waiter];
        $pending = ($client['ring'] ?? true) ? $this->pendingRing : $this->pendingDelivery;
        $reminderDue = $now >= ($this->reminderAt ?? INF);
        $armedAndDue = $client !== null && ($this->checkInbox || $pending || $reminderDue);
        if (!$this->waking && $client !== null && $client['ack'] && !$this->canAcknowledge($this->inboxSession)) {
            // Answer from the backlog, or, when the budget is held on open sockets, wait for them to close.
            $this->serveBacklog($this->waiter, $this->inboxSession);
            return;
        }
        if ($this->waking || (!$this->refreshInbox && !$armedAndDue)) {
            return;
        }

        $session = $this->inboxSession;
        $ack = $client['ack'] ?? false;
        if ($ack && isset($this->acking[$session])) {
            // Another acknowledging read of this session is in flight; wake once it lands.
            $this->checkInbox = true;
            return;
        }
        $knownRing = $this->pendingRing;
        // The read belongs to the waiter armed now. A newer waiter must not get its result.
        $origin = $client === null ? null : [$this->waiter, $client['socket']];
        $this->waking = true;
        if ($ack) {
            $this->acking[$session] = true;
        }
        $this->refreshInbox = false;
        $this->checkInbox = false;
        $this->reminderAt = null;
        $this->inbox($session, $ack, function (int $status, array $inbox) use ($session, $ack, $knownRing, $reminderDue, $origin): void {
            $this->waking = false;
            if ($ack) {
                unset($this->acking[$session]);
            }
            if ($session !== $this->inboxSession) {
                if ($status === 200 && $ack && $this->hasDelivery($inbox)) {
                    // Acknowledged for a session that is no longer selected: kept whole for its next read.
                    $this->keepReturned($session, $inbox);
                }
                return;
            }

            $id = $this->waiter;
            $waiter = $id === null ? null : $this->clients[$id];
            if ($origin !== null && ($id !== $origin[0] || $waiter['socket'] !== $origin[1])) {
                $this->checkInbox = true;
                if ($status === 200) {
                    $this->remember($inbox, $ack, $reminderDue);
                    if ($ack && $this->hasDelivery($inbox)) {
                        // Acknowledged for a waiter that has gone: the next acknowledging read gets it whole.
                        $this->keepReturned($session, $inbox);
                        if ($waiter !== null && $waiter['ack']) {
                            $this->respond($id, 200, $this->hold($id, $session, $this->takeReturned($session)));
                        }
                    }
                }
                return;
            }
            if ($status !== 200) {
                $this->checkInbox = true;
                if ($id !== null) {
                    $this->respond($id, $status, $inbox);
                }
                return;
            }

            $this->remember($inbox, $ack, $reminderDue);
            // A recovery peek can finish after an acknowledging waiter arms.
            if ($waiter === null || (!$ack && $waiter['ack'])) {
                if ($ack) {
                    $this->defer($session, $inbox);
                }
                return;
            }
            if ($waiter['ring']) {
                $filtered = $this->guard->filter($inbox, (int) self::now(), $this->primaries);
                if (!$this->hasDelivery($filtered) && !$knownRing) {
                    // McpServer acknowledges the whole batch. Keep chatter and
                    // guard-suppressed messages for the next explicit inbox read.
                    if ($ack) {
                        $this->defer($session, $inbox);
                    }
                    return;
                }
                if (!$ack || $this->hasDelivery($filtered)) {
                    if ($ack && $filtered['notice'] !== [] && $filtered['messages'] === [] && $filtered['reminders'] === []) {
                        $this->defer($session, array_replace($inbox, ['notice' => []]));
                    }
                    $inbox = $filtered;
                }
                // A known ring can vanish between recovery and ack. If a different
                // batch was acknowledged, return it so the hook still sees it.
            }
            if ($this->hasDelivery($inbox)) {
                $delivery = $waiter['ring'] ? $inbox : $this->withDeferred($session, $inbox, $ack);
                $this->respond($id, 200, $ack ? $this->hold($id, $session, $delivery) : $this->hookInbox($delivery, false));
            }
        });
    }

    private function remember(array $inbox, bool $acked, bool $checkedReminder = false): void
    {
        $this->lastInboxRead = $this->inboxTime();
        $this->pendingDelivery = !$acked && $this->hasDelivery($inbox);
        $this->pendingRing = $this->pendingDelivery && $this->hasDelivery(
            (clone $this->guard)->filter($inbox, (int) self::now(), $this->primaries)
        );
        $next = array_column($inbox['open'], 'next_ring_at');
        // Kanboard's clock can lag ours. If its read found nothing due, wait before retrying.
        $now = self::now();
        if ($checkedReminder && $inbox['reminders'] === []) {
            $this->reminderRetryAt = $now + 1;
        }
        $this->reminderAt = $next === [] ? null : max(
            $this->reminderRetryAt,
            $now + max(0, min($next) - microtime(true))
        );
    }

    private function hasDelivery(array $inbox): bool
    {
        return $inbox['messages'] !== [] || $inbox['reminders'] !== [] || $inbox['notice'] !== [];
    }

    private function defer(string $session, array $inbox): void
    {
        if ($this->hasDelivery($inbox)) {
            // Acknowledged items are never trimmed; canAcknowledge stops new reads once this session holds a budget.
            $batch = $this->withDeferred($session, $inbox, true);
            unset($this->deferred[$session]);
            $this->deferred[$session] = $batch;
            $this->boundKept($session);
        }
    }

    private static function bytes(array $value): int
    {
        return strlen(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Acknowledged items are never dropped to save memory. A session that already keeps a full
     * budget stops acknowledging: new messages stay unread on the board until its backlog is read.
     */
    private function canAcknowledge(string $session): bool
    {
        $held = 0;
        foreach ($this->clients as $client) {
            if (($client['held'][0] ?? null) === $session) {
                // A held answer comes back to its session if its hook closes unread.
                $held += $client['held'][2];
            }
        }
        return $held + self::bytes($this->returned[$session] ?? []) + self::bytes($this->deferred[$session] ?? []) < $this->answerBytes;
    }

    /** Answer an acknowledging client from what this session already keeps, with no board read. */
    private function serveBacklog(int $id, string $session): bool
    {
        $backlog = $this->withDeferred($session, $this->returned[$session] ?? self::emptyInbox(), true);
        unset($this->returned[$session]);
        if (!$this->hasDelivery($backlog)) {
            return false;
        }
        $this->respond($id, 200, $this->hold($id, $session, $backlog));
        return true;
    }

    /**
     * Other sessions' returned and deferred batches are dropped, longest-idle first, until the kept
     * total is within two answer budgets and 32 entries; the current session's batch is never
     * dropped (canAcknowledge bounds it). Dropped messages stay readable with chat_read room.
     */
    private function boundKept(string $session): void
    {
        $sizes = [];
        foreach (['returned', 'deferred'] as $store) {
            foreach ($this->$store as $key => $batch) {
                $sizes[] = [$store, $key, self::bytes($batch)];
            }
        }
        $total = array_sum(array_column($sizes, 2));
        foreach ($sizes as [$store, $key, $size]) {
            if ($total <= 2 * $this->answerBytes && count($this->returned) + count($this->deferred) <= self::RETURNED_SESSIONS) {
                break;
            }
            if ($key === $session) {
                continue;
            }
            fwrite(STDERR, "doorbell: dropped the $store answer of an idle session\n");
            unset($this->$store[$key]);
            $total -= $size;
        }
    }

    /**
     * Track an acknowledged answer until its client closes, and return its hook form. An answer
     * larger than one budget is sent in parts: the rest is kept for the session's next read.
     */
    private function hold(int $id, string $session, array $delivery): array
    {
        [$delivery, $rest] = $this->splitToBudget($delivery);
        if ($this->hasDelivery($rest)) {
            $this->keepReturned($session, $rest);
        }
        $size = self::bytes($this->hookInbox($delivery, true));
        $held = array_filter($this->clients, static fn (array $client): bool => isset($client['held']));
        $heldBytes = array_sum(array_map(static fn (array $client): int => $client['held'][2], $held));
        foreach (array_keys($held) as $oldest) {
            if (count($held) < self::HELD_LIMIT && $heldBytes + $size <= 2 * $this->answerBytes) {
                break;
            }
            // Recover the oldest answer rather than lose it; its client may then see it twice.
            $heldBytes -= $held[$oldest]['held'][2];
            unset($held[$oldest]);
            $this->close($oldest, true);
        }
        $this->clients[$id]['held'] = [$session, $delivery, $size];
        return $this->hookInbox($delivery, true);
    }

    /**
     * Keep a whole acknowledged answer for its session. The board has marked every item read, so
     * nothing is truncated; memory stays bounded by dropping the answers of the longest-idle other
     * sessions, which can still page them back with chat_read room.
     */
    private function keepReturned(string $session, array $delivery, bool $older = false): void
    {
        $kept = $this->returned[$session] ?? null;
        // A held answer that comes back is older than anything kept for its session since.
        $batch = $kept === null ? $delivery : ($older ? $this->merge($delivery, $kept) : $this->merge($kept, $delivery));
        unset($this->returned[$session]);
        $this->returned[$session] = $batch;
        $this->boundKept($session);
    }

    /** @return array{array, array} the oldest items that fit one budget in hook form, and the rest */
    private function splitToBudget(array $batch): array
    {
        $now = ['messages' => [], 'reminders' => [], 'notice' => []] + $batch;
        $rest = ['messages' => [], 'reminders' => [], 'open' => [], 'notice' => []];
        $size = self::bytes($this->hookInbox($now, true));
        $full = false;
        foreach (['messages', 'reminders', 'notice'] as $kind) {
            foreach ($batch[$kind] as $item) {
                // A notice is printed twice in hook form: as itself and as a display message.
                $cost = self::bytes([$item]) * ($kind === 'notice' ? 2 : 1) + 64;
                if ($full || ($size + $cost > $this->answerBytes && $this->hasDelivery($now))) {
                    $full = true;
                    $rest[$kind][] = $item;
                } else {
                    $now[$kind][] = $item;
                    $size += $cost;
                }
            }
        }
        return [$now, $rest];
    }

    private function takeReturned(string $session): array
    {
        $batch = $this->returned[$session];
        unset($this->returned[$session]);
        return $batch;
    }

    private function merge(array $first, array $second): array
    {
        foreach (['messages', 'reminders', 'notice'] as $kind) {
            $second[$kind] = array_merge($first[$kind], $second[$kind]);
        }
        return $second;
    }

    private function withDeferred(string $session, array $inbox, bool $ack): array
    {
        if (!isset($this->deferred[$session])) {
            return $inbox;
        }
        $deferred = $this->deferred[$session];
        if ($ack) {
            unset($this->deferred[$session]);
        }
        foreach (['messages', 'reminders', 'notice'] as $kind) {
            $inbox[$kind] = array_merge($deferred[$kind], $inbox[$kind]);
        }
        return $inbox;
    }

    private function hookInbox(array $inbox, bool $ack): array
    {
        if ($ack) {
            // The installed hooks only render messages and reminders. Give them a
            // display entry while retaining the typed notice for other consumers.
            foreach ($inbox['notice'] as $notice) {
                preg_match('/read_room (project:[0-9]+)$/D', $notice, $room);
                $inbox['messages'][] = [
                    'id' => 'notice', 'room' => $room[1] ?? 'system', 'from' => 'AgentChat',
                    'body' => $notice, 'ring' => false,
                ];
            }
        }
        return $inbox;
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

    private function close(int $id, bool $unread = false): void
    {
        if ($unread && isset($this->clients[$id]['held'])) {
            [$session, $delivery] = $this->clients[$id]['held'];
            $this->keepReturned($session, $delivery, older: true);
        }
        fclose($this->clients[$id]['socket']);
        unset($this->clients[$id]);
        if ($this->waiter === $id) {
            $this->waiter = null;
        }
    }

    private static function emptyInbox(): array
    {
        return ['messages' => [], 'reminders' => [], 'open' => [], 'notice' => []];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private function inboxTime(): float
    {
        return $this->inboxClock !== null ? ($this->inboxClock)() : self::now();
    }
}
