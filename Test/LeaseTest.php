<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use KanboardTests\units\Base;

class LeaseTest extends Base
{
    private const NOW = 1000;
    private const REPO = '/repos/main/.git';

    private LeaseModel $leases;
    private int $project;
    private int $otherProject;
    private int $agentA;
    private int $agentB;
    private int $outsider;
    private int $viewer;
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $driver = ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'postgres' => 'Postgres'][DB_DRIVER];
        require_once __DIR__."/../Schema/$driver.php";

        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\AgentChat\Schema\version_4($pdo);
        \Kanboard\Plugin\AgentChat\Schema\version_7($pdo);
        $this->leases = new LeaseModel($this->container);
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Main']);
        $this->otherProject = (int) $this->container['projectModel']->create(['name' => 'Other']);
        $this->agentA = $this->member('agent-a', $this->project);
        $this->agentB = $this->member('agent-b', $this->project);
        $this->outsider = $this->member('outsider', $this->otherProject);
        $this->viewer = $this->member('viewer', $this->project, Role::PROJECT_VIEWER);
        $this->admin = (int) $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
    }

    private function member(string $name, int $project, string $role = Role::PROJECT_MEMBER): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $name]);
        $this->container['projectUserRoleModel']->addUser($project, $id, $role);
        return $id;
    }

    private function reserve(int $user, array $paths, int $project = 0, string $repo = self::REPO, mixed ...$more): array
    {
        return $this->leases->reserve($user, $project ?: $this->project, $repo, $paths, ...($more + ['now' => self::NOW]));
    }

    public function testWorktreesConflictByGitCommonDirAndOtherReposAreIndependent(): void
    {
        $first = $this->reserve($this->agentA, ['src/Main.php']);
        $conflict = $this->reserve($this->agentB, ['src/Main.php']);
        $independent = $this->reserve($this->agentB, ['src/Main.php'], repo: '/repos/other/.git');

        $this->assertSame(self::REPO, $first['lease']['repo']);
        $this->assertSame($this->project, $first['lease']['project_id']);
        $this->assertSame([$first['lease']], $conflict['holders']);
        $this->assertSame('/repos/other/.git', $independent['lease']['repo']);
    }

    public function testFolderOverlapNamesTheHolderAndExpiry(): void
    {
        $first = $this->reserve($this->agentA, ['./src//']);
        $conflict = $this->reserve($this->agentB, ['src/Main.php']);
        $sibling = $this->reserve($this->agentB, ['src-old/Main.php']);

        $this->assertSame('leased by another agent', $conflict['error']);
        $this->assertSame([$first['lease']], $conflict['holders']);
        $this->assertFalse($conflict['held_elsewhere']);
        $this->assertSame('agent-a', $conflict['holders'][0]['agent']);
        $this->assertSame(self::NOW + 3600, $conflict['holders'][0]['expires_at']);
        $this->assertSame(['src-old/Main.php'], $sibling['lease']['paths']);
    }

    public function testAConflictInAnotherProjectNamesNeitherHolderNorReason(): void
    {
        $this->reserve($this->agentA, ['src'], reason: 'secret plan');
        $conflict = $this->reserve($this->outsider, ['src/Main.php'], $this->otherProject);

        $this->assertSame(['error' => 'held in another project', 'holders' => [], 'held_elsewhere' => true], $conflict);
        $this->assertStringNotContainsString('secret', json_encode($conflict));
        $this->assertStringNotContainsString('agent-a', json_encode($conflict));
    }

    public function testMixedConflictsShowOnlySameProjectHolders(): void
    {
        $this->reserve($this->outsider, ['src/a.php'], $this->otherProject);
        $local = $this->reserve($this->agentA, ['src/b.php'])['lease'];
        $conflict = $this->reserve($this->agentB, ['src']);

        $this->assertSame('leased by another agent', $conflict['error']);
        $this->assertSame([$local], $conflict['holders']);
        $this->assertTrue($conflict['held_elsewhere']);
    }

    public function testReservingNeedsPostRightsInTheProject(): void
    {
        $this->assertSame(['error' => 'Access denied'], $this->reserve($this->outsider, ['src']));
        $this->assertSame(['error' => 'Access denied'], $this->reserve($this->viewer, ['src']));
        $this->assertSame(['error' => 'Access denied'], $this->reserve($this->agentA, ['src'], 999999));
        $this->assertSame(0, $this->container['db']->table(LeaseModel::TABLE)->count());
        $this->assertArrayHasKey('lease', $this->reserve($this->admin, ['src']));
    }

    public function testTtlIsCappedAtOneHour(): void
    {
        $default = $this->reserve($this->agentA, ['default'])['lease'];
        $capped = $this->reserve($this->agentA, ['capped'], ttl: 99999)['lease'];
        $short = $this->reserve($this->agentA, ['short'], ttl: 60)['lease'];

        $this->assertSame(3600, LeaseModel::MAX_TTL);
        $this->assertSame(self::NOW + 3600, $default['expires_at']);
        $this->assertSame(self::NOW + 3600, $capped['expires_at']);
        $this->assertSame([$default, $capped, $short], $this->leases->listLive($this->agentA, now: self::NOW + 59));
        $this->assertSame([$default, $capped], $this->leases->listLive($this->agentA, now: self::NOW + 60));
        $this->assertSame([], $this->leases->listLive($this->agentA, now: self::NOW + 3600));

        $next = $this->leases->reserve($this->agentB, $this->project, self::REPO, ['capped'], now: self::NOW + 3600);
        $this->assertSame('agent-b', $next['lease']['agent']);
    }

    public function testEachHolderHasALiveLeaseLimit(): void
    {
        for ($i = 0; $i < LeaseModel::MAX_LIVE_PER_HOLDER; $i++) {
            $this->assertArrayHasKey('lease', $this->reserve($this->agentA, ["p$i"], idempotencyKey: "k$i"));
        }
        $this->assertSame(20, LeaseModel::MAX_LIVE_PER_HOLDER);

        $over = $this->reserve($this->agentA, ['one-more']);
        $this->assertSame(['error' => 'lease limit reached: 20 live leases; release one first'], $over);
        $this->assertTrue($this->reserve($this->agentA, ['p0'], idempotencyKey: 'k0')['existing'], 'a replay is not a new lease');
        $this->assertArrayHasKey('lease', $this->reserve($this->agentB, ['one-more']), 'the limit is per holder');
        $this->assertArrayHasKey('lease', $this->leases->reserve($this->agentA, $this->project, self::REPO, ['later'], now: self::NOW + 3600));
    }

    public function testListShowsOnlyLeasesInProjectsTheCallerCanSee(): void
    {
        $mine = $this->reserve($this->agentA, ['src'])['lease'];
        $theirs = $this->reserve($this->outsider, ['docs'], $this->otherProject)['lease'];

        $this->assertSame([$mine], $this->leases->listLive($this->agentB, now: self::NOW));
        $this->assertSame([$mine], $this->leases->listLive($this->viewer, now: self::NOW));
        $this->assertSame([$theirs], $this->leases->listLive($this->outsider, now: self::NOW));
        $this->assertSame([$mine, $theirs], $this->leases->listLive($this->admin, now: self::NOW));
        $this->assertSame([$theirs], $this->leases->listLive($this->admin, $this->otherProject, self::NOW));
        $this->assertSame([], $this->leases->listLive($this->agentA, $this->otherProject, self::NOW));
    }

    public function testOnlyTheHolderOrAnAdminCanReleaseALiveLease(): void
    {
        $lease = $this->reserve($this->agentA, ['src'])['lease'];
        $id = $lease['id'];

        $this->assertSame(['error' => 'held by another agent'], $this->leases->release($this->agentB, $id, self::NOW));
        $this->assertSame(['error' => 'no such live lease'], $this->leases->release($this->outsider, $id, self::NOW), 'no hint across projects');
        $this->assertSame([$lease], $this->leases->listLive($this->agentA, now: self::NOW));
        $this->assertSame(['released' => $id], $this->leases->release($this->agentA, $id, self::NOW));
        $this->assertSame(['error' => 'no such live lease'], $this->leases->release($this->agentA, $id, self::NOW));

        $other = $this->reserve($this->agentB, ['docs'])['lease'];
        $this->assertSame(['released' => $other['id']], $this->leases->release($this->admin, $other['id'], self::NOW));
        $this->assertSame([], $this->leases->listLive($this->agentA, now: self::NOW));
    }

    public function testAHolderWhoLostAccessCannotRelease(): void
    {
        $lease = $this->reserve($this->agentA, ['src'])['lease'];
        $this->container['projectUserRoleModel']->removeUser($this->project, $this->agentA);

        $this->assertSame(['error' => 'no such live lease'], $this->leases->release($this->agentA, $lease['id'], self::NOW));
        $this->assertSame(['released' => $lease['id']], $this->leases->release($this->admin, $lease['id'], self::NOW));
    }

    public function testAProjectlessLegacyLeaseStillConflictsAndOnlyAdminsSeeIt(): void
    {
        $legacy = (int) $this->container['db']->table(LeaseModel::TABLE)->persist([
            'user_id' => $this->agentB, 'repo' => self::REPO, 'paths' => '["src"]', 'reason' => 'old',
            'idem_key' => null, 'created_at' => self::NOW, 'expires_at' => self::NOW + 600,
        ]);

        $conflict = $this->reserve($this->agentA, ['src/x']);
        $this->assertSame('held in another project', $conflict['error']);
        $this->assertSame([], $this->leases->listLive($this->agentB, now: self::NOW));
        $this->assertSame([$legacy], array_column($this->leases->listLive($this->admin, now: self::NOW), 'id'));
        $this->assertNull($this->leases->listLive($this->admin, now: self::NOW)[0]['project_id']);
        $this->assertSame(['released' => $legacy], $this->leases->release($this->agentB, $legacy, self::NOW), 'the holder may drop it');
    }

    public function testExplicitIdempotencyKeyReplaysTheSameScopeAndPaths(): void
    {
        $first = $this->reserve($this->agentA, ['src', 'tests'], idempotencyKey: 'retry');
        $replay = $this->reserve($this->agentA, ['tests', './src/'], idempotencyKey: 'retry', now: self::NOW + 1);
        $changed = $this->reserve($this->agentA, ['src', 'tests'], repo: '/repos/other/.git', idempotencyKey: 'retry', now: self::NOW + 1);
        $moved = $this->reserve($this->admin, ['src', 'tests'], $this->otherProject, idempotencyKey: 'retry');

        $this->assertSame(['lease' => $first['lease'], 'existing' => true], $replay);
        $this->assertSame('idempotency_key already used for other paths', $changed['error']);
        $this->assertSame($first['lease'], $changed['lease']);
        $this->assertSame('held in another project', $moved['error'], 'another user\'s key never replays');
    }

    public function testAReplayInAnotherProjectIsRefused(): void
    {
        $this->container['projectUserRoleModel']->addUser($this->otherProject, $this->agentA, Role::PROJECT_MEMBER);
        $first = $this->reserve($this->agentA, ['src'], idempotencyKey: 'retry');
        $moved = $this->reserve($this->agentA, ['src'], $this->otherProject, idempotencyKey: 'retry');

        $this->assertSame('idempotency_key already used for other paths', $moved['error']);
        $this->assertSame($first['lease'], $moved['lease']);
    }

    public function testKeylessReservationCreatesAFreshLeaseForTheSamePaths(): void
    {
        $first = $this->reserve($this->agentA, ['src']);
        $next = $this->reserve($this->agentA, ['src'], now: self::NOW + 1);

        $this->assertNotSame($first['lease']['id'], $next['lease']['id']);
        $this->assertSame($first['lease']['expires_at'] + 1, $next['lease']['expires_at']);
        $this->assertArrayNotHasKey('existing', $next);
    }

    public function testExplicitIdempotencyKeyReplaysTheNewestLiveLease(): void
    {
        $this->reserve($this->agentA, ['src'], idempotencyKey: 'retry');
        $latestId = (int) $this->container['db']->table(LeaseModel::TABLE)->persist([
            'user_id' => $this->agentA,
            'project_id' => $this->project,
            'repo' => self::REPO,
            'paths' => '["src"]',
            'reason' => '',
            'idem_key' => 'retry',
            'created_at' => self::NOW + 1,
            'expires_at' => self::NOW + 3601,
        ]);

        $replay = $this->reserve($this->agentA, ['src'], idempotencyKey: 'retry', now: self::NOW + 2);

        $this->assertTrue($replay['existing']);
        $this->assertSame($latestId, $replay['lease']['id']);
    }

    public function testExplicitIdempotencyKeyCannotBeReusedForDifferentPaths(): void
    {
        $first = $this->reserve($this->agentA, ['src', 'tests'], idempotencyKey: 'retry');
        $changed = $this->reserve($this->agentA, ['src', 'docs'], idempotencyKey: 'retry', now: self::NOW + 1);

        $this->assertSame(['error' => 'idempotency_key already used for other paths', 'lease' => $first['lease']], $changed);
        $this->assertSame([$first['lease']], $this->leases->listLive($this->agentA, now: self::NOW + 1));
    }

    public function testDeletingAProjectDropsItsLeases(): void
    {
        $this->reserve($this->agentA, ['src']);
        $this->container['projectModel']->remove($this->project);

        $this->assertSame(0, $this->container['db']->table(LeaseModel::TABLE)->count());
    }
}
