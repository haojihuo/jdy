<?php

namespace Tests\Feature;

use App\Deploy\DatabaseProvisioner;
use App\Deploy\DeployService;
use App\Deploy\WorkspaceInspector;
use App\Gateway\PermissionResolver;
use App\Gateway\SessionService;
use App\Models\HsAudit;
use App\Models\HsDeployment;
use App\Models\HsRoleMapping;
use App\Models\HsScope;
use App\Models\HsServiceAccount;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use App\Sandbox\PodmanRunner;
use App\Sandbox\Process\ProcessResult;
use App\Sandbox\SandboxManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\FakeProcessRunner;

/** 部署全流程（假 podman、假工作区、假 healthz）：产物 = 服务账号 / scope / 映射 / env-file / 沙箱 / 部署记录 / 审计。 */
class DeployServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeProcessRunner $proc;

    private string $envDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->envDir = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'hs-deploy-test-'.getmypid();
        @mkdir($this->envDir, 0700, true);
        config([
            'hardsys.deploy.workspaces_path' => $this->envDir,
            'hardsys.deploy.db_admin_user' => '',
            'hardsys.sandbox.port_min' => 9310,
            'hardsys.sandbox.port_max' => 9312,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->envDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->envDir);
        parent::tearDown();
    }

    private function service(bool $healthy = true): DeployService
    {
        $this->proc = new FakeProcessRunner;
        $this->proc->responses['run'] = fn (array $argv) => new ProcessResult(0, 'cid-'.substr(md5(implode(' ', $argv)), 0, 6), '');
        $this->proc->responses['container'] = new ProcessResult(1, '', '');
        $this->proc->responses['logs'] = new ProcessResult(0, '', "php: boom\n");
        $cfg = (array) config('hardsys.sandbox');
        $sandboxes = new SandboxManager(new PodmanRunner($cfg, $this->proc), $cfg);

        Http::fake(fn () => $healthy ? Http::response('ok') : Http::response('starting', 503));

        $inspector = new class((string) config('hardsys.deploy.workspaces_path')) extends WorkspaceInspector
        {
            public function resolve(string $sourceOrSlug): string
            {
                return '/opt/jdy2/hardsys/workspaces/'.$sourceOrSlug;
            }

            public function manifest(string $workspace): array
            {
                return ['name' => '安全管理系统', 'slug' => 'safety', 'resources' => ['memory_mb' => 768], 'permissions' => [
                    ['key' => 'hazard.view', 'label' => '查看', 'default' => ['levels' => ['super_admin', 'admin', 'employee'], 'data_scope' => ['employee' => 'dept']]],
                    ['key' => 'hazard.review', 'label' => '复查', 'default' => ['levels' => ['super_admin', 'admin']]],
                ]];
            }
        };

        return new DeployService(
            $sandboxes,
            new PermissionResolver,
            new SessionService((array) config('hardsys.gateway'), new PlatformProbe((array) config('hardsys.platform'))),
            new DatabaseProvisioner((array) config('hardsys.deploy')),
            $inspector,
        );
    }

    public function test_deploy_produces_everything_and_env_file_has_no_secrets_in_argv(): void
    {
        $system = HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => '', 'status' => 'draft']);
        $lines = [];
        $svc = $this->service();
        $dep = $svc->deploy($system, ['cpus' => 1.0], 99, function (string $l) use (&$lines) {
            $lines[] = $l;
        });

        $system->refresh();
        $this->assertSame('running', $dep->status);
        $this->assertSame('deployed', $system->status);
        $this->assertSame($dep->id, $system->current_deployment_id);
        $this->assertSame('安全管理系统', $system->name, '名字从 manifest 补');
        $this->assertSame(768, $dep->memory_mb, 'manifest.resources 生效');
        $this->assertSame(1.0, (float) $dep->cpus);
        $this->assertSame('jdy2_hs_safety', $dep->db_name);
        $this->assertSame('jdy2_hs_safety', $dep->db_user);
        $this->assertNull($dep->sandbox->host_port, '无网沙箱不发布端口');
        $this->assertSame('hs-sys-safety', $dep->sandbox->name);
        $this->assertSame('unix:/run/jdy2-hs/web/safety/app.sock', $svc->upstreamOf($system));

        $account = HsServiceAccount::query()->where('system_id', $system->id)->firstOrFail();
        $this->assertSame('hs_safety', $account->account);
        $this->assertSame(64, strlen($account->identity_secret));
        $this->assertSame(HsScope::DEFAULT_ENABLED, HsScope::query()->where('system_id', $system->id)->where('enabled', true)->orderBy('id')->pluck('scope')->all());
        $this->assertSame(5, HsRoleMapping::query()->where('system_id', $system->id)->count());

        // env-file：0600、含密钥；podman run 命令行里没有任何密钥
        $envFile = $this->envDir.DIRECTORY_SEPARATOR.'safety.env';
        $this->assertFileExists($envFile);
        $env = parse_ini_string((string) file_get_contents($envFile), false, INI_SCANNER_RAW);
        $this->assertSame('/hs/safety', $env['HS_BASE_PATH']);
        $this->assertSame('/run/hs/gw/gateway.sock', $env['HS_PLATFORM_SOCKET']);
        $this->assertSame('/run/hs/db/mysql.sock', $env['DB_SOCKET']);
        $this->assertSame($account->identity_secret, $env['HS_IDENTITY_SECRET']);
        $this->assertStringStartsWith('hs_safety.', $env['HS_SERVICE_TOKEN']);
        $this->assertSame($account, HsServiceAccount::findByToken($env['HS_SERVICE_TOKEN']) ? $account : null, 'env 里的 token 能换到服务账号');
        $this->assertStringStartsWith('base64:', $env['APP_KEY']);
        $run = implode(' ', $this->proc->argvs('run')[0]);
        $this->assertStringNotContainsString($env['HS_IDENTITY_SECRET'], $run);
        $this->assertStringNotContainsString($env['HS_SERVICE_TOKEN'], $run);
        $this->assertStringNotContainsString($env['DB_PASSWORD'], $run);
        $this->assertMatchesRegularExpression('#--env-file \S+[\\\\/]safety\.env #', $run);
        $this->assertStringContainsString('--network none', $run);
        $this->assertStringContainsString('--read-only', $run);
        $this->assertStringContainsString('-v /opt/jdy2/hardsys/workspaces/safety:/app:ro', $run);
        $this->assertStringContainsString('-v /run/jdy2-hs/gw:/run/hs/gw:ro', $run);
        $this->assertStringContainsString('-v /run/jdy2-hs/db:/run/hs/db:ro', $run);
        $this->assertStringContainsString('-v /run/jdy2-hs/web/safety:/run/hs/web:rw', $run);
        $this->assertStringContainsString('--tmpfs /app/storage:', $run);
        $this->assertStringNotContainsString(' -p ', $run, '--network none 下不能也不该发布端口');
        $this->assertSame('/run/hs/web/app.sock', $env['HS_SOCKET']);
        foreach ($lines as $l) {
            $this->assertStringNotContainsString($env['HS_IDENTITY_SECRET'], $l, '日志不回显密钥');
        }

        $this->assertSame('ok', HsAudit::query()->where('action', 'admin.deploy')->value('result'));
        $this->assertSame(99, HsAudit::query()->where('action', 'admin.deploy')->value('user_id'));

        // 重部署：轮换 token / 密钥，旧部署 stopped，APP_KEY 与库密码不变
        $oldSecret = $account->identity_secret;
        $oldDbPass = $env['DB_PASSWORD'];
        $dep2 = $this->service()->deploy($system->refresh());
        $account->refresh();
        $this->assertNotSame($oldSecret, $account->identity_secret);
        $env2 = parse_ini_string((string) file_get_contents($envFile), false, INI_SCANNER_RAW);
        $this->assertSame($oldDbPass, $env2['DB_PASSWORD']);
        $this->assertSame($env['APP_KEY'], $env2['APP_KEY']);
        $this->assertSame('stopped', HsDeployment::query()->find($dep->id)->status);
        $this->assertSame($dep2->id, $system->refresh()->current_deployment_id);
        $this->assertSame('removed', $dep->refresh()->sandbox->status, '旧沙箱先销毁');
        $this->assertSame('hs-sys-safety', $dep2->sandbox->name);
        $this->assertSame('running', $dep2->sandbox->status);
    }

    public function test_failed_health_marks_deployment_failed_and_keeps_system_undeployed(): void
    {
        config(['hardsys.deploy.health_timeout' => 1]);
        $system = HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => 'x', 'status' => 'draft']);
        $svc = $this->service(healthy: false);
        try {
            $svc->deploy($system, ['health_timeout' => 1]);
            $this->fail('应抛异常');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('healthz', $e->getMessage());
            $this->assertStringContainsString('php: boom', $e->getMessage(), '把容器日志带出来');
        }
        $dep = HsDeployment::query()->firstOrFail();
        $this->assertSame('failed', $dep->status);
        $this->assertStringContainsString('healthz', (string) $dep->last_error);
        $this->assertSame('draft', $system->refresh()->status);
        $this->assertNull($system->current_deployment_id);
        $this->assertSame('error', HsAudit::query()->where('action', 'admin.deploy')->value('result'));
    }
}
