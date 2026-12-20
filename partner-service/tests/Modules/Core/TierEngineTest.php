<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Contracts\PartnerTier;
use App\Modules\Core\Services\TierEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 服务商体系 V2 · N1：合作等级引擎（product/20 §1.2、§3）。
 * 免费入驻 → 基础；有效推广组织（滚动 12 个月）达标立即晋级；月度复核发降级通知，宽限 30 天后仍不达标才降；
 * 平台手工指定（双人审核 + 原因 + 审计，保底语义）；tierAt 按历史时点取等级与当时的分成比例。
 */
class TierEngineTest extends CoreTestCase
{
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Shanghai'));
    }

    private function engine(): TierEngine
    {
        return app(TierEngine::class);
    }

    private function partner(int $companyId = 100): int
    {
        return $this->subjectId($this->activeMembership($companyId, 'PARTNER', 'PT_BASIC'));
    }

    /** 给主体加 n 家有效推广组织（effective_at = $at，默认现在） */
    private function clients(int $sid, int $n, ?string $at = null): void
    {
        $at ??= now()->format('Y-m-d H:i:s');
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $this->seq++;
            $rows[] = ['company_id' => 50000 + $this->seq, 'subject_id' => $sid, 'status' => 'ACTIVE', 'source' => 'notify', 'bound_at' => $at, 'effective_at' => $at, 'effective_basis' => 'active', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('pr_bindings')->insert($rows);
    }

    private function dropClients(int $sid, int $n): void
    {
        $ids = DB::table('pr_bindings')->where('subject_id', $sid)->where('status', 'ACTIVE')->orderByDesc('id')->limit($n)->pluck('id');
        DB::table('pr_bindings')->whereIn('id', $ids)->update(['status' => 'UNBOUND']);
    }

    private function tier(int $sid): ?string
    {
        return DB::table('pt_partner_tiers')->where('subject_id', $sid)->value('tier_code');
    }

    private function planOf(int $sid): string
    {
        return (string) DB::table('pt_memberships')->where('subject_id', $sid)->where('role_type_code', 'PARTNER')->whereNotNull('live_key')->value('plan_code');
    }

    public function test_free_partner_starts_basic_permanent_and_promotes_immediately(): void
    {
        $sid = $this->partner();
        $m = DB::table('pt_memberships')->where('subject_id', $sid)->where('role_type_code', 'PARTNER')->first();
        $this->assertSame('ACTIVE', $m->status);
        $this->assertNull($m->expires_at); // 免费长期身份
        $this->assertSame('BASIC', $this->tier($sid));
        $this->assertSame('PT_BASIC', $this->planOf($sid));
        $this->assertSame([], $this->callSeq('/orders')); // 不收费：不建 billing 单

        $this->clients($sid, 49);
        $this->assertSame('unchanged', $this->engine()->evaluate($sid)['result']);
        $this->clients($sid, 1);
        $r = $this->engine()->evaluate($sid);
        $this->assertSame(['promoted', 'BASIC', 'GROWTH', 50], [$r['result'], $r['from'], $r['to'], $r['clients']]);
        $this->assertSame('GROWTH', $this->tier($sid));
        $this->assertSame('PT_GROWTH', $this->planOf($sid)); // 权益跟着等级换
        $this->assertTrue(DB::table('pt_events')->where('type', 'partner.tier.changed')->exists());

        // 一次跨两级：直接到战略
        $this->clients($sid, 250);
        $this->artisan('partner:tier-review', ['--mode' => 'daily'])->assertSuccessful();
        $this->assertSame('STRATEGIC', $this->tier($sid));

        $s = $this->getJson('/api/v1/partner/tier', $this->gw(100))->assertOk()->json('data');
        $this->assertSame('STRATEGIC', $s['tier']['code']);
        $this->assertSame(300, $s['effective_clients']);
        $this->assertNull($s['next']);
    }

    public function test_window_is_rolling_twelve_months(): void
    {
        $sid = $this->partner();
        $this->clients($sid, 50, '2025-11-30 09:00:00'); // 13 个月前：不算
        $this->clients($sid, 10);
        $this->assertSame(10, $this->engine()->countClients($sid));
        $this->engine()->evaluate($sid);
        $this->assertSame('BASIC', $this->tier($sid));
        $sum = $this->getJson('/api/v1/partner/tier', $this->gw(100))->assertOk()->json('data');
        $this->assertSame(['GROWTH', 40], [$sum['next']['code'], $sum['next']['gap']]);
    }

    public function test_downgrade_notice_grace_and_cancel(): void
    {
        $sid = $this->partner();
        $this->clients($sid, 160);
        $this->engine()->evaluate($sid);
        $this->assertSame('CORE', $this->tier($sid));

        // 掉到 100：日常复核不降、不发通知
        $this->dropClients($sid, 60);
        $this->assertSame('below_waiting_review', $this->engine()->evaluate($sid)['result']);
        $this->assertSame('CORE', $this->tier($sid));

        // 月度复核：发降级通知，宽限 30 天
        $this->artisan('partner:tier-review', ['--mode' => 'monthly'])->assertSuccessful();
        $st = $this->engine()->state($sid);
        $this->assertSame(['CORE', 'GROWTH'], [$st->tier_code, $st->pending_tier_code]);
        $this->assertSame('2026-12-31', substr((string) $st->pending_effective_at, 0, 10));
        $this->assertTrue(DB::table('pt_tier_history')->where('subject_id', $sid)->where('action', 'DOWNGRADE_NOTICE')->exists());
        // 重复跑不重复通知
        $this->artisan('partner:tier-review', ['--mode' => 'monthly'])->assertSuccessful();
        $this->assertSame(1, DB::table('pt_tier_history')->where('subject_id', $sid)->where('action', 'DOWNGRADE_NOTICE')->count());

        // 宽限期内回到门槛：取消降级
        $this->travel(10)->days();
        $this->clients($sid, 60);
        $this->assertSame('downgrade_cancelled', $this->engine()->evaluate($sid)['result']);
        $this->assertNull($this->engine()->state($sid)->pending_tier_code);

        // 再掉、再通知，宽限期满仍不达标 → 降
        $this->dropClients($sid, 60);
        $this->engine()->evaluate($sid, true);
        $this->travel(29)->days();
        $this->assertSame('pending', $this->engine()->evaluate($sid)['result']);
        $this->travel(2)->days();
        $this->artisan('partner:tier-review', ['--mode' => 'daily'])->assertSuccessful();
        $this->assertSame('GROWTH', $this->tier($sid));
        $this->assertSame('PT_GROWTH', $this->planOf($sid));
    }

    public function test_tier_at_uses_history_and_config_versions(): void
    {
        $sid = $this->partner();
        $t0 = CarbonImmutable::now('Asia/Shanghai');
        $this->clients($sid, 50);
        $this->travel(1)->hours();
        $this->engine()->evaluate($sid);
        $t1 = CarbonImmutable::now('Asia/Shanghai');

        $api = app(PartnerTier::class);
        $this->assertSame(['BASIC', 1500, 1000, 1000], array_values(array_intersect_key($api->tierAt($sid, $t0->addMinutes(1)), array_flip(['code', 'first_rate_bp', 'renew_rate_bp', 'app_rate_bp']))));
        $this->assertSame('GROWTH', $api->tierAt($sid, $t1)['code']);
        $this->assertSame('NONE', $api->tierAt($sid, $t0->subDay())['code']);
        $this->assertSame(['NONE', 0], [$api->tierAt(999999, $t1)['code'], $api->tierAt(999999, $t1)['first_rate_bp']]);

        // 分成比例不再在等级页改（以 billing 分成规则为准）：带不带原因都 422，pt_tiers 不变
        $this->travel(1)->days();
        $this->putJson('/api/v1/partner/admin/tiers/GROWTH', ['first_rate_bp' => 2600], $this->admin(901))->assertStatus(422);
        $this->putJson('/api/v1/partner/admin/tiers/GROWTH', ['first_rate_bp' => 2600, 'reason' => '调整'], $this->admin(901))->assertStatus(422);
        $this->assertSame(2500, (int) DB::table('pt_tiers')->where('code', 'GROWTH')->value('first_rate_bp'));
        $this->assertSame(2500, $api->tierAt($sid, $t1)['first_rate_bp']);

        // 门槛 / 权益：单人 + 审计，立即生效；门槛必须单调
        $this->putJson('/api/v1/partner/admin/tiers/CORE', ['min_effective_clients' => 40], $this->admin(901))->assertStatus(422);
        $this->putJson('/api/v1/partner/admin/tiers/CORE', ['min_effective_clients' => 160], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'APPLIED');
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'tier.update')->exists());
        // 带前置版本：对不上就不改
        $v = (int) DB::table('pt_tiers')->where('code', 'CORE')->value('version');
        $this->putJson('/api/v1/partner/admin/tiers/CORE', ['description' => 'k1', 'expect_version' => $v - 1], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'STALE_VALUE');
        $this->assertNotSame('k1', DB::table('pt_tiers')->where('code', 'CORE')->value('description'));
        $this->putJson('/api/v1/partner/admin/tiers/CORE', ['description' => 'k1', 'expect_version' => $v], $this->admin(901))->assertOk();

        // 内部接口（billing 计提用）：要内部口令
        $this->assertContains($this->getJson('/api/v1/internal/partner/tiers/at?subject_id='.$sid)->status(), [401, 403]);
        $d = $this->getJson('/api/v1/internal/partner/tiers/at?company_id=100&at='.urlencode($t1->toIso8601String()), $this->internal())->assertOk()->json('data');
        $this->assertSame([$sid, 'GROWTH', 2500], [$d['subject_id'], $d['code'], $d['first_rate_bp']]);
        $this->assertSame('NONE', $this->getJson('/api/v1/internal/partner/tiers/at?company_id=424242', $this->internal())->assertOk()->json('data.code'));
    }

    public function test_manual_assign_needs_dual_review_and_acts_as_floor(): void
    {
        $sid = $this->partner();
        $this->clients($sid, 10);
        $url = '/api/v1/partner/admin/tier-partners/'.$sid.'/assign';
        $this->postJson($url, ['tier_code' => 'CORE'], $this->admin(901))->assertStatus(422); // 原因必填
        $id = $this->postJson($url, ['tier_code' => 'CORE', 'reason' => '战略客户扶持'], $this->admin(901))->assertStatus(202)->json('data.admin_request_id');
        $this->assertSame('BASIC', $this->tier($sid));
        $this->postJson('/api/v1/partner/admin/reviews/'.$id.'/approve', [], $this->admin(901))->assertStatus(409); // 同一人不能复核
        $this->postJson('/api/v1/partner/admin/reviews/'.$id.'/approve', [], $this->admin(902))->assertOk();
        $st = $this->engine()->state($sid);
        $this->assertSame(['CORE', 'CORE', 'BASIC'], [$st->tier_code, $st->floor_tier_code, $st->auto_tier_code]);
        $this->assertSame('PT_CORE', $this->planOf($sid));
        $h = DB::table('pt_tier_history')->where('subject_id', $sid)->where('action', 'MANUAL_SET')->first();
        $this->assertSame([901, 902, '战略客户扶持'], [(int) $h->requested_by, (int) $h->reviewed_by, $h->reason]);

        // 保底：月度复核不降
        $this->artisan('partner:tier-review', ['--mode' => 'monthly'])->assertSuccessful();
        $this->assertSame('CORE', $this->tier($sid));
        $this->assertNull($this->engine()->state($sid)->pending_tier_code);
        // 计数超过保底：照常晋级
        $this->clients($sid, 300);
        $this->engine()->evaluate($sid);
        $this->assertSame('STRATEGIC', $this->tier($sid));
        $this->dropClients($sid, 300);

        // AUTO：取消保底；低于当前等级 → 先通知、宽限，不立即降
        $id = $this->postJson($url, ['tier_code' => 'AUTO', 'reason' => '扶持期结束'], $this->admin(901))->assertStatus(202)->json('data.admin_request_id');
        $this->postJson('/api/v1/partner/admin/reviews/'.$id.'/approve', [], $this->admin(903))->assertOk();
        $st = $this->engine()->state($sid);
        $this->assertSame(['STRATEGIC', null, 'BASIC'], [$st->tier_code, $st->floor_tier_code, $st->pending_tier_code]);

        // 非合作伙伴不能指定
        $this->postJson('/api/v1/partner/admin/tier-partners/987654/assign', ['tier_code' => 'CORE', 'reason' => 'x'], $this->admin(901))->assertStatus(409);
        $this->getJson('/api/v1/partner/admin/tier-partners', $this->admin())->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_exit_records_history_and_catalog_is_public(): void
    {
        $sid = $this->partner();
        $this->engine()->onExited($sid); // 身份还在：不动
        $this->assertSame('BASIC', $this->tier($sid));
        DB::table('pt_memberships')->where('subject_id', $sid)->update(['status' => 'EXITED', 'live_key' => null]);
        $this->engine()->run('daily');
        $this->assertNull($this->tier($sid));
        $this->assertSame('NONE', app(PartnerTier::class)->tierAt($sid, CarbonImmutable::now('Asia/Shanghai')->addSecond())['code']);

        $c = $this->getJson('/api/v1/partner/tier-catalog', $this->gw(500, 10, 'member'))->assertOk()->json('data');
        $this->assertSame(['BASIC', 'GROWTH', 'CORE', 'STRATEGIC'], array_column($c['tiers'], 'code'));
        $this->assertFalse($this->getJson('/api/v1/partner/tier', $this->gw(500))->assertOk()->json('data.is_partner'));
    }
}
