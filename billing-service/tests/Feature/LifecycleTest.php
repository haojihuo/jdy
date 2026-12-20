<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 到期 → 7 天宽限 → 免费版；试用一次；试用到期回免费版；内部无限版不过期 */
class LifecycleTest extends TestCase
{
    public function test_expiry_grace_then_free(): void
    {
        $this->putOn(5, 'PRO', '+1 day');
        $this->travel(2)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('PRO', $sub->edition_code);
        $this->assertSame('GRACE', $sub->status);
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertJsonPath('data.status', 'GRACE');

        $this->travel(7)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('FREE', $sub->edition_code);
        $this->assertSame('ACTIVE', $sub->status);
        $this->assertNull($sub->expires_at);
    }

    public function test_trial_once_then_back_to_free(): void
    {
        $this->postJson('/api/v1/billing/trial', [], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson('/api/v1/billing/trial', ['edition' => 'PRO'], $this->gw(5))->assertOk()->assertJsonPath('data.edition', 'PRO');
        $this->postJson('/api/v1/billing/trial', [], $this->gw(5))->assertStatus(409);
        $this->getJson('/api/v1/billing/overview', $this->gw(5))->assertOk()->assertJsonPath('data.status', 'TRIAL');

        $this->travel(15)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $this->assertSame('FREE', DB::table('subscriptions')->where('company_id', 5)->value('edition_code'));
        $this->postJson('/api/v1/billing/trial', [], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'TRIAL_USED');
    }

    public function test_internal_never_expires_and_unlimited(): void
    {
        $this->putOn(5, 'INTERNAL', null);
        $this->travel(3650)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $this->assertSame('INTERNAL', DB::table('subscriptions')->where('company_id', 5)->value('edition_code'));
        $e = $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertOk();
        $this->assertTrue($e->json('data.exempt'));
        $this->commit(5, 'ai_points', 10000000, 'big', ['strict' => true])->assertOk();
    }

    public function test_lazy_free_for_unknown_company(): void
    {
        $this->getJson('/api/v1/internal/billing/entitlements/4242', $this->internal(4242))->assertOk()
            ->assertJsonPath('data.edition', 'FREE')->assertJsonPath('data.exempt', false);
        $this->assertSame('FREE', DB::table('subscriptions')->where('company_id', 4242)->value('edition_code'));
    }
}
