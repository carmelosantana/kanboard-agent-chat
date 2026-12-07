<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/AgentsRosterFixture.php';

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
use Kanboard\Plugin\Agents\Model\AgentTable;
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

        AgentsRosterFixture::create($this->container['db']->getConnection());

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
        $live = $leases->reserve($holder, $this->project, '/repo/.git', ['held.php'], 600, now: $now)['lease'];
        $leases->reserve($holder, $this->project, '/repo/.git', ['expired.php'], 60, now: $now - 60);
        $released = $leases->reserve($holder, $this->project, '/repo/.git', ['released.php'], now: $now)['lease'];
        $leases->release($holder, $released['id'], $now);
        $foreign = $this->member('foreign-holder', $this->otherProject);
        $leases->reserve($foreign, $this->otherProject, '/repo/.git', ['foreign.php'], now: $now);

        $html = $this->fragment('leases');
        $this->assertStringContainsString('holder', $html);
        $this->assertStringContainsString('held.php', $html);
        $this->assertStringContainsString(gmdate(DATE_ATOM, $live['expires_at']), $html);
        $this->assertStringNotContainsString('expired.php', $html);
        $this->assertStringNotContainsString('released.php', $html);
        $this->assertStringNotContainsString('foreign.php', $html, 'the panel lists only this project\'s leases');
    }

    public function testNonMemberCannotReadPanels(): void
    {
        $outsider = $this->member('outsider', $this->otherProject);
        foreach (['presence', 'tasks', 'leases', 'team'] as $tab) {
            try {
                $this->fragment($tab, $outsider);
                $this->fail("A non-member must get 403 for $tab");
            } catch (AccessForbiddenException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRoomMountsOneCollapsedDrawerWithAllFourTabs(): void
    {
        $html = $this->render(RoomController::class, $this->viewer);
        $this->assertSame(1, substr_count($html, 'data-agentchat-panels='));
        $this->assertStringContainsString('aria-expanded="false" aria-controls="cp-drawer"', $html);
        foreach (['Presence', 'Tasks', 'Leases', 'Team'] as $tab) {
            $this->assertStringContainsString('>'.$tab.'</button>', $html);
        }
        $this->assertStringContainsString('Assets/panels.js', $html);
    }

    public function testOperatorActionsKeepParentPrimaryAndOrchestratorIndependent(): void
    {
        $manager = $this->member('manager', role: Role::PROJECT_MANAGER);
        $agent = $this->agent('worker');
        $lead = $this->agent('lead');
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $lead, 'lead-session');
        $slots->claim($this->project, $agent, 'current');
        $this->assertSame('slot held', $slots->claim($this->project, $agent, 'next')['error']);

        $html = $this->fragment('presence', $manager);
        foreach (['next', 'Switch', 'Make primary'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringNotContainsString('Make orchestrator', $html);
        $this->assertStringNotContainsString('Make orchestrator', $this->fragment('presence'));

        $this->assertSame(200, $this->operator('switch', $manager, $agent, 'next')['status']);
        $this->assertSame('next', $slots->claim($this->project, $agent, 'current')['parent']['session']);
        $this->assertSame($lead, $slots->primaryUserId($this->project));
        $this->assertNull($this->endpoint('orchestrator', 'GET', $agent)['body']['session']);
        $this->assertSame(200, $this->operator('makePrimary', $manager, $agent, 'next')['status']);
        $this->assertSame($agent, $slots->primaryUserId($this->project));

        $admin = (int) $this->container['userModel']->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
        $this->assertStringContainsString('Make orchestrator', $this->fragment('presence', $admin));
        $this->assertSame(200, $this->operator('makeOrchestrator', $admin, $agent, 'next')['status']);
        $this->assertSame('next', $this->endpoint('orchestrator', 'GET', $agent)['body']['session']);
        $this->assertSame(200, $this->operator('makeOrchestrator', $admin, $agent, 'current')['status']);
        $this->assertSame('current', $this->endpoint('orchestrator', 'GET', $agent)['body']['session']);
        $this->assertNull($this->endpoint('orchestrator', 'GET', $lead, ['user_id' => $agent])['body']['session']);
        $this->assertSame('next', $slots->claim($this->project, $agent, 'current')['parent']['session']);
        $this->assertSame($agent, $slots->primaryUserId($this->project));

        $this->assertSame(401, $this->endpoint('orchestrator', 'GET', $agent, token: 'incorrect')['status']);
        $this->assertSame(405, $this->endpoint('orchestrator', 'POST', $agent, payload: ['session' => 'next'])['status']);
    }

    public function testProjectManagerCannotSetTheGlobalOrchestrator(): void
    {
        // The orchestrator session is one per agent across every project, so only an admin sets it.
        $manager = $this->member('manager', role: Role::PROJECT_MANAGER);
        $agent = $this->agent('worker');
        (new ParentSlotModel($this->container))->claim($this->project, $agent, 'current');

        $this->assertStringNotContainsString('Make orchestrator', $this->fragment('presence', $manager));
        $this->assertForbidden(fn () => $this->operator('makeOrchestrator', $manager, $agent, 'current'), 'orchestrator by a project manager');
        $this->assertNull($this->endpoint('orchestrator', 'GET', $agent)['body']['session']);
    }

    public function testPresenceListsOnlySessionsSeenInThisProject(): void
    {
        $manager = $this->member('manager', role: Role::PROJECT_MANAGER);
        $agent = $this->agent('worker');
        $this->container['projectUserRoleModel']->addUser($this->otherProject, $agent, Role::PROJECT_MEMBER);
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $agent, 'session-a1');
        $this->assertSame('slot held', $slots->claim($this->project, $agent, 'session-a2')['error']);
        $slots->claim($this->otherProject, $agent, 'session-b');
        $slots->readInbox($agent, 'session-inbox');

        $html = $this->fragment('presence');
        $this->assertStringContainsString('session-a1', $html);
        $this->assertStringContainsString('session-a2', $html);
        $this->assertStringNotContainsString('session-b', $html);
        $this->assertStringNotContainsString('session-inbox', $html);

        foreach (['session-b', 'session-inbox'] as $session) {
            $this->assertSame(400, $this->operator('switch', $manager, $agent, $session)['status'], $session);
        }
        $this->assertSame(200, $this->operator('switch', $manager, $agent, 'session-a2')['status']);
    }

    public function testOperatorActionsRejectAgentsMembersNonmembersAndForgedRequests(): void
    {
        $agent = $this->agent('holding-manager', Role::PROJECT_MANAGER);
        $member = $this->member('member');
        $outsider = $this->member('outsider', $this->otherProject, Role::PROJECT_MANAGER);
        $manager = $this->member('manager', role: Role::PROJECT_MANAGER);
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $agent, 'current');
        $slots->readInbox($agent, 'next');

        foreach (['switch', 'makePrimary', 'makeOrchestrator'] as $action) {
            foreach ([$agent, $member, $outsider] as $actor) {
                $this->assertForbidden(fn () => $this->operator($action, $actor, $agent, 'next'), "$action by $actor");
            }
            $this->assertForbidden(fn () => $this->operator($action, $manager, $agent, 'next', 'GET'), "$action via GET");
            $this->assertForbidden(fn () => $this->operator($action, $manager, $agent, 'next', csrf: false), "$action without CSRF");
        }
        $this->assertSame('current', $slots->claim($this->project, $agent, 'next')['parent']['session']);
        $this->assertNull($this->endpoint('orchestrator', 'GET', $agent)['body']['session']);
    }

    public function testSwitchRejectsAnotherAgentsSessionAndStaleSlotsRemainReclaimable(): void
    {
        $manager = $this->member('manager', role: Role::PROJECT_MANAGER);
        $agent = $this->agent('worker');
        $other = $this->agent('other');
        $now = time();
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $agent, 'old', $now - 3600);
        $slots->claim($this->project, $other, 'not-mine');

        foreach (['switch', 'makePrimary'] as $action) {
            $this->assertSame(400, $this->operator($action, $manager, $agent, 'not-mine')['status']);
        }
        $admin = (int) $this->container['userModel']->create(['username' => 'site-admin', 'role' => Role::APP_ADMIN]);
        $this->assertSame(400, $this->operator('makeOrchestrator', $admin, $agent, 'not-mine')['status']);
        $claimed = $slots->claim($this->project, $agent, 'mine', $now);
        $this->assertSame('mine', $claimed['parent']['session']);
        $this->assertArrayNotHasKey('error', $claimed);
    }

    public function testTeamAndSkillsUseRosterAndOnlyAgentCanReportItsOwnSkills(): void
    {
        $agent = $this->agent('worker');
        $other = $this->agent('other');
        $human = $this->member('ordinary-person');
        $this->assertStringContainsString('worker', $this->fragment('team'));
        $this->assertStringContainsString('other', $this->fragment('team'));
        $this->assertStringNotContainsString('ordinary-person', $this->fragment('team'));

        $payload = ['user_id' => $other, 'skills' => ['review', 'plan', 'review']];
        $this->assertSame(401, $this->endpoint('reportSkills', 'POST', $agent, payload: $payload, token: 'incorrect')['status']);
        $this->assertSame(401, $this->endpoint('reportSkills', 'POST', $human, payload: $payload)['status']);
        $this->assertSame(405, $this->endpoint('reportSkills', 'GET', $agent, payload: $payload)['status']);
        $this->assertSame(200, $this->endpoint('reportSkills', 'POST', $agent, payload: $payload)['status']);
        $this->assertSame(['skills' => ['plan', 'review']], $this->skills($this->viewer, $agent)['body']);
        $this->assertSame(['skills' => []], $this->skills($this->viewer, $other)['body']);
        $outsider = $this->member('outsider', $this->otherProject);
        $this->assertForbidden(fn () => $this->skills($outsider, $agent), 'autocomplete outside project');
    }

    public function testTeamListsOnlyAgentsWithAccessToThisProject(): void
    {
        $this->agent('worker');
        $foreign = $this->member('foreign-agent', $this->otherProject);
        $this->assertTrue((new AgentTable($this->container))->adopt($this->viewer, $foreign, 'codex'));

        $html = $this->fragment('team');
        $this->assertStringContainsString('worker', $html);
        $this->assertStringNotContainsString('foreign-agent', $html);
    }

    public function testSkillReportRejectsNonArrayDecodedBodies(): void
    {
        $agent = $this->agent('worker');
        $error = ['body' => ['error' => 'Expected a skills array.'], 'status' => 400];
        $this->assertSame($error, $this->endpoint('reportSkills', 'POST', $agent, payload: 'review'));
        $this->assertSame($error, $this->endpoint('reportSkills', 'POST', $agent, payload: ['review']));

        // Even an object with a skills offset must be rejected before the offset is read.
        $decoded = new \ArrayObject(['skills' => ['review']]);
        $this->assertSame($error, $this->endpoint('reportSkills', 'POST', $agent, payload: $decoded));
        $this->assertSame(['skills' => []], $this->skills($this->viewer, $agent)['body']);
    }

    public function testInboxReplyHintNamesTheSendingSessionInProjectRooms(): void
    {
        $agent = $this->agent('worker');
        $recipient = $this->agent('recipient');
        $slots = new ParentSlotModel($this->container);
        $slots->claim($this->project, $agent, 'sending-session');
        $slots->claim($this->project, $recipient, 'receiving-session');
        $inbox = new InboxModel($this->container);
        $inbox->recordPost($this->post($this->room, $agent, '@recipient hello', 'sending-session'), [$recipient], $agent);
        $result = $slots->readInbox($recipient, 'receiving-session');
        $this->assertSame('sending-session', $result['messages'][0]['sender_session']);
    }

    private function assertForbidden(callable $call, string $label): void
    {
        try {
            $call();
            $this->fail("Expected forbidden for $label");
        } catch (AccessForbiddenException $e) {
            $this->addToAssertionCount(1);
        }
    }

    private function agent(string $name, string $role = Role::PROJECT_MEMBER): int
    {
        if (! class_exists(AgentTable::class)) {
            $this->markTestSkipped('Agents is not installed');
        }
        $id = $this->member($name, role: $role);
        $this->assertTrue((new AgentTable($this->container))->adopt($this->viewer, $id, 'claude'));
        return $id;
    }

    private function operator(string $action, int $actor, int $agent, string $session, string $method = 'POST', bool $csrf = true): array
    {
        $this->login($actor);
        return $this->json($action, $method, ['project_id' => $this->project], [
            'user_id' => (string) $agent, 'session' => $session,
        ] + ($csrf ? ['csrf_token' => $this->container['token']->getCSRFToken()] : []));
    }

    private function skills(int $actor, int $agent): array
    {
        $this->login($actor);
        return $this->json('skills', 'GET', ['project_id' => $this->project, 'agent' => $this->container['userModel']->getById($agent)['username']]);
    }

    private function endpoint(string $action, string $method, int $agent, array $params = [], array|string|\ArrayObject $payload = [], string $token = 'personal-token'): array
    {
        $this->container['db']->table('users')->eq('id', $agent)->update(['api_access_token' => 'personal-token']);
        $user = $this->container['userModel']->getById($agent);
        return $this->json($action, $method, $params, header: 'Basic '.base64_encode($user['username'].':'.$token), payload: $payload);
    }

    private function json(string $action, string $method, array $params, array $post = [], string $header = '', array|string|\ArrayObject $payload = []): array
    {
        $this->container['request'] = $this->getMockBuilder(Request::class)
            ->onlyMethods($payload instanceof \ArrayObject ? ['getJson'] : ['getBody'])
            ->setConstructorArgs([$this->container, [
                'REQUEST_METHOD' => $method,
                'HTTP_AUTHORIZATION' => $header,
                'CONTENT_TYPE' => 'application/json',
            ], $params, $post, [], []])
            ->getMock();
        if ($payload instanceof \ArrayObject) {
            $this->container['request']->method('getJson')->willReturn($payload);
        } else {
            $this->container['request']->method('getBody')->willReturn(json_encode($payload));
        }
        $out = [];
        $response = $this->createMock(Response::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('json')->willReturnCallback(function ($body, $status = 200) use (&$out) {
            $out = compact('body', 'status');
        });
        $this->container['response'] = $response;
        (new PanelController($this->container))->$action();
        return $out;
    }

    private function login(int $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
        $this->container['memoryCache']->flush();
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
        $this->login($user);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [
            'project_id' => $this->project,
        ] + $params, [], [], []);
        $body = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->any())
            ->method('html')->willReturnCallback(function ($html, $status = 200) use (&$body) {
                $this->assertSame(200, $status);
                $body = (string) $html;
            });
        $this->container['response'] = $response;

        (new $controller($this->container))->show();
        return $body;
    }
}
