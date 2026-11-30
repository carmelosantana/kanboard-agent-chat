<?php

namespace Kanboard\Plugin\AgentChat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Agents\Model\AgentTable;
use PDO;
use Throwable;

/** Project room deliveries are addressed to users. The caller supplies the session's claimed projects. */
final class InboxModel extends Base
{
    public const AWAITING_PRIMARY = 'agentchat_awaiting_primary';
    public const QUEUE_NOTICE = 'agentchat_primary_queue_notice';
    private const PRIMARY_QUEUE_LIMIT = 20;

    /** Read before opening the transaction in case the optional roster table is unavailable. @return list<int> */
    public function rosterAgentIds(): array
    {
        $key = ParticipantResolver::ROSTER_OVERRIDE;
        $class = $this->container->offsetExists($key) ? (string) $this->container[$key] : AgentTable::class;
        if (! class_exists($class)) {
            return [];
        }
        try {
            return array_map('intval', array_column((new $class($this->container))->getAll(), 'agent_user_id'));
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<int> $agentIds */
    public function isEligiblePrimary(int $projectId, ?int $userId, array $agentIds): bool
    {
        return in_array($userId, $agentIds, true) && (new AccessPolicy($this->container))->canView($userId, $projectId);
    }

    /**
     * Queue a room post for roster agents even if they have no slot. Human posts ring the
     * primary and mentions. Agent posts ring mentions. Returns the user IDs newly rung.
     *
     * @param list<int|numeric-string> $agentIds Roster recipient candidates.
     * @param ?int $primaryUserId The eligible primary, supplied by the caller.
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

        $projectId = (int) $room['project_id'];
        $agentIds = array_unique(array_map('intval', $agentIds));
        $sender = (int) $message['sender_id'];
        $human = $message['sender_kind'] === 'human';
        $lead = $human || ($sender > 0 && $sender === $primaryUserId);
        $mentions = self::mentions($message['body_text']);
        $policy = new AccessPolicy($this->container);
        $recipients = [];
        foreach ($agentIds as $userId) {
            if ($userId === $sender || ! $policy->canView($userId, $projectId)) {
                continue;
            }
            $user = $this->userModel->getById($userId);
            if (empty($user)) {
                continue;
            }
            $recipients[$userId] = ($human && $userId === $primaryUserId)
                || in_array(strtolower($user['username']), $mentions, true);
        }

        $rings = new RingModel($this->container);
        $now ??= (int) $message['created_at'];
        $queueForPrimary = $human && $agentIds !== [] && $primaryUserId === null;
        return $this->atomic(function () use ($rings, $sender, $roomId, $messageId, $recipients, $lead, $now, $queueForPrimary, $message): array {
            $rings->closeOnPost($sender, $roomId, $messageId);
            if ($queueForPrimary) {
                $metadata = json_decode($message['metadata'] ?? '{}') ?? new \stdClass();
                $metadata->{self::AWAITING_PRIMARY} = true;
                $this->saveQueueMetadata($messageId, $metadata);
            }

            $insert = $this->prepareDeliveryInsert();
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

    /** Called under the project lock. @param list<int> $agentIds */
    public function deliverQueuedPrimary(int $projectId, int $userId, array $agentIds, int $now): bool
    {
        // An ineligible assignment leaves the flags for the next eligible roster primary.
        if (! $this->isEligiblePrimary($projectId, $userId, $agentIds)) {
            return false;
        }
        $room = (new RoomModel($this->container))->findForProject($projectId);
        if ($room === null) {
            return false;
        }
        $roomId = (int) $room['id'];
        $candidates = $this->db->table(MessageModel::TABLE)->columns('id', 'sender_id', 'metadata')
            ->eq('room_id', $roomId)->eq('sender_kind', 'human')->eq('visibility', 'room')->eq('status', 'done')
            ->like('metadata', '%"'.self::AWAITING_PRIMARY.'":true%')->asc('id')->findAll();
        $queued = [];
        foreach ($candidates as $message) {
            $metadata = json_decode($message['metadata']);
            if (($metadata->{self::AWAITING_PRIMARY} ?? false) === true) {
                $message['metadata'] = $metadata;
                $queued[] = $message;
            }
        }
        if ($queued === []) {
            return false;
        }

        $omitted = max(0, count($queued) - self::PRIMARY_QUEUE_LIMIT);
        $last = array_key_last($queued);
        $rings = new RingModel($this->container);
        $insert = $this->prepareDeliveryInsert();
        $pdo = $this->db->getConnection();
        $promote = $pdo->prepare(
            'UPDATE agentchat_inbox SET ring = 1, task_state = ?, next_ring_at = ?
            WHERE user_id = ? AND message_id = ? AND ring = 0 AND acked = 0'
        );
        $skip = $pdo->prepare('UPDATE agentchat_inbox SET acked = 1 WHERE user_id = ? AND message_id = ? AND ring = 0 AND acked = 0');
        $rang = false;
        foreach ($queued as $offset => $message) {
            $metadata = $message['metadata'];
            $id = (int) $message['id'];
            unset($metadata->{self::AWAITING_PRIMARY});
            if ($offset === $last && $omitted > 0) {
                // The notice can be read even when this post has no pending inbox delivery.
                $metadata->{self::QUEUE_NOTICE} = ['user_id' => $userId, 'omitted' => $omitted];
            }
            if ($offset < $omitted || (int) $message['sender_id'] === $userId) {
                // Skip the primary's ordinary copies of omitted posts. Explicit mentions keep their delivery.
                if ($offset < $omitted) {
                    $skip->execute([$userId, $id]);
                }
                $this->saveQueueMetadata($id, $metadata);
                continue;
            }

            [$state, $next] = $rings->newTask($userId, $roomId, $id, $now);
            // An unread ordinary delivery can become a ring. An acknowledgment or a
            // mention already delivered the message and keeps its original inbox state.
            $promote->execute([$state, $next, $userId, $id]);
            $newlyRung = $promote->rowCount() === 1;
            if (! $newlyRung) {
                $insert->execute([$userId, $id, 1, $state, $next]);
                $newlyRung = $insert->rowCount() === 1;
            }
            $this->saveQueueMetadata($id, $metadata);
            $rang = $newlyRung || $rang;
        }
        return $rang;
    }

    private function prepareDeliveryInsert(): \PDOStatement
    {
        $pdo = $this->db->getConnection();
        // MySQL dedupe relies on PicoDb leaving MYSQL_ATTR_FOUND_ROWS off so no-op updates count as zero.
        $conflict = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE acked = acked'
            : 'ON CONFLICT (user_id, message_id) DO NOTHING';
        return $pdo->prepare("INSERT INTO agentchat_inbox (user_id, message_id, ring, task_state, next_ring_at)
            VALUES (?, ?, ?, ?, ?) $conflict");
    }

    private function saveQueueMetadata(int $messageId, object $metadata, ?string $previous = null): bool
    {
        $json = (array) $metadata === [] ? null : MessageModel::encodeMetadata((array) $metadata);
        $match = $previous === null ? '' : ' AND metadata = ?';
        $update = $this->db->getConnection()->prepare('UPDATE agentchat_messages SET metadata = ? WHERE id = ?'.$match);
        $update->execute($previous === null ? [$json, $messageId] : [$json, $messageId, $previous]);
        return $update->rowCount() === 1;
    }

    /**
     * Read the user's deliveries in the projects assigned to this session by its parent slots.
     * An empty project list is a session with no assignments. Access is checked again on each read.
     *
     * @param list<int> $projectIds
     * @return array{messages: array, reminders: array, open: array, notice?: list<string>}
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

        return $this->atomic(function () use ($rows, $userId, $projects, $ack, $ifRing, $now): array {
            $out = $this->deliver($rows, $userId, $ack, $ifRing, $now ?? time());
            $notices = $this->readQueueNotices($userId, $projects, $ack);
            if ($notices !== []) {
                $out['notice'] = $notices;
            }
            return $out;
        });
    }

    /** @param list<int> $projects @return list<string> */
    private function readQueueNotices(int $userId, array $projects, bool $ack): array
    {
        $projectParams = implode(', ', array_fill(0, count($projects), '?'));
        $query = $this->db->getConnection()->prepare(
            "SELECT m.id, m.metadata, r.project_id FROM agentchat_rooms r
            JOIN agentchat_messages m ON m.room_id = r.id
            WHERE r.kind = 'project' AND r.project_id IN ($projectParams)
                AND m.visibility = 'room' AND m.status = 'done' AND m.metadata LIKE ?
            ORDER BY m.id"
        );
        $query->execute([...$projects, '%"'.self::QUEUE_NOTICE.'":%']);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();

        $notices = [];
        foreach ($rows as $row) {
            $metadata = json_decode($row['metadata']);
            $notice = $metadata->{self::QUEUE_NOTICE} ?? null;
            if (($notice->user_id ?? null) !== $userId) {
                continue;
            }
            unset($metadata->{self::QUEUE_NOTICE});
            // A competing acknowledging read can remove the same notice first.
            if ($ack && ! $this->saveQueueMetadata((int) $row['id'], $metadata, $row['metadata'])) {
                continue;
            }
            $label = $notice->omitted === 1 ? 'post' : 'posts';
            $notices[] = "{$notice->omitted} older $label not shown — read_room project:{$row['project_id']}";
        }
        return $notices;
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
