<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

use CurlHandle;
use CurlMultiHandle;

final class CurlLoop
{
    private const SOCKET_WAIT_SECONDS = 0.01;

    private readonly CurlMultiHandle $multi;
    private array $callbacks = [];
    private bool $added = false;

    public function __construct()
    {
        $this->multi = curl_multi_init();
    }

    public function add(CurlHandle $handle, callable $complete): void
    {
        curl_multi_add_handle($this->multi, $handle);
        $this->callbacks[spl_object_id($handle)] = $complete;
        $this->added = true;
    }

    public function tick(): void
    {
        $this->added = false;
        curl_multi_exec($this->multi, $running);
        while ($message = curl_multi_info_read($this->multi)) {
            $handle = $message['handle'];
            $id = spl_object_id($handle);
            $complete = $this->callbacks[$id];
            unset($this->callbacks[$id]);
            curl_multi_remove_handle($this->multi, $handle);
            $complete($handle, $message['result']);
        }
    }

    /** Return the time left to wait on PHP socket streams. */
    public function wait(float $now, float $deadline): float
    {
        if ($this->added) {
            return 0;
        }
        if ($this->callbacks === []) {
            return max(0, $deadline - $now);
        }

        // PHP cannot select cURL and PHP streams together. Bound the cURL wait
        // so the listener stays responsive while either upstream is quiet.
        $until = min($deadline, $now + self::SOCKET_WAIT_SECONDS);
        $timeout = $until - $now;
        if ($timeout <= 0 || curl_multi_select($this->multi, $timeout) > 0) {
            return 0;
        }
        return max(0, $until - hrtime(true) / 1e9);
    }
}
