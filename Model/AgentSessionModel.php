<?php

namespace Kanboard\Plugin\AgentChat\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;

/** Session sightings and per-agent preferences, independent of any room. */
final class AgentSessionModel extends Base
{
    /** Records that the session worked in the project; presence lists only sessions seen there. */
    public function observe(int $userId, string $session, int $projectId, int $now): void
    {
        $pdo = $this->db->getConnection();
        $update = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE last_seen = GREATEST(last_seen, VALUES(last_seen))'
            : 'ON CONFLICT (user_id, session_id, project_id) DO UPDATE SET last_seen = GREATEST(agentchat_session_projects.last_seen, excluded.last_seen)';
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $update = str_replace('GREATEST', 'MAX', $update);
        }

        $pdo->prepare("INSERT INTO agentchat_session_projects (user_id, session_id, project_id, last_seen) VALUES (?, ?, ?, ?) $update")
            ->execute([$userId, $session, $projectId, $now]);
    }

    public function lastSeen(int $userId, string $session, int $projectId): ?int
    {
        $pdo = $this->db->getConnection();
        // Parent slots from before session reporting still identify their holder.
        $query = $pdo->prepare('SELECT MAX(last_seen) FROM (
            SELECT last_seen FROM agentchat_session_projects WHERE user_id = ? AND session_id = ? AND project_id = ?
            UNION ALL
            SELECT last_seen FROM agentchat_parent_slots WHERE user_id = ? AND session_id = ? AND project_id = ?
        ) sightings');
        $query->execute([$userId, $session, $projectId, $userId, $session, $projectId]);
        $seen = $query->fetchColumn();
        return $seen === null ? null : (int) $seen;
    }

    /** @return list<array{user_id: int, username: string, session_id: string, last_seen: int}> */
    public function activeForAgents(array $agents, int $projectId, int $since): array
    {
        if ($agents === []) {
            return [];
        }
        return $this->db->table('agentchat_session_projects')->join('users', 'id', 'user_id')
            ->columns('user_id', 'users.username', 'session_id', 'last_seen')
            ->eq('project_id', $projectId)->in('user_id', $agents)->gte('last_seen', $since)->desc('last_seen')->findAll();
    }

    public function setOrchestrator(int $userId, string $session, int $projectId): void
    {
        $previous = $this->orchestrator($userId);
        $this->savePreference($userId, 'orchestrator_session', $session);
        if ($previous !== $session) {
            (new RingModel($this->container))->announce($projectId, [$userId]);
        }
    }

    public function orchestrator(int $userId): ?string
    {
        $session = $this->db->table('agentchat_agent_preferences')
            ->eq('user_id', $userId)->findOneColumn('orchestrator_session');
        return is_string($session) ? $session : null;
    }

    public function reportSkills(int $userId, array $skills): void
    {
        if (! array_is_list($skills) || count($skills) > 1000) {
            throw new InvalidArgumentException('Expected a list of up to 1000 skill names.');
        }
        foreach ($skills as $skill) {
            if (! is_string($skill) || ! preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $skill)) {
                throw new InvalidArgumentException('Invalid skill name.');
            }
        }
        $skills = array_values(array_unique($skills));
        sort($skills, SORT_STRING);
        $this->savePreference($userId, 'skills', json_encode($skills, JSON_THROW_ON_ERROR));
    }

    public function skills(int $userId): array
    {
        $stored = $this->db->table('agentchat_agent_preferences')->eq('user_id', $userId)->findOneColumn('skills');
        return $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function savePreference(int $userId, string $column, string $value): void
    {
        $pdo = $this->db->getConnection();
        $update = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "ON DUPLICATE KEY UPDATE $column = VALUES($column)"
            : "ON CONFLICT (user_id) DO UPDATE SET $column = excluded.$column";
        $pdo->prepare("INSERT INTO agentchat_agent_preferences (user_id, $column) VALUES (?, ?) $update")
            ->execute([$userId, $value]);
    }
}
