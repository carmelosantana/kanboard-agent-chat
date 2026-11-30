<?php

namespace Kanboard\Plugin\AgentChat\Model;

use ChatParts\Model\Message;
use ChatParts\Model\MessageStatus;
use ChatParts\Model\Participant;
use ChatParts\Model\Part\Part;
use ChatParts\Model\Part\TextPart;
use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Agents\Model\AgentTable;
use RuntimeException;
use Throwable;

/**
 * Chat messages: a participant, a status and an ordered list of chatparts parts, stored as the
 * JSON of each part's toArray(); body_text is the derived plain text (text parts only).
 *
 * Senders: `human` and `agent` are Kanboard users (sender_id = user id); `bot` (participant
 * bot:project) and `system` have sender_id NULL. Columns SQLite does not enforce (VARCHAR
 * lengths, enums) are validated here; anything invalid is an InvalidArgumentException.
 */
class MessageModel extends Base
{
    public const TABLE = 'agentchat_messages';
    public const MAX_BODY = 8000;
    /** Bytes of raw body a sender may submit (web send, chatSendMessage); larger is refused before create(). */
    public const MAX_REQUEST_BYTES = 65536;
    public const SENDER_KINDS = ['human', 'agent', 'bot', 'system'];
    public const VISIBILITIES = ['room', 'private'];
    private const OPTIONS = ['client_msg_id', 'visibility', 'private_to', 'task_id', 'reply_to', 'status', 'metadata', 'sender_session'];
    private const CLIENT_MSG_ID = '/^[A-Za-z0-9_-]{1,64}$/';

    /** @var array<int, string> user id => display name, per instance */
    private array $names = [];

    /** Whitespace trimmed before counting: ASCII and Unicode spaces, zero-width space, BOM. */
    private const EDGE_SPACE = '/^[\p{Z}\s\x{200B}\x{FEFF}]+|[\p{Z}\s\x{200B}\x{FEFF}]+$/u';

    /**
     * Error text for a body that is not valid UTF-8, holds a NUL byte, or is outside
     * 1..8000 characters once Unicode whitespace is trimmed from both ends; null when it is fine.
     */
    public static function validateBody(string $body): ?string
    {
        if (! mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            return t('This message contains characters that cannot be sent.');
        }
        $length = mb_strlen((string) preg_replace(self::EDGE_SPACE, '', $body), 'UTF-8');
        if ($length === 0) {
            return t('Write a message first.');
        }
        if ($length > self::MAX_BODY) {
            return t('Messages are limited to %d characters.', self::MAX_BODY);
        }
        return null;
    }

    /** Stores a message and returns its id. @see self::createWithRings() */
    public function create(int $roomId, Participant $p, array $parts, array $opts = []): int
    {
        return $this->createWithRings($roomId, $p, $parts, $opts)['id'];
    }

    /**
     * Stores a message and returns its id and newly rung user IDs. Human and agent bodies must pass validateBody();
     * bot and system messages may start empty (a bot draft is filled by update()).
     * A client_msg_id already used by the same sender in the same room returns that message's
     * id with an empty rang list.
     *
     * @param list<Part> $parts
     * Pass sender_session for agent posts on the session-based chat surface. The legacy room
     * API and browser composer use their existing Kanboard user authentication.
     *
     * @param array{client_msg_id?: string, visibility?: string, private_to?: int, task_id?: int, reply_to?: int, status?: string, metadata?: array, sender_session?: string} $opts
     * @return array{id: int, rang: list<int>}
     */
    public function createWithRings(int $roomId, Participant $p, array $parts, array $opts = []): array
    {
        if ($unknown = array_diff(array_keys($opts), self::OPTIONS)) {
            throw new InvalidArgumentException('Unknown message option: '.implode(', ', $unknown).'.');
        }
        [$senderKind, $senderId] = $this->sender($p);
        $this->assertPartList($parts);
        if (in_array($senderKind, ['human', 'agent'], true) && ($error = self::validateBody($this->joinText($parts))) !== null) {
            throw new InvalidArgumentException($error);
        }
        $partsJson = $this->encodeParts($parts);
        $bodyText = $this->plainText($parts);

        $clientMsgId = $opts['client_msg_id'] ?? null;
        if ($clientMsgId !== null && (! is_string($clientMsgId) || ! preg_match(self::CLIENT_MSG_ID, $clientMsgId))) {
            throw new InvalidArgumentException('client_msg_id must be 1-64 characters of A-Z, a-z, 0-9, _ or -.');
        }
        $visibility = $opts['visibility'] ?? 'room';
        if (! in_array($visibility, self::VISIBILITIES, true)) {
            throw new InvalidArgumentException('visibility must be room or private.');
        }
        $privateTo = isset($opts['private_to']) ? $this->positiveInt($opts['private_to'], 'private_to') : null;
        if (($visibility === 'private') !== ($privateTo !== null)) {
            throw new InvalidArgumentException('A private message needs private_to; a room message must not have it.');
        }
        // A person writes only into their own drawer thread; the bot answers into the asker's.
        if ($privateTo !== null && $senderKind === 'human' && $privateTo !== $senderId) {
            throw new InvalidArgumentException('A private message from a person must be addressed to that person.');
        }
        $taskId = isset($opts['task_id']) ? $this->positiveInt($opts['task_id'], 'task_id') : null;
        $replyTo = isset($opts['reply_to']) ? $this->positiveInt($opts['reply_to'], 'reply_to') : null;
        $status = $this->status($opts['status'] ?? MessageStatus::Done->value);
        $session = $opts['sender_session'] ?? null;
        if (array_key_exists('sender_session', $opts) && ($senderKind !== 'agent' || ! is_string($session))) {
            throw new InvalidArgumentException('sender_session requires an agent and a session ID.');
        }
        // Kanboard registers the schema version after its migration completes.
        $record = $visibility === 'room' && $status === MessageStatus::Done->value
            && (new SchemaHandler($this->container))->getSchemaVersion('AgentChat') >= 5;
        $room = $record || $session !== null ? (new RoomModel($this->container))->get($roomId) : null;
        $projectId = $visibility === 'room' && ($room['kind'] ?? null) === 'project' ? (int) $room['project_id'] : null;
        if ($session !== null && $projectId === null) {
            throw new InvalidArgumentException('A parent session can only post in its project room.');
        }
        $record = $record && $projectId !== null;

        $metadata = $opts['metadata'] ?? null;
        if ($metadata !== null && ! is_array($metadata)) {
            throw new InvalidArgumentException('metadata must be an array.');
        }
        // The validated posting session is the only source of reply routing metadata.
        unset($metadata['sender_session'], $metadata[InboxModel::AWAITING_PRIMARY]);
        if ($session !== null) {
            $metadata['sender_session'] = $session;
        }

        $now = time();
        $values = [
            'room_id' => $roomId,
            'sender_kind' => $senderKind,
            'sender_id' => $senderId,
            'visibility' => $visibility,
            'private_to' => $privateTo,
            'status' => $status,
            'parts' => $partsJson,
            'body_text' => $bodyText,
            'metadata' => $metadata === null ? null : $this->encodeMetadata($metadata),
            'client_msg_id' => $clientMsgId,
            'task_id' => $taskId,
            'reply_to' => $replyTo,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $saved = $this->storePost($values, $projectId, $session, $record);
        if ($saved !== null) {
            if ($saved['rang'] !== []) {
                (new RingModel($this->container))->announce($projectId, $saved['rang']);
            }
            return $saved;
        }
        // Lost a race on agentchat_messages_client_msg_uidx: the other request's row stands.
        // Bot and system rows have sender_id NULL, which that index never compares equal, so
        // for them the lookup before the insert is the only dedupe (accepted: they are server-driven).
        if ($clientMsgId !== null && ($existing = $this->findByClientMsgId($roomId, $senderKind, $senderId, $clientMsgId)) !== null) {
            return ['id' => $existing, 'rang' => []];
        }
        throw new RuntimeException("Could not store the message in room #$roomId.");
    }

    /** @return array{id: int, rang: list<int>}|null */
    private function storePost(array $values, ?int $projectId, ?string $session, bool $record): ?array
    {
        $replay = fn () => $values['client_msg_id'] === null ? null : $this->findByClientMsgId(
            $values['room_id'], $values['sender_kind'], $values['sender_id'], $values['client_msg_id']
        );
        if ($session === null && ($existing = $replay()) !== null) {
            return ['id' => $existing, 'rang' => []];
        }

        // An unavailable optional roster can trigger PicoDb's transaction rollback on query errors.
        $agents = $record ? $this->rosterAgentIds() : [];
        $pdo = $this->db->getConnection();
        $ownsTransaction = ($record || $session !== null) && ! $pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $slots = new ParentSlotModel($this->container);
            if ($session !== null) {
                $slots->assertCanPost($projectId, $values['sender_id'], $session, $values['created_at']);
            } elseif ($record) {
                $slots->lockProject($projectId);
            }
            $existing = $session === null ? null : $replay();
            $id = $existing ?? (int) $this->db->table(self::TABLE)->persist($values);
            $rang = [];
            if ($id && $existing === null && $record) {
                $primary = $slots->primaryUserId($projectId);
                $rang = (new InboxModel($this->container))->recordPost($id, $agents, $primary);
            }
            if ($ownsTransaction && $id) {
                $pdo->commit();
            } elseif ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $id ? ['id' => $id, 'rang' => $rang] : null;
        } catch (Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /** InboxModel narrows these roster IDs to users who can view this project. */
    private function rosterAgentIds(): array
    {
        $key = ParticipantResolver::ROSTER_OVERRIDE;
        $class = $this->container->offsetExists($key) ? (string) $this->container[$key] : AgentTable::class;
        if (! class_exists($class)) {
            return [];
        }
        try {
            return array_column((new $class($this->container))->getAll(), 'agent_user_id');
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The id of $p's message in the room with this client_msg_id, if one is stored; null for a
     * malformed id. What create() would return for a retry.
     */
    public function idForClientMsgId(int $roomId, Participant $p, mixed $clientMsgId): ?int
    {
        if (! is_string($clientMsgId) || ! preg_match(self::CLIENT_MSG_ID, $clientMsgId)) {
            return null;
        }
        [$senderKind, $senderId] = $this->sender($p);
        return $this->findByClientMsgId($roomId, $senderKind, $senderId, $clientMsgId);
    }

    public function getById(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    /**
     * Room messages (visibility=room) with id > $afterId, oldest first, at most $limit.
     * Private messages never appear here, not even to their owner: they are read only through
     * privateThread(). $viewerId is the poller; access is checked by the caller (AccessPolicy).
     *
     * Bot drafts (status submitted/streaming) are included: the poll shows other viewers the bot
     * answering, and the client refetches a non-final message until it is final.
     */
    public function listAfter(int $roomId, int $viewerId, int $afterId, int $limit = 50): array
    {
        return $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'room')
            ->gt('id', $afterId)
            ->asc('id')
            ->limit(max(1, min($limit, 200)))
            ->findAll();
    }

    /**
     * Room messages with id > $afterId, oldest first, at most $limit, ending just before the first
     * unfinished bot message (submitted or streaming): what an API reader gets. A cursor never
     * moves past an answer still being written, so no answer is skipped; the reader sees nothing
     * new until it is final (done, stopped or error). The stall is bounded: the run lifecycle
     * finalises a crashed or stuck run as error within the run time limit plus a grace period.
     */
    public function listSettledAfter(int $roomId, int $afterId, int $limit = 50): array
    {
        $query = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'room')
            ->gt('id', $afterId);
        $draft = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'room')
            ->gt('id', $afterId)
            ->eq('sender_kind', 'bot')
            ->in('status', [MessageStatus::Submitted->value, MessageStatus::Streaming->value])
            ->asc('id')
            ->findOneColumn('id');
        if ($draft) {
            $query->lt('id', (int) $draft);
        }
        return $query->asc('id')->limit(max(1, min($limit, 200)))->findAll();
    }

    /** The newest $limit room messages (visibility=room), oldest first: what the room page opens with. */
    public function latest(int $roomId, int $limit = 50): array
    {
        $rows = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'room')
            ->desc('id')
            ->limit(max(1, min($limit, 200)))
            ->findAll();
        return array_reverse($rows);
    }

    /** The newest $limit room messages (visibility=room) with id < $beforeId, oldest first: the bot's room history. */
    public function roomBefore(int $roomId, int $beforeId, int $limit = 40): array
    {
        $rows = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'room')
            ->lt('id', $beforeId)
            ->desc('id')
            ->limit(max(1, min($limit, 200)))
            ->findAll();
        return array_reverse($rows);
    }

    /** The newest $limit messages of $userId's private drawer thread on $taskId, oldest first. */
    public function privateThread(int $roomId, int $userId, int $taskId, int $limit = 40): array
    {
        $rows = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('visibility', 'private')
            ->eq('private_to', $userId)
            ->eq('task_id', $taskId)
            ->desc('id')
            ->limit(max(1, min($limit, 200)))
            ->findAll();
        return array_reverse($rows);
    }

    /**
     * Rewrites a message's parts (body_text follows), status or metadata.
     *
     * @param array{parts?: list<Part>, status?: string, metadata?: array} $fields
     */
    public function update(int $id, array $fields): void
    {
        $values = [];
        foreach ($fields as $key => $value) {
            match ($key) {
                'parts' => $values += ['parts' => $this->encodeParts($value), 'body_text' => $this->plainText($value)],
                'status' => $values['status'] = $this->status($value),
                'metadata' => $values['metadata'] = $this->encodeMetadata($value),
                default => throw new InvalidArgumentException("Field '$key' cannot be updated."),
            };
        }
        $values['updated_at'] = time();
        $this->db->table(self::TABLE)->eq('id', $id)->update($values);
    }

    /**
     * The stored row as a chatparts Message. A malformed row (bad JSON, unknown part type or
     * status, missing keys) never fails the page: it becomes an error-status message from the
     * same sender with one text part saying it can't be shown, and metadata unreadable=true.
     */
    public function toChatPartsMessage(array $row): Message
    {
        $participant = $this->participant($row);
        try {
            $parts = json_decode((string) $row['parts'], true, 512, JSON_THROW_ON_ERROR);
            $metadata = $row['metadata'] === null || $row['metadata'] === '' ? [] : json_decode((string) $row['metadata'], true, 512, JSON_THROW_ON_ERROR);
            if (is_array($metadata)) {
                unset($metadata[InboxModel::AWAITING_PRIMARY]);
            }
            return Message::fromArray([
                'id' => (string) $row['id'],
                'room' => (string) $row['room_id'],
                'participant' => $participant->toArray(),
                'status' => (string) $row['status'],
                'parts' => $parts,
                'metadata' => $metadata,
                'createdAt' => (int) $row['created_at'],
            ]);
        } catch (\JsonException|InvalidArgumentException $e) {
            return new Message(
                (string) $row['id'],
                (string) $row['room_id'],
                $participant,
                MessageStatus::Error,
                [new TextPart('unreadable', t('This message can\'t be shown.'))],
                ['unreadable' => true],
                (int) $row['created_at'],
            );
        }
    }

    /** @return array{0: string, 1: ?int} sender_kind, sender_id */
    private function sender(Participant $p): array
    {
        if (! in_array($p->kind, self::SENDER_KINDS, true)) {
            throw new InvalidArgumentException("Unknown participant kind '{$p->kind}'.");
        }
        if ($p->kind === 'bot' || $p->kind === 'system') {
            return [$p->kind, null];
        }
        if ($p->id === null || ! ctype_digit($p->id) || (int) $p->id < 1) {
            throw new InvalidArgumentException("A {$p->kind} participant needs a user id.");
        }
        return [$p->kind, (int) $p->id];
    }

    private function participant(array $row): Participant
    {
        $kind = (string) $row['sender_kind'];
        return match ($kind) {
            'bot' => new Participant('bot', 'project', t('Project bot')),
            'human', 'agent' => new Participant($kind, (string) $row['sender_id'], $this->userName((int) $row['sender_id'])),
            default => new Participant($kind, null, t('System')),
        };
    }

    private function userName(int $userId): string
    {
        if (! isset($this->names[$userId])) {
            $user = $this->userModel->getById($userId);
            $this->names[$userId] = empty($user) ? t('Unknown user') : (string) ($user['name'] ?: $user['username']);
        }
        return $this->names[$userId];
    }

    private function findByClientMsgId(int $roomId, string $senderKind, ?int $senderId, string $clientMsgId): ?int
    {
        $query = $this->db->table(self::TABLE)
            ->eq('room_id', $roomId)
            ->eq('sender_kind', $senderKind)
            ->eq('client_msg_id', $clientMsgId);
        $senderId === null ? $query->isNull('sender_id') : $query->eq('sender_id', $senderId);
        $id = $query->findOneColumn('id');
        return $id ? (int) $id : null;
    }

    private function encodeParts(mixed $parts): string
    {
        $this->assertPartList($parts);
        return $this->json(array_map(static fn (Part $part): array => $part->toArray(), $parts), 'parts');
    }

    private function assertPartList(mixed $parts): void
    {
        if (! is_array($parts) || ! array_is_list($parts)) {
            throw new InvalidArgumentException('parts must be a list of chatparts parts.');
        }
        foreach ($parts as $part) {
            if (! $part instanceof Part) {
                throw new InvalidArgumentException('parts must be a list of chatparts parts, got '.get_debug_type($part).'.');
            }
        }
    }

    /** The derived body_text: joinText() without NUL bytes, which Postgres TEXT cannot hold. @param list<Part> $parts */
    private function plainText(array $parts): string
    {
        return str_replace("\0", '', $this->joinText($parts));
    }

    /** Text parts joined by a blank line, as chatparts' Message::plainText(). @param list<Part> $parts */
    private function joinText(array $parts): string
    {
        $texts = [];
        foreach ($parts as $part) {
            if ($part instanceof TextPart) {
                $texts[] = $part->text;
            }
        }
        return implode("\n\n", $texts);
    }

    private function status(mixed $status): string
    {
        if (! is_string($status) || MessageStatus::tryFrom($status) === null) {
            throw new InvalidArgumentException('Unknown message status.');
        }
        return $status;
    }

    private function encodeMetadata(mixed $metadata): string
    {
        if (! is_array($metadata)) {
            throw new InvalidArgumentException('metadata must be an array.');
        }
        return $this->json((object) $metadata, 'metadata');
    }

    /** JSON for storage; unencodable input (invalid UTF-8, too deep) is the caller's bad argument. */
    private function json(mixed $value, string $what): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException("$what cannot be stored: {$e->getMessage()}.", 0, $e);
        }
    }

    private function positiveInt(mixed $value, string $name): int
    {
        if ((! is_int($value) && ! (is_string($value) && ctype_digit($value))) || (int) $value < 1) {
            throw new InvalidArgumentException("$name must be a positive integer.");
        }
        return (int) $value;
    }
}
