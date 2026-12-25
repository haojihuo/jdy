<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectConfigChangesMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Support\Jdy2\ConfigChangeCatalog;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2OpsSecondFactor;
use App\Support\Jdy2\OpsConfigSnapshot;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 平台后台 Y5：配置变更单（overlay 新增文件）—— /api/v1/ops/config-changes*、「配置变更单」菜单、登记表白名单策略、职责分离、2FA 桩。
 *
 * 跑法（网关目录下）：php artisan test --filter=Jdy2ConfigChangeGatewayTest
 * 表只建本包这一个迁移（sqlite :memory: 或测试库）；Http::fake 假装 users / company；登记表与快照写到 sys_get_temp_dir() 下。
 * 不同员工 = 不同的 Bearer（假 /auth/me 按 token 里的数字返回 user_id）。
 */
class Jdy2ConfigChangeGatewayTest extends TestCase
{
    private string $dir = '';

    /** 同 W4：先建 HTTP Kernel 再启动 Provider，overlay 往 api 组加的中间件才留得住 */
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->dir = sys_get_temp_dir().'/jdy2-y5-gw-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_ops_config.enabled' => true,
            'jdy2_ops_config.status_file' => $this->dir.'/config-status.json',
            'jdy2_ops_config.probe_dir' => $this->dir.'/probe',
            'jdy2_ops_config.stale_seconds' => 900,
            'jdy2_config_changes.enabled' => true,
            'jdy2_config_changes.executor_enabled' => true,
            'jdy2_config_changes.registry_file' => $this->dir.'/config-registry.json',
            'jdy2_log.enabled' => false,
            // Y1 合入后：ops.perm 的 stepup=always 行会先 428；这里关掉它，只测本模块自己的 2FA 判定（428 另有一条测试）
            'jdy2_ops.enforce' => 'off',
            'jdy2_ops.stepup_enforce' => 'off',
            'jdy2_ops.verify_secret' => self::OVT_SECRET,
        ]);
        OpsConfigSnapshot::flush();
        ConfigChangeCatalog::flush();
        Schema::dropIfExists('ops_config_changes');
        (require base_path('database/migrations/2026_12_08_700001_create_ops_config_changes_table.php'))->up();
        $this->writeRegistry();
        $this->writeSnapshot(['JDY2_CUSTOMER_CENTER_ENABLED' => 'true', 'JDY2_AI_WORKERS' => '2']);
        $this->bind2fa(true);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('ops_config_changes');
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    // ------------------------------------------------------------------ 夹具

    private function registry(): array
    {
        $ch = fn (array $values, string $script) => ['values' => $values, 'script' => $script, 'level' => 'L3', 'why' => 't'];

        return ['version' => 't', 'sources' => [], 'modules' => [
            ['id' => 'custops', 'title' => '客户中心', 'keys' => [
                ['k' => 'conf:JDY2_CUSTOMER_CENTER_ENABLED', 'label' => '客户中心开关', 'type' => 'bool', 'change' => $ch(['true', 'false'], '32-custops-service.sh')],
            ]],
            ['id' => 'ai-quota', 'title' => 'AI', 'keys' => [
                ['k' => 'conf:JDY2_AI_WORKERS', 'label' => '生成 worker 数', 'type' => 'int', 'change' => $ch(['1', '2', '3', '4'], '08-ai-service.sh')],
                // 下面这些都必须被策略丢掉
                ['k' => 'conf:JDY2_REGISTER_MODE', 'label' => '注册模式', 'change' => $ch(['open', 'closed'], '30-partner-promo.sh')],
                ['k' => 'conf:JDY2_DB_PASS', 'label' => '库口令', 'change' => $ch(['x1'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_HS_MENU_INJECT', 'label' => 'hardsys', 'change' => $ch(['true'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_MARKET_ENABLED', 'label' => '市场', 'change' => $ch(['true'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_PARTNER_PROMO_VIDEO_ENABLED', 'label' => '推广', 'change' => $ch(['true'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_OPS_CONFIG_EXECUTOR_ENABLED', 'label' => '执行器', 'change' => $ch(['true'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_GATEWAY_TOKEN_ENFORCE', 'label' => '强制', 'change' => $ch(['false'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_AI_TOOL_WORKERS', 'label' => '坏值', 'change' => $ch(['1', '2;reboot'], '18-ai-tool-worker.sh')],
                ['k' => 'conf:JDY2_LOG_DIGEST_SLOW_MS', 'label' => '坏脚本', 'change' => $ch(['1000'], '10-hardsys.sh')],
                ['k' => 'conf:JDY2_LOG_SYNC_ENABLED', 'label' => '路径脚本', 'change' => $ch(['true'], '../../bin/sh')],
                ['k' => 'ai:AI_PROVIDER', 'label' => '不是 jdy2.conf', 'change' => $ch(['kimi'], '08-ai-service.sh')],
                ['k' => 'conf:JDY2_AI_PRIMARY', 'label' => '密钥标记', 'secret' => true, 'change' => $ch(['kimi'], '08-ai-service.sh')],
            ]],
        ]];
    }

    private function writeRegistry(?array $reg = null): void
    {
        file_put_contents($this->dir.'/config-registry.json', json_encode($reg ?? $this->registry(), JSON_UNESCAPED_UNICODE));
        ConfigChangeCatalog::flush();
    }

    /** @param array<string, string|null> $values null = MISSING */
    private function writeSnapshot(array $values, ?int $ts = null): void
    {
        $keys = [];
        foreach ($values as $k => $v) {
            $keys[] = ['src' => 'conf', 'key' => $k, 'label' => $k, 'secret' => false, 'state' => $v === null ? 'MISSING' : 'SET'] + ($v === null ? [] : ['value' => $v]);
        }
        file_put_contents($this->dir.'/config-status.json', json_encode([
            'schema' => 1, 'generated_ts' => $ts ?? time() - 10, 'generated_at' => 'x',
            'modules' => [['id' => 'custops', 'title' => 't', 'group' => 'g', 'kind' => 'env', 'status' => 'green', 'keys' => $keys]],
        ]));
        OpsConfigSnapshot::flush();
    }

    private function bind2fa(?bool $ok): void
    {
        app()->forgetInstance(Jdy2OpsSecondFactor::BINDING);
        unset(app()[Jdy2OpsSecondFactor::BINDING]);
        if ($ok !== null) {
            app()->instance(Jdy2OpsSecondFactor::BINDING, fn (Request $r, int $staff, string $token): bool => $ok && $token === 'totp-ok-'.$staff);
        }
    }

    private function fakeDownstream(string $identity = '企业超级管理员', bool $platform = true, int $companyId = 1): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
        GatewayIdentity::flushMemo();
        Cache::flush();
        Http::fake(function (ClientRequest $request) use ($companyId, $identity, $platform) {
            $url = $request->url();
            $uid = preg_match('/\|u(\d+)/', (string) ($request->header('Authorization')[0] ?? ''), $m) ? (int) $m[1] : 5;
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => $uid, 'company_id' => $companyId, 'username' => 'staff'.$uid, 'identity' => $identity, 'company_status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $platform, 'readonly' => false, 'status' => 'active'], 200);
            }
            if (str_contains($url, 'company.stub') && str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $identity === '企业超级管理员' ? 'super_admin' : 'admin', 'perm_keys' => []], 200);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    private const OVT_SECRET = 'y5-test-ovt-secret';

    private static function y1(): bool
    {
        return class_exists(Jdy2OpsSecondFactor::STEPUP_CLASS);
    }

    /** 登录用户 $uid 的 2FA 凭证：Y1 在 → 真 ovt1 令牌（同 OpsStepUp::check）；不在 → 假校验方认的 totp-ok-<uid> */
    private function token(int $uid, ?int $sid = null): string
    {
        if (! self::y1()) {
            return 'totp-ok-'.$uid;
        }
        $b64 = fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $now = time();
        $payload = $b64((string) json_encode(['sid' => $sid ?? $uid, 'uid' => $uid, 'iat' => $now, 'exp' => $now + 300, 'jti' => bin2hex(random_bytes(6))]));

        return 'ovt1.'.$payload.'.'.$b64(hash_hmac('sha256', 'ovt1.'.$payload, self::OVT_SECRET, true));
    }

    private function who(int $uid, bool $with2fa = true): self
    {
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->flushHeaders();
        $h = ['Authorization' => 'Bearer 1|u'.$uid, 'Accept' => 'application/json'];
        if ($with2fa) {
            $h['X-Ops-Verify-Token'] = $this->token($uid);
        }

        return $this->withHeaders($h);
    }

    private function submit(int $uid = 5, string $key = 'JDY2_CUSTOMER_CENTER_ENABLED', string $value = 'false'): \Illuminate\Testing\TestResponse
    {
        return $this->who($uid)->postJson('/api/v1/ops/config-changes', ['key' => $key, 'value' => $value, 'reason' => '演练：先关客户中心']);
    }

    // ------------------------------------------------------------------ 权限

    public function test_requires_login_and_platform_admin(): void
    {
        Http::fake(fn () => Http::response(['message' => 'Unauthenticated.'], 401));
        $this->getJson('/api/v1/ops/config-changes')->assertStatus(401);
        $this->postJson('/api/v1/ops/config-changes', [])->assertStatus(401);

        $this->fakeDownstream('企业成员');
        $this->who(5)->getJson('/api/v1/ops/config-changes')->assertStatus(403);
        $this->submit()->assertStatus(403);

        $this->fakeDownstream('企业超级管理员', false, 12);
        $this->who(5)->getJson('/api/v1/ops/config-changes/catalog')->assertStatus(403);
        $this->assertContains($this->who(5)->getJson('/api/v1/ops//config-changes')->status(), [403, 404]);   // 双斜杠变体（FD4）
        $this->submit()->assertStatus(403);
        $this->assertSame(0, DB::table('ops_config_changes')->count());
    }

    public function test_disabled_is_404(): void
    {
        $this->fakeDownstream();
        config(['jdy2_config_changes.enabled' => false]);
        $this->who(5)->getJson('/api/v1/ops/config-changes/catalog')->assertStatus(404);
        $this->submit()->assertStatus(404);
    }

    // ------------------------------------------------------------------ 目录：白名单 × 写死策略

    public function test_catalog_only_exposes_policy_clean_keys(): void
    {
        $this->fakeDownstream();
        $r = $this->who(5)->getJson('/api/v1/ops/config-changes/catalog')->assertOk()
            ->assertJsonPath('data.executor_enabled', true)->assertJsonPath('data.required_approvals', 2)
            ->assertJsonPath('data.second_factor_header', 'X-Ops-Verify-Token');
        $keys = array_column($r->json('data.keys'), 'key');
        $this->assertSame(['JDY2_AI_WORKERS', 'JDY2_CUSTOMER_CENTER_ENABLED'], $keys);
        $this->assertSame(['state' => 'SET', 'value' => 'true'], $r->json('data.keys.1.current'));
        $this->assertSame('L3', $r->json('data.keys.0.level'));
    }

    public function test_policy_rejects_dangerous_keys_even_if_registered(): void
    {
        foreach (['JDY2_REGISTER_MODE', 'JDY2_DB_PASS', 'JDY2_HS_MENU_INJECT', 'JDY2_MARKET_ENABLED', 'JDY2_PARTNER_REFERRAL', 'JDY2_PROMO_STORAGE',
            'JDY2_OPS_CONFIG_EXECUTOR_ENABLED', 'JDY2_GW_THROTTLE', 'JDY2_GATEWAY_TOKEN_ENFORCE', 'JDY2_OSS_OWNERSHIP_GUARD', 'JDY2_DOMAIN',
            'JDY2_BACKUP_KEEP_DAYS', 'JDY2_AUTO_UPDATE', 'JDY2_WPS_APP_ID_KEY', 'jdy2_lower', 'JDY2_A', 'JDY2_X;rm', "JDY2_X\nY"] as $k) {
            $this->assertFalse(ConfigChangeCatalog::keyAllowed($k), $k);
        }
        foreach (['JDY2_CUSTOMER_CENTER_ENABLED', 'JDY2_AI_WORKERS', 'JDY2_AI_TOOL_WORKERS', 'JDY2_LOG_DIGEST_SLOW_MS', 'JDY2_LOG_PARTITION_MONTHS_AHEAD'] as $k) {
            $this->assertTrue(ConfigChangeCatalog::keyAllowed($k), $k);
        }
    }

    public function test_unreadable_registry_fails_closed(): void
    {
        $this->fakeDownstream();
        @unlink($this->dir.'/config-registry.json');
        ConfigChangeCatalog::flush();
        $this->who(5)->getJson('/api/v1/ops/config-changes/catalog')->assertOk()->assertJsonPath('data.keys', []);
        $this->submit()->assertStatus(422)->assertJsonPath('code', 'KEY_NOT_ALLOWED');
        file_put_contents($this->dir.'/config-registry.json', '{broken');
        ConfigChangeCatalog::flush();
        $this->submit()->assertStatus(422)->assertJsonPath('code', 'KEY_NOT_ALLOWED');
    }

    // ------------------------------------------------------------------ 提交

    public function test_submit_validation(): void
    {
        $this->fakeDownstream();
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_REGISTER_MODE', 'value' => 'open', 'reason' => '想开放注册'])
            ->assertStatus(422)->assertJsonPath('code', 'KEY_NOT_ALLOWED');
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '2; reboot', 'reason' => '注入一下看看'])
            ->assertStatus(422)->assertJsonPath('code', 'VALUE_NOT_ALLOWED');
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '9', 'reason' => '越界值试试'])
            ->assertStatus(422)->assertJsonPath('code', 'VALUE_NOT_ALLOWED');
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => ['3'], 'reason' => '数组'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_INPUT');
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => '短'])
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->who(5)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '2', 'reason' => '与当前值相同'])
            ->assertStatus(422)->assertJsonPath('code', 'NO_CHANGE');
        $this->assertSame(0, DB::table('ops_config_changes')->count());
    }

    public function test_executor_disabled_blocks_submit_and_approve(): void
    {
        $this->fakeDownstream();
        $id = $this->submit()->assertStatus(201)->json('data.id');
        config(['jdy2_config_changes.executor_enabled' => false]);
        $this->submit(5, 'JDY2_AI_WORKERS', '3')->assertStatus(409)->assertJsonPath('code', 'EXECUTOR_DISABLED');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'EXECUTOR_DISABLED');
        $this->who(6)->getJson('/api/v1/ops/config-changes/catalog')->assertJsonPath('data.executor_enabled', false);
        $this->who(6)->getJson("/api/v1/ops/config-changes/{$id}")->assertOk()->assertJsonPath('data.actions.approve', false);
        // 拒绝 / 撤回仍可用
        $this->who(5)->postJson("/api/v1/ops/config-changes/{$id}/withdraw")->assertOk()->assertJsonPath('data.status', 'withdrawn');
    }

    public function test_second_factor_required_fail_closed(): void
    {
        $this->fakeDownstream();
        $this->bind2fa(null);   // Y1 没上线：没有校验方（Y1 的 OpsStepUp 已合入时它就是校验方，假凭证照样 403）
        if (! self::y1()) {
            $this->submit()->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_UNAVAILABLE');
        }
        $this->bind2fa(true);
        $this->who(5, false)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => '没带凭证头'])
            ->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_REQUIRED');
        $this->who(5, false)->withHeaders(['X-Ops-Verify-Token' => $this->token(6)])   // 别人的凭证
            ->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => '借别人的凭证'])
            ->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_REQUIRED');
        $this->who(5, false)->withHeaders(['X-Ops-Verify-Token' => substr($this->token(5), 0, -2).'xx'])   // 签名被改
            ->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => '伪造的凭证'])
            ->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_REQUIRED');
        $this->assertSame(0, DB::table('ops_config_changes')->count());
        if (self::y1()) {
            // Y1 在：校验方就是 OpsStepUp，容器里的假校验方不起作用；ops.perm 开着时 stepup=always 在任何模式都先 428
            config(['jdy2_ops.stepup_enforce' => 'shadow']);
            $this->who(5, false)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => '没带凭证头'])
                ->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
            $this->assertSame(0, DB::table('ops_config_changes')->count());

            return;
        }
        $this->bind2fa(false);
        $this->submit()->assertStatus(403);
        $this->assertSame(0, DB::table('ops_config_changes')->count());
        // Y1 中间件写的属性：false 一票否决
        $this->bind2fa(true);
        $this->app['router']->matched(function ($e) {
            $e->request->attributes->set('ops_2fa_verified', false);
        });
        $this->submit()->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_REQUIRED');
    }

    public function test_y1_attributes_are_honoured(): void
    {
        $this->fakeDownstream();
        $this->bind2fa(null);
        $staff = 0;
        // Y1 ops.perm 放行后写的属性：jdy2_ops_staff（员工）、jdy2_ops_verified（凭证有效 = staff_id）
        $this->app['router']->matched(function ($e) use (&$staff) {
            if ($staff > 0) {
                $e->request->attributes->set('jdy2_ops_staff', ['staff_id' => $staff, 'is_super' => false, 'perms' => [], 'scopes' => []]);
                $e->request->attributes->set('jdy2_ops_verified', $staff);
            }
        });
        $staff = 31;
        $id = $this->who(5, false)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_AI_WORKERS', 'value' => '3', 'reason' => 'Y1 属性提交'])
            ->assertStatus(201)->json('data.id');
        $this->assertSame([31, 5], [(int) DB::table('ops_config_changes')->value('requested_by'), (int) DB::table('ops_config_changes')->value('requested_user')]);
        // 换了登录账号（用户 9）但还是员工 31 → 仍算本人
        $this->who(9, false)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $staff = 32;
        $this->who(6, false)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertOk()->assertJsonPath('data.meta.approvals', 1);
        // 同一员工 32 换账号 7 再审一次 → 已复核过
        $this->who(7, false)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'ALREADY_REVIEWED');
        $staff = 33;
        $this->who(7, false)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $row = DB::table('ops_config_changes')->find($id);
        $this->assertSame([31, 32, 33], [(int) $row->requested_by, (int) $row->review1_by, (int) $row->review2_by]);
        // 没有凭证属性、也没有任何校验方 → 拒绝
        $staff = 0;
        if (! class_exists(Jdy2OpsSecondFactor::STEPUP_CLASS)) {
            $this->who(8, false)->postJson('/api/v1/ops/config-changes', ['key' => 'JDY2_CUSTOMER_CENTER_ENABLED', 'value' => 'false', 'reason' => '没有任何凭证'])
                ->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_UNAVAILABLE');
        }
    }

    public function test_first_batch_allowlist_binds_script_and_values(): void
    {
        $ch = fn (array $values, string $script) => ['values' => $values, 'script' => $script];
        $cat = ConfigChangeCatalog::fromRegistry(['modules' => [['id' => 'x', 'title' => 'x', 'keys' => [
            ['k' => 'conf:JDY2_LOG_DIGEST_SLOW_MS', 'change' => $ch(['1000'], '31-log-service.sh')],          // 不在首批名单
            ['k' => 'conf:JDY2_AI_WORKERS', 'change' => $ch(['1', '9'], '08-ai-service.sh')],                  // 值超出写死集合
            ['k' => 'conf:JDY2_CUSTOMER_CENTER_ENABLED', 'change' => $ch(['true', 'false'], '31-log-service.sh')], // 脚本不对
            ['k' => 'conf:JDY2_AI_TOOL_WORKERS', 'change' => $ch(['1', '2'], '18-ai-tool-worker.sh')],         // 合格（子集）
            ['k' => 'conf:JDY2_LOG_SYNC_ENABLED', 'change' => $ch(['true', 'false'], '31-log-service.sh')],    // 合格
        ]]]]);
        $this->assertSame(['JDY2_AI_TOOL_WORKERS', 'JDY2_LOG_SYNC_ENABLED'], array_keys($cat));
        $this->assertSame(['1', '2'], $cat['JDY2_AI_TOOL_WORKERS']['values']);
        $this->assertCount(5, ConfigChangeCatalog::KEY_ALLOW);
        foreach (ConfigChangeCatalog::KEY_ALLOW as $k => $def) {
            $this->assertTrue(ConfigChangeCatalog::keyAllowed($k), $k);
            $this->assertContains($def['script'], ConfigChangeCatalog::SCRIPT_ALLOW);
            $this->assertStringNotContainsString('REGISTER', $k);
        }
        // 仓库里真实的登记表（服务器联调时用 JDY2_Y5_REGISTRY 指过去）：开放的正好是首批 5 个
        $real = getenv('JDY2_Y5_REGISTRY');
        if (is_string($real) && is_file($real)) {
            $all = ConfigChangeCatalog::fromRegistry(json_decode((string) file_get_contents($real), true));
            $keys = array_keys(ConfigChangeCatalog::KEY_ALLOW);
            sort($keys);
            $this->assertSame($keys, array_keys($all));
        }
    }

    public function test_one_open_change_per_key(): void
    {
        $this->fakeDownstream();
        $this->submit()->assertStatus(201)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.requested_by_me', true)
            ->assertJsonPath('data.diff.0.before', 'true')->assertJsonPath('data.diff.0.after', 'false');
        $this->submit(6)->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
        $this->submit(6, 'JDY2_AI_WORKERS', '3')->assertStatus(201);
        // 数据库层兜底：直接插第二张同键未结单 → 唯一索引拦住
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('ops_config_changes')->insert(['config_key' => 'JDY2_AI_WORKERS', 'new_value' => '4', 'reason' => 'x', 'status' => 'pending',
            'open_key' => 'JDY2_AI_WORKERS', 'requested_by' => 9, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ 复核：两位不同员工，且都不是提交人

    public function test_two_distinct_reviewers_required(): void
    {
        $this->fakeDownstream();
        $id = $this->submit(5)->json('data.id');
        $this->who(5)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->who(6, false)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'OPS_2FA_REQUIRED');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/approve", ['note' => '看过了'])->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.meta.approvals', 1)->assertJsonPath('data.actions.approve', false);
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'ALREADY_REVIEWED');
        $this->who(7)->getJson("/api/v1/ops/config-changes/{$id}")->assertJsonPath('data.actions.approve', true);
        $this->who(7)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.meta.approvals', 2);
        $this->who(8)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $row = DB::table('ops_config_changes')->find($id);
        $this->assertSame([5, 6, 7], [(int) $row->requested_by, (int) $row->review1_by, (int) $row->review2_by]);
        $this->assertNotNull($row->approved_at);
        $this->assertSame('JDY2_CUSTOMER_CENTER_ENABLED', $row->open_key);
        $this->assertCount(1, $this->who(8)->getJson('/api/v1/ops/config-changes?status=open')->json('data.items'));
    }

    public function test_staff_identity_from_ops_service_is_used_for_sod(): void
    {
        $this->fakeDownstream();
        // Y1：同一个人换了 user 账号但员工 id 相同 → 仍算本人
        $this->app['router']->matched(function ($e) {
            $e->request->attributes->set('ops_staff_id', 42);
        });
        $this->bind2fa(null);
        app()->instance(Jdy2OpsSecondFactor::BINDING, fn (Request $r, int $staff, string $t): bool => $staff === 42 && $t !== '');
        $id = $this->submit(5)->assertStatus(201)->json('data.id');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame(42, (int) DB::table('ops_config_changes')->value('requested_by'));
    }

    public function test_stale_baseline_blocks_approve(): void
    {
        $this->fakeDownstream();
        $id = $this->submit(5, 'JDY2_AI_WORKERS', '3')->json('data.id');
        $this->writeSnapshot(['JDY2_AI_WORKERS' => '4', 'JDY2_CUSTOMER_CENTER_ENABLED' => 'true']);   // 期间有人 SSH 改过
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/reject", ['reason' => '基线变了，请重提'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertNull(DB::table('ops_config_changes')->value('open_key'));
    }

    public function test_reject_and_withdraw_rules(): void
    {
        $this->fakeDownstream();
        $id = $this->submit(5)->json('data.id');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/reject", ['reason' => '  '])->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->who(5)->postJson("/api/v1/ops/config-changes/{$id}/reject", ['reason' => '自己拒'])->assertStatus(403)->assertJsonPath('code', 'NOT_REVIEWER');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/withdraw")->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->who(5)->postJson("/api/v1/ops/config-changes/{$id}/withdraw", ['reason' => '不改了'])->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->who(6)->postJson("/api/v1/ops/config-changes/{$id}/reject", ['reason' => '晚了'])->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->who(6)->postJson('/api/v1/ops/config-changes/999/approve')->assertStatus(404)->assertJsonPath('code', 'CHANGE_NOT_FOUND');
        // 执行中的单不能再撤回
        $id2 = $this->submit(5)->json('data.id');
        DB::table('ops_config_changes')->where('id', $id2)->update(['status' => 'running']);
        $this->who(5)->postJson("/api/v1/ops/config-changes/{$id2}/withdraw")->assertStatus(409);
    }

    public function test_response_has_no_secret_like_values(): void
    {
        $this->fakeDownstream();
        $this->submit();
        $body = $this->who(6)->getJson('/api/v1/ops/config-changes')->assertOk()->getContent()
            .$this->who(6)->getJson('/api/v1/ops/config-changes/catalog')->getContent();
        foreach (['JDY2_DB_PASS', 'JDY2_REGISTER_MODE', 'JDY2_HS_', 'totp-ok', 'X-Ops-Verify-Token: '] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    // ------------------------------------------------------------------ 菜单 / 路由

    public function test_menu_injected_for_platform_admin_only(): void
    {
        Http::fake();
        Cache::put('company_subscription_snapshot:1', ['is_platform' => true], 60);
        Cache::put('company_subscription_snapshot:12', ['is_platform' => false], 60);
        $menus = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => [['routeKey' => 'platform-manage_sys-overview']]]];
        $mw = new InjectConfigChangesMenu;
        $req = function (int $cid, string $identity): Request {
            $r = Request::create('/api/v1/users/menu', 'GET');
            $r->attributes->set('company_id', $cid);
            $r->attributes->set('user_id', 5);
            $r->attributes->set('jdy2_me', ['user_id' => 5, 'company_id' => $cid, 'identity' => $identity]);

            return $r;
        };
        GatewayIdentity::flushMemo();
        $out = $mw->handle($req(1, '管理员'), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
        $this->assertSame(['platform-manage_sys-overview', 'platform-manage_sys-changes'], array_column($out[1]['children'], 'routeKey'));
        $again = $mw->handle($req(1, '管理员'), fn () => new JsonResponse(['menus' => $out]))->getData(true)['menus'];
        $this->assertCount(2, $again[1]['children'], '幂等');
        foreach ([[1, '企业成员'], [12, '企业超级管理员']] as [$cid, $who]) {
            GatewayIdentity::flushMemo();
            $o = $mw->handle($req($cid, $who), fn () => new JsonResponse(['menus' => $menus]))->getData(true)['menus'];
            $this->assertSame($menus, $o);
        }
        $this->assertContains('platform-manage_sys-changes', (array) config('jdy2_platform_menu.groups.9.items'));
    }

    public function test_routes_and_menu_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $uris = [];
        foreach ($router->getRoutes() as $route) {
            $uris[] = implode('|', $route->methods()).' '.$route->uri();
        }
        foreach (['GET|HEAD api/v1/ops/config-changes/catalog', 'GET|HEAD api/v1/ops/config-changes', 'POST api/v1/ops/config-changes',
            'POST api/v1/ops/config-changes/{id}/approve', 'POST api/v1/ops/config-changes/{id}/reject', 'POST api/v1/ops/config-changes/{id}/withdraw'] as $u) {
            $this->assertContains($u, $uris);
        }
        $api = array_values($router->getMiddlewareGroups()['api'] ?? []);
        $i = array_search(InjectConfigChangesMenu::class, $api, true);
        $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
        $this->assertNotFalse($i);
        $this->assertGreaterThan($g, $i, '先注入、后分组');
    }
}
