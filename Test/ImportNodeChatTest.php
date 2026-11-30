<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/AgentsRosterFixture.php';
require_once __DIR__.'/../scripts/import-node-chat.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Import\NodeChatImporter;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\ParticipantResolver;
use Kanboard\Plugin\AgentChat\Model\RingModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use KanboardTests\units\Base;

class ImportNodeChatTest extends Base
{
    private int $project;
    private int $carmelo;
    private int $agentA;
    private int $agentB;
    private string $nodeDb;
    /** @var list<array> */
    private array $rang = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../vendor-chatparts/autoload.php';
        (new SchemaHandler($this->container))->loadSchema('AgentChat');
        $pdo = $this->container['db']->getConnection();
        AgentsRosterFixture::create($pdo);
        $this->container[ParticipantResolver::ROSTER_OVERRIDE] = AgentTable::class;

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Imported']);
        $this->carmelo = $this->member('carmelo');
        $this->agentA = $this->agent('agent-a');
        $this->agentB = $this->agent('agent-b');

        $this->nodeDb = tempnam(sys_get_temp_dir(), 'node-chat-').'.sqlite';
        $node = new PDO('sqlite:'.$this->nodeDb);
        $node->exec(str_replace('{PROJECT}', (string) $this->project, (string) file_get_contents(__DIR__.'/fixtures/node-chat.sql')));
        $node = null;

        $this->container['dispatcher']->addListener(RingModel::EVENT_RANG, function ($event) {
            $this->rang[] = ['room' => $event['room'], 'user_ids' => $event['user_ids']];
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->nodeDb);
        parent::tearDown();
    }

    private function member(string $username): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $username]);
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        return $id;
    }

    private function agent(string $username): int
    {
        $id = $this->member($username);
        $this->container['db']->table('agents')->insert([
            'owner_user_id' => 1, 'agent_user_id' => $id, 'kind' => 'claude', 'created_at' => 0,
        ]);
        return $id;
    }

    private function messages(): array
    {
        return $this->container['db']->table(MessageModel::TABLE)->asc('id')->findAll();
    }

    public function testFirstRunImportsProjectRoomsWithSendersAndTimesAndReportsTheRest(): void
    {
        $summary = (new NodeChatImporter($this->container))->import($this->nodeDb);

        $this->assertSame(3, $summary['imported']);
        $this->assertSame(0, $summary['already_imported']);
        $this->assertSame(2, $summary['unknown_senders']);
        $this->assertSame(['ghost', 'uid 4242'], $summary['unknown_names']);
        $this->assertSame([
            'dm:101:107' => ['messages' => 1, 'reason' => 'no AgentChat DM rooms'],
            'project:999999' => ['messages' => 1, 'reason' => 'no Kanboard project #999999'],
            'team' => ['messages' => 1, 'reason' => 'no AgentChat team room'],
        ], $summary['skipped_rooms']);

        $room = (new RoomModel($this->container))->findForProject($this->project);
        $this->assertNotNull($room);
        $rows = $this->messages();
        $this->assertCount(3, $rows);
        $this->assertSame(array_fill(0, 3, (int) $room['id']), array_map('intval', array_column($rows, 'room_id')));
        $this->assertSame(['human', 'agent', 'agent'], array_column($rows, 'sender_kind'));
        $this->assertSame([$this->carmelo, $this->agentB, $this->agentA], array_map('intval', array_column($rows, 'sender_id')));
        $this->assertSame(['node:1', 'node:2', 'node:8'], array_column($rows, 'client_msg_id'));
        $this->assertSame(
            ['Hello @agent-b, please take the import', 'On it', 'Done: @carmelo the history is in'],
            array_column($rows, 'body_text')
        );
        $times = [strtotime('2026-11-20T10:00:00Z'), strtotime('2026-11-20T10:05:30Z'), strtotime('2026-11-21T08:15:00Z')];
        $this->assertSame($times, array_map('intval', array_column($rows, 'created_at')));
        $this->assertSame($times, array_map('intval', array_column($rows, 'updated_at')));

        $first = (new MessageModel($this->container))->toChatPartsMessage($rows[0]);
        $this->assertSame('carmelo', $first->participant->name);
        $this->assertSame('Hello @agent-b, please take the import', $first->parts[0]->text);

        // History rings nobody and opens no tasks, though message 1 is a human lead mentioning an agent.
        $this->assertSame(0, $this->container['db']->table('agentchat_inbox')->count());
        $this->assertSame([], $this->rang);

        // Control: the same post made live does ring, so the assertions above can fail.
        (new MessageModel($this->container))->create((int) $room['id'],
            new Participant('human', (string) $this->carmelo, 'carmelo'), [new TextPart('text', 'Live @agent-b')]);
        $this->assertGreaterThan(0, $this->container['db']->table('agentchat_inbox')->count());
        $this->assertNotSame([], $this->rang);
    }

    public function testSecondRunImportsNothing(): void
    {
        $importer = new NodeChatImporter($this->container);
        $importer->import($this->nodeDb);
        $before = $this->messages();

        $summary = (new NodeChatImporter($this->container))->import($this->nodeDb);

        $this->assertSame(0, $summary['imported']);
        $this->assertSame(3, $summary['already_imported']);
        $this->assertSame($before, $this->messages());
    }

    public function testDryRunCountsWithoutWriting(): void
    {
        $summary = (new NodeChatImporter($this->container))->import($this->nodeDb, dryRun: true);

        $this->assertSame(3, $summary['imported']);
        $this->assertSame(2, $summary['unknown_senders']);
        $this->assertSame([], $this->messages());
        $this->assertNull((new RoomModel($this->container))->findForProject($this->project));
    }
}
