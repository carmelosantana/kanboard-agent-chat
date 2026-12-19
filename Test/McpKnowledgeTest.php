<?php
require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Api\AgentChatKnowledgeProcedure;
use Kanboard\Plugin\AgentChat\Model\KnowledgeModel;
use Kanboard\Plugin\AgentChat\Plugin;

/** The MCP knowledge handlers, as McpServer calls them: one array of declared arguments. */
class McpKnowledgeTest extends Base
{
    private int $project;
    private int $other;
    /** @var array<string, int> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__."/../Schema/$driver.php";
        \Kanboard\Plugin\AgentChat\Schema\version_1($this->container['db']->getConnection());
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);

        $this->project = (int) $this->container['projectModel']->create(['name' => 'Archive']);
        $this->other = (int) $this->container['projectModel']->create(['name' => 'Other']);
        $custom = (int) $this->container['projectRoleModel']->create($this->project, 'Assigned only');
        $this->assertGreaterThan(0, $custom);
        $roles = ['viewer' => Role::PROJECT_VIEWER, 'member' => Role::PROJECT_MEMBER, 'manager' => Role::PROJECT_MANAGER, 'custom' => 'Assigned only', 'former' => Role::PROJECT_MANAGER];
        foreach ($roles as $name => $role) {
            $this->users[$name] = (int) $this->container['userModel']->create(['username' => $name]);
            $this->container['projectUserRoleModel']->addUser($this->project, $this->users[$name], $role);
        }
        $this->users['admin'] = (int) $this->container['userModel']->create(['username' => 'ada', 'role' => Role::APP_ADMIN]);
        // Manages the other project and has no role here.
        $this->users['stranger'] = (int) $this->container['userModel']->create(['username' => 'stranger']);
        $this->container['projectUserRoleModel']->addUser($this->other, $this->users['stranger'], Role::PROJECT_MANAGER);
    }

    private function call(string $as, string $handler, array $args): array
    {
        $user = $this->container['userModel']->getById($this->users[$as]);
        $this->container['userSession']->initialize($user);
        if ($as === 'former') {
            // Disabled after signing in: the session still names a project manager.
            $this->container['userModel']->disable($this->users[$as]);
        }
        $this->container['memoryCache']->flush();
        return (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
    }

    private function doc(array $overrides = []): array
    {
        return $overrides + ['project_id' => $this->project, 'source' => 'meeting-notes', 'key' => 'm-1', 'title' => 'Pricing call', 'body' => 'We settled on two marmalade tiers.'];
    }

    private function stored(array $overrides = []): int
    {
        $doc = $this->doc($overrides);
        return (new KnowledgeModel($this->container))->upsert($doc['project_id'], $doc['source'], $doc['key'], array_diff_key($doc, array_flip(['project_id', 'source', 'key'])));
    }

    private function rows(): array
    {
        return $this->container['db']->table(KnowledgeModel::TABLE)->asc('id')->findAll();
    }

    private function assertDenied(string $as, string $handler, array $args): void
    {
        try {
            $this->call($as, $handler, $args);
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("$as was allowed to $handler");
    }

    private function assertInvalid(string $handler, array $args, string $message): void
    {
        try {
            $this->call('manager', $handler, $args);
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
            return;
        }
        $this->fail("$handler accepted ".substr(json_encode($args), 0, 200));
    }

    /** Catches: a manager-only read, a renamed or leaked field, a write during a read. */
    public function testEveryoneWhoCanViewTheProjectSearchesAndGets(): void
    {
        $id = $this->stored(['url' => 'https://example.com/call', 'author' => 'mia', 'occurred_at' => 1763500000, 'metadata' => ['internal' => 'x']]);
        $before = $this->rows();
        foreach (['viewer', 'member', 'custom', 'manager', 'admin'] as $as) {
            $this->assertSame(['documents' => [[
                'document_id' => $id,
                'title' => 'Pricing call',
                'source' => 'meeting-notes',
                'url' => 'https://example.com/call',
                'occurred_at' => 1763500000,
                'snippet' => 'We settled on two marmalade tiers.',
            ]], 'truncated' => false], $this->call($as, 'searchKnowledge', ['project_id' => $this->project, 'query' => 'marmalade']), $as);
            $this->assertSame([
                'document_id' => $id,
                'project_id' => $this->project,
                'title' => 'Pricing call',
                'source' => 'meeting-notes',
                'key' => 'm-1',
                'author' => 'mia',
                'url' => 'https://example.com/call',
                'occurred_at' => 1763500000,
                'body' => 'We settled on two marmalade tiers.',
                'next_offset' => null,
            ], $this->call($as, 'getKnowledge', ['document_id' => $id]), $as);
        }
        $this->assertSame($before, $this->rows());
    }

    /** Catches: no access check, an id that reveals whether it exists, a check on the session alone. */
    public function testReadsAreDeniedAlikeForStrangersDisabledUsersAndUnknownIds(): void
    {
        $id = $this->stored();
        foreach (['stranger', 'former'] as $as) {
            $this->assertDenied($as, 'searchKnowledge', ['project_id' => $this->project, 'query' => 'marmalade']);
            $this->assertDenied($as, 'getKnowledge', ['document_id' => $id]);
        }
        foreach (['viewer', 'admin'] as $as) {
            $this->assertDenied($as, 'searchKnowledge', ['project_id' => 99999, 'query' => 'marmalade']);
            $this->assertDenied($as, 'getKnowledge', ['document_id' => 99999]);
        }
    }

    /** Catches: validating before authorising, which would tell a stranger more than "Access denied". */
    public function testAStrangersBadArgumentsAreStillDenied(): void
    {
        $this->assertDenied('stranger', 'searchKnowledge', ['project_id' => $this->project, 'query' => '']);
        $this->assertDenied('stranger', 'getKnowledge', ['document_id' => $this->stored(), 'offset' => -1]);
    }

    /** Catches: dropping the session check, since KnowledgeApi lets a call without a user write anywhere. */
    public function testNoSignedInUserIsDenied(): void
    {
        $this->assertFalse($this->container['userSession']->isLogged());
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $calls = ['searchKnowledge' => ['project_id' => $this->project, 'query' => 'x'], 'getKnowledge' => ['document_id' => $this->stored()], 'saveKnowledge' => $this->doc(['key' => 'm-2'])];
        foreach ($calls as $handler => $args) {
            try {
                $handlers[$handler]($args);
                $this->fail("$handler ran without a user");
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertCount(1, $this->rows());
    }

    /** Catches: a search that is not scoped to the project it authorised. */
    public function testSearchNeverReturnsAnotherProjectsDocument(): void
    {
        $here = $this->stored(['title' => 'Notes', 'body' => 'One mention of marmalade among many other words.']);
        $this->stored(['project_id' => $this->other, 'title' => 'Marmalade', 'body' => 'marmalade marmalade marmalade']);
        $found = $this->call('admin', 'searchKnowledge', ['project_id' => $this->project, 'query' => 'marmalade']);
        $this->assertSame([$here], array_column($found['documents'], 'document_id'));
    }

    /** Catches: an ignored source or limit, and a list cut without saying so. */
    public function testSearchFiltersBySourceAndSaysWhenItIsCut(): void
    {
        foreach (range(1, 9) as $n) {
            $this->stored(['key' => "m-$n"]);
        }
        $saved = $this->stored(['source' => 'save-it']);
        $search = fn (array $args): array => $this->call('viewer', 'searchKnowledge', $args + ['project_id' => $this->project, 'query' => 'marmalade']);

        $this->assertSame([$saved], array_column($search(['source' => 'save-it'])['documents'], 'document_id'));
        $default = $search([]);
        $this->assertSame([8, true], [count($default['documents']), $default['truncated']]);
        $two = $search(['limit' => 2]);
        $this->assertSame([2, true], [count($two['documents']), $two['truncated']]);
        $all = $search(['limit' => 20]);
        $this->assertSame([10, false], [count($all['documents']), $all['truncated']]);
    }

    /** Catches: an out-of-range value silently clamped or answered with an empty list. */
    public function testSearchBounds(): void
    {
        $project = ['project_id' => $this->project];
        $this->assertSame([], $this->call('viewer', 'searchKnowledge', $project + ['query' => str_repeat('é', 200)])['documents']);
        $this->assertInvalid('searchKnowledge', $project + ['query' => str_repeat('é', 201)], 'query');
        $this->assertInvalid('searchKnowledge', $project + ['query' => ' ... '], 'query');
        $this->assertInvalid('searchKnowledge', $project + ['query' => 'a', 'limit' => 0], 'limit');
        $this->assertInvalid('searchKnowledge', $project + ['query' => 'a', 'limit' => 21], 'limit');
        $this->assertInvalid('getKnowledge', ['document_id' => $this->stored(), 'offset' => -1], 'offset');
    }

    /** Catches: cutting the text on bytes, a lost or repeated character at a part's edge, an endless last part. */
    public function testALongBodyComesBackInPartsThatJoinToTheOriginal(): void
    {
        $body = str_repeat('marmalade 🍊é ', intdiv(45000, 13)).str_repeat('🍊', 45000 % 13);
        $this->assertSame(45000, mb_strlen($body));
        $id = $this->stored(['body' => $body]);

        $parts = [];
        $offset = 0;
        do {
            $part = $this->call('viewer', 'getKnowledge', ['document_id' => $id, 'offset' => $offset]);
            $parts[] = $part['body'];
            $offset = $part['next_offset'];
        } while ($offset !== null && count($parts) < 10);
        $this->assertSame([20000, 20000, 5000], array_map(mb_strlen(...), $parts));
        $this->assertSame($body, implode('', $parts));

        $past = $this->call('viewer', 'getKnowledge', ['document_id' => $id, 'offset' => 45000]);
        $this->assertSame(['', null], [$past['body'], $past['next_offset']]);
    }

    /** JSON numbers such as 1.0 pass the tool's schema as integers. Catches: a cut search called complete, a fatal on a huge offset. */
    public function testWholeNumbersSentAsFloats(): void
    {
        $id = $this->stored();
        $this->stored(['key' => 'second']);
        $cut = $this->call('viewer', 'searchKnowledge', ['project_id' => $this->project, 'query' => 'marmalade', 'limit' => 1.0]);
        $this->assertSame([1, true], [count($cut['documents']), $cut['truncated']]);
        $past = $this->call('viewer', 'getKnowledge', ['document_id' => $id, 'offset' => 1e30]);
        $this->assertSame(['', null], [$past['body'], $past['next_offset']]);
    }

    /** Catches: a body of exactly one part that promises another. */
    public function testABodyOfExactlyOnePartHasNoNextOffset(): void
    {
        $id = $this->stored(['body' => str_repeat('a', 20000)]);
        $this->assertNull($this->call('viewer', 'getKnowledge', ['document_id' => $id])['next_offset']);
    }

    /** Catches: a document without a date shown as 1970. */
    public function testAnUnknownDateIsNull(): void
    {
        $id = $this->stored();
        $this->assertNull($this->call('viewer', 'getKnowledge', ['document_id' => $id])['occurred_at']);
        $this->assertNull($this->call('viewer', 'searchKnowledge', ['project_id' => $this->project, 'query' => 'marmalade'])['documents'][0]['occurred_at']);
    }

    /** Catches: an unstored field, and a second save that adds a row instead of replacing. */
    public function testManagersAndAdminsSaveAndReplaceADocument(): void
    {
        $saved = $this->call('manager', 'saveKnowledge', $this->doc(['url' => 'https://example.com/call', 'author' => 'mia', 'occurred_at' => 1763500000]));
        $this->assertSame(['document_id', 'page_url'], array_keys($saved));
        $this->assertStringStartsWith('http', $saved['page_url']);
        $this->assertStringContainsString('KnowledgeController', $saved['page_url']);
        $this->assertStringContainsString('id='.$saved['document_id'], $saved['page_url']);
        $row = $this->rows()[0];
        $this->assertEquals(
            [$this->project, 'meeting-notes', 'm-1', 'Pricing call', 'We settled on two marmalade tiers.', 'https://example.com/call', 'mia', 1763500000],
            array_map(fn (string $column) => $row[$column], ['project_id', 'source', 'external_id', 'title', 'body', 'url', 'author', 'occurred_at']),
        );

        $this->assertSame($saved, $this->call('admin', 'saveKnowledge', $this->doc(['title' => 'Second call'])));
        $this->assertSame([['Second call', '']], array_map(fn (array $row): array => [$row['title'], $row['url']], $this->rows()));
    }

    /** Catches: view or post rights taken for manage rights, and a manager of one project writing to another. */
    public function testSaveIsRefusedBelowProjectManager(): void
    {
        foreach (['viewer', 'member', 'custom', 'stranger', 'former'] as $as) {
            $this->assertDenied($as, 'saveKnowledge', $this->doc());
        }
        $this->assertDenied('manager', 'saveKnowledge', $this->doc(['project_id' => $this->other]));
        $this->assertDenied('admin', 'saveKnowledge', $this->doc(['project_id' => 99999]));
        $this->assertSame([], $this->rows());
    }

    /** Catches: a key looked up without its project, and a long numeric key read as a number. */
    public function testAKeyBelongsToItsProjectAndMayBeNineteenDigits(): void
    {
        $key = '3141592653589793238';
        $here = $this->call('admin', 'saveKnowledge', $this->doc(['key' => $key]));
        $there = $this->call('admin', 'saveKnowledge', $this->doc(['key' => $key, 'project_id' => $this->other]));
        $this->assertNotSame($here['document_id'], $there['document_id']);
        $this->assertSame($key, $this->call('admin', 'getKnowledge', $here + [])['key']);
        $this->assertCount(2, $this->rows());
    }

    /** Catches: an agent's save wiping the metadata its importer stored, and a change to what a plain RPC push does. */
    public function testSavingKeepsMetadataAndAJsonRpcPushStillReplacesIt(): void
    {
        $this->stored(['metadata' => ['duration_s' => 412]]);
        $this->call('manager', 'saveKnowledge', $this->doc(['title' => 'Edited']));
        $this->assertSame(['Edited', '{"duration_s":412}'], [$this->rows()[0]['title'], $this->rows()[0]['metadata']]);

        $rpc = new AgentChatKnowledgeProcedure($this->container);
        $rpc->knowledgeUpsert($this->project, 'meeting-notes', 'm-1', 'Edited', 'Body', metadata: ['likes' => 3]);
        $this->assertSame('{"likes":3}', $this->rows()[0]['metadata']);
        $rpc->knowledgeUpsert($this->project, 'meeting-notes', 'm-1', 'Edited', 'Body');
        $this->assertNull($this->rows()[0]['metadata']);
    }

    /** Catches: a message that names external_id, an argument this tool does not have. */
    public function testSaveBounds(): void
    {
        $this->assertInvalid('saveKnowledge', $this->doc(['body' => str_repeat('b', 200001)]), 'body');
        $this->assertInvalid('saveKnowledge', $this->doc(['url' => 'javascript:alert(1)']), 'url');
        $this->assertInvalid('saveKnowledge', $this->doc(['title' => ' ']), 'title');
        $this->assertInvalid('saveKnowledge', $this->doc(['key' => ' ']), 'key is required');
        $this->assertInvalid('saveKnowledge', $this->doc(['key' => str_repeat('k', 192)]), 'key is limited to 191');
        $this->assertSame([], $this->rows());
    }
}
