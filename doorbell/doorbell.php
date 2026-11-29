<?php

declare(strict_types=1);

use AgentChat\Doorbell\Doorbell;
use AgentChat\Doorbell\EventStream;
use AgentChat\Doorbell\Kanboard;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/lib/Kanboard.php';
require __DIR__.'/lib/EventStream.php';
require __DIR__.'/lib/WakeGuard.php';
require __DIR__.'/lib/Doorbell.php';

$agent = getenv('DOORBELL_AGENT') ?: '';
$tokenFile = getenv('DOORBELL_TOKEN_FILE') ?: '';
$boardUrl = rtrim(getenv('DOORBELL_KANBOARD') ?: '', '/');
$streamUrl = getenv('DOORBELL_STREAM_URL') ?: $boardUrl.'/realtime/v1/events';
$host = getenv('DOORBELL_HOST') ?: '127.0.0.1';
$port = getenv('DOORBELL_PORT') ?: '4177';
$stateDir = getenv('STATE_DIRECTORY');
$token = $tokenFile !== '' && is_file($tokenFile) ? trim((string) @file_get_contents($tokenFile)) : '';

$validUrl = static fn (string $url): bool => filter_var($url, FILTER_VALIDATE_URL) !== false
    && preg_match('~^https?://~i', $url) && strpbrk($url, "?#") === false
    && parse_url($url, PHP_URL_USER) === null;
if (!extension_loaded('curl') || !preg_match('/^[A-Za-z0-9_.-]+$/D', $agent)
    || $token === '' || preg_match('/[[:cntrl:]]/', $token)
    || !$validUrl($boardUrl) || !$validUrl($streamUrl)
    || !str_starts_with($host, '127.') || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    || filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
    fwrite(STDERR, "doorbell: configure the agent, token file and Kanboard URL, and enable PHP cURL\n");
    exit(1);
}

$server = @stream_socket_server("tcp://$host:$port", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "doorbell: cannot listen on $host:$port: $error\n");
    exit(1);
}

$authorization = 'Basic '.base64_encode("$agent:$token");
$board = new Kanboard($boardUrl, $authorization);
$events = new EventStream($board, $streamUrl);
$stateFile = $stateDir ? $stateDir.'/orchestrator' : null;
(new Doorbell($board, $events, $authorization, $stateFile, $agent))->serve($server);
