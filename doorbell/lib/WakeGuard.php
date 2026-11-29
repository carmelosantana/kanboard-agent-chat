<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

/** Bounds automatic wakes and drops duplicate text from wake responses. */
final class WakeGuard
{
    private const WINDOW = 600;
    private const SENDER_LIMIT = 10;
    private const WORKER_LIMIT = 2;

    private array $wakes = [];
    private array $last = [];
    private array $workers = [];

    public function __construct(private readonly string $agent = '') {}

    /**
     * The inbox exposes a lead's ringing messages as open tasks. The project claim can also
     * identify the primary in rooms where this doorbell has forwarded a claim.
     */
    public function filter(array $inbox, int $now, array $primaries = []): array
    {
        $tasks = array_column($inbox['open'], null, 'message_id');
        $messages = [];
        $rang = false;
        foreach ($inbox['messages'] as $message) {
            $room = $message['room'];
            $sender = $message['from'];
            $primary = $primaries[$room] ?? null;
            $lead = isset($tasks[$message['id']]) || $sender === $primary;
            $worker = !$lead && $this->agent !== $primary;
            $recipients = $message['to'] ?? [];
            sort($recipients, SORT_STRING);
            $fingerprint = hash('sha256', serialize([$sender, $recipients, $message['body']]));
            $previous = $this->last[$room] ?? null;
            if (!$lead && $previous !== null && $previous[0] === $fingerprint && $previous[1] > $now - self::WINDOW) {
                continue;
            }
            if ($message['ring'] ?? false) {
                $recent = array_values(array_filter($this->wakes[$sender] ?? [], static fn (int $at): bool => $at > $now - self::WINDOW));
                if (count($recent) < self::SENDER_LIMIT && (!$worker || ($this->workers[$room] ?? 0) < self::WORKER_LIMIT)) {
                    $rang = true;
                    $recent[] = $now;
                    $this->wakes[$sender] = $recent;
                    if ($worker) {
                        $this->workers[$room] = ($this->workers[$room] ?? 0) + 1;
                    }
                }
            }
            if ($lead) {
                unset($this->workers[$room]);
            }
            $this->last[$room] = [$fingerprint, $now];
            $messages[] = $message;
        }

        // read_inbox acknowledges a batch. Include held messages if a genuine ring
        // or reminder is already waking the hook so those deliveries are still visible.
        $inbox['messages'] = $rang || $inbox['reminders'] !== [] ? $messages : [];
        return $inbox;
    }
}
