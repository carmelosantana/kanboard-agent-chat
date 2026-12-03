<?php

declare(strict_types=1);

use AgentChat\Doorbell\Config;
use AgentChat\Doorbell\CurlLoop;
use AgentChat\Doorbell\Doorbell;
use AgentChat\Doorbell\EventStream;
use AgentChat\Doorbell\Kanboard;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/lib/Config.php';
require __DIR__.'/lib/CurlLoop.php';
require __DIR__.'/lib/Kanboard.php';
require __DIR__.'/lib/EventStream.php';
require __DIR__.'/lib/Skills.php';
require __DIR__.'/lib/WakeGuard.php';
require __DIR__.'/lib/Doorbell.php';

$agent = getenv('DOORBELL_AGENT') ?: '';
$tokenFile = getenv('DOORBELL_TOKEN_FILE') ?: '';
$boardUrl = rtrim(getenv('DOORBELL_KANBOARD') ?: '', '/');
$streamUrl = getenv('DOORBELL_STREAM_URL') ?: $boardUrl.'/realtime/v1/events';
$host = getenv('DOORBELL_HOST') ?: '127.0.0.1';
$port = getenv('DOORBELL_PORT') ?: '4177';
$stateDir = getenv('STATE_DIRECTORY');
$answerBytes = filter_var(getenv('DOORBELL_ANSWER_BYTES') ?: Kanboard::ANSWER_BYTES, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1 << 20]]);
$token = Config::readToken($tokenFile);

if (!extension_loaded('curl') || !preg_match('/^[A-Za-z0-9_.-]+$/D', $agent)
    || $token === null || !Config::validUrl($boardUrl) || !Config::validUrl($streamUrl)
    || !str_starts_with($host, '127.') || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    || filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false
    || $answerBytes === false) {
    fwrite(STDERR, "doorbell: configure the agent, private token file and HTTPS or loopback URLs, and enable PHP cURL\n");
    exit(1);
}

$server = @stream_socket_server("tcp://$host:$port", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "doorbell: cannot listen on $host:$port: $error\n");
    exit(1);
}

$authorization = 'Basic '.base64_encode("$agent:$token");
$curl = new CurlLoop();
$board = new Kanboard($boardUrl, $authorization, $curl, $answerBytes);
$events = new EventStream($board, $streamUrl, $curl);
$stateFile = $stateDir ? $stateDir.'/orchestrator' : null;
(new Doorbell($board, $events, $curl, $authorization, $stateFile, $agent, answerBytes: $answerBytes))->serve($server);
