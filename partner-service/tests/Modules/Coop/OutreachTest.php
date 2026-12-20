<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\OutreachService;
use App\Modules\Coop\Services\PoolService;
use App\Modules\Coop\Support\Cfg;
use Illuminate\Support\Facades\DB;

/** 伙伴主动联系：意向前不可申请、暂不需要后 90 天冷却、企业每周上限（billing）、允许联系开关、评分门槛、意向前名称脱敏 */
final class OutreachTest extends CoopTestCase
{
    private function svc(): OutreachService
    {
        return app(OutreachService::class);
    }

    private function send(int $sid, int $companyId = self::CO): array
    {
        return $this->svc()->send($this->partnerCtx($sid), ['source' => 'search', 'company_ref' => OutreachService::companyRef($companyId), 'message' => '您好，我们做设备巡检系统，想了解贵司需求']);
    }

    public function test_cannot_apply_before_intent(): void
    {
        $this->partner(1);
        $o = $this->send(1);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->svc()->apply($this->partnerCtx(1), $o['id'], ['summary' => '方案摘要']), 409);
        $this->assertSame(0, DB::table('pd_cooperations')->count());

        $this->svc()->companyDecide($this->companyCtx(), $o['id'], 'intent');
        $r = $this->svc()->apply($this->partnerCtx(1), $o['id'], ['summary' => '方案摘要']);
        $c = DB::table('pd_cooperations')->find($r['cooperation_id']);
        $this->assertSame('partner', $c->initiator_side);
        $this->assertSame('pending', $c->status);
        // 已有在途申请，再次 apply 冲突
        $this->expectCoop('STATE_CONFLICT', fn () => $this->svc()->apply($this->partnerCtx(1), $o['id'], ['summary' => '方案摘要']), 409);
        // 企业确认后成立
        app(CoopService::class)->companyDecide($this->companyCtx(), $r['cooperation_id'], true, []);
        $this->assertSame('accepted', DB::table('pd_cooperations')->find($r['cooperation_id'])->status);
    }

    public function test_decline_starts_90_day_cooldown(): void
    {
        $this->partner(1);
        $o = $this->send(1);
        $this->svc()->companyDecide($this->companyCtx(), $o['id'], 'decline');
        $this->assertCount(1, $this->events->of('outreach.declined'));
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(1), 409, 'COOLDOWN');
        $this->travel(Cfg::int('outreach_decline_cooldown_days') - 1)->days();
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(1), 409, 'COOLDOWN');
        $this->travel(2)->days();
        $this->assertSame('pending', $this->send(1)['status']);
    }

    public function test_company_weekly_cap_from_billing(): void
    {
        $this->partner(1);
        $this->partner(2);
        $this->billing->weekly[self::CO] = 1;
        $this->send(1);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(2), 409, 'COMPANY_WEEKLY_FULL');
        // 下周恢复
        $this->travel(7)->days();
        $this->assertSame('pending', $this->send(2)['status']);
    }

    public function test_company_can_turn_off_outreach_and_block(): void
    {
        $this->partner(1);
        $this->partner(2);
        DB::table('pd_prefs')->insert(['company_id' => self::CO, 'allow_outreach' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(1), 409, 'COMPANY_CLOSED');
        DB::table('pd_prefs')->where('company_id', self::CO)->update(['allow_outreach' => true]);
        $o = $this->send(2);
        $this->svc()->companyDecide($this->companyCtx(), $o['id'], 'block');
        $this->assertCount(1, $this->events->of('outreach.blocked'));
        $this->travel(200)->days();
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(2), 409, 'BLOCKED');
    }

    public function test_search_requires_score_70_and_results_are_desensitised(): void
    {
        $this->partner(1);
        $this->scores->set(1, 65, 'C');
        $this->expectCoop('STATE_CONFLICT', fn () => app(PoolService::class)->searchCompanies($this->partnerCtx(1), ['keyword' => '精密']), 409, 'SCORE_TOO_LOW');
        $this->scores->set(1, 82, 'A');
        $r = app(PoolService::class)->searchCompanies($this->partnerCtx(1), ['keyword' => '精密']);
        $this->assertCount(1, $r['items']);
        $item = $r['items'][0];
        $this->assertSame('杭州**制造有限公司', $item['name']);
        $this->assertArrayNotHasKey('company_id', $item);
        $this->assertStringNotContainsString('13800000000', json_encode($item, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::CO, OutreachService::decodeRef($item['company_ref']));
    }

    public function test_partner_sees_masked_name_until_intent(): void
    {
        $this->partner(1);
        $o = $this->send(1);
        $this->assertStringContainsString('**', (string) $o['company_name']);
        $this->svc()->companyDecide($this->companyCtx(), $o['id'], 'intent');
        $after = $this->svc()->outForPartner(DB::table('pd_outreaches')->find($o['id']));
        $this->assertStringNotContainsString('**', (string) $after['company_name']);
    }

    public function test_outreach_message_with_contact_is_rejected(): void
    {
        $this->partner(1);
        $this->expectCoop('VALIDATION_FAILED', fn () => $this->svc()->send($this->partnerCtx(1), ['source' => 'search',
            'company_ref' => OutreachService::companyRef(self::CO), 'message' => '加我微信 abc12345 或打 13912345678']), 422);
    }

    public function test_no_outreach_hold_blocks_sending(): void
    {
        $this->partner(1);
        DB::table('pd_holds')->insert(['subject_id' => 1, 'kind' => 'NO_OUTREACH', 'until' => now()->addDays(30), 'reason' => '测试', 'created_at' => now(), 'updated_at' => now()]);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->send(1), 409, 'OUTREACH_HOLD');
    }
}
