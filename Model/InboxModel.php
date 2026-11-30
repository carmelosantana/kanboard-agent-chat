<?php

namespace Kanboard\Plugin\AgentChat\Model;

use Kanboard\Core\Base;
use PDO;
use Throwable;

/** Project room deliveries are addressed to users. The caller supplies the session's claimed projects. */
final class InboxModel extends Base
{
    /**
     * Queue a persisted room post for the project's agent user IDs, including agents without a slot.
     * The primary, when set, is also a lead. Returns the user IDs newly rung by this post.
     *
     * @param list<int|numeric-string> $agentIds
     * @return list<int>
     */
    public function recordPost(int $messageId, array $agentIds, ?int $primaryUserId = null, ?int $now = null): array
    {
        $message = (new MessageModel($this->container))->getById($messageId);
        if ($message === null || $message['visibility'] !== 'room' || $message['status'] !== 'done') {
            return [];
        }
        $roomId = (int) $message['room_id'];
        $room = (new RoomModel($this->container))->get($roomId);
        if ($room === null || $room['kind'] !== 'project') {
            return [];
        }

        $sender = (int) $message['sender_id'];
        $lead = $message['sender_kind'] === 'human' || ($sender > 0 && $sender === $primaryUserId);
        $mentions = self::mentions($message['body_text']);
        $policy = new AccessPolicy($this->container);
        $recipients = [];
        foreach (array_unique($agentIds) as $userId) {
            $userId = (int) $userId;
            if ($userId === $sender || ! $policy->canView($userId, (int) $room['project_id'])) {
                continue;
            }
            $user = $this->userModel->getById($userId);
            if (empty($user)) {
                continue;
            }
            $recipients[$userId] = in_array(strtolower($user['username']), $mentions, true);
        }

        $pdo = $this->db->getConnection();
        $rings = new RingModel($this->container);
        $now ??= (int) $message['created_at'];
        return $this->atomic(function () use ($pdo, $rings, $sender, $roomId, $messageId, $recipients, $lead, $now): array {
            $rings->closeOnPost($sender, $roomId, $messageId);
            // MySQL dedupe relies on PicoDb leaving MYSQL_ATTR_FOUND_ROWS off so no-op updates count as zero.
            $conflict = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? 'ON DUPLICATE KEY UPDATE acked = acked'
                : 'ON CONFLICT (user_id, message_id) DO NOTHING';
            $insert = $pdo->prepare("INSERT INTO agentchat_inbox (user_id, message_id, ring, task_state, next_ring_at)
                VALUES (?, ?, ?, ?, ?) $conflict");

            $rang = [];
            foreach ($recipients as $userId => $ring) {
                [$state, $next] = $ring && $lead
                    ? $rings->newTask($userId, $roomId, $messageId, $now)
                    : [null, null];
                $insert->execute([$userId, $messageId, (int) $ring, $state, $next]);
                if ($ring && $insert->rowCount() === 1) {
                    $rang[] = $userId;
                }
            }
            return $rang;
        });
    }

    /**
     * Read the user's deliveries in the projects assigned to this session by its parent slots.
     * An empty project list is a session with no assignments. Access is checked again on each read.
     *
     * @param list<int> $projectIds
     * @return array{messages: array, reminders: array, open: array}
     */
    public function readInbox(int $userId, array $projectIds, bool $ack = false, bool $ifRing = false, ?int $now = null): array
    {
        $policy = new AccessPolicy($this->container);
        $projects = array_values(array_filter(array_unique($projectIds), fn (int $id) => $policy->canView($userId, $id)));
        if ($projects === []) {
            return ['messages' => [], 'reminders' => [], 'open' => []];
        }

        $select = "SELECT m.id, m.sender_id, m.sender_kind, m.metadata, m.body_text, m.created_at, u.username,
                r.project_id, i.acked, i.ring, i.task_state, i.rerings, i.next_ring_at
            FROM agentchat_inbox i
            JOIN agentchat_messages m ON m.id = i.message_id
            JOIN agentchat_rooms r ON r.id = m.room_id
            LEFT JOIN users u ON u.id = m.sender_id
            WHERE i.user_id = ? AND r.kind = 'project' AND m.visibility = 'room' AND m.status = 'done'
                AND r.project_id = ?";
        // Open tasks whose messages were already delivered do not consume the pending delivery limit.
        $page = $this->db->getConnection()->prepare(
            "SELECT * FROM ($select AND i.acked = 0 ORDER BY m.id LIMIT 200) pending
            UNION ALL
            $select AND i.acked = 1 AND i.task_state = 'open'"
        );
        $rows = [];
        foreach ($projects as $projectId) {
            $page->execute([$userId, $projectId, $userId, $projectId]);
            array_push($rows, ...$page->fetchAll(PDO::FETCH_ASSOC));
            $page->closeCursor();
        }
        usort($rows, static fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

        $read = fn () => $this->deliver($rows, $userId, $ack, $ifRing, $now ?? time());
        return $rows !== [] ? $this->atomic($read) : $read();
    }

    /** The latest completed room messages before an optional id, oldest first. */
    public function readRoom(int $userId, int $projectId, ?int $before = null, int $limit = 50): array
    {
        if (! (new AccessPolicy($this->container))->canView($userId, $projectId)) {
            return [];
        }
        $room = (new RoomModel($this->container))->findForProject($projectId);
        if ($room === null) {
            return [];
        }

        $query = $this->db->table(MessageModel::TABLE)
            ->columns('agentchat_messages.id', 'sender_id', 'sender_kind', 'metadata', 'body_text', 'agentchat_messages.created_at', 'users.username')
            ->join('users', 'id', 'sender_id')
            ->eq('room_id', (int) $room['id'])->eq('visibility', 'room')->eq('status', 'done');
        if ($before !== null) {
            $query->lt('agentchat_messages.id', $before);
        }
        $rows = $query->desc('agentchat_messages.id')->limit(max(1, min(200, $limit)))->findAll();
        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'from' => self::senderName($row),
            'body' => $row['body_text'],
            'created_at' => (int) $row['created_at'],
        ] + self::replyHint($row), array_reverse($rows));
    }

    private function deliver(array $rows, int $userId, bool $ack, bool $ifRing, int $now): array
    {
        $mark = $this->db->getConnection()->prepare(
            'UPDATE agentchat_inbox SET acked = 1 WHERE user_id = ? AND message_id = ? AND acked = 0'
        );
        // Claim ringing rows first. A concurrent reader that loses those claims must leave
        // ordinary messages pending unless it delivers a reminder or was asked for all messages.
        $rang = [];
        foreach ($rows as $row) {
            if ($row['ring'] && ! $row['acked'] && $this->take($mark, $userId, (int) $row['id'], $ack)) {
                $rang[(int) $row['id']] = true;
            }
        }

        $out = ['messages' => []] + (new RingModel($this->container))->readTasks($userId, $rows, $now, $ack);
        if ($ifRing && $rang === [] && $out['reminders'] === []) {
            return $out;
        }

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($rang[$id]) || (! $row['ring'] && ! $row['acked'] && $this->take($mark, $userId, $id, $ack))) {
                $out['messages'][] = [
                    'id' => $id,
                    'room' => 'project:'.$row['project_id'],
                    'from' => self::senderName($row),
                    'to' => self::mentions($row['body_text']),
                    'body' => $row['body_text'],
                    'created_at' => (int) $row['created_at'],
                    'ring' => (bool) $row['ring'],
                ] + self::replyHint($row);
            }
        }
        return $out;
    }

    private function take(\PDOStatement $mark, int $userId, int $messageId, bool $ack): bool
    {
        if (! $ack) {
            return true;
        }
        $mark->execute([$userId, $messageId]);
        return $mark->rowCount() === 1;
    }

    /** @return list<string> */
    private static function mentions(string $body): array
    {
        preg_match_all('/(?<![\w.-])@([A-Za-z0-9_.-]+)/', $body, $matches);
        $names = array_map(static fn (string $name) => strtolower(rtrim($name, '.')), $matches[1]);
        return array_values(array_unique(array_filter($names, 'strlen')));
    }

    public static function replyHint(array $row): array
    {
        if ($row['sender_kind'] !== 'agent' || $row['metadata'] === null) {
            return [];
        }
        $session = json_decode($row['metadata'], true)['sender_session'] ?? null;
        return is_string($session) && $session !== '' ? ['sender_session' => $session] : [];
    }

    public static function senderName(array $row): string
    {
        return $row['username'] ?? ($row['sender_id'] === null ? $row['sender_kind'] : 'user:'.$row['sender_id']);
    }

    private function atomic(callable $write): array
    {
        $pdo = $this->db->getConnection();
        if ($pdo->inTransaction()) {
            return $write();
        }

        $pdo->beginTransaction();
        try {
            $result = $write();
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }
}
