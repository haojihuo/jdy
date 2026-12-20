<?php

namespace Tests\Modules\License;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\License\Services\LicenseSweep;
use App\Modules\License\Services\Licenses;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 授权：幂等发放、K15 / C3 状态推进、运行时快照与工具授权形状（MG.md §4）、跨企业、安装令牌一次性、installer 事件 */
class LicenseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['task_id' => 'T1']])]);
    }

    private function grant(array $spec = []): int
    {
        [$pid] = $this->makeProduct();

        return app(Licenses::class)->grant($spec + ['company_id' => 5, 'product_id' => $pid, 'type' => 'SUBSCRIPTION', 'mode' => 'MANAGED', 'source' => 'ORDER', 'source_ref' => 'r'.random_int(1, 1e9),
            'expires_at' => Clock::now()->addDays(10)->format('Y-m-d H:i:s')]);
    }

    public function test_grant_is_idempotent_by_source_ref(): void
    {
        [$pid] = $this->makeProduct();
        $l = app(Licenses::class);
        $a = $l->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'same']);
        $b = $l->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ORDER', 'source_ref' => 'same']);
        $this->assertSame($a, $b);
        $this->assertSame(1, DB::table('lic_licenses')->count());
        $this->assertNotNull(DB::table('lic_licenses')->where('id', $a)->value('update_until'));
    }

    public function test_k15_subscription_lifecycle(): void
    {
        $id = $this->grant();
        $sweep = app(LicenseSweep::class);
        $states = [];
        $base = Clock::now();
        foreach ([11, 11 + 7 + 1, 11 + 7 + 30 + 2, 11 + 7 + 30 + 180 + 3] as $days) {
            $this->travelTo($base->addDays($days));
            $sweep->run();
            $states[] = DB::table('lic_licenses')->where('id', $id)->value('state');
        }
        $this->travelBack();
        $this->assertSame(['GRACE', 'READONLY', 'SUSPENDED', 'EXPIRED'], $states);
        $this->assertGreaterThanOrEqual(4, DB::table('lic_events')->where('license_id', $id)->count());
    }

    public function test_c3_trial_frozen_then_expired(): void
    {
        $id = $this->grant(['type' => 'TRIAL']);
        $base = Clock::now();
        $this->travelTo($base->addDays(11));
        app(LicenseSweep::class)->run();
        $this->assertSame('TRIAL_FROZEN', DB::table('lic_licenses')->where('id', $id)->value('state'));
        $this->travelTo($base->addDays(11 + 16));
        app(LicenseSweep::class)->run();
        $this->travelBack();
        $this->assertSame('EXPIRED', DB::table('lic_licenses')->where('id', $id)->value('state'));
    }

    public function test_extend_restores_active_and_is_idempotent(): void
    {
        $id = $this->grant();
        DB::table('lic_licenses')->where('id', $id)->update(['state' => 'READONLY']);
        $until = Clock::now()->addYear()->format('Y-m-d H:i:s');
        app(Licenses::class)->extend($id, $until, 'renew:1');
        app(Licenses::class)->extend($id, Clock::now()->addYears(5)->format('Y-m-d H:i:s'), 'renew:1');
        $l = DB::table('lic_licenses')->where('id', $id)->first();
        $this->assertSame('ACTIVE', $l->state);
        $this->assertSame($until, (string) $l->expires_at);
    }

    public function test_runtime_snapshot_and_tool_license_shapes(): void
    {
        $id = $this->grant();
        DB::table('lic_installations')->insert(['installation_id' => 'I1', 'license_id' => $id, 'company_id' => 5, 'product_id' => 1, 'system_ids' => json_encode([501]),
            'tool_ids' => json_encode(['tool-9']), 'mode' => 'MANAGED', 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lic_licenses')->where('id', $id)->update(['state' => 'READONLY', 'state_changed_at' => now()]);
        $d = $this->getJson('/api/v1/internal/market/runtime-snapshot?company_id=5', $this->internal('gateway'))->assertOk()->assertJsonPath('code', 'OK')->json('data');
        $this->assertArrayHasKey('version', $d);
        $this->assertSame('READONLY', $d['systems']['501']['state']);
        $this->assertSame('MANAGED', $d['systems']['501']['mode']);
        $this->assertSame($id, $d['systems']['501']['license_id']);
        $this->assertNotEmpty($d['systems']['501']['readonly_since']);
        $this->assertSame([], (array) $this->getJson('/api/v1/internal/market/runtime-snapshot?company_id=6', $this->internal())->json('data.systems'));
        $t = $this->getJson('/api/v1/internal/market/tool-license?company_id=5&tool_id=tool-9', $this->internal('ai'))->assertOk()->json('data');
        $this->assertSame(['tool_id' => 'tool-9', 'allowed' => false, 'state' => 'READONLY', 'license_id' => $id], array_intersect_key($t, array_flip(['tool_id', 'allowed', 'state', 'license_id'])));
        $this->getJson('/api/v1/internal/market/tool-license?company_id=6&tool_id=tool-9', $this->internal('ai'))->assertJsonPath('data.allowed', true)->assertJsonPath('data.market_tool', false);
    }

    public function test_cross_company_and_install_permissions(): void
    {
        $id = $this->grant(['type' => 'PERPETUAL', 'mode' => 'COPY', 'expires_at' => null]);
        $this->getJson("/api/v1/market/licenses/{$id}", $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system']], $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5, 12, 'admin'))->assertStatus(403);
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertOk()->assertJsonPath('data.task_id', 'T1');
        // 同一授权已有运行中的安装任务
        $this->postJson("/api/v1/market/licenses/{$id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'INSTALL_IN_PROGRESS');
        $this->putJson("/api/v1/market/licenses/{$id}/seats", ['user_ids' => [1]], $this->gw(5, 12, 'admin'))->assertStatus(403);
    }

    public function test_install_token_is_one_time_and_installer_events_are_company_scoped(): void
    {
        $id = $this->grant(['type' => 'PERPETUAL', 'mode' => 'COPY', 'expires_at' => null]);
        $l = DB::table('lic_licenses')->where('id', $id)->first();
        $token = app(\App\Modules\License\Services\Installations::class)->issueToken($l, 1, str_repeat('a', 64));
        $this->getJson('/api/v1/internal/market/install-token/verify?token='.$token, $this->internal('installer'))->assertOk()->assertJsonPath('data.license_id', $id);
        $this->getJson('/api/v1/internal/market/install-token/verify?token='.$token, $this->internal('installer'))->assertStatus(409);
        // 别的企业的事件不能改这份授权的实例
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'e1', 'type' => 'installation.succeeded', 'company_id' => 6, 'license_id' => $id,
            'installation_id' => 'X1', 'data' => ['system_ids' => [1]]], $this->internal('installer'))->assertOk();
        $this->assertSame(0, DB::table('lic_installations')->count());
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'e2', 'type' => 'installation.succeeded', 'company_id' => 5, 'license_id' => $id,
            'installation_id' => 'X2', 'data' => ['system_ids' => [1]]], $this->internal('installer'))->assertOk();
        $this->assertSame(1, DB::table('lic_installations')->where('license_id', $id)->count());
        // 同 event_uid 重投不重复处理
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'e2', 'type' => 'installation.succeeded', 'company_id' => 5, 'license_id' => $id], $this->internal('installer'))
            ->assertJsonPath('data.items.0.accepted', false);
    }

    public function test_k7_partner_exit_schedules_copy_conversion(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $id = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'type' => 'SUBSCRIPTION', 'mode' => 'MANAGED', 'source' => 'ORDER', 'source_ref' => 'k7',
            'expires_at' => Clock::now()->addDays(10)->format('Y-m-d H:i:s')]);
        $this->postJson('/api/v1/internal/market/partner-events', ['event_uid' => 'm1', 'type' => 'membership.exited', 'subject_id' => 7], $this->internal('partner'))->assertOk();
        $this->assertSame('LOCKED', DB::table('mkt_products')->where('id', $pid)->value('status'));
        $this->assertNotNull(DB::table('lic_licenses')->where('id', $id)->value('copy_convert_at'));
        app(LicenseSweep::class)->run();
        $l = DB::table('lic_licenses')->where('id', $id)->first();
        $this->assertSame('COPY', $l->mode);
        $this->assertNotNull($l->converted_at);
    }

    public function test_edition_gifts_respect_partner_switch(): void
    {
        [$self] = $this->makeProduct();
        [$partner] = $this->makeProduct(['owner_partner_id' => 7]);
        $body = ['company_id' => 5, 'order_no' => 'B1', 'items' => [['product_id' => $self], ['product_id' => $partner]]];
        // MD 安全复核：公共市场内部口令发不了赠品授权，只认 billing 专用口令
        $this->postJson('/api/v1/internal/market/edition-gifts', $body, $this->internal('ai-service'))->assertStatus(403);
        $this->assertSame(0, DB::table('lic_licenses')->where('source', 'EDITION_GIFT')->count());
        $billing = ['X-Market-Internal-Token' => 'test-billing-callback-token', 'X-Service-Name' => 'billing-service'];
        $d = $this->postJson('/api/v1/internal/market/edition-gifts', $body, $billing)
            ->assertOk()->json('data.items');
        $this->assertSame(['GRANTED', 'SKIPPED'], array_column($d, 'status'));
        $this->assertSame('COPY', DB::table('lic_licenses')->where('source', 'EDITION_GIFT')->value('mode'));
        $this->getJson('/api/v1/internal/market/edition-gifts/deductions?company_id=5&order_no=B1', $billing)->assertOk()->assertJsonPath('data.deduct_cents', 0);
    }

    /** ME（S4）：安装事件 / 安装令牌核验只认 installer 专用口令；公共内部口令（网关、ai、partner…都有）一律 403，事件不落地 */
    public function test_installer_events_need_installer_token(): void
    {
        $ev = ['event_uid' => 'forge1', 'type' => 'installation.succeeded', 'company_id' => 5, 'license_id' => 1, 'installation_id' => 'F1', 'data' => ['system_ids' => [1]]];
        $this->postJson('/api/v1/internal/market/installer-events', $ev, $this->internal('gateway'))->assertStatus(403);
        $this->postJson('/api/v1/internal/market/installer-events', $ev, ['X-Market-Internal-Token' => 'test-internal-token', 'X-Service-Name' => 'installer'])->assertStatus(403);
        $this->getJson('/api/v1/internal/market/install-token/verify?token=x', ['X-Market-Internal-Token' => 'test-internal-token', 'X-Service-Name' => 'installer'])->assertStatus(403);
        $this->assertSame(0, DB::table('lic_installations')->count());
        // 公共口令照样能走别的内部口（快照）
        $this->getJson('/api/v1/internal/market/runtime-snapshot?company_id=5', $this->internal('gateway'))->assertOk();
        // 专用口令能进
        $this->postJson('/api/v1/internal/market/installer-events', $ev, $this->internal('installer'))->assertOk();
    }
}
