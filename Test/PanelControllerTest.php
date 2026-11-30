<?php
require_once 'tests/units/Base.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Controller\PanelController;
use Kanboard\Plugin\AgentChat\Controller\RoomController;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\AgentChat\Plugin;
use KanboardTests\units\Base;

class PanelControllerTest extends Base
{
    private int $project;
    private int $otherProject;
    private int $viewer;
    private int $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('AgentChat');

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Operators']);
        $this->otherProject = (int) $this->container['projectModel']->create(['name' => 'Other project']);
        $this->viewer = $this->member('viewer', role: Role::PROJECT_VIEWER);
        $this->room = (int) (new RoomModel($this->container))->forProject($this->project)['id'];
    }

    public function testPresenceSeparatesActiveSessionsFromReclaimableParentSlots(): void
    {
        $now = time();
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $this->member('active'), 'session-active', $now - 290);
        $slots->claim($this->project, $this->member('quiet'), 'session-quiet', $now - 310);
        $slots->claim($this->project, $this->member('stale'), 'session-stale', $now - 3600);
        $slots->claim($this->otherProject, $this->member('foreign', $this->otherProject), 'session-foreign', $now);

        $html = $this->fragment('presence');
        [$active, $parents] = explode('Project parent slots', $html, 2);
        $this->assertStringContainsString('session-active', $active);
        $this->assertStringNotContainsString('session-quiet', $active);
        $this->assertStringNotContainsString('session-stale', $active);
        $this->assertStringNotContainsString('session-foreign', $html);

        foreach (['active', 'quiet', 'stale'] as $holder) {
            $this->assertStringContainsString('session-'.$holder, $parents);
        }
        $this->assertStringContainsString('Reclaim at', $parents);
        $this->assertStringContainsString(gmdate(DATE_ATOM, $now - 310 + 3600), $parents);
        $this->assertStringContainsString('Reclaimable now', $parents);
    }

    public function testTasksShowOnlyOpenLeadRingsInThisRoom(): void
    {
        $primary = $this->member('primary');
        $otherAgent = $this->member('worker');
        $human = $this->member('human');
        $recipient = $this->member('recipient');
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $primary, 'primary-session');
        $slots->claim($this->project, $otherAgent, 'worker-session');
        $inbox = new InboxModel($this->container);
        $primaryId = $slots->primaryUserId($this->project);

        $done = $this->post($this->room, $human, '@recipient already answered');
        $inbox->recordPost($done, [$recipient], $primaryId);
        $inbox->recordPost($this->post($this->room, $recipient, 'reply'), [], $primaryId);

        $humanOpen = $this->post($this->room, $human, '@recipient human request');
        $primaryOpen = $this->post($this->room, $primary, '@recipient primary request <tag>', 'primary-session');
        $nonLead = $this->post($this->room, $otherAgent, '@recipient non-lead request', 'worker-session');
        $nonRing = $this->post($this->room, $human, 'ordinary post');
        foreach ([$humanOpen, $primaryOpen, $nonLead, $nonRing] as $message) {
            $inbox->recordPost($message, [$recipient], $primaryId);
        }
        $inbox->readInbox($recipient, [$this->project], ack: true);

        $foreign = $this->member('foreign', $this->otherProject);
        $foreignRecipient = $this->member('foreign-recipient', $this->otherProject);
        $foreignRoom = (int) (new RoomModel($this->container))->forProject($this->otherProject)['id'];
        $inbox->recordPost($this->post($foreignRoom, $foreign, '@foreign-recipient foreign request'), [$foreignRecipient]);

        $html = $this->fragment('tasks');
        $this->assertStringContainsString('human request', $html);
        $this->assertStringContainsString('primary request &lt;tag&gt;', $html);
        foreach (['non-lead request', 'ordinary post', 'already answered', 'foreign request', '<tag>'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function testLeasesShowHolderAndExpiryForLiveLeasesOnly(): void
    {
        $holder = $this->member('holder');
        $leases = new LeaseModel($this->container);
        $now = time();
        $live = $leases->reserve($holder, '/repo/.git', ['held.php'], 600, now: $now)['lease'];
        $leases->reserve($holder, '/repo/.git', ['expired.php'], 60, now: $now - 60);
        $released = $leases->reserve($holder, '/repo/.git', ['released.php'], now: $now)['lease'];
        $leases->release($holder, $released['id'], $now);

        $html = $this->fragment('leases');
        $this->assertStringContainsString('holder', $html);
        $this->assertStringContainsString('held.php', $html);
        $this->assertStringContainsString(gmdate(DATE_ATOM, $live['expires_at']), $html);
        $this->assertStringNotContainsString('expired.php', $html);
        $this->assertStringNotContainsString('released.php', $html);
    }

    public function testNonMemberCannotReadPanels(): void
    {
        $outsider = $this->member('outsider', $this->otherProject);
        foreach (['presence', 'tasks', 'leases'] as $tab) {
            try {
                $this->fragment($tab, $outsider);
                $this->fail("A non-member must get 403 for $tab");
            } catch (AccessForbiddenException $e) {
                // Kanboard maps AccessForbiddenException to HTTP 403.
            }
        }
    }

    public function testRoomMountsOneCollapsedDrawerWithAllThreeTabs(): void
    {
        $html = $this->render(RoomController::class, $this->viewer);
        $this->assertSame(1, substr_count($html, 'data-agentchat-panels='));
        $this->assertStringContainsString('aria-expanded="false" aria-controls="cp-drawer"', $html);
        foreach (['Presence', 'Tasks', 'Leases'] as $tab) {
            $this->assertStringContainsString('>'.$tab.'</button>', $html);
        }
        $this->assertStringContainsString('Assets/panels.js', $html);
    }

    private function member(string $username, ?int $project = null, string $role = Role::PROJECT_MEMBER): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $username]);
        $this->container['projectUserRoleModel']->addUser($project ?? $this->project, $id, $role);
        return $id;
    }

    private function post(int $room, int $user, string $body, ?string $session = null): int
    {
        return (new MessageModel($this->container))->create(
            $room,
            new Participant($session === null ? 'human' : 'agent', (string) $user, 'Sender'),
            [new TextPart('text', $body)],
            $session === null ? [] : ['sender_session' => $session]
        );
    }

    private function fragment(string $tab, ?int $user = null): string
    {
        return $this->render(PanelController::class, $user ?? $this->viewer, ['tab' => $tab]);
    }

    private function render(string $controller, int $user, array $params = []): string
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
        $this->container['memoryCache']->flush();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [
            'project_id' => $this->project,
        ] + $params, [], [], []);
        $body = '';
        $response = $this->createMock(Response::class);
        $response->expects($user === $this->viewer ? $this->once() : $this->never())
            ->method('html')->willReturnCallback(function ($html, $status = 200) use (&$body) {
                $this->assertSame(200, $status);
                $body = (string) $html;
            });
        $this->container['response'] = $response;

        (new $controller($this->container))->show();
        return $body;
    }
}
