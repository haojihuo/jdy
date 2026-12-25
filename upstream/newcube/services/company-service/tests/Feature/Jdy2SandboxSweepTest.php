<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxDatabases;
use App\Support\Jdy2\Sandbox\SandboxLeftovers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** 契约 88 §9：每小时兜底。只拆试用自己登记过的；别的沙箱只报告；真企业碰都不碰。 */
class Jdy2SandboxSweepTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dropped = [];

    /** @var array<string, bool> 库 → 还在 */
    private array $there = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenant.db_prefix' => 'jdy2_company_', 'tenant.mongodb_enabled' => false]);
        $dbs = Mockery::mock(SandboxDatabases::class);
        $dbs->shouldReceive('drop')->andReturnUsing(function (string $db): void {
            $this->dropped[] = $db;
            $this->there[$db] = false;
        });
        $dbs->shouldReceive('remaining')->andReturnUsing(fn (string $db): array => $this->there[$db] ?? false ? ['mysql'] : []);
        $this->app->instance(SandboxDatabases::class, $dbs);
        $left = Mockery::mock(SandboxLeftovers::class);
        $left->shouldReceive('of')->andReturnUsing(function (string $db): array {
            if ($db === 'jdy2_company_0') {
                throw new \RuntimeException('x');
            }

            return $this->there[$db] ?? false ? [['kind' => 'mysql', 'kb' => 42, 'last_write' => '2026-12-24 10:00:00']] : [];
        });
        $this->app->instance(SandboxLeftovers::class, $left);
    }

    private function room(int $dlg, ?string $gone, int $hoursAgo = 1, bool $there = true, string $no = ''): string
    {
        $c = Company::query()->create(['name' => 'x', 'code' => 'sbx-'.$dlg.'-abcd', 'status' => 'active', 'provision_status' => $gone === null ? 'ready' : 'failed']);
        Company::query()->whereKey($c->id)->update(['updated_at' => now()->subHours($hoursAgo)]);
        DB::table(SandboxCompanies::TABLE)->insert(['company_id' => $c->id, 'parent_company_id' => 1, 'delegation_id' => $dlg, 'delegation_no' => $no,
            'status' => $gone === null ? 'ready' : 'destroyed', 'destroyed_at' => $gone, 'created_at' => now()->subHours($hoursAgo), 'updated_at' => now()]);
        $this->there['jdy2_company_'.$c->id] = $there;

        return 'jdy2_company_'.$c->id;
    }

    public function test_only_our_own_leftovers_are_dropped(): void
    {
        $at = '2026-12-20 01:02:03';
        $back = $this->room(8800000001, $at);
        $stuck = $this->room(8800000002, null, 13);
        $running = $this->room(8800000003, null, 2);
        $clean = $this->room(8800000004, $at, 30, false);
        $partner = $this->room(15, $at, 30, true, 'WT-15');
        $partnerLive = $this->room(16, null, 300);
        $edge = $this->room(8800499001, $at);
        $before = $this->room(8800000000, $at);
        $real = Company::query()->create(['name' => 'r', 'code' => 'REAL', 'status' => 'active', 'provision_status' => 'ready']);
        $this->there['jdy2_company_'.$real->id] = true;

        $this->artisan('jdy2:sandbox-sweep', ['--report-only' => true])->assertSuccessful();
        $this->assertSame([], $this->dropped, '只看不拆');

        $this->artisan('jdy2:sandbox-sweep')->expectsOutputToContain('WT-15')->expectsOutputToContain('42KB，最后写入 2026-12-24 10:00:00')->assertSuccessful();
        $this->assertSame([$back, $stuck], $this->dropped);
        foreach ([$running, $partner, $partnerLive, $edge, $before, 'jdy2_company_'.$real->id] as $db) {
            $this->assertTrue($this->there[$db], $db);
        }
        $row = DB::table(SandboxCompanies::TABLE)->where('delegation_id', 8800000001)->first();
        $this->assertSame($at, (string) $row->destroyed_at, '第一次的拆除时间不变');
        $this->assertSame('destroyed', DB::table(SandboxCompanies::TABLE)->where('delegation_id', 8800000002)->value('status'));
        $this->dropped = [];
        $this->artisan('jdy2:sandbox-sweep')->assertSuccessful();
        $this->assertSame([], $this->dropped, '拆过的不再拆');
        unset($clean);
    }

    public function test_registry_unreadable_does_nothing(): void
    {
        $this->room(8800000001, '2026-12-20 01:02:03');
        Schema::rename(SandboxCompanies::TABLE, 'away');
        $this->artisan('jdy2:sandbox-sweep')->assertFailed();
        $this->assertSame([], $this->dropped);
    }

    public function test_one_time_limit(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->room(8800000000 + $i, '2026-12-20 01:02:03');
        }
        $this->artisan('jdy2:sandbox-sweep', ['--limit' => 2])->assertSuccessful();
        $this->assertCount(2, $this->dropped);
    }
}
