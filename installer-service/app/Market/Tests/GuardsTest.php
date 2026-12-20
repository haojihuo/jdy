<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\DB;

/** 口令、跨企业、幂等、令牌与 W1 旁路 */
final class GuardsTest extends MarketTestBase
{
    public function test_token_required_and_separate_from_w1_token(): void
    {
        $this->getJson('/api/v1/internal/installer/market/tasks')->assertStatus(403);
        $this->getJson('/api/v1/internal/installer/market/tasks', ['X-Installer-Internal-Token' => 'test-installer-token'])->assertStatus(403);
        $this->getJson('/api/v1/internal/installer/market/tasks', $this->h())->assertOk();
        config(['installer_market.token' => '']);
        $this->getJson('/api/v1/internal/installer/market/tasks', $this->h())->assertStatus(403);
    }

    public function test_idempotency_cross_company_and_install_token_checks(): void
    {
        [, $signed] = $this->release();
        $tok = $this->market->issue('t-1', self::TGT, 5, $signed);
        $body = ['task_type' => 'install', 'company_id' => self::TGT, 'license_id' => 5, 'package_sha256' => $signed, 'idempotency_key' => 'lic5:install:1',
            'payload' => ['install_token' => $tok, 'bindings' => $this->bindings()]];
        $a = $this->postJson('/api/v1/internal/installer/market/tasks', $body, $this->h())->assertStatus(201)->json('data');
        $b = $this->postJson('/api/v1/internal/installer/market/tasks', $body, $this->h())->assertOk()->json('data');
        $this->assertSame($a['task_id'], $b['task_id']);
        $this->assertTrue($b['replayed']);
        $this->assertSame('market', $a['lane']);
        $this->assertNull(json_decode((string) DB::table('installer_tasks')->where('id', $a['task_id'])->value('payload'), true)['install_token'] ?? null, '令牌不落任务表');

        // 令牌是别的企业的 → 403；没令牌 → 422
        $tok2 = $this->market->issue('t-2', 33, 5, $signed);
        $this->postJson('/api/v1/internal/installer/market/tasks', ['idempotency_key' => 'k2', 'payload' => ['install_token' => $tok2]] + $body, $this->h())->assertStatus(403);
        $this->postJson('/api/v1/internal/installer/market/tasks', ['idempotency_key' => 'k3', 'payload' => []] + $body, $this->h())->assertStatus(422);

        $this->work();
        $instId = (int) DB::table('installer_tasks')->where('id', $a['task_id'])->first()?->id;
        $inst = (int) json_decode((string) DB::table('installer_tasks')->where('id', $a['task_id'])->value('result'), true)['installation_id'];
        // 跨企业：别家企业查任务 / 对实例下任务 → 404
        $this->getJson('/api/v1/internal/installer/market/tasks/'.$a['task_id'].'?company_id=33', $this->h())->assertStatus(404);
        $this->getJson('/api/v1/internal/installer/market/tasks/'.$a['task_id'].'?company_id='.self::TGT, $this->h())->assertOk()->assertJsonPath('data.status', 'SUCCEEDED');
        $this->task('uninstall', 33, ['installation_id' => $inst, 'uninstall_mode' => 'delete_now'], [], 404);
        $this->getJson('/api/v1/internal/installer/market/installations/'.$inst.'/data-volume?company_id=33', $this->h())->assertStatus(404);
        $this->getJson('/api/v1/internal/installer/market/managed-systems?company_id='.self::TGT, $this->h())->assertOk()->assertJsonPath('data.items', []);
        $this->assertGreaterThan(0, $instId);
    }

    public function test_market_kinds_created_through_w1_route_are_refused(): void
    {
        [, $signed] = $this->release();
        // W1 旧口直接拒收市场任务类型（总控批准改 TaskController 一处）
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'install', 'idempotency_key' => 'w1-bypass', 'payload' => ['company_id' => self::TGT, 'package_sha256' => $signed]], $this->token())
            ->assertStatus(422);
        $this->assertSame(0, DB::table('installer_tasks')->where('idempotency_key', 'w1-bypass')->count());
        $this->assertSame(0, DB::table('ins_installations')->count());
    }

    public function test_ms2_demo_trial_install_is_readonly_review_lane_and_events_carry_license(): void
    {
        [, $signed] = $this->release();
        $body = fn (string $k, int $company, string $tok) => ['task_type' => 'install', 'company_id' => $company, 'license_id' => 77, 'idempotency_key' => $k,
            'payload' => ['install_token' => $tok, 'mode' => 'MANAGED', 'lane' => 'review', 'demo' => true, 'readonly' => true, 'trial_no' => 'DTR20261207001', 'target' => [], 'operator_id' => 0]];
        // 非沙箱企业 → 403
        $this->postJson('/api/v1/internal/installer/market/tasks', $body('demo:x', self::TGT, $this->market->issue('d-0', self::TGT, 77, $signed, 'MANAGED')), $this->h())->assertStatus(403);
        $a = $this->postJson('/api/v1/internal/installer/market/tasks', $body('demo:DTR20261207001', self::SBX, $this->market->issue('d-1', self::SBX, 77, $signed, 'MANAGED')), $this->h())
            ->assertStatus(201)->json('data');
        $this->assertSame('review', $a['lane']);
        $p = json_decode((string) DB::table('installer_tasks')->where('id', $a['task_id'])->value('payload'), true);
        $this->assertTrue($p['sandbox'] && $p['demo'] && $p['readonly']);
        $this->assertSame(77, (int) $p['license_id']);
        $this->work();
        $t = DB::table('installer_tasks')->find($a['task_id']);
        $this->assertSame('SUCCEEDED', $t->status, (string) $t->result);
        $inst = DB::table('ins_installations')->where('company_id', self::SBX)->first();
        $this->assertSame([1, 1, 1, 'DTR20261207001'], [(int) $inst->sandbox, (int) $inst->demo, (int) $inst->readonly, $inst->trial_no]);
        $this->assertSame('停用', array_values($this->ports->rulesOf(self::SBX)->messages)[0]['status'], '只读演示不启用外发');
        foreach (array_filter($this->market->events, static fn ($e) => str_starts_with($e['type'], 'installation.')) as $e) {
            $this->assertSame(77, $e['license_id'], $e['type'].' 要带 license_id');
            $this->assertSame('DTR20261207001', $e['trial_no']);
        }
        $ok = $this->market->ofType('installation.succeeded');
        $this->assertCount(1, $ok);
        $this->assertTrue($ok[0]['data']['readonly'] && $ok[0]['data']['demo']);
        // 只读演示实例：升级 / 修复 / 导出一律 409，卸载照常
        $this->task('repair', self::SBX, ['installation_id' => (int) $inst->id], [], 409);
        $this->task('data_export', self::SBX, ['installation_id' => (int) $inst->id], [], 409);
        $this->task('uninstall', self::SBX, ['installation_id' => (int) $inst->id, 'uninstall_mode' => 'delete_now']);
    }

    public function test_unsigned_package_cannot_be_installed(): void
    {
        [$unsigned] = $this->release();
        $t = $this->installSigned($unsigned);
        $this->assertSame('FAILED', $t->status);
        $this->assertSame('PACKAGE_SIGNATURE_INVALID', $t->result['error']);
        $this->assertNotEmpty($this->market->ofType('installation.failed'));
    }
}
