<?php

namespace Tests\Modules\Sandbox;

use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Sandbox\Services\SandboxService;
use App\Modules\Sandbox\Services\Upstreams;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Modules\Sandbox\Fakes\FakeUpstreams;
use Tests\TestCase;

/**
 * G 包测试基类：出站全换成 FakeUpstreams；F 的 DesignLocks 用 Mockery（契约 §7：G 只调 lock()）。
 * 企业 10 = 客户；企业 20 = 伙伴；用户 11 = 客户超管，12 = 审核人，13 = 客户普通成员，21 = 伙伴员工。
 */
abstract class SandboxTestCase extends TestCase
{
    protected const CUSTOMER = 10;

    protected const PARTNER = 20;

    protected FakeUpstreams $up;

    /** @var list<array> */
    protected array $locks = [];

    protected array $lockConflicts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['partner.sandbox_enabled' => true, 'partner.delegation_enabled' => true]);
        $this->up = new FakeUpstreams();
        $this->app->forgetScopedInstances();
        $this->app->instance(Upstreams::class, $this->up);
        $locks = Mockery::mock(DesignLocks::class);
        $locks->shouldReceive('lock')->andReturnUsing(function (int $dlg, int $cid, array $ids) {
            $this->locks[] = [$dlg, $cid, $ids];

            return ['locked' => $this->lockConflicts === [] ? $ids : [], 'conflicts' => $this->lockConflicts];
        });
        $this->app->instance(DesignLocks::class, $locks);
    }

    protected function svc(): SandboxService
    {
        return app(SandboxService::class);
    }

    protected function delegation(int $id = 7, array $extra = []): int
    {
        DB::table('dlg_delegations')->insert($extra + [
            'id' => $id, 'no' => 'WT'.$id, 'customer_company_id' => self::CUSTOMER, 'partner_subject_id' => 3, 'partner_company_id' => self::PARTNER,
            'membership_id' => 40, 'types' => json_encode(['modify']), 'scope_json' => json_encode(['systems' => [['system_id' => 5, 'mode' => 'modify']]]),
            'status' => 'IN_PROGRESS', 'reviewer_user_ids' => json_encode([12]), 'created_by' => 11, 'ai_payer' => 'PARTNER',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('dlg_staff')->insert(['delegation_id' => $id, 'user_id' => 21, 'side' => 'partner', 'role' => 'builder', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function submission(int $dlg = 7, int $id = 1): int
    {
        DB::table('dlg_submissions')->insert(['id' => $id, 'delegation_id' => $dlg, 'round' => 1, 'submitted_by' => 21, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** 建好沙箱并让克隆成功 → READY */
    protected function readySandbox(int $dlg = 7): void
    {
        $r = $this->svc()->create($dlg, self::CUSTOMER, [5], false);
        $this->up->finish((int) $r['task_id'], 'SUCCEEDED', ['base_package' => ['path' => '/pkg/base.json', 'hash' => 'sha256:base'], 'base_fingerprint' => 'sha256:base', 'reference_only_system_ids' => [8]]);
        $this->assertSame('READY', $this->svc()->status($dlg)['state']);
    }
}
