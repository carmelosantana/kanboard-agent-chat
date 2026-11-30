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
use Kanboard\Plugin\AgentChat\Model\RingModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use KanboardTests\units\Base;

final class ParentSlotInboxStatement extends PDOStatement
{
    protected function __construct(ArrayObject $queries)
    {
        $queries[] = $this->queryString;
    }
}

class ParentSlotTest extends Base
{
    private const NOW = 1000;

    private int $project;
    private int $room;
    private int $human;
    private int $agent;
    private array $rangEvents = [];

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
        $this->adopt($this->agent);
        $slots = new ParentSlotModel($this->container);
        $this->listenForRings();
        $id = $this->post($this->human, 'human', 'Queued before claim');
        $this->assertSame([], $this->rangEvents);
        $this->assertSame([], $slots->readInbox($this->agent, 'parent', ack: true)['messages']);

        $slots->claim($this->project, $this->agent, 'parent', self::NOW);
        $this->assertRangFor([[$this->agent]]);
        $this->assertSame([], $slots->readInbox($this->agent, 'child', ack: true)['messages']);
        $delivery = $slots->readInbox($this->agent, 'parent', ack: true, ifRing: true, now: self::NOW);
        $this->assertSame([$id], array_column($delivery['messages'], 'id'));
        $this->assertSame([$id], array_column($delivery['open'], 'message_id'));
        $this->assertSame([self::NOW + 15], array_column($delivery['open'], 'next_ring_at'));
        $slots->claim($this->project, $this->agent, 'parent', self::NOW + 1);
        $this->assertSame([], $slots->readInbox($this->agent, 'parent', ack: true)['messages']);
        $this->assertRangFor([[$this->agent]]);
    }

    public function testHumanPostWithoutAgentsDoesNotQueueForTheFirstMemberToClaim(): void
    {
        $this->container[ParticipantResolver::ROSTER_OVERRIDE] = '\\No\\Such\\Roster';
        $id = $this->post($this->human, 'human', 'Ordinary room history');
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'member');

        $this->assertSame(['messages' => [], 'reminders' => [], 'open' => []], $slots->readInbox($this->agent, 'member'));
        $this->assertNull((new MessageModel($this->container))->getById($id)['metadata']);
    }

    public function testNonRosterClaimLeavesTheQueueForTheNextRosterAgent(): void
    {
        $this->adopt($this->agent);
        $slots = new ParentSlotModel($this->container);
        $first = $this->post($this->human, 'human', 'Before the member claims');
        $member = $this->member('ordinary-member');
        $slots->claim($this->project, $member, 'member');
        $second = $this->post($this->human, 'human', 'After the member claims');
        $this->assertSame(['messages' => [], 'reminders' => [], 'open' => []], $slots->readInbox($member, 'member'));

        $slots->claim($this->project, $this->agent, 'agent');
        $this->assertSame($this->agent, $slots->primaryUserId($this->project));
        $delivery = $slots->readInbox($this->agent, 'agent', ack: true, ifRing: true);
        $this->assertSame([$first, $second], array_column($delivery['messages'], 'id'));
        $this->assertSame([$first, $second], array_column($delivery['open'], 'message_id'));
        $slots->claim($this->project, $this->agent, 'agent');
        $this->assertSame([], $slots->readInbox($this->agent, 'agent', ack: true)['messages']);
    }

    public function testPrimaryAssignmentWithoutRoomAccessPreservesQueueForAnEligiblePrimary(): void
    {
        $this->adopt($this->agent);
        $outside = (int) $this->container['userModel']->create(['username' => 'outside']);
        $this->adopt($outside);
        $slots = new ParentSlotModel($this->container);
        $messages = new MessageModel($this->container);
        $metadata = ['link' => 'https://example.org/café'];
        $this->listenForRings();
        $first = $this->post($this->human, 'human', 'Before assignment', ['metadata' => $metadata]);
        $this->assertSame('{"link":"https://example.org/café","agentchat_awaiting_primary":true}', $messages->getById($first)['metadata']);

        $slots->setPrimary($this->project, $outside);
        $this->assertRangFor([]);
        $second = $this->post($this->human, 'human', 'After assignment');
        $this->assertTrue(json_decode($messages->getById($first)['metadata'], true)[InboxModel::AWAITING_PRIMARY]);

        $slots->setPrimary($this->project, $this->agent);
        $this->assertRangFor([[$this->agent]]);
        $delivery = (new InboxModel($this->container))->readInbox($this->agent, [$this->project], ifRing: true);
        $this->assertSame([$first, $second], array_column($delivery['messages'], 'id'));
        $this->assertSame([$first, $second], array_column($delivery['open'], 'message_id'));
        $this->assertSame('{"link":"https://example.org/café"}', $messages->getById($first)['metadata']);
    }

    public function testClaimRingsOnlyTheNewestTwentyQueuedPostsAndShowsAnOmissionNotice(): void
    {
        $this->adopt($this->agent);
        $other = $this->member('other-agent');
        $this->adopt($other);
        $this->listenForRings();
        $ids = [];
        for ($i = 1; $i <= 25; $i++) {
            $ids[] = $this->post($this->human, 'human', "Queued post $i");
        }
        $this->assertRangFor([]);

        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'agent', self::NOW);
        $this->assertRangFor([[$this->agent]]);
        $delivery = $slots->readInbox($this->agent, 'agent', ack: true, now: self::NOW);
        $newest = array_slice($ids, -20);
        $this->assertSame($newest, array_column($delivery['messages'], 'id'));
        $this->assertSame(array_fill(0, 20, true), array_column($delivery['messages'], 'ring'));
        $this->assertSame($newest, array_column($delivery['open'], 'message_id'));
        $this->assertSame(array_map(static fn (int $i) => "Queued post $i", range(6, 25)),
            array_column($delivery['messages'], 'body'));
        $this->assertSame(['5 older posts not shown — read_room project:'.$this->project], $delivery['notice'] ?? []);
        $next = $slots->readInbox($this->agent, 'agent', ack: true, now: self::NOW);
        $this->assertSame([], $next['messages']);
        $this->assertArrayNotHasKey('notice', $next);

        $inbox = new InboxModel($this->container);
        $history = $inbox->readRoom($this->agent, $this->project);
        $this->assertSame($ids, array_column($history, 'id'));
        $this->assertSame('Queued post 6', $history[5]['body']);
        $this->assertFalse($this->container['db']->table(MessageModel::TABLE)
            ->like('metadata', '%"'.InboxModel::AWAITING_PRIMARY.'":true%')->exists());
        $slots->setPrimary($this->project, $other);
        $this->assertRangFor([[$this->agent]]);
        $this->assertSame([], $inbox->readInbox($other, [$this->project], ifRing: true)['messages']);
        $this->assertSame('Queued post 6', $inbox->readInbox($other, [$this->project])['messages'][5]['body']);
    }

    public function testOmissionNoticeSurvivesWhenTheNewestTwentyPostsWereAlreadyAcknowledged(): void
    {
        $this->adopt($this->agent);
        $other = $this->member('other-agent');
        $this->adopt($other);
        $this->post($this->human, 'human', 'Oldest post');
        $recent = [];
        for ($i = 1; $i <= 20; $i++) {
            $recent[] = $this->post($this->human, 'human', "@agent Recent post $i");
        }
        $inbox = new InboxModel($this->container);
        $beforeAssignment = $inbox->readInbox($this->agent, [$this->project], ack: true, now: self::NOW);
        $this->assertSame($recent, array_column(array_filter($beforeAssignment['messages'], static fn (array $m) => $m['ring']), 'id'));
        $slots = new ParentSlotModel($this->container);
        $slots->setPrimary($this->project, $this->agent);
        $slots->claim($this->project, $this->agent, 'agent', self::NOW);

        $this->assertArrayNotHasKey('notice', $slots->readInbox($this->agent, 'child', ack: true, now: self::NOW));
        $this->assertArrayNotHasKey('notice', $inbox->readInbox($other, [$this->project], ack: true, now: self::NOW));
        $notice = ['1 older post not shown — read_room project:'.$this->project];
        $peek = $slots->readInbox($this->agent, 'agent', ifRing: true, now: self::NOW);
        $this->assertSame([], $peek['messages']);
        $this->assertSame($notice, $peek['notice'] ?? []);
        $delivery = $slots->readInbox($this->agent, 'agent', ack: true, ifRing: true, now: self::NOW);
        $this->assertSame([], $delivery['messages']);
        $this->assertSame($notice, $delivery['notice'] ?? []);
        $this->assertArrayNotHasKey('notice', $slots->readInbox($this->agent, 'agent', ack: true, now: self::NOW));
    }

    public function testNoticeLookupUsesTheProjectPrimaryKey(): void
    {
        $inbox = new InboxModel($this->container);
        $queries = new ArrayObject();
        $pdo = $this->container['db']->getConnection();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ParentSlotInboxStatement::class, [$queries]]);
        try {
            $inbox->readInbox($this->agent, [$this->project], ifRing: true);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        $sql = implode("\n", $queries->getArrayCopy());
        $this->assertStringNotContainsString('m.metadata LIKE', $sql);
        $this->assertMatchesRegularExpression('/FROM agentchat_project_primary\s+WHERE project_id = \? AND user_id = \?/', $sql);
    }

    public function testSettingThePrimaryRingsQueuedPostsOnceIncludingAnExistingMention(): void
    {
        $this->adopt($this->agent);
        $other = $this->member('other-agent');
        $this->adopt($other);
        $slots = new ParentSlotModel($this->container);
        $inbox = new InboxModel($this->container);
        $this->listenForRings();

        $mentioned = $this->post($this->human, 'human', '@agent first');
        $plain = $this->post($this->human, 'human', 'second');
        $this->assertRangFor([[$this->agent]]);
        $slots->setPrimary($this->project, $this->agent);
        $this->assertRangFor([[$this->agent], [$this->agent]]);

        $slots->setPrimary($this->project, $this->agent);
        $slots->setPrimary($this->project, $other);
        $this->assertRangFor([[$this->agent], [$this->agent]]);
        $this->assertSame([], $inbox->readInbox($other, [$this->project], ifRing: true)['messages']);

        $delivery = $inbox->readInbox($this->agent, [$this->project], ack: true, ifRing: true);
        $this->assertSame([$mentioned, $plain], array_column($delivery['messages'], 'id'));
        $this->assertSame([true, true], array_column($delivery['messages'], 'ring'));
        $this->assertSame([$mentioned, $plain], array_column($delivery['open'], 'message_id'));
        $this->assertSame([], $inbox->readInbox($this->agent, [$this->project], ack: true)['messages']);
    }

    public function testProjectPostsAnnounceOnlyTheirRungRecipients(): void
    {
        $this->adopt($this->agent);
        $other = $this->member('other-agent');
        $this->adopt($other);
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'parent');
        $slots->claim($this->project, $other, 'other');
        $this->listenForRings();

        $plain = $this->post($this->human, 'human', 'Please reply');
        $this->assertRangFor([[$this->agent]]);
        $both = $this->post($this->human, 'human', '@other-agent too');
        $this->assertRangFor([[$this->agent], [$this->agent, $other]]);
        $same = $this->post($this->human, 'human', '@agent again');
        $this->assertRangFor([[$this->agent], [$this->agent, $other], [$this->agent]]);

        $delivery = $slots->readInbox($this->agent, 'parent', ack: true, ifRing: true);
        $this->assertSame([$plain, $both, $same], array_column($delivery['messages'], 'id'));
        $this->assertSame([$plain, $both, $same], array_column($delivery['open'], 'message_id'));
        $delivery = $slots->readInbox($other, 'other', ack: true, ifRing: true);
        $this->assertSame([$both], array_column(array_filter($delivery['messages'], fn ($m) => $m['ring']), 'id'));
        $this->assertSame([$both], array_column($delivery['open'], 'message_id'));

        $this->rangEvents = [];
        $this->post($other, 'agent', 'An update', ['sender_session' => 'other']);
        $this->post($this->agent, 'agent', '@agent self mention', ['sender_session' => 'parent']);
        $this->assertRangFor([]);
        $this->post($this->agent, 'agent', '@agent @other-agent reply', ['sender_session' => 'parent']);
        $this->assertRangFor([[$other]]);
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

    private function adopt(int $userId): void
    {
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        AgentsRosterFixture::create($this->container['db']->getConnection());
        (new AgentTable($this->container))->adopt($this->human, $userId, 'codex');
    }

    private function listenForRings(): void
    {
        $this->container['dispatcher']->addListener(RingModel::EVENT_RANG, function ($event) {
            $this->assertFalse($this->container['db']->getConnection()->inTransaction());
            $payload = $event->getAll();
            sort($payload['user_ids']);
            $this->rangEvents[] = $payload;
        });
    }

    private function assertRangFor(array $recipientLists): void
    {
        $this->assertSame(array_map(fn (array $ids) => [
            'room' => 'project:'.$this->project, 'user_ids' => $ids,
        ], $recipientLists), $this->rangEvents);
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
