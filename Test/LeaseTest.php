<?php
require_once 'tests/units/Base.php';

use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use KanboardTests\units\Base;

class LeaseTest extends Base
{
    private const NOW = 1000;
    private const REPO = '/repos/main/.git';

    private LeaseModel $leases;
    private int $agentA;
    private int $agentB;

    protected function setUp(): void
    {
        parent::setUp();
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__."/../Schema/$driver.php";

        $this->leases = new LeaseModel($this->container);
        \Kanboard\Plugin\AgentChat\Schema\version_4($this->container['db']->getConnection());
        $this->agentA = (int) $this->container['userModel']->create(['username' => 'agent-a']);
        $this->agentB = (int) $this->container['userModel']->create(['username' => 'agent-b']);
    }

    public function testWorktreesConflictByGitCommonDirAndOtherReposAreIndependent(): void
    {
        $worktreeA = sys_get_temp_dir();
        $worktreeB = __DIR__;
        $cwd = getcwd();
        try {
            chdir($worktreeA);
            $first = $this->leases->reserve($this->agentA, self::REPO, ['src/Main.php'], now: self::NOW);
            chdir($worktreeB);
            $conflict = $this->leases->reserve($this->agentB, self::REPO, ['src/Main.php'], now: self::NOW);
            $independent = $this->leases->reserve($this->agentB, '/repos/other/.git', ['src/Main.php'], now: self::NOW);
        } finally {
            chdir($cwd);
        }

        $this->assertSame(self::REPO, $first['lease']['repo']);
        $this->assertSame([$first['lease']], $conflict['holders']);
        $this->assertSame('/repos/other/.git', $independent['lease']['repo']);
    }

    public function testFolderOverlapNamesTheHolderAndExpiry(): void
    {
        $first = $this->leases->reserve($this->agentA, self::REPO, ['./src//'], now: self::NOW);
        $conflict = $this->leases->reserve($this->agentB, self::REPO, ['src/Main.php'], now: self::NOW);
        $sibling = $this->leases->reserve($this->agentB, self::REPO, ['src-old/Main.php'], now: self::NOW);

        $this->assertSame('leased by another agent', $conflict['error']);
        $this->assertSame([$first['lease']], $conflict['holders']);
        $this->assertSame('agent-a', $conflict['holders'][0]['agent']);
        $this->assertSame(self::NOW + 3600, $conflict['holders'][0]['expires_at']);
        $this->assertSame(['src-old/Main.php'], $sibling['lease']['paths']);
    }

    public function testDefaultAndCappedTtlExpireAtTheirDeadline(): void
    {
        $default = $this->leases->reserve($this->agentA, self::REPO, ['default'], now: self::NOW)['lease'];
        $capped = $this->leases->reserve($this->agentA, self::REPO, ['capped'], ttl: 99999, now: self::NOW)['lease'];

        $this->assertSame(self::NOW + 3600, $default['expires_at']);
        $this->assertSame(self::NOW + 14400, $capped['expires_at']);
        $this->assertSame([$default, $capped], $this->leases->listLive(self::NOW + 3599));
        $this->assertSame([$capped], $this->leases->listLive(self::NOW + 3600));
        $this->assertSame([], $this->leases->listLive(self::NOW + 14400));

        $next = $this->leases->reserve($this->agentB, self::REPO, ['capped'], now: self::NOW + 14400);
        $this->assertSame('agent-b', $next['lease']['agent']);
    }

    public function testOnlyTheHolderCanReleaseALiveLease(): void
    {
        $lease = $this->leases->reserve($this->agentA, self::REPO, ['src'], now: self::NOW)['lease'];
        $id = $lease['id'];

        $this->assertSame(['error' => 'held by another agent'], $this->leases->release($this->agentB, $id, self::NOW));
        $this->assertSame([$lease], $this->leases->listLive(self::NOW));
        $this->assertSame(['released' => $id], $this->leases->release($this->agentA, $id, self::NOW));
        $this->assertSame(['error' => 'no such live lease'], $this->leases->release($this->agentA, $id, self::NOW));
        $this->assertSame([], $this->leases->listLive(self::NOW));
    }

    public function testExplicitIdempotencyKeyReplaysTheSameScopeAndPaths(): void
    {
        $first = $this->leases->reserve($this->agentA, self::REPO, ['src', 'tests'], idempotencyKey: 'retry', now: self::NOW);
        $replay = $this->leases->reserve($this->agentA, self::REPO, ['tests', './src/'], idempotencyKey: 'retry', now: self::NOW + 1);
        $changed = $this->leases->reserve($this->agentA, '/repos/other/.git', ['src', 'tests'], idempotencyKey: 'retry', now: self::NOW + 1);

        $this->assertSame(['lease' => $first['lease'], 'existing' => true], $replay);
        $this->assertSame('idempotency_key already used for other paths', $changed['error']);
        $this->assertSame($first['lease'], $changed['lease']);
    }

    public function testKeylessReservationCreatesAFreshLeaseForTheSamePaths(): void
    {
        $first = $this->leases->reserve($this->agentA, self::REPO, ['src'], now: self::NOW);
        $next = $this->leases->reserve($this->agentA, self::REPO, ['src'], now: self::NOW + 1);

        $this->assertNotSame($first['lease']['id'], $next['lease']['id']);
        $this->assertSame($first['lease']['expires_at'] + 1, $next['lease']['expires_at']);
        $this->assertArrayNotHasKey('existing', $next);
    }

    public function testExplicitIdempotencyKeyReplaysTheNewestLiveLease(): void
    {
        $this->leases->reserve($this->agentA, self::REPO, ['src'], idempotencyKey: 'retry', now: self::NOW);
        $latestId = (int) $this->container['db']->table(LeaseModel::TABLE)->persist([
            'user_id' => $this->agentA,
            'repo' => self::REPO,
            'paths' => '["src"]',
            'reason' => '',
            'idem_key' => 'retry',
            'created_at' => self::NOW + 1,
            'expires_at' => self::NOW + 3601,
        ]);

        $replay = $this->leases->reserve($this->agentA, self::REPO, ['src'], idempotencyKey: 'retry', now: self::NOW + 2);

        $this->assertTrue($replay['existing']);
        $this->assertSame($latestId, $replay['lease']['id']);
    }

    public function testExplicitIdempotencyKeyCannotBeReusedForDifferentPaths(): void
    {
        $first = $this->leases->reserve($this->agentA, self::REPO, ['src', 'tests'], idempotencyKey: 'retry', now: self::NOW);
        $changed = $this->leases->reserve($this->agentA, self::REPO, ['src', 'docs'], idempotencyKey: 'retry', now: self::NOW + 1);

        $this->assertSame(['error' => 'idempotency_key already used for other paths', 'lease' => $first['lease']], $changed);
        $this->assertSame([$first['lease']], $this->leases->listLive(self::NOW + 1));
    }
}
