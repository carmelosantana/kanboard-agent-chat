<?php

namespace Kanboard\Plugin\AgentChat\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\AgentChat\Helper\KanboardHost;
use Kanboard\Plugin\AgentChat\Model\AccessPolicy;
use Kanboard\Plugin\AgentChat\Model\AgentSessionModel;
use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use PDO;

final class PanelController extends BaseController
{
    private const ACTIVE_SECONDS = 300;

    public function show(): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $userId = (int) $this->userSession->getId();
        if (! (new AccessPolicy($this->container))->canView($userId, $projectId)) {
            throw new AccessForbiddenException();
        }

        $tab = $this->request->getStringParam('tab');
        $params = match ($tab) {
            'presence' => $this->presence($projectId, $userId, time()),
            'tasks' => ['tasks' => $this->tasks($projectId)],
            'team' => ['agents' => $this->projectAgents($projectId, 'canView')],
            'leases' => ['leases' => (new LeaseModel($this->container))->listLive($userId, $projectId)],
            default => null,
        };
        if ($params === null) {
            $this->response->status(404);
            return;
        }

        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->html($this->template->render('AgentChat:panels/'.$tab, $params + [
            'host' => new KanboardHost($this->container),
        ]));
    }

    public function switch(): void
    {
        $this->changeSession('switch');
    }

    public function makePrimary(): void
    {
        $this->changeSession('primary');
    }

    public function makeOrchestrator(): void
    {
        $this->changeSession('orchestrator');
    }

    public function orchestrator(): void
    {
        $userId = $this->authenticateAgent('GET');
        if ($userId !== null) {
            $this->response->json(['session' => (new AgentSessionModel($this->container))->orchestrator($userId)]);
        }
    }

    public function reportSkills(): void
    {
        $userId = $this->authenticateAgent('POST');
        if ($userId === null) {
            return;
        }

        $body = $this->request->getJson();
        if (! is_array($body) || ! is_array($body['skills'] ?? null)) {
            $this->response->json(['error' => 'Expected a skills array.'], 400);
            return;
        }

        try {
            (new AgentSessionModel($this->container))->reportSkills($userId, $body['skills']);
        } catch (InvalidArgumentException $error) {
            $this->response->json(['error' => $error->getMessage()], 400);
            return;
        }
        $this->response->json(['ok' => true]);
    }

    public function skills(): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $viewer = (int) $this->userSession->getId();
        $policy = new AccessPolicy($this->container);
        if (! $policy->canView($viewer, $projectId)) {
            throw new AccessForbiddenException();
        }

        $agent = (int) $this->userModel->getIdByUsername($this->request->getStringParam('agent'));
        $skills = $this->roster()?->isAgent($agent) && $policy->canPost($agent, $projectId)
            ? (new AgentSessionModel($this->container))->skills($agent) : [];
        $this->response->withHeader('Cache-Control', 'no-store')->json(['skills' => $skills]);
    }

    private function changeSession(string $action): void
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $actor = (int) $this->userSession->getId();
        $policy = new AccessPolicy($this->container);
        $roster = $this->roster();
        // The orchestrator session is one per agent across all projects, so only an admin changes it.
        if (! $this->request->isPost() || ! $policy->canManage($actor, $projectId) || $roster?->isAgent($actor)
            || ($action === 'orchestrator' && ! $this->userSession->isAdmin())) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        $agent = filter_var($this->request->getRawValue('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $sessions = new AgentSessionModel($this->container);
        $slots = new ParentSlotModel($this->container);
        try {
            $session = $this->request->getRawValue('session');
            if (! is_string($session)) {
                throw new InvalidArgumentException('A session ID is required.');
            }
            $session = ParentSlotModel::sessionId($session);
            $lastSeen = $agent && $roster?->isAgent($agent) && $policy->canPost($agent, $projectId)
                ? $sessions->lastSeen($agent, $session, $projectId) : null;
            if ($lastSeen === null) {
                throw new InvalidArgumentException('Unknown project agent session.');
            }

            match ($action) {
                'switch' => $slots->switchTo($projectId, $agent, $session, $lastSeen),
                'primary' => $slots->setPrimary($projectId, $agent),
                'orchestrator' => $sessions->setOrchestrator($agent, $session, $projectId),
            };
        } catch (InvalidArgumentException $error) {
            $this->response->json(['error' => $error->getMessage()], 400);
            return;
        }
        $this->response->json(['ok' => true]);
    }

    /** Authenticate only the agent named by the personal token, independently of browser cookies. */
    private function authenticateAgent(string $method): ?int
    {
        $this->response->withHeader('Cache-Control', 'no-store');
        if ($this->request->getMethod() !== $method) {
            $this->response->withHeader('Allow', $method)->json(['error' => 'Method not allowed'], 405);
            return null;
        }

        $header = trim((string) $this->request->getHeader('Authorization'));
        $decoded = preg_match('/^Basic +([A-Za-z0-9+\/=]+)$/iD', $header, $match)
            ? base64_decode($match[1], true) : false;
        if ($decoded !== false && str_contains($decoded, ':')) {
            [$username, $token] = explode(':', $decoded, 2);
            if ($username !== '' && $token !== '' && ! $this->userLockingModel->isLocked($username)) {
                $user = $this->userModel->getByUsername($username);
                if (! empty($user) && (int) $user['is_active'] === 1
                    && hash_equals((string) $user['api_access_token'], $token)) {
                    if ($this->roster()?->isAgent((int) $user['id'])) {
                        return (int) $user['id'];
                    }
                } else {
                    $this->userLockingModel->incrementFailedLogin($username);
                }
            }
        }

        $this->response->json(['error' => 'Unauthorized'], 401);
        return null;
    }

    private function presence(int $projectId, int $viewer, int $now): array
    {
        $query = $this->db->getConnection()->prepare('SELECT u.id AS user_id, u.username, s.session_id, s.last_seen
            FROM agentchat_parent_slots s JOIN users u ON u.id = s.user_id
            WHERE s.project_id = ? ORDER BY s.last_seen DESC, u.id');
        $query->execute([$projectId]);
        $slots = $query->fetchAll(PDO::FETCH_ASSOC);
        $policy = new AccessPolicy($this->container);
        $agents = array_keys($this->projectAgents($projectId, 'canPost'));
        $canOperate = $policy->canManage($viewer, $projectId) && ! $this->roster()?->isAgent($viewer);
        $since = $now - self::ACTIVE_SECONDS;
        $model = new AgentSessionModel($this->container);
        $sessions = [];
        $parents = [];
        foreach ($slots as &$slot) {
            $slot['reclaim_at'] = (int) $slot['last_seen'] + ParentSlotModel::FRESHNESS_SECONDS;
            $slot['fresh'] = $slot['reclaim_at'] > $now;
            $parents[$slot['user_id']] = $slot['session_id'];
            if ((int) $slot['last_seen'] >= $since) {
                $sessions[$slot['user_id']][$slot['session_id']] = $slot;
            }
        }
        unset($slot);
        foreach ($model->activeForAgents($agents, $projectId, $since) as $session) {
            $sessions[$session['user_id']][$session['session_id']] = $session;
        }

        $orchestrators = [];
        foreach (array_intersect(array_keys($sessions), $agents) as $agent) {
            $orchestrators[$agent] = $model->orchestrator($agent);
        }

        return [
            'project_id' => $projectId,
            'slots' => $slots,
            'sessions' => $sessions === [] ? [] : array_merge(...array_values(array_map('array_values', $sessions))),
            'primary' => (new ParentSlotModel($this->container))->primaryUserId($projectId),
            'parents' => $parents,
            'orchestrators' => $orchestrators,
            'can_operate' => $canOperate,
            'can_orchestrate' => $canOperate && $this->userSession->isAdmin(),
        ];
    }

    private function roster(): ?AgentTable
    {
        return class_exists(AgentTable::class) ? new AgentTable($this->container) : null;
    }

    /** Roster agents that pass the AccessPolicy check ($ability) in the project. */
    private function projectAgents(int $projectId, string $ability): array
    {
        $policy = new AccessPolicy($this->container);
        $agents = [];
        foreach ($this->roster()?->getAll() ?? [] as $entry) {
            $id = (int) $entry['agent_user_id'];
            $user = $this->userModel->getById($id);
            if ($user && $policy->$ability($id, $projectId)) {
                $agents[$id] = ['username' => $user['username'], 'kind' => $entry['kind']];
            }
        }
        return $agents;
    }

    private function tasks(int $projectId): array
    {
        $room = (new RoomModel($this->container))->findForProject($projectId);
        if ($room === null) {
            return [];
        }

        // InboxModel sets task_state only for lead rings. The state retains the lead
        // decision made when the post was sent, including after the primary changes.
        $query = $this->db->getConnection()->prepare("SELECT m.body_text, m.sender_id, m.sender_kind,
                sender.username, recipient.username AS recipient
            FROM agentchat_inbox i
            JOIN agentchat_messages m ON m.id = i.message_id
            JOIN users recipient ON recipient.id = i.user_id
            LEFT JOIN users sender ON sender.id = m.sender_id
            WHERE m.room_id = ? AND m.visibility = 'room' AND m.status = 'done'
                AND i.ring = 1 AND i.task_state = 'open'
            ORDER BY m.id DESC, i.user_id");
        $query->execute([(int) $room['id']]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
