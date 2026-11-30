<?php
require_once 'tests/units/Base.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\RingModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use KanboardTests\units\Base;

class InboxRingTest extends Base
{
    private const NOW = 1000;

    private InboxModel $inbox;
    private int $project;
    private int $otherProject;
    private int $human;
    private int $agentA;
    private int $agentB;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../vendor-chatparts/autoload.php';
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__."/../Schema/$driver.php";
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\AgentChat\Schema\version_1($pdo);
        \Kanboard\Plugin\AgentChat\Schema\version_2($pdo);
        \Kanboard\Plugin\AgentChat\Schema\version_3($pdo);

        $this->inbox = new InboxModel($this->container);
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Chat']);
        $this->otherProject = (int) $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->human = $this->member('human');
        $this->agentA = $this->member('agent-a');
        $this->agentB = $this->member('agent-b');
    }

    private function member(string $name): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $name]);
        foreach ([$this->project, $this->otherProject] as $project) {
            $this->container['projectUserRoleModel']->addUser($project, $id, Role::PROJECT_MEMBER);
        }
        return $id;
    }

    private function message(int $sender, string $kind, int $project, string $text, array $options = []): int
    {
        $room = (new RoomModel($this->container))->forProject($project);
        return (new MessageModel($this->container))->create((int) $room['id'],
            new Participant($kind, (string) $sender, 'Sender'), [new TextPart('text', $text)], $options);
    }

    private function record(int $id, ?int $primary = null): array
    {
        return $this->inbox->recordPost($id, [$this->agentA, $this->agentB], $primary, self::NOW);
    }

    private function read(int $now = self::NOW, bool $ack = false, bool $ifRing = false): array
    {
        return $this->inbox->readInbox($this->agentB, [$this->project, $this->otherProject], $ack, $ifRing, $now);
    }

    public function testMentionIsDeliveredOnceEvenWhenThePostIsRecordedAgain(): void
    {
        $id = $this->message($this->agentA, 'agent', $this->project, '@AGENT-B. @agent-b please review');
        $this->assertSame([$this->agentB], $this->record($id, $this->agentA));
        $this->assertSame([], $this->record($id, $this->agentA));

        $this->assertSame([], $this->inbox->readInbox($this->agentB, [], true)['messages']);
        $messages = $this->read(ifRing: true)['messages'];
        $this->assertCount(1, $messages);
        $this->assertSame($id, $messages[0]['id']);
        $this->assertSame('agent-a', $messages[0]['from']);
        $this->assertTrue($messages[0]['ring']);
        $this->assertSame($messages, $this->read(ack: true)['messages']);
        $this->assertSame([], $this->read(ack: true)['messages']);
        $this->assertSame([], $this->record($id, $this->agentA));
        $this->assertSame([], $this->read(ack: true)['messages']);
    }

    public function testProjectBacklogSurvivesRingOnlyReadsAndRoomHistoryPages(): void
    {
        $plain = $this->message($this->agentA, 'agent', $this->project, 'email x@agent-b');
        $this->assertSame([], $this->record($plain));
        $this->assertSame([], $this->read(ack: true, ifRing: true)['messages']);

        $ring = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->assertSame([$this->agentB], $this->record($ring));
        $this->assertSame([$plain, $ring], array_column($this->read(ack: true, ifRing: true)['messages'], 'id'));
        $this->assertSame([$ring], array_column($this->inbox->readRoom($this->agentB, $this->project, limit: 1), 'id'));
        $this->assertSame([$plain], array_column($this->inbox->readRoom($this->agentB, $this->project, before: $ring), 'id'));
    }

    public function testUnmentionedHumanPostRingsThePrimaryAndOpensATask(): void
    {
        $id = $this->message($this->human, 'human', $this->project, 'Please review');
        $this->assertSame([$this->agentA], $this->record($id, $this->agentA));
        $this->assertSame([], $this->read(ifRing: true)['messages']);
        $delivery = $this->inbox->readInbox($this->agentA, [$this->project], ifRing: true, now: self::NOW);
        $this->assertSame([$id], array_column($delivery['messages'], 'id'));
        $this->assertSame([$id], array_column($delivery['open'], 'message_id'));
        $this->assertSame([self::NOW + 15], array_column($delivery['open'], 'next_ring_at'));
    }

    public function testStringRecipientIdsStillExcludeTheSender(): void
    {
        $id = $this->message($this->agentA, 'agent', $this->project, '@agent-a @agent-b hello');
        $this->assertSame([$this->agentB], $this->inbox->recordPost(
            $id, [(string) $this->agentA, (string) $this->agentB], null, self::NOW
        ));
        $this->assertSame([], $this->inbox->readInbox($this->agentA, [$this->project])['messages']);
    }

    public function testRecipientMissingAfterTheAccessCheckIsSkipped(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b hello');
        $agent = $this->container['userModel']->getById($this->agentB);
        $users = $this->createMock(UserModel::class);
        $users->method('getById')->with($this->agentB)->willReturn($agent, null);
        unset($this->container['userModel']);
        $this->container['userModel'] = $users;

        $this->assertSame([], $this->inbox->recordPost($id, [$this->agentB], null, self::NOW));
        $this->assertFalse($this->container['db']->table('agentchat_inbox')->eq('message_id', $id)->exists());
    }

    public function testInboxPagesDeliveriesOldestFirstWithASeparateLimitForEachProject(): void
    {
        $task = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($task);
        $this->read(ack: true);

        $firstPage = [];
        $secondPage = [];
        for ($i = 0; $i < 201; $i++) {
            foreach ([$this->project, $this->otherProject] as $project) {
                $id = $this->message($this->agentA, 'agent', $project, 'Update');
                $this->record($id);
                if ($i < 200) {
                    $firstPage[] = $id;
                } else {
                    $secondPage[] = $id;
                }
            }
        }

        $this->assertSame($firstPage, array_column($this->read()['messages'], 'id'));
        $first = $this->read(ack: true);
        $this->assertSame($firstPage, array_column($first['messages'], 'id'));
        $this->assertSame([$task], array_column($first['open'], 'message_id'));
        $this->assertSame($secondPage, array_column($this->read(ack: true)['messages'], 'id'));
        $this->assertSame([], $this->read(ack: true)['messages']);
    }

    public function testReringsStartAfterFifteenSecondsAndStopAfterThree(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($id);
        $beforeDue = $this->read(self::NOW + 14, ifRing: true);
        $this->assertSame([], $beforeDue['reminders']);
        $this->assertSame([self::NOW + 15], array_column($beforeDue['open'], 'next_ring_at'));
        $first = $this->read(self::NOW + 15, ifRing: true)['reminders'];
        $this->assertSame([$id], array_column($first, 'message_id'));
        $this->assertSame([1], array_column($first, 'rerings'));
        $acked = $this->read(self::NOW + 15, ack: true, ifRing: true);
        $this->assertSame($first, $acked['reminders']);
        $this->assertSame([self::NOW + 30], array_column($acked['open'], 'next_ring_at'));
        $this->assertSame([], $this->read(self::NOW + 15, ack: true, ifRing: true)['reminders']);

        foreach ([2, 3] as $count) {
            $out = $this->read(self::NOW + 15 * $count, ack: true, ifRing: true);
            $this->assertSame([$count], array_column($out['reminders'], 'rerings'));
        }
        $out = $this->read(self::NOW + 60, ifRing: true);
        $this->assertSame([], $out['reminders']);
        $this->assertSame([], $out['open']);
        $this->assertSame('unanswered', $this->container['db']->table('agentchat_inbox')
            ->eq('message_id', $id)->eq('user_id', $this->agentB)->findOneColumn('task_state'));
        $this->assertSame($out, $this->read(self::NOW + 60, ack: true, ifRing: true));
        $this->assertSame([], $this->read(self::NOW + 120, ack: true)['reminders']);
        $this->assertSame('unanswered', $this->container['db']->table('agentchat_inbox')
            ->eq('message_id', $id)->eq('user_id', $this->agentB)->findOneColumn('task_state'));
    }

    public function testLosingAReminderClaimKeepsTheTaskInOpen(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($id);
        $due = self::NOW + 15;
        $stale = [
            'id' => $id, 'project_id' => $this->project, 'task_state' => 'open',
            'rerings' => 0, 'next_ring_at' => $due, 'sender_kind' => 'human',
            'username' => 'human', 'body_text' => '@agent-b status?',
        ];
        $this->assertCount(1, $this->read($due, ack: true)['reminders']);
        $lost = (new RingModel($this->container))->readTasks($this->agentB, [$stale], $due, true);
        $this->assertSame([], $lost['reminders']);
        $this->assertSame([$id => $due], array_column($lost['open'], 'next_ring_at', 'message_id'));
    }

    public function testOnlyTheRecipientPostingInTheSameRoomClosesTheTask(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($id);
        $this->assertSame([$id], array_column($this->read(ack: true)['open'], 'message_id'));

        $this->record($this->message($this->agentA, 'agent', $this->project, 'Another sender'));
        $this->record($this->message($this->agentB, 'agent', $this->otherProject, 'Another room'));
        $this->assertSame([$id], array_column($this->read(self::NOW + 15, ack: true)['reminders'], 'message_id'));

        $this->record($this->message($this->agentB, 'agent', $this->project, 'Done'));
        $out = $this->read(self::NOW + 30, ack: true);
        $this->assertSame([], $out['open']);
        $this->assertSame([], $out['reminders']);
        $this->assertSame('done', $this->container['db']->table('agentchat_inbox')
            ->eq('message_id', $id)->eq('user_id', $this->agentB)->findOneColumn('task_state'));
    }

    public function testAReplyInTheSameRoomClosesAnUnansweredTask(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($id);
        foreach ([15, 30, 45, 60] as $seconds) {
            $this->read(self::NOW + $seconds, ack: true);
        }
        $task = $this->container['db']->table('agentchat_inbox')
            ->eq('message_id', $id)->eq('user_id', $this->agentB);

        $this->record($this->message($this->agentA, 'agent', $this->project, 'Another sender'));
        $this->record($this->message($this->agentB, 'agent', $this->otherProject, 'Another room'));
        $this->assertSame('unanswered', $task->findOneColumn('task_state'));

        $this->record($this->message($this->agentB, 'agent', $this->project, 'Late reply'));
        $this->assertSame('done', $task->findOneColumn('task_state'));
    }

    public function testNonLeadMentionsRingWithoutOpeningATask(): void
    {
        $id = $this->message($this->agentA, 'agent', $this->project, '@agent-b hello');
        $this->assertSame([$this->agentB], $this->record($id));
        $out = $this->read(ack: true, ifRing: true);
        $this->assertTrue($out['messages'][0]['ring']);
        $this->assertSame([], $out['open']);
    }

    public function testPrivateMessagesAndRevokedAccessNeverReachTheInbox(): void
    {
        $private = $this->message($this->human, 'human', $this->project, '@agent-b private', [
            'visibility' => 'private', 'private_to' => $this->human,
        ]);
        $this->assertSame([], $this->record($private));
        $this->assertSame([], $this->read()['messages']);

        $public = $this->message($this->human, 'human', $this->project, '@agent-b public');
        $this->record($public);
        $this->container['projectUserRoleModel']->removeUser($this->project, $this->agentB);
        $this->assertSame([], $this->read(self::NOW + 15, ack: true)['messages']);
        $this->assertSame([], $this->read(self::NOW + 15, ack: true)['reminders']);
        $this->assertSame([], $this->inbox->readRoom($this->agentB, $this->project));
    }
}
