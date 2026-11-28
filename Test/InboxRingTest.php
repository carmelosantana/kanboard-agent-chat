<?php
require_once 'tests/units/Base.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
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

        $this->inbox = new InboxModel($this->container);
        \Kanboard\Plugin\AgentChat\Schema\version_3($pdo);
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

    public function testReringsStartAfterFifteenSecondsAndStopAfterThree(): void
    {
        $id = $this->message($this->human, 'human', $this->project, '@agent-b status?');
        $this->record($id);
        $this->assertSame([], $this->read(self::NOW + 14, ifRing: true)['reminders']);
        $first = $this->read(self::NOW + 15, ifRing: true)['reminders'];
        $this->assertSame([$id], array_column($first, 'message_id'));
        $this->assertSame([1], array_column($first, 'rerings'));
        $this->assertSame($first, $this->read(self::NOW + 15, ack: true, ifRing: true)['reminders']);
        $this->assertSame([], $this->read(self::NOW + 15, ack: true, ifRing: true)['reminders']);

        foreach ([2, 3] as $count) {
            $out = $this->read(self::NOW + 15 * $count, ack: true, ifRing: true);
            $this->assertSame([$count], array_column($out['reminders'], 'rerings'));
        }
        $out = $this->read(self::NOW + 60, ack: true, ifRing: true);
        $this->assertSame([], $out['reminders']);
        $this->assertSame([], $out['open']);
        $this->assertSame([], $this->read(self::NOW + 120, ack: true)['reminders']);
        $this->assertSame('unanswered', $this->container['db']->table('agentchat_inbox')
            ->eq('message_id', $id)->eq('user_id', $this->agentB)->findOneColumn('task_state'));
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
