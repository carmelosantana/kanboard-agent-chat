<?php

namespace Kanboard\Plugin\AgentChat\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use RuntimeException;
use Throwable;

/** One parent session per project and user. Deliveries stay addressed to the user across claims. */
final class ParentSlotModel extends Base
{
    public const FRESHNESS_SECONDS = 3600;
    private const TABLE = 'agentchat_parent_slots';
    public const PRIMARY_TABLE = 'agentchat_project_primary';

    public function claim(int $projectId, int $userId, string|array $session, ?int $now = null): array
    {
        $session = self::sessionId($session);
        if (! (new AccessPolicy($this->container))->canView($userId, $projectId)) {
            throw new InvalidArgumentException("No chat for project $projectId.");
        }

        $inbox = new InboxModel($this->container);
        $agents = $inbox->rosterAgentIds();
        [$result, $changed] = $this->atomic(function () use ($projectId, $userId, $session, $now, $inbox, $agents): array {
            $this->lockProject($projectId);
            $now ??= time();
            $slot = $this->slot($projectId, $userId);
            $username = (string) $this->userModel->getById($userId)['username'];
            (new AgentSessionModel($this->container))->observe($userId, $session, $now);
            if ($slot !== null && $slot['session_id'] !== $session
                && (int) $slot['last_seen'] > $now - self::FRESHNESS_SECONDS) {
                return [['error' => 'slot held', 'parent' => [
                    'agent' => $username,
                    'session' => $slot['session_id'],
                    'last_seen' => (int) $slot['last_seen'],
                ]], false];
            }

            $values = ['session_id' => $session, 'last_seen' => $now];
            if ($slot === null) {
                $saved = $this->db->table(self::TABLE)->insert($values + ['project_id' => $projectId, 'user_id' => $userId]);
            } else {
                $values['last_seen'] = max($now, (int) $slot['last_seen']);
                $saved = $this->db->table(self::TABLE)->eq('project_id', $projectId)->eq('user_id', $userId)->update($values);
            }
            $primary = $this->primaryUserId($projectId);
            if ($saved && $primary === null) {
                $primary = $userId;
                $saved = $this->db->table(self::PRIMARY_TABLE)->insert(['project_id' => $projectId, 'user_id' => $primary]);
            } elseif ($saved && $primary !== $userId && in_array($userId, $agents, true)
                && ! $inbox->isEligiblePrimary($projectId, $primary, $agents)) {
                $primary = $userId;
                $saved = $this->db->table(self::PRIMARY_TABLE)->eq('project_id', $projectId)
                    ->update(['user_id' => $primary, 'omitted_notice' => 0]);
            }
            if (! $saved) {
                throw new RuntimeException("Could not claim a parent slot in project $projectId.");
            }
            $rang = $primary === $userId && $inbox->deliverQueuedPrimary($projectId, $userId, $agents, $now);

            return [
                ['project_id' => $projectId, 'primary' => (string) $this->userModel->getById($primary)['username'],
                    'parent' => ['agent' => $username, 'session' => $session]],
                $rang || $slot === null || $slot['session_id'] !== $session
                    || (int) $slot['last_seen'] <= $now - self::FRESHNESS_SECONDS,
            ];
        });
        if ($changed) {
            (new RingModel($this->container))->announce($projectId, [$userId]);
        }
        return $result;
    }

    public function switchTo(int $projectId, int $userId, string $session, int $lastSeen): void
    {
        $changed = $this->atomic(function () use ($projectId, $userId, $session, $lastSeen): bool {
            $this->lockProject($projectId);
            $slot = $this->slot($projectId, $userId);
            if (($slot['session_id'] ?? null) === $session) {
                $lastSeen = max($lastSeen, (int) $slot['last_seen']);
            }
            $values = ['session_id' => $session, 'last_seen' => $lastSeen];
            $slots = $this->db->table(self::TABLE);
            $saved = $slot === null
                ? $slots->insert($values + ['project_id' => $projectId, 'user_id' => $userId])
                : $slots->eq('project_id', $projectId)->eq('user_id', $userId)->update($values);
            if (! $saved) {
                throw new RuntimeException("Could not switch a parent slot in project $projectId.");
            }
            return ($slot['session_id'] ?? null) !== $session;
        });
        if ($changed) {
            (new RingModel($this->container))->announce($projectId, [$userId]);
        }
    }

    public function setPrimary(int $projectId, int $userId): void
    {
        $inbox = new InboxModel($this->container);
        $agents = $inbox->rosterAgentIds();
        $rang = $this->atomic(function () use ($projectId, $userId, $inbox, $agents): bool {
            $this->lockProject($projectId);
            $primary = $this->db->table(self::PRIMARY_TABLE);
            $previous = $this->primaryUserId($projectId);
            $values = ['user_id' => $userId, 'omitted_notice' => 0];
            $saved = $previous === null
                ? $primary->insert($values + ['project_id' => $projectId])
                : $previous === $userId || $primary->eq('project_id', $projectId)->update($values);
            if (! $saved) {
                throw new RuntimeException("Could not set the primary in project $projectId.");
            }
            return $inbox->deliverQueuedPrimary($projectId, $userId, $agents, time());
        });
        if ($rang) {
            (new RingModel($this->container))->announce($projectId, [$userId]);
        }
    }

    public function primaryUserId(int $projectId): ?int
    {
        $id = $this->db->table(self::PRIMARY_TABLE)->eq('project_id', $projectId)->findOneColumn('user_id');
        return $id ? (int) $id : null;
    }

    /** Call inside the message transaction so a claim cannot replace the holder during the save. */
    public function assertCanPost(int $projectId, int $userId, string $session, int $now): void
    {
        $session = self::sessionId($session);
        $this->lockProject($projectId);
        if (! (new AccessPolicy($this->container))->canPost($userId, $projectId)) {
            throw new InvalidArgumentException("You cannot post in project:$projectId.");
        }
        $holder = $this->slot($projectId, $userId)['session_id'] ?? null;
        if ($holder !== $session) {
            $detail = $holder === null ? 'Claim a parent slot first.' : "Current holder: $holder.";
            throw new InvalidArgumentException("Only your parent session posts in project:$projectId. $detail");
        }
        $this->touch($userId, $session, $now, $projectId);
    }

    /** The read_inbox notice list repeats on peeks. Callers should print it on acknowledging reads. */
    public function readInbox(int $userId, string|array $session, bool $ack = false, bool $ifRing = false, ?int $now = null): array
    {
        $session = $session === '' ? '' : self::sessionId($session);
        return $this->atomic(function () use ($userId, $session, $ack, $ifRing, $now): array {
            $now ??= time();
            // The write locks the session's slots until delivery and acknowledgment finish.
            $this->touch($userId, $session, $now);
            if ($session !== '') {
                (new AgentSessionModel($this->container))->observe($userId, $session, $now);
            }
            $projects = $this->db->table(self::TABLE)->eq('user_id', $userId)->eq('session_id', $session)
                ->findAllByColumn('project_id');
            return (new InboxModel($this->container))->readInbox($userId, array_map('intval', $projects), $ack, $ifRing, $now);
        });
    }

    private function slot(int $projectId, int $userId): ?array
    {
        $pdo = $this->db->getConnection();
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $query = $pdo->prepare('SELECT session_id, last_seen FROM '.self::TABLE.' WHERE project_id = ? AND user_id = ?'.$lock);
        $query->execute([$projectId, $userId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        return $row ?: null;
    }

    /** Serialize project posts with primary and parent slot changes inside the caller's transaction. */
    public function lockProject(int $projectId): void
    {
        $pdo = $this->db->getConnection();
        $sql = match ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'sqlite' => 'UPDATE projects SET id = id WHERE id = ?',
            'pgsql' => 'SELECT id FROM projects WHERE id = ? FOR NO KEY UPDATE',
            default => 'SELECT id FROM projects WHERE id = ? FOR UPDATE',
        };
        $lock = $pdo->prepare($sql);
        $lock->execute([$projectId]);
        $lock->closeCursor();
    }

    private function touch(int $userId, string $session, int $now, ?int $projectId = null): void
    {
        $sql = 'UPDATE '.self::TABLE.' SET last_seen = CASE WHEN last_seen < ? THEN ? ELSE last_seen END
            WHERE user_id = ? AND session_id = ?';
        $params = [$now, $now, $userId, $session];
        if ($projectId !== null) {
            $sql .= ' AND project_id = ?';
            $params[] = $projectId;
        }
        $this->db->getConnection()->prepare($sql)->execute($params);
    }

    public static function sessionId(string|array $session): string
    {
        // Real Codex hooks supply session_id, which takes precedence. A turn_id changes each turn,
        // so a turn_id-only claim can get "slot held" from its own previous turn.
        $id = is_string($session) ? $session : ($session['session_id'] ?? $session['turn_id'] ?? null);
        if (! is_string($id) || $id === '' || strlen($id) > 200 || str_contains($id, "\0") || ! mb_check_encoding($id, 'UTF-8')) {
            throw new InvalidArgumentException('A session ID of 1–200 bytes is required.');
        }
        return $id;
    }

    private function atomic(callable $write): mixed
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
