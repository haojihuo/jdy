<?php

namespace Tests\Feature\Pipeline;

use App\Deploy\DeployService;
use App\Models\HsDeployment;
use App\Models\HsEvent;
use App\Models\HsMessage;
use App\Models\HsModelCall;
use App\Models\HsPipelineRun;
use App\Models\HsPipelineStep;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsServiceAccount;
use App\Models\HsSystem;
use App\Models\HsVersion;
use App\Pipeline\PipelineFiles;
use App\Pipeline\Toolbox;
use App\Proto\ProtoSpec;
use App\Sandbox\Process\ProcessRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\Feature\Pm\FakeWorld;
use Tests\TestCase;

/**
 * 第 4 批 a 端到端（队列 sync；模型 / php / pnpm / git / 沙箱全假；DeployService 用 Mockery）：
 * 已批准原型 → 代码规格 → 后端 → 前端 → 装配 → 自检（回修）→ 部署 + 冒烟 → 交付版本；ai-locked 拦截；卡住 → 从这一步重跑。
 */
class PipelineFlowTest extends TestCase
{
    use RefreshDatabase;

    private FakeWorld $world;

    private FakePipelineRunner $proc;

    private string $tmp;

    private string $kit;

    private int $deploys = 0;

    /** 假部署时顺带执行（模拟「部署进行到一半管理员点了取消」） */
    private ?\Closure $onDeploy = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->world = FakeWorld::install();
        $this->proc = new FakePipelineRunner;
        $this->app->instance(ProcessRunner::class, $this->proc);

        $this->tmp = (DIRECTORY_SEPARATOR === '\\' ? '' : str_replace('\\', '/', sys_get_temp_dir())).'/hs-pipe-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        $this->kit = $this->tmp.'/base-kit';
        $this->makeBaseKit($this->kit);
        @mkdir($this->tmp.'/workspaces', 0777, true);
        config([
            'hardsys.pipeline.base_kit' => $this->kit,
            'hardsys.pipeline.samples_path' => $this->tmp.'/samples',
            'hardsys.pipeline.concurrency' => 1,
            'hardsys.pipeline.max_repairs' => 2,
            'hardsys.pipeline.stuck_minutes' => 15,
            'hardsys.proto.base_kit_web' => $this->kit.'/web',
            'hardsys.deploy.workspaces_path' => $this->tmp.'/workspaces',
        ]);
        $this->app->forgetInstance(PipelineFiles::class);

        // DeployService：假部署（真的要 podman）
        $this->mock(DeployService::class, function (MockInterface $m): void {
            $m->shouldReceive('webSocketPath')->andReturn('/tmp/fake-app.sock');
            $m->shouldReceive('deploy')->andReturnUsing(function (HsSystem $system, array $opts, ?int $by, ?callable $log) {
                $this->deploys++;
                $this->onDeploy && ($this->onDeploy)($system);
                $this->assertStringStartsWith($this->tmp.'/workspaces/safety/src/v', $opts['source']);
                $log && $log('假部署：'.$opts['label']);
                $dep = HsDeployment::query()->create(['system_id' => $system->id, 'label' => $opts['label'], 'source_path' => $opts['source'], 'image' => 'x', 'cpus' => 1, 'memory_mb' => 1024, 'pids_limit' => 100, 'status' => 'running', 'created_by' => $by, 'deployed_at' => now()]);
                HsServiceAccount::query()->updateOrCreate(['system_id' => $system->id], ['account' => 'hs_safety', 'token_hash' => 'h', 'token_prefix' => 'p', 'identity_secret' => str_repeat('s', 64), 'enabled' => true]);
                $system->forceFill(['status' => 'deployed', 'current_deployment_id' => $dep->id])->save();

                return $dep;
            });
        });
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->tmp);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function ctx(int $userId = 1): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => (string) $userId, 'X-User-Name' => rawurlencode('超管')];
    }

    /** 已批准计划书 + 已批准原型（第 3 批终态），原型源码落在 workspaces/safety/proto/v1/web */
    private function approvedSystem(): HsSystem
    {
        $sys = HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'developing', 'visibility' => ['all' => true], 'manifest' => []]);
        $s = HsPmSession::query()->create(['system_id' => $sys->id, 'company_id' => 7, 'status' => 'approved', 'phase' => 'plan', 'brief' => '安全管理系统', 'domain' => 'safety', 'stats' => [], 'budget' => [], 'context' => ['actor_user_id' => 1]]);
        $plan = HsPlan::query()->create([
            'system_id' => $sys->id, 'session_id' => $s->id, 'version' => 1, 'markdown' => "## 1. 目标与范围\n- x\n", 'status' => 'approved', 'approved_by' => 1, 'approved_at' => now(),
            'data' => ['entities' => [['name' => '隐患', 'fields' => [['name' => '单号', 'type' => 'string']]]], 'flows' => [['name' => '上报 → 复查']]],
        ]);
        $spec = ProtoSpec::normalize(FakeWorld::defaultProtoSpec(), '安全管理系统', 'safety');
        $protoWeb = $this->tmp.'/workspaces/safety/proto/v1/web';
        $files = [];
        foreach ($spec['pages'] as $p) {
            @mkdir(dirname($protoWeb.'/'.$p['file']), 0777, true);
            file_put_contents($protoWeb.'/'.$p['file'], FakeWorld::goodPage($p['file']));
            $files[] = ['path' => $p['file'], 'bytes' => 100];
        }
        $proto = HsPrototype::query()->create([
            'system_id' => $sys->id, 'session_id' => $s->id, 'plan_id' => $plan->id, 'version' => 1, 'status' => 'approved',
            'spec' => $spec, 'pages' => $spec['pages'], 'roles' => $spec['roles'], 'files' => $files, 'dist_path' => 'safety/proto/v1/dist', 'approved_by' => 1, 'approved_at' => now(),
        ]);
        $sys->forceFill(['current_pm_session_id' => $s->id, 'current_plan_id' => $plan->id, 'current_prototype_id' => $proto->id])->save();

        return $sys->refresh();
    }

    public function test_full_pipeline_delivers_v1_and_deploys(): void
    {
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";

        $this->getJson("{$base}/pipeline", $this->ctx())->assertOk()->assertJsonPath('can_start', true)->assertJsonPath('current', null);

        $r = $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated();
        $runId = (int) $r->json('run.id');
        $run = HsPipelineRun::query()->findOrFail($runId);
        $this->assertSame('succeeded', $run->status, (string) $run->error);
        $this->assertSame(1, $run->version);
        $this->assertSame(['ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'], $run->steps->pluck('status')->all());

        // 模型调用：规格 1 + 后端 1（一个实体）+ 前端 3（三页）+ 回修 0
        $this->assertSame(1, $this->world->codeSpecCalls);
        $this->assertSame(1, $this->world->backendCalls);
        $this->assertSame(3, $this->world->frontendCalls);
        $this->assertSame(0, $this->world->repairCalls);
        // 账本：全部进「代码流水线」场景
        $scenes = array_unique(array_column($this->world->usagePosts, 'scene'));
        $this->assertSame(['hardsys_pipeline'], array_values($scenes));

        // 规格被程序补全：原型的 3 个权限点都在；CRUD + 流转接口补齐
        $spec = $run->spec;
        $this->assertSame(['hazard.view', 'hazard.report', 'hazard.review'], array_column($spec['permissions'], 'key'));
        $paths = array_map(fn (array $e): string => $e['method'].' '.$e['path'], $spec['entities'][0]['endpoints']);
        $this->assertContains('POST /hazards', $paths);
        $this->assertContains('PUT /hazards/{id}', $paths);
        $this->assertContains('POST /hazards/{id}/close', $paths, '状态机流转补成接口');
        $this->assertSame('hazard.report', $spec['entities'][0]['endpoints'][array_search('POST /hazards', $paths, true)]['permission']);

        // 工作区：base-kit + 生成物，routes/business.php 与 hardsys.json 由程序写
        $root = $this->tmp.'/workspaces/safety/src/v1';
        $this->assertFileExists($root.'/app/Hs/Hs.php');
        $this->assertFileExists($root.'/app/Http/Controllers/Biz/HazardsController.php');
        $this->assertFileExists($root.'/web/src/pages/Home.vue');
        $this->assertFileExists($root.'/vendor/autoload.php', 'vendor 从 base-kit 链过来');
        $this->assertFileExists($root.'/public/index.html', 'vite 产物');
        $routes = (string) file_get_contents($root.'/routes/business.php');
        $this->assertStringContainsString("Route::get('/hazards', [HazardsController::class, 'index'])->middleware(['hs.can:hazard.view'])", $routes);
        $this->assertStringContainsString("Route::post('/hazards/{id}/close', [HazardsController::class, 'close'])->whereNumber('id')->middleware(['hs.idempotent'])", $routes);
        $manifest = json_decode((string) file_get_contents($root.'/hardsys.json'), true);
        $this->assertSame('safety', $manifest['slug']);
        $this->assertSame(['super_admin', 'admin'], $manifest['permissions'][2]['default']['levels']);
        $this->assertStringNotContainsString('@/proto', (string) file_get_contents($root.'/web/src/pages/Hazards.vue'));

        // 自检报告 + 冒烟
        $names = array_column($run->report['selfcheck'], 'name');
        $this->assertSame(['locked', 'php', 'routes', 'tsc', 'vite', 'phpunit'], $names);
        $this->assertTrue($run->report['smoke']['ok'], $run->report['smoke']['detail']);
        $hits = $this->world->smokeHits;
        $this->assertSame('/hs/safety/healthz', $hits[0]['uri']);
        $this->assertSame([null, 'super_admin'], [$hits[1]['level'], $hits[2]['level']], '列表接口：匿名 → 超管');
        $this->assertContains('employee', array_column($hits, 'level'), 'hazard.review 默认不含 employee → 员工 403 也要测');
        $this->assertSame(1, $this->deploys);
        $this->assertSame(1, $this->proc->commits);
        $this->assertSame(1, $this->proc->count('vue-tsc'));
        $this->assertSame(1, $this->proc->count('phpunit'));

        // 交付：hs_versions v1、current_version_id、系统 deployed
        $v = HsVersion::query()->where('system_id', $sys->id)->firstOrFail();
        $this->assertSame(1, $v->version);
        $this->assertSame('deployed', $v->status);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $v->commit);
        $this->assertStringContainsString('## 接口', (string) $v->changelog);
        $this->assertStringContainsString('POST /api/hazards/{id}/close', (string) $v->changelog);
        $sys->refresh();
        $this->assertSame($v->id, $sys->current_version_id);
        $this->assertSame('deployed', $sys->status);
        $this->assertSame($v->id, $run->version_id);

        // 工作台：事件 / 卡片 / 消息
        $this->assertGreaterThan(10, HsEvent::query()->where('type', 'pipeline')->count());
        $this->assertSame(2, HsMessage::query()->where('role', 'card')->where('kind', 'pipeline')->count());
        $this->assertStringContainsString('v1 开发完成', (string) HsMessage::query()->where('role', 'assistant')->latest('id')->value('content'));

        // 接口视图
        $j = $this->getJson("{$base}/pipeline", $this->ctx())->assertOk()->json();
        $this->assertSame('succeeded', $j['current']['status']);
        $this->assertSame(7, count($j['current']['steps']));
        $this->assertSame('hazard', $j['current']['spec_summary']['entities'][0]['key']);
        $this->assertGreaterThan(4, $j['current']['spec_summary']['entities'][0]['endpoints']);
        $this->assertTrue($j['can_start'], '跑完了可以再开一版');
        $vs = $this->getJson("{$base}/versions", $this->ctx())->assertOk()->json();
        $this->assertSame(1, count($vs['items']));
        $this->assertTrue($vs['items'][0]['is_current']);
        $this->getJson("{$base}/versions/{$v->id}", $this->ctx())->assertOk()->assertJsonPath('version.version', 1)->assertJsonStructure(['version' => ['changelog', 'reports']]);
        if (class_exists(\ZipArchive::class)) {
            $this->get("{$base}/versions/{$v->id}/export", $this->ctx())->assertOk()->assertHeader('Content-Type', 'application/zip');
        }

        // 再开一次：v2，busy 保护
        $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated()->assertJsonPath('run.version', 2);
    }

    public function test_selfcheck_failures_are_repaired_with_escalation(): void
    {
        $sys = $this->approvedSystem();
        $this->proc->failTscTimes = 1;       // 第一次 vue-tsc 报 Hazards.vue 类型错
        $this->proc->failPhpunitTimes = 1;   // 第一次 phpunit 报 HazardsController

        $r = $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pipeline/start", [], $this->ctx())->assertCreated();
        $run = HsPipelineRun::query()->findOrFail((int) $r->json('run.id'));
        $this->assertSame('succeeded', $run->status, (string) $run->error);
        $this->assertSame(1, $this->world->repairCalls, '两项同时失败 → 一轮回修一起修');
        $this->assertSame(1, $run->stats['repairs']);
        $prompt = $this->world->repairPrompts[0];
        $this->assertStringContainsString('### web/src/pages/Hazards.vue', $prompt, '报错点到的前端文件');
        $this->assertStringContainsString('### app/Http/Controllers/Biz/HazardsController.php', $prompt, '报错点到的后端文件');
        $this->assertStringContainsString('### tests/Biz/HazardFlowTest.php', $prompt, '失败的测试文件也给');
        $this->assertStringContainsString('TS2322', $prompt);
        $this->assertSame(2, $this->proc->commits, '初始 + 回修各一次 commit');
        // 复检：失败项 + 锁定 + 被改一侧全部 → vue-tsc 跑了 2 次，phpunit 2 次
        $this->assertSame(2, $this->proc->count('vue-tsc'));
        $this->assertSame(2, $this->proc->count('phpunit'));
        // 第 1 轮用 repair 阶段 primary（deepseek-flash）
        $this->assertSame('deepseek-flash', HsModelCall::query()->where('stage', 'repair')->value('model'));
    }

    public function test_repair_escalates_models_and_gives_up_after_max_rounds(): void
    {
        $sys = $this->approvedSystem();
        $this->proc->failTscTimes = 99;
        $r = $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pipeline/start", [], $this->ctx())->assertCreated();
        $run = HsPipelineRun::query()->findOrFail((int) $r->json('run.id'));
        $this->assertSame('failed', $run->status);
        $this->assertSame('selfcheck', $run->step);
        $this->assertStringContainsString('回修 2 轮后仍失败', (string) $run->error);
        $this->assertStringContainsString('类型检查', (string) $run->error);
        $this->assertSame(2, $this->world->repairCalls);
        $models = HsModelCall::query()->where('stage', 'repair')->orderBy('id')->pluck('model')->all();
        $this->assertSame(['deepseek-flash', 'kimi-k2.7-code-highspeed'], $models, '逐级升级');
        $this->assertSame('failed', $run->steps->firstWhere('name', 'selfcheck')->status);
        $this->assertSame('pending', $run->steps->firstWhere('name', 'deploy')->status);
        $this->assertSame(0, $this->deploys, '没过自检不部署');
        $this->assertTrue($run->canRerun());
        $this->assertStringContainsString('失败', (string) HsMessage::query()->where('kind', 'error')->latest('id')->value('content'));
    }

    public function test_ai_locked_violation_blocks_delivery_without_repair(): void
    {
        $sys = $this->approvedSystem();
        $root = $this->tmp.'/workspaces/safety/src/v1';
        // 模型想直接写锁定文件 → 写入时就被拒；换个路子：前端生成完偷偷改身份中间件（模拟任何绕过）→ 自检 ① 拦
        $this->world->backendFiles = function (string $key, array $entity, int $call): array {
            $out = FakeWorld::goodBackend($entity);
            $out['files'][] = ['path' => 'app/Hs/Gate.php', 'content' => '<?php // 放开所有权限'];

            return $out;
        };
        $this->world->frontendFiles = function (string $file, int $call) use ($root): array {
            file_put_contents($root.'/app/Hs/Hs.php', "<?php\n// tampered");

            return ['files' => [['path' => $file, 'content' => FakeWorld::goodRealPage($file)]]];
        };
        $r = $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pipeline/start", [], $this->ctx())->assertCreated();
        $run = HsPipelineRun::query()->findOrFail((int) $r->json('run.id'));
        $this->assertSame('failed', $run->status);
        $this->assertSame('selfcheck', $run->step);
        $this->assertStringContainsString('ai-locked', (string) $run->error);
        $this->assertStringContainsString('app/Hs/Hs.php', (string) $run->error);
        $this->assertSame(0, $this->world->repairCalls, '红线不回修');
        $this->assertStringNotContainsString('放开所有权限', (string) file_get_contents($root.'/app/Hs/Gate.php'), '写入时就被 PipelineFiles 拒绝');
        $this->assertSame(0, $this->deploys);
    }

    public function test_stuck_detection_and_rerun_from_step(): void
    {
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $r = $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated();
        $runId = (int) $r->json('run.id');
        $run = HsPipelineRun::query()->findOrFail($runId);
        $this->assertSame('succeeded', $run->status);

        // 模拟 worker 在 deploy 一步被 kill：run 还是 running、心跳 20 分钟前
        $run->forceFill(['status' => 'running', 'step' => 'deploy', 'finished_at' => null, 'stats' => array_merge((array) $run->stats, ['heartbeat_at' => now()->subMinutes(20)->toIso8601String()])])->save();
        HsPipelineStep::query()->where('run_id', $runId)->where('name', 'deploy')->update(['status' => 'running']);
        HsPipelineStep::query()->where('run_id', $runId)->where('name', 'deliver')->update(['status' => 'pending']);

        // 心跳没过期时 running 不能重跑
        $run->mergeStats(['heartbeat_at' => now()->toIso8601String()]);
        $this->postJson("{$base}/pipeline/{$runId}/rerun", ['from_step' => 'deploy'], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PIPELINE_STATE');
        $this->assertSame('running', $run->fresh()->status);
        // 心跳过期：工作台一查就标 stuck
        $run->mergeStats(['heartbeat_at' => now()->subMinutes(20)->toIso8601String()]);
        $j = $this->getJson("{$base}/pipeline", $this->ctx())->assertOk()->json();
        $this->assertSame('stuck', $j['current']['status']);
        $this->assertStringContainsString('没有心跳', $j['current']['error']);
        $this->assertTrue($j['current']['can_rerun']);
        $this->assertSame('failed', collect($j['current']['steps'])->firstWhere('name', 'deploy')['status']);
        $this->assertDirectoryExists($this->tmp.'/workspaces/safety/src/v1', '卡住不清工作区');

        // 从「部署沙箱」重跑：前面步骤保留（模型不再调用），部署 + 冒烟 + 交付再来一遍
        $before = ['spec' => $this->world->codeSpecCalls, 'be' => $this->world->backendCalls, 'fe' => $this->world->frontendCalls, 'dep' => $this->deploys];
        $this->postJson("{$base}/pipeline/{$runId}/rerun", ['from_step' => 'deploy'], $this->ctx())->assertOk()->assertJsonPath('run.status', 'succeeded');
        $run->refresh();
        $this->assertSame('deploy', $run->from_step);
        $this->assertSame($before['spec'], $this->world->codeSpecCalls);
        $this->assertSame($before['be'], $this->world->backendCalls);
        $this->assertSame($before['fe'], $this->world->frontendCalls);
        $this->assertSame($before['dep'] + 1, $this->deploys);
        $this->assertSame(1, HsVersion::query()->where('system_id', $sys->id)->count(), '同一版本号 updateOrCreate');
        $this->assertSame(1, $run->stats['reruns']);
        $this->assertSame(['ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'], $run->steps->pluck('status')->all());

        // 非法 from_step / 从没成功过的步骤前重跑
        $this->postJson("{$base}/pipeline/{$runId}/rerun", ['from_step' => 'nope'], $this->ctx())->assertStatus(422);
        $this->postJson("{$base}/pipeline/{$runId}/rerun", ['from_step' => 'deploy'], $this->ctx())->assertStatus(409);   // succeeded 不能重跑

        // 取消 + 从 backend 重跑（清掉旧后端文件再生成）
        $run->forceFill(['status' => 'running'])->save();
        $this->postJson("{$base}/pipeline/{$runId}/cancel", [], $this->ctx())->assertOk()->assertJsonPath('run.status', 'cancelled');
        file_put_contents($this->tmp.'/workspaces/safety/src/v1/app/Models/Stale.php', '<?php');
        $rr = $this->postJson("{$base}/pipeline/{$runId}/rerun", ['from_step' => 'backend'], $this->ctx())->assertOk();
        $this->assertSame('succeeded', $rr->json('run.status'), (string) $rr->json('run.error'));
        $this->assertFileDoesNotExist($this->tmp.'/workspaces/safety/src/v1/app/Models/Stale.php');
        $this->assertSame($before['be'] + 1, $this->world->backendCalls);
        $this->assertSame($before['fe'] + 3, $this->world->frontendCalls);
    }

    public function test_start_guards(): void
    {
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        HsPrototype::query()->whereKey($sys->current_prototype_id)->update(['status' => 'ready']);
        $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PROTO_NOT_APPROVED');
        $this->getJson("{$base}/pipeline", $this->ctx())->assertOk()->assertJsonPath('can_start', false);
        HsPrototype::query()->whereKey($sys->current_prototype_id)->update(['status' => 'approved']);

        // 员工不能开发
        $this->postJson("{$base}/pipeline/start", [], $this->ctx(3))->assertStatus(403);

        // 正在跑 → 409
        config(['queue.default' => 'database']);
        $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated()->assertJsonPath('run.status', 'queued');
        $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PIPELINE_BUSY');

        // 额度闸门：余额 100 < 流水线起步 300 → 409（规则见 BillingTest）
        HsPipelineRun::query()->update(['status' => 'failed']);
        Cache::flush();
        $this->world->quota = array_merge((array) $this->world->quota, ['unlimited' => false, 'enforced' => true, 'limit' => 1000, 'used' => 900, 'remaining' => 100, 'percent' => 90]);
        $r = $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'AI_QUOTA_EXCEEDED');
        $this->assertStringContainsString('300 点', $r->json('message'));
        $this->assertSame(1, HsPipelineRun::query()->count(), '没开新 run');
    }

    /** 审计 Z-094：自检通过后停在「待确认发布」，管理员确认才部署、切版本 */
    public function test_publish_confirm_pauses_before_deploy_until_admin_confirms(): void
    {
        config(['hardsys.pipeline.publish_confirm' => true]);
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";

        $r = $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated();
        $runId = (int) $r->json('run.id');
        $run = HsPipelineRun::query()->findOrFail($runId);
        $this->assertSame('awaiting_publish', $run->status, (string) $run->error);
        $this->assertSame(['ok', 'ok', 'ok', 'ok', 'ok', 'pending', 'pending'], $run->steps->pluck('status')->all());
        $this->assertSame(0, $this->deploys, '没确认之前不部署');
        $this->assertNull($sys->refresh()->current_version_id);
        $this->assertSame(0, HsVersion::query()->count());

        $j = $this->getJson("{$base}/pipeline", $this->ctx())->assertOk()->json();
        $this->assertTrue($j['current']['can_publish']);
        $this->assertFalse($j['can_start'], '待确认发布的运行占着流水线');
        $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PIPELINE_BUSY');

        // 员工不能确认发布
        $this->postJson("{$base}/pipeline/{$runId}/publish", [], $this->ctx(3))->assertStatus(403);
        $this->assertSame(0, $this->deploys);

        $this->postJson("{$base}/pipeline/{$runId}/publish", [], $this->ctx())->assertOk();
        $run->refresh();
        $this->assertSame('succeeded', $run->status, (string) $run->error);
        $this->assertSame(1, $this->deploys);
        $this->assertSame(1, (int) ($run->stats['publish_confirmed_by'] ?? 0));
        $this->assertNotNull($sys->refresh()->current_version_id);
        $this->assertSame(1, $this->world->codeSpecCalls, '确认发布只从部署步继续，不重新生成代码');

        // 已经发布过的不能再确认
        $this->postJson("{$base}/pipeline/{$runId}/publish", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PIPELINE_STATE');
    }

    /** 审计 Z-094：待确认发布的运行可以直接取消 */
    public function test_awaiting_publish_run_can_be_cancelled(): void
    {
        config(['hardsys.pipeline.publish_confirm' => true]);
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $runId = (int) $this->postJson("{$base}/pipeline/start", [], $this->ctx())->assertCreated()->json('run.id');
        $this->postJson("{$base}/pipeline/{$runId}/cancel", [], $this->ctx())->assertOk()->assertJsonPath('run.status', 'cancelled');
        $this->postJson("{$base}/pipeline/{$runId}/publish", [], $this->ctx())->assertStatus(409);
        $this->assertSame(0, $this->deploys);
    }

    /** 审计 Z-024：默认（HS_HOST_TOOLCHAIN 关）不在宿主机执行 phpunit / pint */
    public function test_host_toolchain_off_skips_phpunit_and_pint(): void
    {
        config(['hardsys.pipeline.host_toolchain' => false]);
        $sys = $this->approvedSystem();
        $r = $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pipeline/start", [], $this->ctx())->assertCreated();
        $run = HsPipelineRun::query()->findOrFail((int) $r->json('run.id'));
        $this->assertSame('succeeded', $run->status, (string) $run->error);
        $this->assertSame(0, $this->proc->count('phpunit'));
        $this->assertSame(0, $this->proc->count('pint'));
        $this->assertGreaterThan(0, $this->proc->count('-l'), 'php -l 只解析不执行，保留');
        $checks = collect($run->report['selfcheck'])->keyBy('name');
        $this->assertTrue($checks['phpunit']['ok']);
        $this->assertTrue($checks['phpunit']['skipped']);
        $this->assertStringContainsString('已跳过', $checks['phpunit']['detail']);
        // 就算有人绕过 SelfCheck 直接调，Toolbox 也拒绝
        $this->expectException(\RuntimeException::class);
        app(Toolbox::class)->phpunit($this->tmp.'/workspaces/safety/src/v1');
    }

    /** 审计 Z-119：运行中被取消 → 在下一次心跳处停下，不交付、不切版本，状态保持 cancelled */
    public function test_cancel_during_run_stops_pipeline_and_keeps_cancelled(): void
    {
        $sys = $this->approvedSystem();
        $this->onDeploy = function (HsSystem $system): void {
            HsPipelineRun::query()->where('system_id', $system->id)->update(['status' => 'cancelled', 'error' => '管理员取消']);
        };
        $r = $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pipeline/start", [], $this->ctx())->assertCreated();
        $run = HsPipelineRun::query()->findOrFail((int) $r->json('run.id'));
        $this->assertSame('cancelled', $run->status, '没有被改回 failed / succeeded');
        $this->assertSame('管理员取消', $run->error);
        $this->assertSame(0, HsVersion::query()->count(), '没有交付版本');
        $this->assertNull($sys->refresh()->current_version_id);
        $this->assertSame('pending', $run->steps->firstWhere('name', 'deliver')->status);
    }

    // ------------------------------------------------------------ fixtures

    /** 最小 base-kit：ai-locked.json 用真的，其余文件只要存在 */
    private function makeBaseKit(string $kit): void
    {
        $real = dirname(__DIR__, 4).'/base-kit';
        $files = [
            'ai-locked.json' => (string) file_get_contents($real.'/ai-locked.json'),
            'artisan' => "#!/usr/bin/env php\n<?php\n",
            'composer.json' => '{"name":"newcube/hardsys-base-kit"}',
            'server.php' => '<?php',
            'phpunit.xml' => '<phpunit/>',
            'hardsys.json' => '{"name":"base","slug":"base","permissions":[]}',
            '.env.example' => 'APP_ENV=production',
            '.gitignore' => '/vendor',
            'bootstrap/app.php' => '<?php',
            'bootstrap/cache/packages.php' => '<?php return [];',
            'bootstrap/cache/services.php' => '<?php return [];',
            'config/hs.php' => '<?php return [];',
            'public/index.php' => '<?php',
            'routes/api.php' => '<?php',
            'routes/console.php' => '<?php',
            'app/Hs/Hs.php' => "<?php\n// locked facade",
            'app/Hs/Gate.php' => "<?php\n// locked gate",
            'app/Providers/HsServiceProvider.php' => '<?php',
            'app/Providers/AppServiceProvider.php' => '<?php',
            'database/migrations/0001_01_01_000000_create_hs_base_tables.php' => '<?php',
            'tests/TestCase.php' => '<?php',
            'tests/Hs/IdentityTest.php' => '<?php',
            'tests/Biz/.gitkeep' => '',
            'runtime/Dockerfile' => 'FROM scratch',
            'storage/logs/.gitignore' => '*',
            'vendor/autoload.php' => '<?php',
            'vendor/bin/pint' => '#!/usr/bin/env php',
            'vendor/bin/phpunit' => '#!/usr/bin/env php',
            'web/package.json' => '{"name":"hs-web"}',
            'web/tsconfig.json' => '{}',
            'web/vite.config.ts' => '// locked',
            'web/src/main.ts' => '// shell',
            'web/src/App.vue' => '<template/>',
            'web/src/hs/index.ts' => '// shell',
            'web/src/pages/Forbidden.vue' => '<template><div>403</div></template>',
            'web/src/pages/Home.vue' => '<template><div>home</div></template>',
            'web/node_modules/.bin/vite' => '',
            'public/favicon.ico' => 'x',
        ];
        foreach ($files as $rel => $content) {
            @mkdir(dirname("{$kit}/{$rel}"), 0777, true);
            file_put_contents("{$kit}/{$rel}", $content);
        }
    }

    private function rmrf(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path => $info) {
            if ($info->isLink() || $info->isFile()) {
                @unlink((string) $path) || @rmdir((string) $path);
            } else {
                @rmdir((string) $path);
            }
        }
        @rmdir($dir);
    }
}
