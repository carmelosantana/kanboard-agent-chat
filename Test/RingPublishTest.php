<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/AgentsRosterFixture.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Controller\RoomController;
use Kanboard\Plugin\AgentChat\Model\AgentSessionModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\RingModel;
use Kanboard\Plugin\AgentChat\Model\RoomApi;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\AgentChat\Plugin;
use Kanboard\Plugin\Agents\Model\AgentTable;
use KanboardTests\units\Base;

/**
 * Each post that rings hands its new recipients to whoever listens on agentchat.rang (the
 * Realtime plugin, when installed): room and user ids only, after the post is committed.
 * Nobody listening, or a listener failing, changes nothing about the post.
 */
class RingPublishTest extends Base
{
    private int $project;
    private int $room;
    private int $human;
    private int $agent;
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        require_once __DIR__.'/../vendor-chatparts/autoload.php';
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('AgentChat');
        AgentsRosterFixture::create($this->container['db']->getConnection());

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Chat']);
        $this->room = (int) (new RoomModel($this->container))->forProject($this->project)['id'];
        $this->human = $this->member('human');
        $this->agent = $this->member('agent');
        (new AgentTable($this->container))->adopt($this->human, $this->agent, 'codex');
    }

    private function member(string $name): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $name, 'name' => ucfirst($name)]);
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        return $id;
    }

    private function listen(): void
    {
        $this->container['dispatcher']->addListener(RingModel::EVENT_RANG, function ($event) {
            $pdo = $this->container['db']->getConnection();
            $this->events[] = [
                'room' => $event['room'],
                'user_ids' => $event['user_ids'],
                'committed' => ! $pdo->inTransaction(),
                'keys' => array_keys($event->getAll()),
            ];
        });
    }

    private function post(string $text, array $opts = []): array
    {
        return (new MessageModel($this->container))->createWithRings(
            $this->room, new Participant('human', (string) $this->human, 'human'), [new TextPart('t', $text)], $opts
        );
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    public function testARingIsHandedOnOnceWithRoomAndRecipientsOnly(): void
    {
        // Mutations: announce before commit, add the body, announce on a replay, announce with no ring.
        $this->listen();
        $saved = $this->post('@agent SENTINEL-agentchat-31 review please', ['client_msg_id' => 'ring-1']);
        $this->assertSame([$this->agent], $saved['rang']);
        $this->assertSame([[
            'room' => 'project:'.$this->project,
            'user_ids' => [$this->agent],
            'committed' => true,
            'keys' => ['room', 'user_ids'],
        ]], $this->events);

        $this->post('@agent SENTINEL-agentchat-31 review please', ['client_msg_id' => 'ring-1']);
        $this->post('no mention here');
        $this->assertCount(1, $this->events, 'replays and posts that ring nobody hand on nothing');
    }

    public function testWithoutAListenerThePostIsUnchanged(): void
    {
        $saved = $this->post('@agent hello');
        $this->assertSame([$this->agent], $saved['rang']);
        $this->assertSame('@agent hello', (new MessageModel($this->container))->getById($saved['id'])['body_text']);
    }

    public function testClaimingAndSwitchingASlotAnnounceForTheAffectedAgent(): void
    {
        $this->listen();
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->agent, 'first', 100);
        $blocked = $slots->claim($this->project, $this->agent, 'second', 101);
        $this->assertSame('slot held', $blocked['error']);
        $slots->claim($this->project, $this->agent, 'first', 102);
        $slots->switchTo($this->project, $this->agent, 'second', 103);

        $event = [
            'room' => 'project:'.$this->project,
            'user_ids' => [$this->agent],
            'committed' => true,
            'keys' => ['room', 'user_ids'],
        ];
        $this->assertSame([$event, $event], $this->events);
    }

    public function testChangingTheOrchestratorAnnouncesForTheAffectedAgent(): void
    {
        $this->listen();
        $sessions = new AgentSessionModel($this->container);
        $sessions->setOrchestrator($this->agent, 'first', $this->project);
        $sessions->setOrchestrator($this->agent, 'first', $this->project);
        $sessions->setOrchestrator($this->agent, 'second', $this->project);
        $this->assertSame('second', $sessions->orchestrator($this->agent));
        $event = [
            'room' => 'project:'.$this->project,
            'user_ids' => [$this->agent],
            'committed' => true,
            'keys' => ['room', 'user_ids'],
        ];
        $this->assertSame([$event, $event], $this->events);
    }

    public function testAFailingListenerNeverFailsThePost(): void
    {
        $this->container['dispatcher']->addListener(RingModel::EVENT_RANG, static function () {
            throw new RuntimeException('hub plugin broke');
        });
        $this->container['logger']->expects($this->once())->method('error')
            ->with($this->stringContains('hub plugin broke'));
        $saved = $this->post('@agent hello');
        $this->assertSame([$this->agent], $saved['rang']);
        $this->assertNotNull((new MessageModel($this->container))->getById($saved['id']));
    }

    public function testRoomApiSendRings(): void
    {
        $this->listen();
        $this->loginAs($this->human);
        $result = (new RoomApi($this->container))->send($this->project, '@agent from the API', null);
        $this->assertSame(['message_id'], array_keys($result));
        $this->assertSame([['project:'.$this->project, [$this->agent]]], array_map(
            static fn ($e) => [$e['room'], $e['user_ids']], $this->events
        ));
    }

    public function testComposerSendRings(): void
    {
        $this->listen();
        $this->loginAs($this->human);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST', 'HTTP_HX_REQUEST' => 'true'], ['project_id' => $this->project], [
            'csrf_token' => $this->container['token']->getCSRFToken(),
            'message' => '@agent from the composer',
        ], [], []);
        $status = 0;
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function ($data, $code = 200) use (&$status) {
            $status = $code;
        });
        $this->container['response'] = $response;
        (new RoomController($this->container))->send();
        $this->assertSame(200, $status);
        $this->assertSame([['project:'.$this->project, [$this->agent]]], array_map(
            static fn ($e) => [$e['room'], $e['user_ids']], $this->events
        ));
    }
}
