<?php

namespace Tests\Feature\Proto;

use App\Models\HsAudit;
use App\Models\HsEvent;
use App\Models\HsMessage;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsPrototype;
use App\Models\HsSystem;
use App\Sandbox\Process\ProcessRunner;
use App\Sandbox\SandboxRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Pm\FakeWorld;
use Tests\TestCase;

/**
 * 第 3 批端到端（队列 sync；模型 / pnpm / Playwright 容器全假）：
 * 批准的计划书 → 规格 → 逐页生成 → lint/构建（回修）→ 截图 → 评审 → 自修正 → ready → 预览入场 → 对话改原型（回写计划书）→ 批准。
 */
class ProtoFlowTest extends TestCase
{
    use RefreshDatabase;

    private FakeWorld $world;

    private FakeBuildRunner $pnpm;

    private FakeShotRunner $podman;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
        $this->world = FakeWorld::install();
        $this->pnpm = new FakeBuildRunner;
        $this->podman = new FakeShotRunner;
        $this->app->instance(ProcessRunner::class, $this->pnpm);
        $this->app->instance(SandboxRunner::class, $this->podman);

        // SandboxSpec 红线要求宿主挂载路径是 / 开头且不含 ':'，Windows 上用当前盘根下的临时目录（PHP 把 /x 解析到 cwd 所在盘）
        $this->tmp = (DIRECTORY_SEPARATOR === '\\' ? '' : str_replace('\\', '/', sys_get_temp_dir())).'/hs-proto-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        $kit = $this->tmp.'/base-kit/web';
        @mkdir($this->tmp.'/tools/shoot', 0777, true);
        copy(dirname(__DIR__, 4).'/tools/shoot/shoot.mjs', $this->tmp.'/tools/shoot/shoot.mjs');
        @mkdir($kit.'/src/hs', 0777, true);
        file_put_contents($kit.'/package.json', '{"name":"hs-web"}');
        file_put_contents($kit.'/tsconfig.json', '{}');
        file_put_contents($kit.'/src/main.ts', '// shell');
        file_put_contents($kit.'/src/hs/index.ts', '// shell');
        @mkdir($kit.'/node_modules/.bin', 0777, true);
        file_put_contents($kit.'/node_modules/.bin/vite', '');
        @mkdir($kit.'/public', 0777, true);
        file_put_contents($kit.'/public/favicon.ico', 'x');
        @mkdir($this->tmp.'/workspaces', 0777, true);
        config([
            'hardsys.proto.base_kit_web' => $kit,
            'hardsys.proto.tools_path' => $this->tmp.'/tools',
            'hardsys.proto.baseline_path' => $this->tmp.'/baseline',
            'hardsys.deploy.workspaces_path' => $this->tmp.'/workspaces',
            'hardsys.proto.min_score' => 0.75,
            'hardsys.proto.max_rounds' => 2,
            'hardsys.proto.max_build_fixes' => 2,
            'hardsys.proto.concurrency' => 1,
        ]);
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

    /** 已批准计划书、处于 prototyping 的系统（第 2 批的终态） */
    private function approvedSystem(): HsSystem
    {
        $sys = HsSystem::query()->create(['company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'prototyping', 'visibility' => ['all' => true], 'manifest' => []]);
        $s = HsPmSession::query()->create(['system_id' => $sys->id, 'company_id' => 7, 'status' => 'approved', 'phase' => 'plan', 'brief' => '安全管理系统', 'domain' => 'safety', 'stats' => [], 'budget' => []]);
        $md = '';
        foreach (['1. 目标与范围', '2. 角色与权限', '3. 业务对象与关系', '4. 核心流程', '5. 页面清单', '6. 对平台 / 低代码的集成点', '7. 非功能', '8. 里程碑', '9. 开放问题'] as $t) {
            $md .= "## {$t}\n- 原条目 [RL-01]\n\n";
        }
        $plan = HsPlan::query()->create([
            'system_id' => $sys->id, 'session_id' => $s->id, 'version' => 1, 'markdown' => $md, 'status' => 'approved', 'approved_by' => 1, 'approved_at' => now(),
            'data' => [
                'roles' => [['name' => '安全员', 'platform_mapping' => 'employee', 'data_scope' => 'dept', 'permissions' => ['hazard.report'], 'refs' => ['RL-01']]],
                'entities' => [['name' => '隐患', 'fields' => [['name' => '单号', 'type' => 'string']], 'master_data' => false]],
                'pages' => [['menu' => '隐患台账', 'name' => '隐患台账', 'features' => ['列表'], 'actions' => [['action' => '上报', 'roles' => ['安全员']]], 'refs' => ['PG-01']]],
            ],
        ]);
        $sys->forceFill(['current_pm_session_id' => $s->id, 'current_plan_id' => $plan->id])->save();

        return $sys->refresh();
    }

    public function test_generate_preview_revise_and_approve(): void
    {
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";

        // 1. 生成（sync 队列：请求返回时整条链已跑完）
        $r = $this->postJson("{$base}/pm/prototype", [], $this->ctx())->assertCreated();
        $pid = (int) $r->json('prototype.id');
        $p = HsPrototype::query()->findOrFail($pid);
        $this->assertSame('ready', $p->status, (string) $p->error);
        $this->assertSame(1, $p->version);
        $this->assertSame(0, $p->rounds, '首轮评分 0.9 ≥ 0.75 不需要修正');
        $this->assertSame(1, $this->world->protoSpecCalls);
        $this->assertSame(3, $this->world->protoPageCalls, '三页各一次');
        $this->assertSame(0, $this->world->protoFixCalls);
        $this->assertSame(1, $this->pnpm->count('vue-tsc'));
        $this->assertSame(1, $this->pnpm->count('vite'));
        $this->assertStringContainsString('"pages"', $this->world->lastProtoSpecPrompt, '计划书 JSON 节选进了提示');
        $this->assertStringNotContainsString('上一版原型规格', $this->world->lastProtoSpecPrompt);

        // 工作区：壳 + 程序文件 + 模型页面；node_modules 不拷贝；public 不拷贝
        $web = "{$this->tmp}/workspaces/safety/proto/v1/web";
        $this->assertFileExists("{$web}/src/hs/index.ts");
        $this->assertFileExists("{$web}/src/proto/manifest.ts");
        $this->assertFileExists("{$web}/src/proto/data.ts");
        $this->assertFileExists("{$web}/src/router.ts");
        $this->assertFileExists("{$web}/hardsys.json");
        $this->assertFileExists("{$web}/src/pages/Hazards.vue");
        $this->assertFileExists("{$web}/src/pages/Home.vue");
        $this->assertFileDoesNotExist("{$web}/public/favicon.ico");
        $this->assertFileDoesNotExist("{$web}/node_modules/.bin/vite", 'node_modules 只能是链接，不能拷贝');
        $manifest = (string) file_get_contents("{$web}/src/proto/manifest.ts");
        $this->assertStringContainsString('"key": "admin"', $manifest);
        $this->assertStringContainsString('隐患台账', $manifest);
        $this->assertStringContainsString("permission: 'hazard.review'", (string) file_get_contents("{$web}/src/router.ts"));
        $hj = json_decode((string) file_get_contents("{$web}/hardsys.json"), true);
        $this->assertSame('safety', $hj['slug']);
        $this->assertContains('hazard.review', array_column($hj['permissions'], 'key'));
        // 构建产物 + current 链接 + 截图
        $this->assertFileExists("{$this->tmp}/workspaces/safety/proto/v1/dist/index.html");
        $this->assertSame('safety/proto/v1/dist', $p->dist_path);
        $this->assertFileExists("{$this->tmp}/workspaces/safety/proto/current/index.html", 'current → v1/dist');
        $shots = (array) $p->shots;
        $this->assertCount(4, $shots, '3 页 × admin + employee 能看的第一页');
        $this->assertSame(['home__admin.png', 'hazards__admin.png', 'review__admin.png', 'home__employee.png'], array_column($shots, 'file'));
        $this->assertFileExists("{$this->tmp}/workspaces/safety/proto/v1/shots/home__admin.png");
        $this->assertSame(1, $this->world->protoJudgeCalls, '4 张图一批');
        $this->assertEqualsWithDelta(0.9, $p->scores['judge']['avg'], 0.001);
        // 截图容器：无网、只读、keep-id、dist 只读挂载、用完即删
        $this->assertCount(1, $this->podman->created);
        $spec = $this->podman->created[0];
        $this->assertSame('none', $spec->network);
        $this->assertTrue($spec->readOnly);
        $this->assertSame('keep-id', $spec->userns);
        $this->assertStringStartsWith('hs-shot-safety-v1-', $spec->name);
        $this->assertSame([$spec->name], $this->podman->removed);
        // 事件 / 消息 / 会话状态恢复
        $s = HsPmSession::query()->findOrFail($sys->current_pm_session_id);
        $this->assertSame('approved', $s->status, '原型跑完会话状态回到 approved');
        $statuses = HsEvent::query()->where('session_id', $s->id)->where('type', 'prototype')->get()->map(fn (HsEvent $e): string => (string) ($e->payload['status'] ?? ''))->unique()->values()->all();
        foreach (['generating', 'building', 'shooting', 'judging', 'ready'] as $st) {
            $this->assertContains($st, $statuses);
        }
        $this->assertTrue(HsMessage::query()->where('session_id', $s->id)->where('role', 'assistant')->where('content', 'like', '%原型 v1 做好了%')->exists());
        $this->assertSame($pid, $sys->fresh()->current_prototype_id);

        // 2. 列表 / 详情 / 截图接口
        $this->getJson("{$base}/prototypes", $this->ctx())->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.status', 'ready')->assertJsonPath('items.0.pages', 3)->assertJsonPath('system_status', 'prototyping');
        $show = $this->getJson("{$base}/prototypes/{$pid}", $this->ctx())->assertOk()->assertJsonPath('prototype.preview_path', '/hs/safety/_proto/')->assertJsonCount(4, 'prototype.shots')->json('prototype');
        $this->assertSame('/api/v1/hardsys/systems/'.$sys->id.'/prototypes/'.$pid.'/shots/home__admin.png', $show['shots'][0]['url']);
        $this->assertEqualsWithDelta(0.9, $show['shots'][0]['score'], 0.001);
        $this->assertSame('hazards', $show['pages'][1]['key']);
        $this->get("{$base}/prototypes/{$pid}/shots/home__admin.png", $this->ctx())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get("{$base}/prototypes/{$pid}/shots/nope.png", $this->ctx())->assertNotFound();
        $this->get("{$base}/prototypes/{$pid}/shots/..%2F..%2Fplan.json", $this->ctx())->assertNotFound();
        // 别的企业看不到
        $this->getJson("{$base}/prototypes", ['X-Company-Id' => '8', 'X-User-Id' => '1', 'X-User-Name' => 'x'])->assertNotFound();

        // 3. 预览入场：一次性码 + next=/hs/safety/_proto/，cookie 之后 auth_request 放行 _proto 路径（系统并未部署）
        $sess = $this->postJson("{$base}/prototypes/{$pid}/session", [], $this->ctx())->assertOk()->assertJsonPath('base_path', '/hs/safety/_proto/')->assertJsonCount(2, 'roles')->json();
        $this->assertStringStartsWith('/hs/safety/_hs/enter?code=', $sess['enter_url']);
        $this->assertStringContainsString('&next='.rawurlencode('/hs/safety/_proto/'), $sess['enter_url']);
        $this->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/_proto/', 'X-Original-Method' => 'GET'])->assertStatus(401);
        $enter = $this->get($sess['enter_url']);
        $enter->assertRedirect('/hs/safety/_proto/');
        $cookie = collect($enter->headers->getCookies())->first(fn ($c) => $c->getName() === 'hs_sess_safety');
        $this->assertNotNull($cookie);
        foreach (['/hs/safety/_proto/', '/hs/safety/_proto/index.html', '/hs/safety/_proto/assets/index-abc123.js', '/hs/safety/_proto'] as $uri) {
            $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
                ->get('/_hs/auth', ['X-Original-URI' => $uri, 'X-Original-Method' => 'GET'])->assertOk()->assertHeader('X-HS-Mode', 'proto');
        }
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/_proto/../../.env', 'X-Original-Method' => 'GET'])->assertStatus(403);
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/_proto/a%00b', 'X-Original-Method' => 'GET'])->assertStatus(403);
        // 同一张 cookie 去真系统路径：系统没部署 → 503（原型模式不会放大到正式入口）
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/api/x', 'X-Original-Method' => 'GET'])->assertStatus(503);

        // 4. 对话改原型：prototyping 阶段的消息 = 修改意见 → v2，规格带上一版 + 意见，计划书 §5 回写为 v2
        $this->world->protoSpec = array_replace_recursive(FakeWorld::defaultProtoSpec(), []);
        $this->world->protoSpec['pages'][] = ['key' => 'stats', 'path' => '/stats', 'title' => '统计分析', 'kind' => 'board', 'icon' => 'PieChart', 'permission' => 'hazard.view', 'description' => '按部门统计', 'refs' => ['PG-04']];
        $r2 = $this->postJson("{$base}/pm/message", ['text' => '加一个统计分析页，按部门看隐患数'], $this->ctx())->assertOk();
        $pid2 = (int) $r2->json('prototype_id');
        $this->assertGreaterThan($pid, $pid2);
        $p2 = HsPrototype::query()->findOrFail($pid2);
        $this->assertSame('ready', $p2->status, (string) $p2->error);
        $this->assertSame(2, $p2->version);
        $this->assertSame('加一个统计分析页，按部门看隐患数', $p2->revision_note);
        $this->assertStringContainsString('上一版原型规格', $this->world->lastProtoSpecPrompt);
        $this->assertStringContainsString('用户的修改意见', $this->world->lastProtoSpecPrompt);
        $this->assertCount(4, $p2->pages);
        $this->assertSame('superseded', $p->fresh()->status, '新版 ready 后旧版 superseded');
        $this->assertFileExists("{$this->tmp}/workspaces/safety/proto/v2/dist/index.html");
        $this->assertSame($pid2, $sys->fresh()->current_prototype_id);
        $plan2 = HsPlan::query()->where('system_id', $sys->id)->orderByDesc('version')->firstOrFail();
        $this->assertSame(2, $plan2->version);
        $this->assertSame('approved', $plan2->status);
        $this->assertSame('superseded', HsPlan::query()->where('system_id', $sys->id)->where('version', 1)->value('status'));
        $this->assertSame($plan2->id, $sys->fresh()->current_plan_id);
        $this->assertSame($plan2->id, $p2->plan_id);
        $this->assertSame('prototype', $plan2->review['source']);
        $this->assertStringContainsString('**统计分析**（/stats，board）', $plan2->markdown);
        $this->assertStringContainsString('## 6. 对平台', $plan2->markdown, '只替换第 5 节，其它节保留');
        $this->assertStringContainsString('## 1. 目标与范围', $plan2->markdown);
        $this->assertSame('统计分析', $plan2->data['pages'][3]['name']);
        $this->assertSame(['安全管理员', '安全员'], $plan2->data['pages'][1]['actions'][0]['roles'], '按钮角色按权限反推');
        $this->assertTrue(HsMessage::query()->where('role', 'user')->where('content', '加一个统计分析页，按部门看隐患数')->exists(), '修改意见作为用户消息留在对话里');

        // 5. 批准：系统进入 developing；再批一次 409
        $this->postJson("{$base}/prototypes/{$pid}/approve", [], $this->ctx())->assertStatus(409);
        $this->postJson("{$base}/prototypes/{$pid2}/approve", [], $this->ctx())->assertOk()->assertJsonPath('prototype.status', 'approved');
        $this->assertSame('developing', $sys->fresh()->status);
        $this->assertSame(1, HsPrototype::query()->findOrFail($pid2)->approved_by);
        $this->postJson("{$base}/prototypes/{$pid2}/approve", [], $this->ctx())->assertStatus(409);

        $actions = HsAudit::query()->orderBy('id')->pluck('action')->all();
        foreach (['admin.proto.start', 'gw.proto_session', 'gw.enter', 'admin.proto.revise', 'admin.proto.approve'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function test_lint_and_typecheck_failures_are_fixed_by_model(): void
    {
        $sys = $this->approvedSystem();
        // Hazards 页第一次带 axios + 写死颜色，回修后干净；vue-tsc 第一次报 Hazards 的类型错
        $this->world->protoPage = function (string $file, bool $isFix, int $call): array {
            if ($file === 'src/pages/Hazards.vue' && ! $isFix) {
                return ['files' => [
                    ['path' => $file, 'content' => "<script setup lang=\"ts\">\nimport axios from 'axios';\n</script>\n<template><HsPage title=\"x\"><div style=\"color: #ff0000\">x</div></HsPage></template>"],
                    ['path' => 'src/hs/api.ts', 'content' => 'export const hacked = 1;'],
                    ['path' => '../../etc/passwd', 'content' => 'x'],
                ]];
            }

            return ['files' => [['path' => $file, 'content' => FakeWorld::goodPage($file)]]];
        };
        $this->pnpm->failTypecheckTimes = 1;

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, (string) $p->error);
        $this->assertSame(2, $this->world->protoFixCalls, 'lint 回修一次 + 类型报错回修一次');
        $this->assertStringContainsString('静态检查未通过', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('no-axios', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('no-hex', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('TS2322', $this->world->protoFixPrompts[1]);
        $this->assertStringContainsString('src/pages/Hazards.vue:12:5', $this->world->protoFixPrompts[1], '报错里的绝对路径已去掉');
        $this->assertSame(2, $this->pnpm->count('vue-tsc'));
        $this->assertSame(2, $this->pnpm->count('vite'), 'vite 不做类型检查，类型错时也跑一遍拿产物');
        $web = "{$this->tmp}/workspaces/safety/proto/v1/web";
        $this->assertFileDoesNotExist("{$web}/src/hs/api.ts", '白名单外的壳路径不被模型写入');
        $this->assertFileDoesNotExist("{$this->tmp}/etc/passwd");
        $this->assertStringNotContainsString('axios', (string) file_get_contents("{$web}/src/pages/Hazards.vue"));
        $this->assertSame(2, $p->scores['build']['attempt']);
        $this->assertTrue($p->scores['build']['typecheck']);
    }

    public function test_persistent_type_errors_degrade_to_vite_output_instead_of_failing(): void
    {
        $sys = $this->approvedSystem();
        $this->pnpm->failTypecheckTimes = 99;   // 模型怎么修都过不了 vue-tsc，但 vite 能出产物

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, (string) $p->error);
        $this->assertSame(2, $this->world->protoFixCalls, 'max_build_fixes=2 轮回修');
        $this->assertSame(3, $this->pnpm->count('vue-tsc'));
        $this->assertFalse($p->scores['build']['typecheck']);
        $this->assertSame(1, $p->scores['build']['type_errors']);
        $this->assertSame(3, $p->scores['build']['attempt']);
        $this->assertFileExists("{$this->tmp}/workspaces/safety/proto/current/index.html");
        $logs = HsEvent::query()->where('type', 'log')->pluck('payload')->map(fn (array $x): string => $x['text'] ?? '')->all();
        $this->assertNotEmpty(array_filter($logs, fn (string $t): bool => str_contains($t, '按 vite 产物继续')));
        // 回修提示只含这一页自己的报错，并说明壳文件不可改
        $this->assertStringContainsString('src/pages/Hazards.vue:12:5', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('壳文件不可改', $this->world->protoFixPrompts[0]);
    }

    public function test_low_judge_score_triggers_fix_round_with_screenshot(): void
    {
        $sys = $this->approvedSystem();
        // 第 1 轮 hazards 页 0.4，其它 0.9；第 2 轮全 0.9
        $this->world->protoScore = fn (string $file, int $judgeCall): float => $judgeCall === 1 && str_starts_with($file, 'hazards__') ? 0.4 : 0.9;

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, (string) $p->error);
        $this->assertSame(1, $p->rounds);
        $this->assertSame(2, $this->world->protoJudgeCalls);
        $this->assertSame(1, $this->world->protoFixCalls);
        $this->assertStringContainsString('表格操作列挤成两行', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('data:image/png;base64,', $this->world->protoFixPrompts[0], '回修时把截图一起喂给模型');
        $this->assertCount(2, $p->scores['history']);
        $this->assertEqualsWithDelta(0.9, $p->scores['judge']['avg'], 0.001);
        $this->assertSame(2, count($this->podman->created), '修正后重新截图');
        $this->assertSame(2, $this->pnpm->count('vite'), '修正后重新构建');
        $this->assertTrue(HsEvent::query()->where('type', 'prototype')->get()->contains(fn (HsEvent $e): bool => ($e->payload['status'] ?? '') === 'fixing'));
    }

    public function test_max_rounds_then_deliver_and_failed_shots_score_zero(): void
    {
        $sys = $this->approvedSystem();
        config(['hardsys.proto.max_rounds' => 1]);
        $this->world->protoScore = fn (string $file, int $call): float => str_starts_with($file, 'review__') ? 0.3 : 0.9;
        $this->podman->failFiles = ['home__employee.png'];

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, '修不好也按当前版本交付');
        $this->assertSame(1, $p->rounds);
        $this->assertSame(2, $this->world->protoJudgeCalls);
        $this->assertSame(0.0, (float) $p->scores['judge']['pages']['home__employee.png']['score'], '截图失败的页记 0 分');
        $this->assertFalse($p->shots[3]['ok']);
        $this->assertTrue(HsEvent::query()->where('type', 'log')->get()->contains(fn (HsEvent $e): bool => str_contains((string) ($e->payload['text'] ?? json_encode($e->payload)), '达到最大修正轮数')));
    }

    /** 原型 #4 的真实翻车：评审把 fix 回成数组 / 对象、issues 里夹对象 → 以前 Array to string conversion 整版 failed */
    public function test_judge_tolerates_array_fix_and_object_issues(): void
    {
        $sys = $this->approvedSystem();
        $this->world->protoScore = fn (string $file, int $call): float => $call === 1 && str_starts_with($file, 'hazards__') ? 0.4 : 0.9;
        $this->world->protoJudgeRows = function (array $rows, int $call): array {
            foreach ($rows as &$r) {
                if ($call === 1 && str_starts_with($r['file'], 'hazards__')) {
                    $r['fix'] = ['区域' => '表格操作列', '改法' => '固定宽度 120px 并用 el-button link'];
                    $r['issues'] = ['表格操作列挤成两行', ['area' => '筛选条', 'text' => '日期范围没有默认值']];
                    $r['similarity'] = '0.4';
                }
            }

            return $rows;
        };

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, (string) $p->error);
        $this->assertSame(1, $p->rounds);
        $this->assertStringContainsString('区域：表格操作列；改法：固定宽度 120px', $this->world->protoFixPrompts[0]);
        $this->assertStringContainsString('area：筛选条；text：日期范围没有默认值', $this->world->protoFixPrompts[0]);
    }

    /** 评审漏回一张：沿用上一轮这张的分数，而不是从平均分里消失；首轮漏回才记 failed */
    public function test_judge_missing_page_carries_previous_round_score(): void
    {
        $sys = $this->approvedSystem();
        config(['hardsys.proto.max_rounds' => 1]);
        $this->world->protoScore = fn (string $file, int $call): float => $call === 1 && str_starts_with($file, 'review__') ? 0.3 : 0.9;
        // 第 2 轮模型把 review 页漏了，且回的条数也对不上（只回 3 条，顺序兜底也救不了）
        $this->world->protoJudgeRows = fn (array $rows, int $call): array => $call === 2 ? array_values(array_filter($rows, fn (array $r): bool => ! str_starts_with($r['file'], 'review__'))) : $rows;

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p->status, (string) $p->error);
        $judge = $p->scores['judge'];
        $this->assertSame(2, $this->world->protoJudgeCalls);
        $this->assertSame(['review__admin.png'], $judge['carried']);
        $this->assertSame([], $judge['failed']);
        $this->assertEqualsWithDelta(0.3, $judge['pages']['review__admin.png']['score'], 0.001, '沿用第 1 轮的 0.3');
        $this->assertTrue($judge['pages']['review__admin.png']['carried']);
        $this->assertCount(4, $judge['pages']);
        $this->assertEqualsWithDelta((0.9 * 3 + 0.3) / 4, $judge['avg'], 0.001, '漏回的页没有从平均分里消失');
        $this->assertSame(1, $p->rounds);
        $this->assertTrue(HsEvent::query()->where('type', 'log')->get()->contains(fn (HsEvent $e): bool => str_contains((string) ($e->payload['text'] ?? ''), '沿用上一轮分数')));
    }

    /** 失败的版本不能留在台前：current 链接与 current_prototype_id 退回上一个 ready 版本 */
    public function test_failed_revision_restores_previous_ready_version(): void
    {
        $sys = $this->approvedSystem();
        $base = "/api/v1/hardsys/systems/{$sys->id}";
        $this->postJson("{$base}/pm/prototype", [], $this->ctx())->assertCreated();
        $p1 = HsPrototype::query()->firstOrFail();
        $this->assertSame('ready', $p1->status);
        $v1Index = (string) file_get_contents("{$this->tmp}/workspaces/safety/proto/v1/dist/index.html");

        // v2：构建成功（current 已切到 v2）之后截图容器整个失败 → failed
        $this->podman->noResult = true;
        $this->postJson("{$base}/prototypes/{$p1->id}/revise", ['note' => '把颜色改蓝'], $this->ctx())->assertCreated();
        $p2 = HsPrototype::query()->where('version', 2)->firstOrFail();
        $this->assertSame('failed', $p2->status);
        $this->assertNotNull($p2->dist_path, 'v2 构建过、发布过');
        $this->assertSame($p1->id, $sys->fresh()->current_prototype_id, 'current_prototype_id 退回 v1');
        $this->assertSame('ready', $p1->fresh()->status);
        $this->assertSame($v1Index, (string) file_get_contents("{$this->tmp}/workspaces/safety/proto/current/index.html"), 'current 链接退回 v1/dist');
        $this->assertSame(realpath("{$this->tmp}/workspaces/safety/proto/v1/dist"), realpath("{$this->tmp}/workspaces/safety/proto/current"));
        $this->assertTrue(HsEvent::query()->where('type', 'log')->get()->contains(fn (HsEvent $e): bool => str_contains((string) ($e->payload['text'] ?? ''), '预览已退回原型 v1')));
        // 详情接口对着的也是 v1
        $this->getJson("{$base}/prototypes", $this->ctx())->assertOk()->assertJsonPath('items.0.status', 'failed')->assertJsonPath('items.1.status', 'ready');
        // 没有任何好版本时：current_prototype_id 清空
        HsPrototype::query()->whereKey($p1->id)->update(['status' => 'failed']);
        $this->podman->noResult = true;
        $this->postJson("{$base}/pm/prototype", [], $this->ctx())->assertCreated();
        $this->assertNull($sys->fresh()->current_prototype_id);
    }

    public function test_busy_prototype_queues_chat_and_rejects_second_start(): void
    {
        $sys = $this->approvedSystem();
        $s = HsPmSession::query()->findOrFail($sys->current_pm_session_id);
        $plan = HsPlan::query()->findOrFail($sys->current_plan_id);
        $busy = HsPrototype::query()->create(['system_id' => $sys->id, 'session_id' => $s->id, 'plan_id' => $plan->id, 'version' => 1, 'status' => 'building']);
        $sys->forceFill(['current_prototype_id' => $busy->id])->save();
        $base = "/api/v1/hardsys/systems/{$sys->id}";

        $this->postJson("{$base}/pm/prototype", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PROTO_BUSY');
        $this->postJson("{$base}/prototypes/{$busy->id}/revise", ['note' => '改一下'], $this->ctx())->assertStatus(409);
        $this->postJson("{$base}/pm/message", ['text' => '顺便把颜色改蓝'], $this->ctx())->assertOk()->assertJsonPath('queued', true);
        $this->assertTrue(HsMessage::query()->where('role', 'user')->where('content', '顺便把颜色改蓝')->exists());
        $this->assertSame(0, $this->world->protoSpecCalls);
        $this->postJson("{$base}/prototypes/{$busy->id}/session", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PROTO_NOT_READY');
        $this->postJson("{$base}/prototypes/{$busy->id}/approve", [], $this->ctx())->assertStatus(409);
    }

    public function test_start_requires_approved_plan(): void
    {
        $sys = $this->approvedSystem();
        HsPlan::query()->whereKey($sys->current_plan_id)->update(['status' => 'draft']);
        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertStatus(409)->assertJsonPath('code', 'HS_PLAN_NOT_APPROVED');
        $this->assertSame(0, HsPrototype::query()->count());
    }

    public function test_page_generation_failure_marks_prototype_failed(): void
    {
        $sys = $this->approvedSystem();
        // Review 页模型永远不给页面文件（只给别的路径）→ 重试一次仍失败 → failed，会话状态回 approved
        $this->world->protoPage = fn (string $file, bool $isFix, int $call): array => $file === 'src/pages/Review.vue'
            ? ['files' => [['path' => 'src/components/Nope.vue', 'content' => '<template><div/></template>']]]
            : ['files' => [['path' => $file, 'content' => FakeWorld::goodPage($file)]]];

        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated();
        $p = HsPrototype::query()->firstOrFail();
        $this->assertSame('failed', $p->status);
        $this->assertStringContainsString('页面生成失败：review', (string) $p->error);
        $this->assertStringContainsString('src/pages/Review.vue', (string) $p->error);
        $this->assertSame(4, $this->world->protoPageCalls, '3 页 + 失败页重试 1 次');
        $this->assertSame('approved', HsPmSession::query()->findOrFail($sys->current_pm_session_id)->status);
        $this->assertTrue(HsMessage::query()->where('kind', 'error')->where('content', 'like', '%原型 v1 生成失败%')->exists());
        // 失败后可以重新开始
        $this->world->protoPage = null;
        $this->postJson("/api/v1/hardsys/systems/{$sys->id}/pm/prototype", [], $this->ctx())->assertCreated()->assertJsonPath('prototype.version', 2);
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
