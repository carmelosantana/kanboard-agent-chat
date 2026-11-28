<?php

namespace Kanboard\Plugin\AgentChat\Model;

use Kanboard\Core\Base;

/** The task carried by a lead's ringing delivery. Acknowledging delivery leaves the task open. */
final class RingModel extends Base
{
    private const RERING_SECONDS = 15;
    private const MAX_RERINGS = 3;

    /** @return array{string, ?int} */
    public function newTask(int $userId, int $roomId, int $messageId, int $now): array
    {
        // Recording may be retried after a newer post has already been recorded.
        $replied = $this->db->table(MessageModel::TABLE)
            ->eq('room_id', $roomId)->eq('sender_id', $userId)
            ->eq('visibility', 'room')->eq('status', 'done')->gt('id', $messageId)->exists();
        return $replied ? ['done', null] : ['open', $now + self::RERING_SECONDS];
    }

    public function closeOnPost(int $userId, int $roomId, int $messageId): void
    {
        if ($userId === 0) {
            return;
        }
        $close = $this->db->getConnection()->prepare(
            "UPDATE agentchat_inbox SET task_state = 'done', next_ring_at = NULL
            WHERE user_id = ? AND task_state = 'open' AND message_id IN (
                SELECT id FROM agentchat_messages WHERE room_id = ? AND id < ?
            )"
        );
        $close->execute([$userId, $roomId, $messageId]);
    }

    /** @return array{reminders: array, open: array} */
    public function readTasks(int $userId, array $rows, int $now, bool $ack): array
    {
        $pdo = $this->db->getConnection();
        $claim = $pdo->prepare("UPDATE agentchat_inbox
            SET task_state = ?, rerings = ?, next_ring_at = ?
            WHERE user_id = ? AND message_id = ? AND task_state = 'open' AND rerings = ?");
        $out = ['reminders' => [], 'open' => []];

        foreach ($rows as $row) {
            if ($row['task_state'] !== 'open') {
                continue;
            }

            $count = (int) $row['rerings'];
            $id = (int) $row['id'];
            $due = (int) $row['next_ring_at'] <= $now;
            $item = [
                'message_id' => $id,
                'room' => 'project:'.$row['project_id'],
                'from' => InboxModel::senderName($row),
                'body' => $row['body_text'],
            ];

            if ($due && $count >= self::MAX_RERINGS) {
                if ($ack) {
                    $claim->execute(['unanswered', $count, null, $userId, $id, $count]);
                }
                continue;
            }

            $out['open'][] = $item;
            if (! $due) {
                continue;
            }
            if ($ack) {
                $claim->execute(['open', $count + 1, $now + self::RERING_SECONDS, $userId, $id, $count]);
                if ($claim->rowCount() !== 1) {
                    continue;
                }
            }
            // The hook renders the count as “re-ring N/3” alongside the original message.
            $out['reminders'][] = $item + ['rerings' => $count + 1];
        }
        return $out;
    }
}
