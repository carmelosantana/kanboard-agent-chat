<?php

namespace Kanboard\Plugin\AgentChat\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\AgentChat\Helper\KanboardHost;
use Kanboard\Plugin\AgentChat\Model\AccessPolicy;
use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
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
            'presence' => $this->presence($projectId, time()),
            'tasks' => ['tasks' => $this->tasks($projectId)],
            'leases' => ['leases' => (new LeaseModel($this->container))->listLive()],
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

    private function presence(int $projectId, int $now): array
    {
        $query = $this->db->getConnection()->prepare('SELECT u.id AS user_id, u.username, s.session_id, s.last_seen
            FROM agentchat_parent_slots s JOIN users u ON u.id = s.user_id
            WHERE s.project_id = ? ORDER BY s.last_seen DESC, u.id');
        $query->execute([$projectId]);
        $slots = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($slots as &$slot) {
            $slot['reclaim_at'] = (int) $slot['last_seen'] + ParentSlotModel::FRESHNESS_SECONDS;
            $slot['fresh'] = $slot['reclaim_at'] > $now;
        }
        unset($slot);

        return [
            'slots' => $slots,
            'sessions' => array_filter($slots, static fn (array $slot) => (int) $slot['last_seen'] >= $now - self::ACTIVE_SECONDS),
        ];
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
