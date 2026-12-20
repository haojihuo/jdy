<?php

namespace Tests\Feature;

use App\Billing\QuotaClient;
use App\Billing\QuotaDenied;
use App\Deploy\DeployService;
use App\Deploy\WorkspaceInspector;
use App\Llm\LlmGateway;
use App\Models\HsDeployment;
use App\Models\HsSandbox;
use App\Models\HsServiceAccount;
use App\Models\HsSession;
use App\Models\HsSystem;
use App\Models\HsVersion;
use App\Sandbox\PodmanRunner;
use App\Sandbox\Process\ProcessResult;
use App\Sandbox\QuotaExceededException;
use App\Sandbox\SandboxManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\FakeProcessRunner;

/**
 * 2026-12 审计修复的回归用例（hardsys 部分）：
 *   Z-026 工作区不分租户、Z-050 额度闸门可被编码路径绕过 / 上传不判额、Z-091 镜像与资源、
 *   Z-092 会话不复核、Z-155 cookie Secure、Z-156 入场与桥接口令。
 */
class AuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** 企业 7 的成员表：测试里可以随时改（模拟被移出企业 / 降级） @var array<int, array<string, mixed>> */
    private array $members = [];

    /** true = company-service 回 500 */
    private bool $platformDown = false;

    /** @var array<string, mixed>|null ai-service 的额度摘要 */
    private ?array $quota = null;

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->members = [
            1 => ['id' => 11, 'user_id' => 1, 'display_name' => '超管', 'permission_level' => 'super_admin', 'primary_dept_id' => 10, 'departments' => [['dept_id' => 10]]],
            3 => ['id' => 13, 'user_id' => 3, 'display_name' => '安全员', 'permission_level' => 'employee', 'primary_dept_id' => 30, 'departments' => [['dept_id' => 30]]],
        ];
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, '/api/v1/ai/internal/usage')) {
                return $this->quota === null ? Http::response(['error' => 'down'], 503) : Http::response(['data' => $this->quota]);
            }
            if ($this->platformDown) {
                return Http::response(['message' => 'down'], 500);
            }
            if (str_contains($url, '/api/v1/internal/admin-perm/effective')) {
                $uid = (int) ($r->data()['user_id'] ?? 0);

                return Http::response(['permission_level' => $this->members[$uid]['permission_level'] ?? 'employee']);
            }
            if (str_contains($url, '/api/v1/org/members')) {
                return Http::response(['items' => array_values($this->members), 'total' => count($this->members), 'page' => 1, 'page_size' => 100]);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf '.escapeshellarg($this->tmp));
        }
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function ctx(int $userId, int $companyId = 7): array
    {
        return ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId, 'X-User-Name' => 'u'];
    }

    private function deployedSystem(): HsSystem
    {
        $s = HsSystem::query()->create([
            'company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'deployed',
            'visibility' => ['all' => false, 'levels' => [], 'dept_ids' => [30], 'user_ids' => []], 'manifest' => ['name' => 'x', 'slug' => 'safety', 'permissions' => []],
        ]);
        $sb = HsSandbox::query()->create(['system_id' => $s->id, 'name' => 'hs-sys-safety', 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512, 'pids_limit' => 64, 'network' => 'none', 'status' => 'running']);
        $dep = HsDeployment::query()->create(['system_id' => $s->id, 'label' => 'd1', 'source_path' => '/x', 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512, 'pids_limit' => 64, 'sandbox_id' => $sb->id, 'status' => 'running']);
        $s->forceFill(['current_deployment_id' => $dep->id])->save();
        $minted = HsServiceAccount::mintToken('hs_safety');
        HsServiceAccount::query()->create(['system_id' => $s->id, 'account' => 'hs_safety', 'token_hash' => $minted['hash'], 'token_prefix' => $minted['prefix'], 'identity_secret' => 'secret-for-test']);

        return $s->refresh();
    }

    /** 入场并返回会话 cookie 值 */
    private function enter(HsSystem $s, int $userId = 3): string
    {
        $enter = $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx($userId))->assertOk()->json('enter_url');
        $r = $this->get($enter, ['Sec-Fetch-Site' => 'same-origin'])->assertRedirect('/hs/safety/');

        return (string) collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'hs_sess_safety')->getValue();
    }

    private function auth(string $cookie): TestResponse
    {
        return $this->withUnencryptedCookie('hs_sess_safety', $cookie)->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/api/x', 'X-Original-Method' => 'GET']);
    }

    // ------------------------------------------------------------------ Z-026

    public function test_workspace_source_is_limited_to_own_slug_and_version_dirs(): void
    {
        $this->tmp = sys_get_temp_dir().'/hs-audit-'.getmypid().'-'.bin2hex(random_bytes(3));
        foreach (['safety', 'safety/src/v2', 'other'] as $d) {
            foreach (['artisan', 'public/index.php', 'bootstrap/cache/packages.php'] as $f) {
                @mkdir(dirname("{$this->tmp}/{$d}/{$f}"), 0777, true);
                file_put_contents("{$this->tmp}/{$d}/{$f}", '');
            }
            file_put_contents("{$this->tmp}/{$d}/hardsys.json", json_encode(['name' => 'n', 'slug' => basename(explode('/src/', $d)[0]), 'permissions' => []]));
        }
        $root = (string) realpath($this->tmp);
        $ws = new WorkspaceInspector($root);

        $this->assertSame($root.'/safety', $ws->resolveFor('safety'));
        $this->assertSame($root.'/safety', $ws->resolveFor('safety', 'safety'));
        $this->assertSame($root.'/safety/src/v2', $ws->resolveFor('safety', $root.'/safety/src/v2'));
        foreach (['other', $root.'/other', $root.'/safety/../other'] as $bad) {
            try {
                $ws->resolveFor('safety', $bad);
                $this->fail("应拒绝来源 {$bad}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('只能部署本系统自己的工作区', $e->getMessage());
            }
        }

        // 清单只列调用方给的 slug（控制器传本企业 hs_systems 的 slug）
        $this->assertSame(['other', 'safety'], array_column($ws->list(), 'slug'));
        $this->assertSame(['safety'], array_column($ws->list(['safety']), 'slug'));
        $this->assertSame([], $ws->list([]));
    }

    public function test_workspaces_endpoint_only_lists_own_company_and_deploy_rejects_foreign_source(): void
    {
        $this->tmp = sys_get_temp_dir().'/hs-audit-'.getmypid().'-'.bin2hex(random_bytes(3));
        foreach (['mine', 'theirs'] as $d) {
            foreach (['artisan', 'public/index.php', 'bootstrap/cache/packages.php'] as $f) {
                @mkdir(dirname("{$this->tmp}/{$d}/{$f}"), 0777, true);
                file_put_contents("{$this->tmp}/{$d}/{$f}", '');
            }
            file_put_contents("{$this->tmp}/{$d}/hardsys.json", json_encode(['name' => $d, 'slug' => $d, 'permissions' => []]));
        }
        config(['hardsys.deploy.workspaces_path' => (string) realpath($this->tmp)]);
        $this->app->forgetInstance(WorkspaceInspector::class);
        $this->app->forgetInstance(DeployService::class);
        $mine = HsSystem::query()->create(['company_id' => 7, 'slug' => 'mine', 'name' => 'm', 'status' => 'draft']);
        HsSystem::query()->create(['company_id' => 8, 'slug' => 'theirs', 'name' => 't', 'status' => 'draft']);

        $this->getJson('/api/v1/hardsys/workspaces', $this->ctx(1))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.slug', 'mine');
        // 企业 7 的管理员想把企业 8 的工作区部署成自己的系统
        $r = $this->postJson("/api/v1/hardsys/systems/{$mine->id}/deploy", ['source' => 'theirs'], $this->ctx(1))->assertStatus(422);
        $this->assertStringContainsString('只能部署本系统自己的工作区', (string) $r->json('message'));
        $this->assertSame(0, HsDeployment::query()->count(), '没有留下部署记录');

        // 目录是自己的、但 hardsys.json 的 slug 对不上 → 也拒绝
        file_put_contents("{$this->tmp}/mine/hardsys.json", json_encode(['name' => 'x', 'slug' => 'theirs', 'permissions' => []]));
        $r = $this->postJson("/api/v1/hardsys/systems/{$mine->id}/deploy", [], $this->ctx(1))->assertStatus(422);
        $this->assertStringContainsString('不一致', (string) $r->json('message'));

        // 镜像不在白名单 → 拒绝（审计 Z-091）
        file_put_contents("{$this->tmp}/mine/hardsys.json", json_encode(['name' => 'x', 'slug' => 'mine', 'permissions' => [], 'resources' => ['image' => 'docker.io/evil/miner:latest']]));
        $r = $this->postJson("/api/v1/hardsys/systems/{$mine->id}/deploy", [], $this->ctx(1))->assertStatus(422);
        $this->assertStringContainsString('不在部署白名单', (string) $r->json('message'));
        $this->assertSame(0, HsDeployment::query()->count());
    }

    // ------------------------------------------------------------------ Z-091

    public function test_sandbox_quota_is_per_company(): void
    {
        $cfg = array_merge((array) config('hardsys.sandbox'), ['driver' => 'podman', 'total_cpu_cores' => 16, 'total_memory_mb' => 24576, 'company_cpu_cores' => 2, 'company_memory_mb' => 4096]);
        $proc = new FakeProcessRunner;
        $proc->responses['run'] = fn (array $argv) => new ProcessResult(0, 'cid-1', '');
        $proc->responses['container'] = new ProcessResult(1, '', '');   // exists -> no
        $manager = new SandboxManager(new PodmanRunner($cfg, $proc), $cfg);
        $a = HsSystem::query()->create(['company_id' => 7, 'slug' => 'aa', 'name' => 'a', 'status' => 'draft']);
        $b = HsSystem::query()->create(['company_id' => 8, 'slug' => 'bb', 'name' => 'b', 'status' => 'draft']);
        HsSandbox::query()->create(['system_id' => $a->id, 'name' => 'hs-sys-aa', 'image' => 'i', 'cpus' => 2, 'memory_mb' => 1024, 'pids_limit' => 64, 'network' => 'none', 'status' => 'running']);

        $this->assertSame(2.0, $manager->companyUsage(7)['cpu_used']);
        $this->assertSame(0.0, $manager->companyUsage(8)['cpu_used']);
        try {
            $manager->launch('sys-aa2', ['system_id' => $a->id, 'company_id' => 7, 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512]);
            $this->fail('企业 7 已用满 2 核，应拒绝');
        } catch (QuotaExceededException $e) {
            $this->assertStringContainsString('本企业 CPU 配额不足', $e->getMessage());
        }
        // 企业 8 不受企业 7 的占用影响
        $row = $manager->launch('sys-bb', ['system_id' => $b->id, 'company_id' => 8, 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512]);
        $this->assertSame('running', $row->status);
    }

    // ------------------------------------------------------------------ Z-092

    public function test_session_is_rechecked_and_dropped_when_member_removed_or_no_longer_visible(): void
    {
        config(['hardsys.gateway.recheck_seconds' => 300]);
        $s = $this->deployedSystem();
        $cookie = $this->enter($s);
        $this->auth($cookie)->assertOk()->assertHeader('X-HS-Level', 'employee');

        // 复核间隔内不问平台：平台挂了也不影响
        $this->platformDown = true;
        $this->auth($cookie)->assertOk();

        // 到了复核时间但平台没答上来 → 保留会话
        Cache::flush();
        $this->auth($cookie)->assertOk();
        $this->assertSame(1, HsSession::query()->count());

        // 平台恢复，成员被提成管理员 → 会话快照跟着变
        $this->platformDown = false;
        $this->members[3]['permission_level'] = 'admin';
        Cache::flush();
        $this->auth($cookie)->assertOk()->assertHeader('X-HS-Level', 'admin');

        // 换了部门、不在可见范围里了 → 会话被删
        $this->members[3]['permission_level'] = 'employee';
        $this->members[3]['primary_dept_id'] = 40;
        $this->members[3]['departments'] = [['dept_id' => 40]];
        Cache::flush();
        $this->auth($cookie)->assertStatus(401);
        $this->assertSame(0, HsSession::query()->count());

        // 被移出企业 → 会话被删
        $this->members[3]['primary_dept_id'] = 30;
        $this->members[3]['departments'] = [['dept_id' => 30]];
        Cache::flush();
        $cookie = $this->enter($s);
        unset($this->members[3]);
        Cache::flush();
        $this->auth($cookie)->assertStatus(401);
        $this->assertSame(0, HsSession::query()->count());
    }

    public function test_changing_visibility_revokes_sessions(): void
    {
        $s = $this->deployedSystem();
        $cookie = $this->enter($s);
        $this->auth($cookie)->assertOk();
        $this->putJson("/api/v1/hardsys/systems/{$s->id}/visibility", ['all' => true], $this->ctx(1))->assertOk();
        $this->auth($cookie)->assertStatus(401);
    }

    // ------------------------------------------------------------------ Z-155 / Z-156

    public function test_enter_rejects_cross_site_and_cookie_secure_follows_public_base(): void
    {
        $s = $this->deployedSystem();
        $enter = $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(3))->assertOk()->json('enter_url');

        // 别的站点嵌进来 / 直接点链接：拒绝，且不消耗入场码
        $this->get($enter, ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(403);
        $this->get($enter, ['Sec-Fetch-Site' => 'none'])->assertStatus(403);
        $this->assertSame(0, HsSession::query()->count());

        config(['hardsys.gateway.cookie_secure' => true]);
        $r = $this->get($enter, ['Sec-Fetch-Site' => 'same-origin'])->assertRedirect('/hs/safety/');
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'hs_sess_safety');
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_enter_checks_client_ip_once_the_gateway_forwards_it(): void
    {
        $s = $this->deployedSystem();
        $enter = $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(3) + ['X-Forwarded-For' => '203.0.113.9'])->assertOk()->json('enter_url');
        $this->get($enter, ['X-Real-IP' => '198.51.100.7'])->assertStatus(401);

        $enter = $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(3) + ['X-Forwarded-For' => '203.0.113.9'])->assertOk()->json('enter_url');
        $this->get($enter, ['X-Real-IP' => '203.0.113.9'])->assertRedirect('/hs/safety/');
    }

    public function test_version_view_does_not_echo_workspace_path(): void
    {
        $s = $this->deployedSystem();
        $v = HsVersion::query()->create(['system_id' => $s->id, 'version' => 1, 'status' => 'deployed', 'workspace_path' => 'safety/src/v1', 'files_count' => 1]);
        $this->getJson("/api/v1/hardsys/systems/{$s->id}/versions/{$v->id}", $this->ctx(1))->assertOk()->assertJsonPath('version.workspace_path', null);
    }

    public function test_empty_bridge_token_is_rejected_in_production(): void
    {
        config(['hardsys.bridge_token' => '']);
        $this->getJson('/api/v1/hardsys/me', $this->ctx(1))->assertOk();
        $this->app['env'] = 'production';
        $this->getJson('/api/v1/hardsys/me', $this->ctx(1))->assertStatus(503)->assertJsonPath('code', 'HS_BRIDGE_NOT_CONFIGURED');
        config(['hardsys.bridge_token' => 'bt']);
        $this->getJson('/api/v1/hardsys/me', $this->ctx(1) + ['X-HS-Bridge-Token' => 'bt'])->assertOk();
        $this->app['env'] = 'testing';
    }

    // ------------------------------------------------------------------ Z-050

    private function enforceQuota(float $remaining): void
    {
        config(['hardsys.billing.internal_token' => 'test-ai-internal', 'hardsys.billing.enforce' => true]);
        $this->app->forgetInstance(QuotaClient::class);
        $this->app->forgetInstance(LlmGateway::class);
        $this->quota = ['company_id' => 7, 'limit' => 1000, 'used' => 1000 - $remaining, 'remaining' => $remaining, 'unlimited' => false, 'in_plan' => true, 'enforced' => true];
        Cache::flush();
    }

    public function test_quota_gate_covers_uploads_and_percent_encoded_paths(): void
    {
        $s = HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => 'x', 'status' => 'draft']);
        $this->enforceQuota(0);
        $base = "/api/v1/hardsys/systems/{$s->id}";

        // 上传（图片会同步调多模态模型）原来不在清单里
        $this->postJson("{$base}/uploads", ['filename' => 'a.txt', 'text' => 'hello'], $this->ctx(1))->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        // 路径里夹 %xx：路由照样命中，闸门原来按未解码路径匹配就漏过去了
        $this->postJson("{$base}/pm/st%61rt", ['brief' => '我要一个安全管理系统'], $this->ctx(1))->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        $this->postJson("{$base}/upload%73", ['filename' => 'a.txt', 'text' => 'hello'], $this->ctx(1))->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        // 删除材料不花钱，不拦（走到控制器）
        $this->deleteJson("{$base}/uploads/999", [], $this->ctx(1))->assertOk();

        // 有余额时文本材料照常能传；数量到上限后拒绝
        $this->enforceQuota(500);
        config(['hardsys.uploads.max_per_system' => 1]);
        $this->postJson("{$base}/uploads", ['filename' => 'a.txt', 'text' => 'hello'], $this->ctx(1))->assertCreated();
        $this->postJson("{$base}/uploads", ['filename' => 'b.txt', 'text' => 'hello'], $this->ctx(1))->assertStatus(422)->assertJsonPath('code', 'HS_UPLOAD_LIMIT');
    }

    public function test_model_exit_guard_checks_quota_for_synchronous_calls(): void
    {
        $this->enforceQuota(0);
        $quota = app(QuotaClient::class);
        // 队列任务 / 命令行（runningInConsole）默认不拦：进行中的任务不半途而废
        $quota->guardCall(7);
        // 没有企业的调用（评测、冒烟）不判
        config(['hardsys.billing.enforce_in_jobs' => true]);
        $this->app->forgetInstance(QuotaClient::class);
        app(QuotaClient::class)->guardCall(0);
        // 打开「任务里也判」后（等价于 HTTP 请求里同步调模型的路径）额度用完即拒
        $this->expectException(QuotaDenied::class);
        app(QuotaClient::class)->guardCall(7);
    }
}
