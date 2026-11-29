<?php

namespace Kanboard\Plugin\AgentChat\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use RuntimeException;

/** Advisory leases on paths in a caller-supplied Git common directory. */
final class LeaseModel extends Base
{
    public const TABLE = 'agentchat_leases';
    public const DEFAULT_TTL = 3600;
    public const MAX_TTL = 14400;

    public function reserve(
        int $userId,
        string $repo,
        array $paths,
        int $ttl = self::DEFAULT_TTL,
        string $reason = '',
        ?string $idempotencyKey = null,
        ?int $now = null
    ): array {
        if ($repo === '' || str_contains($repo, "\0")) {
            throw new InvalidArgumentException('repo must identify the Git common directory');
        }
        if ($ttl <= 0) {
            throw new InvalidArgumentException('ttl_s must be positive');
        }
        if (count($paths) < 1 || count($paths) > 100) {
            throw new InvalidArgumentException('paths must contain 1-100 strings');
        }

        $paths = array_values(array_unique(array_map(self::normalizePath(...), $paths)));
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // A write takes the lock before we read, even on SQLite or with an empty lease table.
            $pdo->exec('UPDATE agentchat_lease_lock SET id = 1 WHERE id = 1');
            $now ??= time();
            $result = $this->reserveLocked($userId, $repo, $paths, min($ttl, self::MAX_TTL), $reason, $idempotencyKey, $now);
            $pdo->commit();
            return $result;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function reserveLocked(
        int $userId,
        string $repo,
        array $paths,
        int $ttl,
        string $reason,
        ?string $idempotencyKey,
        int $now
    ): array {
        $holders = [];
        $replayRow = null;
        foreach ($this->liveRows($now) as $row) {
            if ((int) $row['user_id'] === $userId) {
                if ($idempotencyKey !== null && $row['idem_key'] === $idempotencyKey) {
                    // Live rows are ordered by ascending ID, so the last match is the newest.
                    $replayRow = $row;
                }
                continue;
            }
            if ($row['repo'] === $repo) {
                $lease = self::formatLease($row);
                if (self::overlaps($lease['paths'], $paths)) {
                    $holders[] = $lease;
                }
            }
        }
        if ($replayRow !== null) {
            $lease = self::formatLease($replayRow);
            $samePaths = count($lease['paths']) === count($paths) && array_diff($lease['paths'], $paths) === [];
            if ($lease['repo'] === $repo && $samePaths) {
                return ['lease' => $lease, 'existing' => true];
            }
            return ['error' => 'idempotency_key already used for other paths', 'lease' => $lease];
        }
        if ($holders !== []) {
            return ['error' => 'leased by another agent', 'holders' => $holders];
        }

        $row = [
            'user_id' => $userId,
            'repo' => $repo,
            'paths' => json_encode($paths, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'idem_key' => $idempotencyKey,
            'created_at' => $now,
            'expires_at' => $now + $ttl,
        ];
        $id = (int) $this->db->table(self::TABLE)->persist($row);
        if ($id <= 0) {
            throw new RuntimeException('Could not persist path lease');
        }
        $user = $this->userModel->getById($userId);
        return ['lease' => self::formatLease($row + ['id' => $id, 'username' => $user['username'] ?? null])];
    }

    public function release(int $userId, int $id, ?int $now = null): array
    {
        $now ??= time();
        $pdo = $this->db->getConnection();
        $update = $pdo->prepare('UPDATE agentchat_leases SET released_at = ?
            WHERE id = ? AND user_id = ? AND released_at IS NULL AND expires_at > ?');
        $update->execute([$now, $id, $userId, $now]);
        if ($update->rowCount() === 1) {
            return ['released' => $id];
        }

        $held = $this->db->table(self::TABLE)->eq('id', $id)->isNull('released_at')->gt('expires_at', $now)->exists();
        return ['error' => $held ? 'held by another agent' : 'no such live lease'];
    }

    public function listLive(?int $now = null): array
    {
        return array_map(self::formatLease(...), $this->liveRows($now ?? time()));
    }

    private function liveRows(int $now): array
    {
        $select = $this->db->getConnection()->prepare('SELECT l.*, u.username
            FROM agentchat_leases l JOIN users u ON u.id = l.user_id
            WHERE l.released_at IS NULL AND l.expires_at > ? ORDER BY l.id');
        $select->execute([$now]);
        return $select->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function formatLease(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'agent' => $row['username'] ?? 'user:'.$row['user_id'],
            'paths' => json_decode($row['paths'], true, flags: JSON_THROW_ON_ERROR),
            'reason' => $row['reason'],
            'repo' => $row['repo'],
            'created_at' => (int) $row['created_at'],
            'expires_at' => (int) $row['expires_at'],
        ];
    }

    private static function normalizePath(mixed $path): string
    {
        if (! is_string($path) || strlen($path) > 500 || str_contains($path, "\0")) {
            throw new InvalidArgumentException('each path must be a string of 1-500 bytes');
        }
        $path = rtrim(preg_replace('#/+#', '/', $path), '/');
        $path = preg_replace('#^(\./)+#', '', $path);
        $segments = explode('/', ltrim($path, '/'));
        if (array_intersect($segments, ['', '.', '..']) !== []) {
            throw new InvalidArgumentException('a path must not be empty or contain empty, . or .. segments');
        }
        return $path;
    }

    private static function overlaps(array $leased, array $requested): bool
    {
        foreach ($leased as $left) {
            foreach ($requested as $right) {
                if ($left === $right || str_starts_with($left, $right.'/') || str_starts_with($right, $left.'/')) {
                    return true;
                }
            }
        }
        return false;
    }
}
