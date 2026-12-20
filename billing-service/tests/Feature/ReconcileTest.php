<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 对账：平 → 0；篡改缓存余额 → 不平、冻结自动扣费、告警；结算跳过冻结企业 */
class ReconcileTest extends TestCase
{
    public function test_balanced_books_pass(): void
    {
        $this->fund(5, 10000, 300);
        $this->artisan('billing:reconcile')->assertExitCode(0);
        $this->assertTrue((bool) DB::table('reconcile_runs')->value('ok'));
    }

    public function test_tampered_wallet_is_detected_and_frozen(): void
    {
        $this->fund(5, 10000);
        DB::table('wallets')->where('company_id', 5)->update(['cash_cents' => 99999]);
        $this->artisan('billing:reconcile', ['--dry-run' => true])->assertExitCode(2);
        $this->assertFalse((bool) DB::table('company_settings')->where('company_id', 5)->value('auto_deduct_frozen'));

        $this->artisan('billing:reconcile')->assertExitCode(2);
        $this->assertTrue((bool) DB::table('company_settings')->where('company_id', 5)->value('auto_deduct_frozen'));
        $this->assertDatabaseHas('alerts', ['company_id' => 5, 'type' => 'RECONCILE_MISMATCH']);

        $r = $this->getJson('/api/v1/billing/admin/reconcile', $this->admin())->assertOk()->assertJsonPath('data.ok', false);
        $r->assertJsonPath('data.items.0.company_id', 5)->assertJsonPath('data.items.0.check', 'wallet_balance')
            ->assertJsonPath('data.items.0.expected', 10000)->assertJsonPath('data.items.0.actual', 99999)->assertJsonPath('data.items.0.status', 'OPEN');

        // 冻结期间按量结算不扣
        $this->putOn(5, 'PRO');
        DB::table('wallets')->where('company_id', 5)->update(['overage_pending_micros' => 50000]);
        $this->artisan('billing:settle', ['--no-sync' => true])->assertExitCode(0);
        $this->assertSame(50000, (int) DB::table('wallets')->where('company_id', 5)->value('overage_pending_micros'));

        // 核查后解冻：告警算已处理
        $this->putJson('/api/v1/billing/admin/companies/5/flags', ['auto_deduct_frozen' => false, 'remark' => '已核查'], $this->admin())->assertOk();
        $this->getJson('/api/v1/billing/admin/reconcile?status=OPEN', $this->admin())->assertOk()->assertJsonCount(0, 'data.items');
    }
}
