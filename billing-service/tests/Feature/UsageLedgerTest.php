<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** FLOW 扣减顺序、幂等、预留、续用、按量结算、并发槽 */
class UsageLedgerTest extends TestCase
{
    private function pack(int $cid, string $meter, int $total, string $expires): int
    {
        return DB::table('pack_instances')->insertGetId([
            'company_id' => $cid, 'meter_key' => $meter, 'total' => $total, 'used' => 0, 'source' => 'GRANT',
            'starts_at' => now()->subDay(), 'expires_at' => now()->modify($expires), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function balanceMode(int $cid): void
    {
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE'], $this->gw($cid))->assertOk();
    }

    public function test_deduction_order_plan_then_packs_soonest_first(): void
    {
        $this->putOn(5, 'BASIC'); // ai_points 2000
        $late = $this->pack(5, 'ai_points', 500, '+300 days');
        $soon = $this->pack(5, 'ai_points', 300, '+10 days');
        $expired = $this->pack(5, 'ai_points', 999, '-1 day');

        $this->commit(5, 'ai_points', 1500, 'a')->assertOk()->assertJsonPath('data.charged_from.plan', 1500)->assertJsonPath('data.charged_from.pack', 0);
        $this->commit(5, 'ai_points', 900, 'b')->assertOk()
            ->assertJsonPath('data.charged_from.plan', 500)->assertJsonPath('data.charged_from.pack', 400)->assertJsonPath('data.overage_cents', 0);
        $this->assertSame(300, (int) DB::table('pack_instances')->where('id', $soon)->value('used'));
        $this->assertSame(100, (int) DB::table('pack_instances')->where('id', $late)->value('used'));
        $this->assertSame(0, (int) DB::table('pack_instances')->where('id', $expired)->value('used'));

        $e = $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5));
        $e->assertJsonPath('data.meters.ai_points.used', 2000)->assertJsonPath('data.meters.ai_points.pack_remaining', 400)->assertJsonPath('data.meters.ai_points.available', 400);

        // 套餐和包都用完、没开续用：402 QUOTA_EXCEEDED
        $this->commit(5, 'ai_points', 401, 'c', ['strict' => true])->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')
            ->assertJsonPath('data.meter', 'ai_points')->assertJsonPath('data.limit', 2000)->assertJsonPath('data.upgrade_to', 'PRO')->assertJsonPath('data.can_overage', false);
        $this->commit(5, 'ai_points', 400, 'd')->assertOk()->assertJsonPath('data.charged_from.pack', 400);
    }

    public function test_idempotent_commit(): void
    {
        $this->commit(5, 'ai_points', 50, 'same')->assertOk()->assertJsonPath('data.duplicate', false);
        $this->commit(5, 'ai_points', 50, 'same')->assertOk()->assertJsonPath('data.duplicate', true);
        $this->commit(5, 'ai_points', 70, 'same')->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.charged_from.plan', 50);
        $this->assertSame(50, (int) DB::table('usage_monthly')->where('company_id', 5)->value('used'));
        $this->assertSame(1, DB::table('usage_ledger')->where('company_id', 5)->count());
        // 同一个键在别的企业不冲突
        $this->commit(6, 'ai_points', 10, 'same')->assertOk()->assertJsonPath('data.duplicate', false);
    }

    public function test_reserve_commit_release(): void
    {
        $r = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 150, 'idempotency_key' => 'r1'], $this->internal(5, 'page-service'))
            ->assertOk()->assertJsonPath('data.granted', 150);
        $rid = $r->json('data.reservation_id');
        // 重复预留：同一个
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 150, 'idempotency_key' => 'r1'], $this->internal(5))
            ->assertOk()->assertJsonPath('data.reservation_id', $rid)->assertJsonPath('data.duplicate', true);
        // 剩 50，再预留 100 不够
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 100, 'idempotency_key' => 'r2'], $this->internal(5))
            ->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        // 不带预留的小额也只能用剩下的 50
        $this->commit(5, 'ai_points', 60, 'small', ['strict' => true])->assertStatus(402);
        // 带预留结算：实际用了 180，超出部分照记（用量已经发生）
        $this->commit(5, 'ai_points', 180, 'run1', ['reservation_id' => $rid])->assertOk()->assertJsonPath('data.charged_from.plan', 180);
        $m = DB::table('usage_monthly')->where('company_id', 5)->first();
        $this->assertSame(0, (int) $m->reserved);
        $this->assertSame(180, (int) $m->plan_used);
        $this->assertSame('COMMITTED', DB::table('reservations')->where('id', $rid)->value('status'));

        $r3 = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 20, 'idempotency_key' => 'r3'], $this->internal(5))->assertOk();
        $this->postJson('/api/v1/internal/billing/release', ['reservation_id' => $r3->json('data.reservation_id')], $this->internal(5))->assertOk()->assertJsonPath('data.released', true);
        $this->postJson('/api/v1/internal/billing/release', ['reservation_id' => $r3->json('data.reservation_id')], $this->internal(5))->assertOk()->assertJsonPath('data.released', false);
        $this->assertSame(0, (int) DB::table('usage_monthly')->where('company_id', 5)->value('reserved'));

        // 过期预留由 billing:settle 释放
        $r4 = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 10, 'ttl_seconds' => 1, 'idempotency_key' => 'r4'], $this->internal(5))->assertOk();
        $this->travel(5)->seconds();
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $this->assertSame('EXPIRED', DB::table('reservations')->where('id', $r4->json('data.reservation_id'))->value('status'));
        $this->assertSame(0, (int) DB::table('usage_monthly')->where('company_id', 5)->value('reserved'));
    }

    public function test_allow_over_records_even_when_exhausted(): void
    {
        $this->commit(5, 'survey_responses', 100, 's1')->assertOk();
        $this->commit(5, 'survey_responses', 1, 's2', ['strict' => true])->assertStatus(402);
        $this->commit(5, 'survey_responses', 1, 's3', ['allow_over' => true])->assertOk()->assertJsonPath('data.overflow', 1);
    }

    public function test_overage_accrues_micros_and_settles_gift_first(): void
    {
        $this->putOn(5, 'PRO'); // ai_points 10000，0.05 元/点
        $this->balanceMode(5);
        $this->fund(5, 1000, 300);
        $this->commit(5, 'ai_points', 10000, 'all')->assertOk();
        // 超出 100 点 = 100 × 50,000 微元 = 500 分
        $this->commit(5, 'ai_points', 100, 'over')->assertOk()
            ->assertJsonPath('data.charged_from.overage', 100)->assertJsonPath('data.overage_cents', 500)->assertJsonPath('data.overage_micros', 5000000);
        $this->assertSame(5000000, (int) DB::table('wallets')->where('company_id', 5)->value('overage_pending_micros'));

        Artisan::call('billing:settle', ['--no-sync' => true]);
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(0, (int) $w->gift_cents);   // 先扣赠送金 300
        $this->assertSame(800, (int) $w->cash_cents); // 再扣现金 200
        $this->assertSame(0, (int) $w->overage_pending_micros);
        $this->assertSame(5000000, (int) $w->overage_settled_micros);
    }

    public function test_sub_cent_remainder_carries_over(): void
    {
        $this->putOn(5, 'PRO'); // messages 100000，0.002 元/条 = 2000 微元
        $this->balanceMode(5);
        $this->fund(5, 100);
        DB::table('usage_monthly')->insert(['company_id' => 5, 'meter_key' => 'messages', 'month' => now()->format('Ym'), 'used' => 100000, 'plan_used' => 100000]);
        $this->commit(5, 'messages', 3, 'm1')->assertOk()->assertJsonPath('data.overage_micros', 6000);
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $this->assertSame(100, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->commit(5, 'messages', 3, 'm2')->assertOk();
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(99, (int) $w->cash_cents);
        $this->assertSame(2000, (int) $w->overage_pending_micros);
    }

    public function test_overage_insufficient_balance_and_suspend_then_resume(): void
    {
        $this->putOn(5, 'PRO');
        $this->balanceMode(5);
        DB::table('usage_monthly')->insert(['company_id' => 5, 'meter_key' => 'ai_points', 'month' => now()->format('Ym'), 'used' => 10000, 'plan_used' => 10000]);
        // 没余额：402 INSUFFICIENT_BALANCE
        $this->commit(5, 'ai_points', 100, 'x1', ['strict' => true])->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE')
            ->assertJsonPath('data.need_cents', 500)->assertJsonPath('data.balance_cents', 0);

        $this->fund(5, 200);
        // 预留之后实际超了：照记应付，结算时钱不够 → 停续用
        $rid = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 1, 'idempotency_key' => 'rr'], $this->internal(5))->assertOk()->json('data.reservation_id');
        $this->commit(5, 'ai_points', 39, 'x2', ['strict' => true])->assertOk(); // 39 + 预留 1 = 200 分正好
        $this->commit(5, 'ai_points', 100, 'x3', ['reservation_id' => $rid])->assertOk();
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(0, (int) $w->cash_cents);
        $this->assertGreaterThan(0, (int) $w->overage_pending_micros);
        $this->assertTrue((bool) DB::table('company_settings')->where('company_id', 5)->value('overage_suspended'));
        $this->assertDatabaseHas('alerts', ['company_id' => 5, 'type' => 'OVERAGE_SUSPENDED']);
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertJsonPath('data.overage_enabled', false);
        $this->commit(5, 'ai_points', 1, 'x4', ['strict' => true])->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE');

        // 充值入账（走转账审核）→ 先补扣，再恢复续用
        $rc = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 10000, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->json('data.recharge_no');
        $this->postJson("/api/v1/billing/recharges/{$rc}/receipt", ['file_id' => 1], $this->gw(5))->assertOk();
        $this->postJson("/api/v1/billing/admin/transfers/{$rc}/approve", [], $this->admin())->assertOk();
        $this->assertFalse((bool) DB::table('company_settings')->where('company_id', 5)->value('overage_suspended'));
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('overage_pending_micros'));
        $this->assertSame(10000 - 495, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_free_and_basic_cannot_overage(): void
    {
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE'], $this->gw(5))->assertStatus(403);
        $this->commit(5, 'ai_points', 201, 'f', ['strict' => true])->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED');
    }

    public function test_threshold_alerts(): void
    {
        $this->commit(5, 'ai_points', 160, 'a')->assertOk();
        $this->assertSame(1, DB::table('alerts')->where('company_id', 5)->where('type', 'QUOTA_THRESHOLD')->count());
        $this->commit(5, 'ai_points', 40, 'b')->assertOk();
        $this->commit(5, 'ai_points', 0, 'c')->assertOk();
        $this->assertSame(2, DB::table('alerts')->where('company_id', 5)->where('type', 'QUOTA_THRESHOLD')->count());
        $o = $this->getJson('/api/v1/billing/overview', $this->gw(5, 11, 'member'))->assertOk();
        $this->assertSame(2, $o->json('data.unread_alerts'));
    }

    public function test_concurrency_slots(): void
    {
        $acq = fn (string $slot) => $this->postJson('/api/v1/internal/billing/concurrency/acquire', ['meter' => 'ai_concurrent_runs', 'slot_key' => $slot, 'ttl_seconds' => 60], $this->internal(5));
        $acq('a')->assertOk()->assertJsonPath('data.acquired', true);
        $acq('a')->assertOk()->assertJsonPath('data.renewed', true);
        $acq('b')->assertStatus(409)->assertJsonPath('code', 'CONCURRENCY_LIMIT')->assertJsonPath('data', ['meter' => 'ai_concurrent_runs', 'limit' => 1]);
        $this->postJson('/api/v1/internal/billing/concurrency/release', ['meter' => 'ai_concurrent_runs', 'slot_key' => 'a'], $this->internal(5))->assertOk()->assertJsonPath('data.released', true);
        $acq('b')->assertOk();
        // 过期的槽不占名额
        $this->travel(2)->minutes();
        $acq('c')->assertOk();
        // FREE 的在线文档同时编辑 = 0
        $this->postJson('/api/v1/internal/billing/concurrency/acquire', ['meter' => 'wps_concurrency', 'slot_key' => 'doc1'], $this->internal(5))->assertStatus(409);
    }

    public function test_commit_never_blocks_by_default_and_tolerates_bad_reservations(): void
    {
        // FREE ai_points 200：不带 strict 超了照记（overflow），带 strict 才 402
        $this->commit(5, 'ai_points', 250, 'over')->assertOk()->assertJsonPath('data.overflow', 50);
        $this->commit(5, 'ai_points', 1, 'strict', ['strict' => true])->assertStatus(402);
        // 不存在的预留：照记
        $this->commit(5, 'ai_points', 3, 'ghost', ['reservation_id' => 999999])->assertOk()->assertJsonPath('data.duplicate', false);
        // 已释放的预留、过期的预留：照记，同一个键只记一次
        $rid = $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'page_builds', 'qty' => 2, 'idempotency_key' => 'r1'], $this->internal(5))->assertOk()->json('data.reservation_id');
        $this->postJson('/api/v1/internal/billing/release', ['reservation_id' => $rid], $this->internal(5))->assertOk();
        $this->commit(5, 'page_builds', 2, 'released', ['reservation_id' => $rid])->assertOk();
        $this->commit(5, 'page_builds', 2, 'released', ['reservation_id' => $rid])->assertOk()->assertJsonPath('data.duplicate', true);
        // 计量项和预留对不上：也照记（按不带预留）
        $this->commit(5, 'ai_points', 1, 'mismatch', ['reservation_id' => $rid])->assertOk();
        $this->assertSame(1, DB::table('usage_ledger')->where('company_id', 5)->where('idempotency_key', 'released')->count());
        $this->assertSame(250 + 3 + 1, (int) DB::table('usage_monthly')->where('company_id', 5)->where('meter_key', 'ai_points')->value('used'));
    }

    public function test_decimal_qty_carries_fraction(): void
    {
        $this->putOn(5, 'PRO');
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => 0.4, 'idempotency_key' => 'd1'], $this->internal(5))
            ->assertOk()->assertJsonPath('data.qty', 0)->assertJsonPath('data.qty_input', '0.4');
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => '0.6001', 'idempotency_key' => 'd2'], $this->internal(5))
            ->assertOk()->assertJsonPath('data.qty', 1);
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => 2.9999, 'idempotency_key' => 'd3'], $this->internal(5))
            ->assertOk()->assertJsonPath('data.qty', 3);
        $m = DB::table('usage_monthly')->where('company_id', 5)->where('meter_key', 'ai_points')->first();
        $this->assertSame(4, (int) $m->used);
        $this->assertSame(0, (int) $m->frac_units);
        // 超过 4 位小数：422
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => '1.23456', 'idempotency_key' => 'd4'], $this->internal(5))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        // 预留 / 检查：向上取整
        $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => 0.5, 'idempotency_key' => 'rv'], $this->internal(5))
            ->assertOk()->assertJsonPath('data.granted', 1);
    }
}
