<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

use CurlHandle;
use CurlMultiHandle;

/** One user stream. The hub ticket is single use, so every retry asks Kanboard for a new one. */
final class EventStream
{
    private const RETRY_SECONDS = 0.25;
    private const MAX_RETRY_SECONDS = 10.0;
    private const LOCAL_WAIT_SECONDS = 0.025;

    private readonly CurlMultiHandle $multi;
    private ?CurlHandle $connection = null;
    private string $cursor = '';
    private string $buffer = '';
    private bool $connected = false;
    private bool $rang = false;
    private float $retryAt = 0;
    private float $delay = self::RETRY_SECONDS;

    public function __construct(private readonly Kanboard $board, private readonly string $url)
    {
        $this->multi = curl_multi_init();
    }

    /** Block for SSE activity and return the remaining time to wait on local sockets. */
    public function wait(float $now, float $deadline): float
    {
        if ($this->connection === null) {
            return max(0, min($deadline, $this->retryAt) - $now);
        }
        // PHP cannot select curl sockets and PHP streams together. Bound the curl
        // wait so a local hook gets serviced promptly even on a quiet event stream.
        $until = min($deadline, $now + self::LOCAL_WAIT_SECONDS);
        $timeout = $until - $now;
        if ($timeout <= 0 || curl_multi_select($this->multi, $timeout) > 0) {
            return 0;
        }
        // Curl can return early when it has no descriptors yet.
        return max(0, $until - hrtime(true) / 1e9);
    }

    public function tick(float $now): bool
    {
        if ($this->connection === null && $now >= $this->retryAt) {
            $this->open();
            if ($this->connection === null) {
                $this->retry(hrtime(true) / 1e9);
            }
        }
        if ($this->connection !== null) {
            curl_multi_exec($this->multi, $running);
            if (!$running) {
                curl_multi_remove_handle($this->multi, $this->connection);
                $this->connection = null;
                $this->retry($now);
            }
        }
        $rang = $this->rang;
        $this->rang = false;
        return $rang;
    }

    private function open(): void
    {
        $ticket = $this->board->ticket();
        if ($ticket === null) {
            return;
        }
        $query = ['ticket' => $ticket];
        if ($this->cursor !== '') {
            $query['after'] = $this->cursor;
        }

        $this->connected = false;
        $this->buffer = '';
        $this->connection = curl_init($this->url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        curl_setopt_array($this->connection, [
            CURLOPT_HTTPHEADER => ['Accept: text/event-stream'],
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 90,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $bytes): int {
                if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200
                    || !str_starts_with((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE), 'text/event-stream')) {
                    return 0;
                }
                return $this->consume($bytes);
            },
        ]);
        if (strtolower((string) parse_url($this->url, PHP_URL_SCHEME)) === 'http') {
            curl_setopt($this->connection, CURLOPT_PROXY, '');
        }
        curl_multi_add_handle($this->multi, $this->connection);
    }

    private function retry(float $now): void
    {
        $this->retryAt = $now + $this->delay;
        $this->delay = min(self::MAX_RETRY_SECONDS, 2 * $this->delay);
    }

    private function consume(string $bytes): int
    {
        if (!$this->connected) {
            // Check for queued rings on startup and after each reconnect.
            $this->rang = true;
            $this->connected = true;
            $this->delay = self::RETRY_SECONDS;
        }
        $this->buffer .= $bytes;
        while (preg_match('/\r?\n\r?\n/', $this->buffer, $separator, PREG_OFFSET_CAPTURE)) {
            [$delimiter, $offset] = $separator[0];
            $frame = substr($this->buffer, 0, $offset);
            $this->buffer = substr($this->buffer, $offset + strlen($delimiter));
            $this->event($frame);
        }
        return strlen($this->buffer) <= 65536 ? strlen($bytes) : 0;
    }

    private function event(string $frame): void
    {
        if (!preg_match('/^id: ?([A-Za-z0-9]+-[0-9]+)\r?$/m', $frame, $id) || $id[1] === $this->cursor) {
            return;
        }
        $this->cursor = $id[1];
        if (!preg_match('/^event: ?rang\r?$/m', $frame)) {
            return;
        }
        preg_match_all('/^data: ?([^\r\n]*)/m', $frame, $lines);
        $event = json_decode(implode("\n", $lines[1]), true);
        $hint = $event['data'] ?? null;
        if (($hint['type'] ?? null) === 'rang' && is_int($hint['user_id'] ?? null)
            && is_string($hint['room'] ?? null) && preg_match('/^project:[1-9][0-9]*$/D', $hint['room'])) {
            $this->rang = true;
        }
    }
}
