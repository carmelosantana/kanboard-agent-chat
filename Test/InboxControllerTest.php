<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\AgentChat\Controller\InboxController;
use Kanboard\Plugin\AgentChat\Plugin;

class InboxControllerTest extends Base
{
    private int $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container->register(new \Kanboard\ServiceProvider\ApiProvider());
        (new Plugin($this->container))->initialize();
        $this->owner = (int) $this->container['userModel']->create(['username' => 'lou']);
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->owner));
    }

    public function testMenuChecksForBosunAtRenderTime(): void
    {
        $menu = fn () => $this->container['helper']->hook->render('template:header:dropdown', []);
        $this->assertStringNotContainsString('Bosun Inbox', $menu());
        $this->container['bosun'] = new stdClass();
        $this->assertStringContainsString('Bosun Inbox', $menu());
        unset($this->container['bosun']);
        $this->expectException(AccessForbiddenException::class);
        (new InboxController($this->container))->index();
    }

    private function service(): object
    {
        return $this->container['bosun'] = new class {
            public array $data = ['agents' => [], 'agent_id' => 0, 'projects' => [], 'watches' => [], 'healthy' => true];
            public int $owner = 0;
            public array $changes = [];

            public function inbox(int $owner): array
            {
                $this->owner = $owner;
                return $this->data;
            }

            public function change(int $owner, string $operation, array $values): bool
            {
                $this->changes[] = [$owner, $operation, $values];
                return true;
            }
        };
    }

    private function renderPage(int $project = 0): string
    {
        $query = ['user_id' => 1, 'owner_id' => 1, 'project_id' => $project];
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], $query, [], [], []);
        $body = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function ($html) use (&$body) {
            $body = $html;
        });
        $this->container['response'] = $response;
        (new InboxController($this->container))->index();
        return $body;
    }

    public function testOnboardingOnlyOffersOwnedAccountsOrExplicitCreation(): void
    {
        $service = $this->service();
        $service->data['agents'] = [11 => 'watch&crew'];
        $body = $this->renderPage();
        $this->assertSame($this->owner, $service->owner);
        $this->assertSame([], $service->changes);
        $this->assertStringContainsString('Create Bosun', $body);
        $this->assertStringContainsString('watch&amp;crew', $body);
        $this->assertStringContainsString('name="csrf_token"', $body);
        $this->assertStringContainsString('name="agent_id"', $body);
        $this->assertStringNotContainsString('name="project_id"', $body);
    }

    public function testSelectedWatchRendersItsOwnEvidenceAndEligibleProjects(): void
    {
        $service = $this->service();
        $watch = [
            'id' => 3, 'project_id' => 7, 'name' => 'Ship & sail', 'paused' => false, 'zone' => 'UTC',
            'hour' => 9, 'last_scan' => 1800000000, 'next_due' => 1800086400, 'error' => false,
            'items' => [[
                'id' => 15, 'task_id' => 37, 'title' => '<script>Launch</script>', 'due' => 1799999999,
                'question' => 'Who <owns> this?',
            ]],
        ];
        $service->data = [
            'agents' => [10 => 'crew'], 'agent_id' => 10, 'projects' => [7 => 'Ship & sail', 9 => 'Next'],
            'watches' => [['id' => 2, 'project_id' => 6, 'name' => 'Other', 'items' => [['title' => 'Other item']]] + $watch, $watch],
            'healthy' => false,
        ];
        $body = $this->renderPage(7);
        $this->assertStringContainsString('@crew', $body);
        $this->assertStringContainsString('value="9">Next', $body);
        $this->assertStringContainsString('name="zone"', $body);
        $this->assertStringContainsString('data-watch-id="3"', $body);
        $this->assertStringContainsString('data-finding-id="15"', $body);
        $this->assertStringContainsString('Ship &amp; sail', $body);
        $this->assertStringContainsString('&lt;script&gt;Launch&lt;/script&gt;', $body);
        $this->assertStringContainsString('Who &lt;owns&gt; this?', $body);
        $this->assertStringContainsString('2027-01-15 07:59', $body);
        $this->assertStringContainsString('task_id=37', $body);
        $this->assertStringContainsString('scheduler', $body);
        $this->assertStringNotContainsString('Other item', $body);
    }

    private function submit(array $post, bool $token = true): void
    {
        $server = ['REQUEST_METHOD' => $post ? 'POST' : 'GET'];
        if ($token) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request($this->container, $server, [], $post, [], []);
        $response = $this->createMock(Response::class);
        $response->expects($token && $server['REQUEST_METHOD'] === 'POST' ? $this->once() : $this->never())
            ->method('redirect')->with($this->stringContains('InboxController'));
        $this->container['response'] = $response;
        $controller = new InboxController($this->container);
        $controller->change();
    }

    public function testOnlySessionOwnerAndOperationFieldsReachBosun(): void
    {
        $service = $this->service();
        $values = ['project_id' => '8', 'zone' => 'UTC', 'hour' => '0'];
        $this->submit($values + ['operation' => 'watch', 'owner_id' => '1', 'agent_id' => '42']);
        $this->assertSame([[$this->owner, 'watch', $values]], $service->changes);
    }

    public function testRejectsGetAndMissingCsrfBeforeAnyChange(): void
    {
        $service = $this->service();
        foreach ([[], ['operation' => 'create']] as $post) {
            try {
                $this->submit($post, false);
                $this->fail('Expected the request to be rejected');
            } catch (AccessForbiddenException) {
                $this->assertSame([], $service->changes);
            }
        }
    }
}
