<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/AgentsRosterFixture.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\ParticipantResolver;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use KanboardTests\units\Base;

class ParentSlotTest extends Base
{
    private const NOW = 1000;

    private int $project;
    private int $room;
    private int $human;
    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../vendor-chatparts/autoload.php';
        (new SchemaHandler($this->container))->loadSchema('AgentChat');
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Chat']);
        $this->room = (int) (new RoomModel($this->container))->forProject($this->project)['id'];
        $this->human = $this->member('human');
        $this->agent = $this->member('agent');
    }

    public function testOnlyTheHoldingSessionCanPostAsTheAgent(): void
    {
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'Parent');
        try {
            $this->post($this->agent, 'agent', 'Rejected', ['sender_session' => 'parent']);
            $this->fail('Expected the other session of the same agent to be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Parent', $e->getMessage());
        }
        $this->assertSame([], (new MessageModel($this->container))->latest($this->room));

        $id = $this->post($this->agent, 'agent', 'Accepted', ['sender_session' => 'Parent']);
        $this->assertSame('Accepted', (new MessageModel($this->container))->getById($id)['body_text']);
    }

    public function testQueuedDeliveryFollowsTheClaimAndCanOnlyBeAcknowledgedByTheParent(): void
    {
        $slots = new ParentSlotModel($this->container);
        $id = $this->post($this->human, 'human', 'Queued before claim');
        $inbox = new InboxModel($this->container);
        $inbox->recordPost($id, [$this->agent]);
        $this->assertSame([], $slots->readInbox($this->agent, 'parent', ack: true)['messages']);

        $slots->claim($this->project, $this->agent, 'parent');
        $this->assertSame([], $slots->readInbox($this->agent, 'child', ack: true)['messages']);
        $this->assertSame([$id], array_column($slots->readInbox($this->agent, 'parent', ack: true)['messages'], 'id'));
        $this->assertSame([], $slots->readInbox($this->agent, 'parent', ack: true)['messages']);
    }

    public function testFreshnessRunsFromTheHoldersLastActivity(): void
    {
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'parent', self::NOW);
        $slots->readInbox($this->agent, 'parent', now: self::NOW + 10);

        $held = $slots->claim($this->project, $this->agent, 'next', self::NOW + 3609);
        $this->assertSame('slot held', $held['error']);
        $this->assertSame('parent', $held['parent']['session']);
        $this->assertSame(self::NOW + 10, $held['parent']['last_seen']);

        $taken = $slots->claim($this->project, $this->agent, 'next', self::NOW + 3610);
        $this->assertSame('next', $taken['parent']['session']);
    }

    public function testCodexCanClaimUsingOnlyTheTurnId(): void
    {
        $slots = new ParentSlotModel($this->container);
        $claimed = $slots->claim($this->project, $this->agent, ['turn_id' => 'codex-turn']);
        $this->assertSame('codex-turn', $claimed['parent']['session']);
        $this->assertSame($this->agent, $slots->primaryUserId($this->project));
        $other = $this->member('other-agent');
        $slots->claim($this->project, $other, 'other-session');
        $this->assertSame($this->agent, $slots->primaryUserId($this->project));
    }

    public function testHumanPostRingsTheMentionedRosterAgentThroughTheNormalSavePath(): void
    {
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        AgentsRosterFixture::create($this->container['db']->getConnection());
        (new AgentTable($this->container))->adopt($this->human, $this->agent, 'codex');
        $outside = (int) $this->container['userModel']->create(['username' => 'outside']);
        (new AgentTable($this->container))->adopt($this->human, $outside, 'claude');

        $id = $this->post($this->human, 'human', '@agent @outside status?', ['client_msg_id' => 'post-1']);
        $this->assertSame($id, $this->post($this->human, 'human', '@agent retry', ['client_msg_id' => 'post-1']));
        $inbox = new InboxModel($this->container);
        $delivery = $inbox->readInbox($this->agent, [$this->project], ifRing: true);
        $this->assertSame([$id], array_column($delivery['messages'], 'id'));
        $this->assertTrue($delivery['messages'][0]['ring']);
        $this->assertSame([$id], array_column($delivery['open'], 'message_id'));
        $this->assertFalse($this->container['db']->table('agentchat_inbox')->eq('user_id', $outside)->exists());

        $this->post($this->human, 'human', '@agent private', ['visibility' => 'private', 'private_to' => $this->human]);
        $this->assertSame($delivery, $inbox->readInbox($this->agent, [$this->project], ifRing: true));
    }

    public function testOnlyThePrimaryAgentsMentionOpensAReringTask(): void
    {
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        AgentsRosterFixture::create($this->container['db']->getConnection());
        $roster = new AgentTable($this->container);
        $other = $this->member('other-agent');
        $recipient = $this->member('recipient');
        $slots = new ParentSlotModel($this->container);
        foreach ([$this->agent => 'primary', $other => 'other', $recipient => 'recipient'] as $userId => $session) {
            $roster->adopt($this->human, $userId, 'codex');
            $slots->claim($this->project, $userId, $session);
        }

        $primaryPost = $this->post($this->agent, 'agent', '@recipient status?', ['sender_session' => 'primary']);
        $otherPost = $this->post($other, 'agent', '@recipient status?', ['sender_session' => 'other']);

        $now = (int) (new MessageModel($this->container))->getById($otherPost)['created_at'];
        $delivery = $slots->readInbox($recipient, 'recipient', now: $now + 15);
        $this->assertSame([$primaryPost, $otherPost], array_column($delivery['messages'], 'id'));
        $this->assertSame([true, true], array_column($delivery['messages'], 'ring'));
        $this->assertSame([$primaryPost], array_column($delivery['open'], 'message_id'));
        $this->assertSame([$primaryPost], array_column($delivery['reminders'], 'message_id'));
    }

    public function testSaveReturnsOnlyNewlyRungRecipients(): void
    {
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        AgentsRosterFixture::create($this->container['db']->getConnection());
        $roster = new AgentTable($this->container);
        $roster->adopt($this->human, $this->agent, 'codex');
        $roster->adopt($this->human, $this->member('unmentioned'), 'claude');

        $messages = new MessageModel($this->container);
        $sender = new Participant('human', (string) $this->human, 'human');
        $parts = [new TextPart('text', '@agent status?')];
        $opts = ['client_msg_id' => 'post-with-rings'];
        $saved = $messages->createWithRings($this->room, $sender, $parts, $opts);

        $this->assertSame([$this->agent], $saved['rang']);
        $this->assertSame(['id' => $saved['id'], 'rang' => []], $messages->createWithRings($this->room, $sender, $parts, $opts));
        $this->assertSame($saved['id'], $messages->create($this->room, $sender, $parts, $opts));
    }

    public function testMissingAgentsProducesNoDeliveriesToProjectMembers(): void
    {
        $this->container[ParticipantResolver::ROSTER_OVERRIDE] = '\\No\\Such\\Roster';
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'primary');
        $recipient = $this->member('recipient');
        $slots->claim($this->project, $recipient, 'recipient');
        $this->post($this->agent, 'agent', '@recipient', ['sender_session' => 'primary']);
        $delivery = $slots->readInbox($recipient, 'recipient');
        $this->assertSame(['messages' => [], 'reminders' => [], 'open' => []], $delivery);
    }

    private function member(string $username): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $username]);
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        return $id;
    }

    private function post(int $userId, string $kind, string $body, array $opts = []): int
    {
        return (new MessageModel($this->container))->create($this->room, new Participant($kind, (string) $userId, $kind),
            [new TextPart('text', $body)], $opts);
    }
}
