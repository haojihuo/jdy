<?php

namespace Tests\Modules\Trial;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · Trial：开关默认关；建沙箱 → 演示授权发给沙箱企业 → MI install（lane review）→ 就绪；72 小时销毁；上限；越权 */
class TrialTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
    }

    public function test_trial_lifecycle(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5))->assertStatus(403)->assertJsonPath('data.feature', 'demo_trial');
        Features::override(['demo_trial' => true]);
        $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5, 11, 'member'))->assertStatus(403);
        $no = $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5))->assertOk()->json('data.trial_no');
        $this->outbox();
        $t = DB::table('mkd_trials')->where('trial_no', $no)->first();
        $this->assertSame('INSTALLING', $t->status);
        $this->assertSame(9001, (int) $t->sandbox_company_id);
        $l = DB::table('lic_licenses')->where('id', $t->license_id)->first();
        $this->assertSame([9001, 'TRIAL', 'MANAGED', 'DEMO'], [(int) $l->company_id, $l->type, $l->mode, $l->source]);
        $this->assertFalse(DB::table('lic_licenses')->where('company_id', 5)->exists()); // 客户企业里不装任何东西
        Http::assertSent(fn ($r) => str_contains($r->url(), 'installer.test') && $r['task_type'] === 'install' && $r['company_id'] === 9001 && $r['payload']['lane'] === 'review' && $r['payload']['demo'] === true);
        $this->getJson("/api/v1/market/trials/$no", $this->gw(6))->assertStatus(404);
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'd1', 'type' => 'installation.succeeded', 'company_id' => 9001, 'task_id' => $t->task_id,
            'license_id' => $t->license_id, 'installation_id' => 'INSD1'], $this->internal('installer'))->assertOk();
        $this->getJson("/api/v1/market/trials/$no", $this->gw(5))->assertOk()->assertJsonPath('data.status', 'READY')->assertJsonPath('data.entry_available', false);
        // 72 小时后销毁：收回授权 + partner 删沙箱
        $this->travel(73)->hours();
        $this->artisan('market:trial-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('DESTROYED', DB::table('mkd_trials')->where('trial_no', $no)->value('status'));
        $this->assertSame('REVOKED', DB::table('lic_licenses')->where('id', $t->license_id)->value('state'));
        $this->assertContains(['trial-sandboxes', 'DELETE'], array_map(fn ($c) => [$c[0], $c[1]], $this->fulfilCalls));
    }

    public function test_sandbox_disabled_fails_and_limits(): void
    {
        Features::override(['demo_trial' => true]);
        [$pid] = $this->makeProduct();
        $this->fulfil['trial-sandboxes'] = fn () => Http::response(['code' => 'FEATURE_DISABLED', 'message' => 'off', 'data' => ['feature' => 'sandbox']], 403);
        $no = $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5))->assertOk()->json('data.trial_no');
        $this->outbox();
        $t = DB::table('mkd_trials')->where('trial_no', $no)->first();
        $this->assertContains($t->status, ['FAILED', 'DESTROYED']);
        $this->assertSame('沙箱功能暂未开放', $t->error);
        // 同一商品 30 天最多 2 次
        $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5))->assertOk();
        $this->postJson('/api/v1/market/trials', ['product_id' => $pid], $this->gw(5))->assertStatus(422);
    }
}
