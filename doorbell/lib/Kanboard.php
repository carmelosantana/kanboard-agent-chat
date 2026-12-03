<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

use CurlHandle;

final class Kanboard
{
    /** Default byte budget for one answer: a Kanboard response, or one session's kept batch. */
    public const ANSWER_BYTES = 8 << 20;

    public function __construct(
        private readonly string $base,
        private readonly string $authorization,
        private readonly CurlLoop $curl,
        /** No Kanboard response that marks nothing read may be larger than the doorbell's answer budget. */
        private readonly int $responseBytes = self::ANSWER_BYTES,
    ) {}

    public function ticket(callable $complete): void
    {
        $this->request('POST', '/realtime/ticket', null, static function (int $status, ?array $result) use ($complete): void {
            $ticket = $result['ticket'] ?? null;
            $complete($status === 200 && is_string($ticket) && $ticket !== '' ? $ticket : null);
        });
    }

    public function orchestrator(callable $complete): void
    {
        $this->request('GET', '/agentchat/orchestrator', null, $complete);
    }

    public function reportSkills(array $skills, callable $complete): void
    {
        $this->request('POST', '/agentchat/skills', ['skills' => $skills], $complete);
    }

    /**
     * $bounded false receives the response whole: a read that acknowledges has already changed the
     * board, so refusing it would lose what it marked read. The board bounds such a read itself.
     */
    public function tool(string $name, array $arguments, callable $complete, bool $bounded = true): void
    {
        $this->request('POST', '/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], static function (int $status, ?array $reply) use ($name, $complete): void {
            $complete(...self::toolResult($name, $status, $reply));
        }, $bounded);
    }

    private static function toolResult(string $name, int $status, ?array $reply): array
    {
        if ($status === 401 || $status === 403) {
            return [401, ['error' => 'Kanboard refused the credential']];
        }
        $result = $reply['result'] ?? null;
        if ($status !== 200 || !is_array($result)) {
            return [503, ['error' => 'Kanboard tool unavailable']];
        }
        $text = $result['content'][0]['text'] ?? '';
        $data = $result['structuredContent'] ?? json_decode($text, true);
        if ($result['isError'] ?? false) {
            return [$name === 'chat_write' ? 409 : 503, ['error' => $data['message'] ?? ($text ?: 'Kanboard tool refused the request')]];
        }
        if (!is_array($data)) {
            return [503, ['error' => 'Invalid Kanboard tool response']];
        }
        return [200, $data];
    }

    private function request(string $method, string $route, ?array $body, callable $complete, bool $bounded = true): void
    {
        $request = curl_init($this->base.$route);
        curl_setopt_array($request, [
            CURLOPT_HTTPHEADER => ["Authorization: $this->authorization", 'Content-Type: application/json', 'Accept: application/json, text/event-stream'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if (!$bounded) {
            // Losing an acknowledging response loses what it marked read, so give a large one time to arrive.
            curl_setopt($request, CURLOPT_TIMEOUT, 30);
        } else {
            curl_setopt_array($request, [
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => fn ($handle, int $total, int $received): int
                    => max($total, $received) > $this->responseBytes ? 1 : 0,
            ]);
        }
        if ($method === 'POST') {
            curl_setopt($request, CURLOPT_POSTFIELDS, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        }
        if (strtolower((string) parse_url($this->base, PHP_URL_SCHEME)) === 'http') {
            curl_setopt($request, CURLOPT_PROXY, '');
        }
        $this->curl->add($request, static function (CurlHandle $handle, int $result) use ($complete): void {
            if ($result === CURLE_ABORTED_BY_CALLBACK) {
                fwrite(STDERR, "doorbell: refused a Kanboard response over the answer budget\n");
            }
            $response = $result === CURLE_OK ? json_decode((string) curl_multi_getcontent($handle), true) : null;
            $status = $result === CURLE_OK ? curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0;
            $complete($status, is_array($response) ? $response : null);
        });
    }
}
