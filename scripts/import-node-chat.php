<?php
/**
 * Imports the Node chat history (~/MCP/kanboard-mcp/chat, a node:sqlite store) into AgentChat.
 *
 *   php plugins/AgentChat/scripts/import-node-chat.php [--dry-run] [--kanboard=DIR] <node-chat.sqlite>
 *
 * Kanboard's database comes from its own config: DIR/config.php, DIR/data/config.php or the
 * DATABASE_URL environment variable. DIR defaults to the Kanboard root this plugin sits in.
 * The Node file is opened read-only; point it at a copy, not the live server's store.
 *
 * Mapping: Node room `project:<id>` → that Kanboard project's AgentChat room (made if missing).
 * `team`, `dm:<a>:<b>` and any other room have no AgentChat equivalent and are skipped and
 * reported. Senders map by username (Node `humans` → human, `known_agents` → agent) to Kanboard
 * users; a sender with no name in Node or no Kanboard user is skipped and counted. Each row keeps
 * its Node time and carries client_msg_id `node:<id>` (a colon live clients cannot send), which
 * makes a re-run import nothing. Rows are written directly: history rings nobody and opens no tasks.
 */

namespace Kanboard\Plugin\AgentChat\Import;

use ChatParts\Model\Part\TextPart;
use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use PDO;
use Throwable;

// As a CLI, Kanboard boots first: the class below extends one of its classes. A require (the test)
// only defines the class.
$cli = PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__;
if ($cli) {
    $dryRun = false;
    $kanboard = dirname(__DIR__, 3);
    $paths = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($arg, '--kanboard=')) {
            $kanboard = substr($arg, strlen('--kanboard='));
        } else {
            $paths[] = $arg;
        }
    }
    if (count($paths) !== 1 || ! is_file($kanboard.'/app/common.php')) {
        fwrite(STDERR, "Usage: php {$argv[0]} [--dry-run] [--kanboard=DIR] <node-chat.sqlite>\n");
        exit(2);
    }
    require $kanboard.'/app/common.php';
    require_once __DIR__.'/../vendor-chatparts/autoload.php';
}

class NodeChatImporter extends Base
{
    public const SOURCE_PREFIX = 'node:';

    /**
     * @return array{imported: int, already_imported: int, unknown_senders: int, unknown_names: list<string>,
     *     invalid: int, skipped_rooms: array<string, array{messages: int, reason: string}>}
     */
    public function import(string $path, bool $dryRun = false): array
    {
        $node = $this->open($path);
        $names = $this->senderNames($node);
        $summary = ['imported' => 0, 'already_imported' => 0, 'unknown_senders' => 0, 'unknown_names' => [], 'invalid' => 0, 'skipped_rooms' => []];
        $rooms = [];
        $users = [];

        $pdo = $this->db->getConnection();
        $ownsTransaction = ! $dryRun && ! $pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $rows = $node->query('SELECT id, room, sender_uid, to_json, body, created_at FROM messages ORDER BY id');
            foreach ($rows as $row) {
                $room = (string) $row['room'];
                if (! array_key_exists($room, $rooms)) {
                    $rooms[$room] = $this->target($room, $dryRun);
                }
                if (is_string($rooms[$room])) {
                    $summary['skipped_rooms'][$room] ??= ['messages' => 0, 'reason' => $rooms[$room]];
                    $summary['skipped_rooms'][$room]['messages']++;
                    continue;
                }

                $uid = (int) $row['sender_uid'];
                [$kind, $username] = $names[$uid] ?? [null, null];
                if ($username !== null && ! array_key_exists($username, $users)) {
                    $user = $this->userModel->getByUsername($username);
                    $users[$username] = empty($user) ? null : (int) $user['id'];
                }
                $userId = $username === null ? null : $users[$username];
                if ($userId === null) {
                    $summary['unknown_senders']++;
                    $label = $username ?? "uid $uid";
                    if (! in_array($label, $summary['unknown_names'], true)) {
                        $summary['unknown_names'][] = $label;
                    }
                    continue;
                }

                $clientMsgId = self::SOURCE_PREFIX.(int) $row['id'];
                if ($this->db->table(MessageModel::TABLE)->eq('client_msg_id', $clientMsgId)->exists()) {
                    $summary['already_imported']++;
                    continue;
                }

                $body = (string) $row['body'];
                $time = strtotime((string) $row['created_at']);
                if ($time === false || MessageModel::validateBody($body) !== null) {
                    $summary['invalid']++;
                    continue;
                }

                if (! $dryRun) {
                    $this->insert($rooms[$room], $kind, $userId, $body, $time, $clientMsgId, (int) $row['id'], (string) $row['to_json']);
                }
                $summary['imported']++;
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        ksort($summary['skipped_rooms']);
        return $summary;
    }

    private function open(string $path): PDO
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("No Node chat database at $path.");
        }
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        if (defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) {
            $options[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
        }
        return new PDO('sqlite:'.$path, null, null, $options);
    }

    /** @return array<int, array{0: string, 1: string}> Node uid => [sender kind, username] */
    private function senderNames(PDO $node): array
    {
        $names = [];
        foreach (['known_agents' => 'agent', 'humans' => 'human'] as $table => $kind) {
            foreach ($node->query("SELECT uid, username FROM $table") as $row) {
                $names[(int) $row['uid']] = [$kind, (string) $row['username']];
            }
        }
        return $names;
    }

    /** The AgentChat room id for a Node room, or the reason it is skipped. A dry run makes no room. */
    private function target(string $room, bool $dryRun): int|string
    {
        if ($room === 'team') {
            return 'no AgentChat team room';
        }
        if (str_starts_with($room, 'dm:')) {
            return 'no AgentChat DM rooms';
        }
        if (! preg_match('/^project:([1-9][0-9]*)$/', $room, $m)) {
            return 'no AgentChat equivalent';
        }
        $projectId = (int) $m[1];
        if (empty($this->projectModel->getById($projectId))) {
            return "no Kanboard project #$projectId";
        }
        $rooms = new RoomModel($this->container);
        return $dryRun ? (int) ($rooms->findForProject($projectId)['id'] ?? 0) : (int) $rooms->forProject($projectId)['id'];
    }

    /** A plain insert: never MessageModel::createWithRings(), whose recordPost() would ring and open tasks. */
    private function insert(int $roomId, string $kind, int $userId, string $body, int $time, string $clientMsgId, int $nodeId, string $toJson): void
    {
        $to = json_decode($toJson, true);
        $metadata = ['imported_from' => 'node-chat', 'node_id' => $nodeId] + (is_array($to) && $to !== [] ? ['to' => array_values($to)] : []);
        $this->db->table(MessageModel::TABLE)->insert([
            'room_id' => $roomId,
            'sender_kind' => $kind,
            'sender_id' => $userId,
            'visibility' => 'room',
            'status' => 'done',
            'parts' => json_encode([(new TextPart('text', $body))->toArray()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'body_text' => $body,
            'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'client_msg_id' => $clientMsgId,
            'created_at' => $time,
            'updated_at' => $time,
        ]);
    }
}

if ($cli) {
    try {
        $summary = (new NodeChatImporter($container))->import($paths[0], $dryRun);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Import failed: '.$error->getMessage()."\n");
        exit(1);
    }

    echo ($dryRun ? "Dry run: nothing written.\n" : '');
    printf("%s: %d\nAlready imported: %d\nUnknown senders: %d%s\nInvalid (bad time or body): %d\n",
        $dryRun ? 'Would import' : 'Imported', $summary['imported'], $summary['already_imported'],
        $summary['unknown_senders'], $summary['unknown_names'] === [] ? '' : ' ('.implode(', ', $summary['unknown_names']).')',
        $summary['invalid']);
    $skipped = array_sum(array_column($summary['skipped_rooms'], 'messages'));
    printf("Skipped rooms: %d (%d messages)\n", count($summary['skipped_rooms']), $skipped);
    foreach ($summary['skipped_rooms'] as $room => $info) {
        printf("  %s: %d messages, %s\n", $room, $info['messages'], $info['reason']);
    }
}
