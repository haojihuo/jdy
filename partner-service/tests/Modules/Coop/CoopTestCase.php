<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Ports\BillingPort;
use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Ports\EventPort;
use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\ScorePort;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use Carbon\CarbonImmutable;
use Database\Seeders\CoopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Coop\Fakes\FakeBillingPort;
use Tests\Modules\Coop\Fakes\FakeCompanyPort;
use Tests\Modules\Coop\Fakes\FakeEventPort;
use Tests\Modules\Coop\Fakes\FakeNotifyPort;
use Tests\Modules\Coop\Fakes\FakePartnerPort;
use Tests\Modules\Coop\Fakes\FakeScorePort;

/**
 * D 包测试基类：sqlite 内存库跑全部迁移 + CoopSeeder；依赖端口全部换成内存假实现（A/E/billing 不参与）。
 * 时间固定在周一 10:00（北京时间），避免 SLA 跳过周末让断言随运行日期变化。
 */
abstract class CoopTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakePartnerPort $partners;

    protected FakeScorePort $scores;

    protected FakeBillingPort $billing;

    protected FakeNotifyPort $notify;

    protected FakeEventPort $events;

    protected FakeCompanyPort $companies;

    /** 企业 A（发需求的一方）*/
    protected const CO = 500;

    protected const CO_ADMIN = 5001;

    protected const CO_MEMBER = 5002;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Shanghai'));
        Cfg::flush();
        $this->seed(CoopSeeder::class);
        $this->partners = new FakePartnerPort();
        $this->scores = new FakeScorePort();
        $this->billing = new FakeBillingPort();
        $this->notify = new FakeNotifyPort();
        $this->events = new FakeEventPort();
        $this->companies = new FakeCompanyPort();
        $this->app->instance(PartnerPort::class, $this->partners);
        $this->app->instance(ScorePort::class, $this->scores);
        $this->app->instance(BillingPort::class, $this->billing);
        $this->app->instance(NotifyPort::class, $this->notify);
        $this->app->instance(EventPort::class, $this->events);
        $this->app->instance(CompanyPort::class, $this->companies);
        $this->companies->add(self::CO, '杭州某某精密制造有限公司', '13800000000');
    }

    protected function tearDown(): void
    {
        Cfg::flush();
        parent::tearDown();
    }

    /** 建一个在名录中的伙伴：主体 sid，所属企业 cid，伙伴超管 user = cid*10+1 */
    protected function partner(int $sid, ?int $cid = null, array $caps = ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_SEARCH', 'CAP_OUTREACH_POOL'], bool $listed = true): int
    {
        $cid ??= $sid + 1000;
        $mid = $this->partners->addPartner($sid, $cid, $caps);
        $this->partners->staff[$cid.':'.($cid * 10 + 1)] = ['SUPER_ADMIN', 'PARTNER_ADMIN', 'COOP_MANAGER'];
        $this->companies->add($cid, '伙伴'.$sid.'科技有限公司');
        DB::table('pd_listings')->insert(['subject_id' => $sid, 'company_id' => $cid, 'listed' => $listed, 'name' => '伙伴'.$sid, 'created_at' => now(), 'updated_at' => now()]);

        return $mid;
    }

    protected function companyCtx(int $cid = self::CO, string $role = 'super_admin', ?int $uid = null): Ctx
    {
        return new Ctx($cid, $uid ?? ($cid === self::CO ? self::CO_ADMIN : $cid * 10 + 1), $role, false);
    }

    protected function partnerCtx(int $sid, string $role = 'super_admin'): Ctx
    {
        $cid = $this->partners->subjects[$sid]['company_id'];

        return new Ctx($cid, $cid * 10 + 1, $role, false);
    }

    /** 期望抛 CoopException，返回它以便再断言 data */
    protected function expectCoop(string $code, callable $fn, ?int $status = null, ?string $reason = null): CoopException
    {
        try {
            $fn();
        } catch (CoopException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
            if ($status !== null) {
                $this->assertSame($status, $e->status);
            }
            if ($reason !== null) {
                $this->assertSame($reason, $e->data['reason'] ?? null, $e->getMessage());
            }

            return $e;
        }
        $this->fail("期望抛出 {$code}，实际没有异常");
    }

    protected function demand(array $targets, array $extra = []): array
    {
        return app(\App\Modules\Coop\Services\CoopService::class)->createDemand($this->companyCtx(), $extra + [
            'type_code' => 'system_build', 'budget_band' => '5k_20k', 'description' => str_repeat('需要搭建一套设备巡检与工单系统。', 3), 'partner_subject_ids' => $targets,
        ]);
    }

    protected function gatewayHeaders(int $cid, int $uid, string $role = 'super_admin', bool $platformAdmin = false): array
    {
        return ['X-Partner-Gateway-Token' => 'test-gateway-token', 'X-Company-Id' => (string) $cid, 'X-User-Id' => (string) $uid, 'X-Company-Role' => $role,
            'X-Platform-Admin' => $platformAdmin ? '1' : '0'];
    }
}
