<?php

namespace Tests\Feature\CubeBuild;

use App\Domain\CubeBuild\ActionCatalog;
use App\Domain\CubeBuild\Models\CubeBinding;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Http\Support\RouteRel;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\CubeSim\CubeApi;
use Tests\TestCase;

/**
 * 安全测试 S11 的回归：绑定会话走旧接口（S11-1）、调速度（S11-2）、收回权限自动停（S11-3）、
 * 文本过滤（S11-5）、只能绑自己的会话（S11-6）。网关开关（S11-4）的用例在 overlay 的 Jdy2CubeActorGuardTest。
 */
class S11Test extends TestCase
{
    use CubeApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCube();
    }

    private function old(string $method, string $path, int $user, array $body = []): TestResponse
    {
        return $this->json($method, '/api/v1/ai/'.$path, $body, ['X-Company-Id' => '7', 'X-User-Id' => (string) $user]);
    }

    /** 业务组里所有带 {session} 的接口（内部回报接口除外），其他参数填 1 @return list<array{0: string, 1: string}> */
    private function sessionRoutes(int $session): array
    {
        $out = [];
        foreach (Route::getRoutes() as $r) {
            /** @var LaravelRoute $r */
            $rel = RouteRel::fromUri($r->uri());
            if ($rel === null || ! str_starts_with($rel, 'sessions/*') || RouteRel::isInternal($rel)) {
                continue;
            }
            $path = preg_replace('/\{[^}]+\}/', '1', str_replace('{session}', (string) $session, substr($r->uri(), strlen('api/v1/ai/'))));
            foreach (array_diff($r->methods(), ['HEAD']) as $m) {
                $out[] = [$m, $path];
            }
        }
        $this->assertGreaterThan(60, count($out));

        return $out;
    }

    private function rows(): string
    {
        return json_encode([AiGenSession::withTrashed()->get(), CubeBinding::query()->get(), CubeRun::query()->get(), DB::table('ai_gen_blueprints')->count(), DB::table('ai_gen_messages')->count()]);
    }

    public function test_s11_1_a_bound_session_follows_the_build_permission_on_every_old_door(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        $before = $this->rows();
        $routes = $this->sessionRoutes($session);
        // 44 只管 901；46 是员工；两人都有 AI 编辑权限
        foreach ([44, 46] as $user) {
            foreach ($routes as [$method, $path]) {
                $r = $this->old($method, $path, $user);
                // R1：会话只给创建人，别人拿到的跟「没有这个会话」一字不差
                $miss = $this->old($method, preg_replace("#^sessions/{$session}(?=/|\$)#", 'sessions/999999', $path), $user);
                $this->assertSame([$miss->getStatusCode(), $miss->json('code')], [$r->getStatusCode(), $r->json('code')], "{$user} {$method} {$path}: ".$r->getContent());
                $this->assertGreaterThanOrEqual(400, $r->getStatusCode());
            }
        }
        // 45 同范围：不能改、停、删
        foreach ($routes as [$method, $path]) {
            if ($method !== 'GET') {
                $r = $this->old($method, $path, 45);
                $miss = $this->old($method, preg_replace("#^sessions/{$session}(?=/|\$)#", 'sessions/999999', $path), 45);
                $this->assertSame([$miss->getStatusCode(), $miss->json('code')], [$r->getStatusCode(), $r->json('code')], "45 {$method} {$path}: ".$r->getContent());
                $this->assertGreaterThanOrEqual(400, $r->getStatusCode());
            }
        }
        $this->assertSame($before, $this->rows(), '被拒的请求改了库');
        $this->assertSame([], $this->world->s['writes']);
        // R1：同范围的 45 读也看不到（推流接口跳过，测试里会一直挂着）
        foreach ($routes as [$method, $path]) {
            if ($method === 'GET' && ! str_ends_with($path, '/stream')) {
                $this->assertSame(404, $this->old($method, $path, 45)->getStatusCode(), "45 {$method} {$path}");
            }
        }

        // 本人照常；R1 起企业超管也只看自己的
        $this->old('GET', "sessions/{$session}", 42)->assertOk();
        $this->old('GET', "sessions/{$session}", 43)->assertNotFound();
        $this->old('PUT', "sessions/{$session}/name", 42, ['name' => '设备系统 A'])->assertOk();
        $this->old('PUT', "sessions/{$session}/name", 43, ['name' => '设备系统 B'])->assertNotFound();

        // 列表：只有本人看得到
        $ids = fn (int $u) => array_column($this->old('GET', 'sessions?mode=studio', $u)->assertOk()->json('data'), 'id');
        $this->assertNotContains($session, $ids(44));
        $this->assertNotContains($session, $ids(45));
        $this->assertContains($session, $ids(42));
        $this->assertNotContains($session, $ids(43));

        // 开关关着也照样拦
        config(['cube_build.enabled' => false]);
        $this->assertSame(404, $this->old('DELETE', "sessions/{$session}", 44)->getStatusCode());
        $this->assertSame(404, $this->old('GET', "sessions/{$session}", 44)->getStatusCode());
        $this->old('GET', "sessions/{$session}", 42)->assertOk();
    }

    public function test_s11_1_sessions_that_are_not_bound_behave_as_before(): void
    {
        $plain = app(SessionService::class)->create(7, 42, '', SessionMode::Studio, '老工作台');
        $this->old('GET', "sessions/{$plain->id}", 42)->assertOk();
        // R1：没绑定的会话也只给创建人
        $this->old('GET', "sessions/{$plain->id}", 44)->assertNotFound();
        $this->assertNotContains($plain->id, array_column($this->old('GET', 'sessions?mode=studio', 44)->json('data'), 'id'));
    }

    public function test_s11_1_a_colleague_who_loses_the_scope_loses_the_session(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        $this->old('GET', "sessions/{$session}", 42)->assertOk();
        $this->world->user(7, 42, 'admin', []);
        $this->freshCache();
        $this->assertSame(403, $this->old('GET', "sessions/{$session}", 42)->getStatusCode());
        $this->assertSame(403, $this->old('POST', "sessions/{$session}/modify", 42, ['instruction' => '加一张表'])->getStatusCode());
    }

    public function test_s11_2_only_the_starter_or_the_boss_changes_the_speed(): void
    {
        $x = $this->executor();
        $x->start();
        // R1：搭建记录跟着会话走，同事和企业超管都当没有这次搭建
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/speed", ['speed' => 'slow'], 45));
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/speed", ['speed' => 'slow'], 43));
        $this->assertSame('fast', CubeRun::query()->find($x->run)->speed);
        $this->api('POST', "runs/{$x->run}/speed", ['speed' => 'slow'], 42)->assertOk()->assertJsonPath('data.run.speed', 'slow');
    }

    /** R1 复测 G2：别人会话上的搭建记录，读写都跟不存在一模一样，列表和系统页也不带别人的会话编号 */
    public function test_runs_follow_the_session_creator(): void
    {
        $x = $this->executor();
        $x->start();
        $run = $x->run;
        $session = (int) CubeRun::query()->find($run)->session_id;
        $paths = [['GET', "runs/{$run}"], ['GET', "runs/{$run}/summary"], ['GET', "runs/{$run}/events"], ['POST', "runs/{$run}/pause"], ['POST', "runs/{$run}/resume"],
            ['POST', "runs/{$run}/stop"], ['POST', "runs/{$run}/speed"], ['POST', "runs/{$run}/claim"], ['POST', "runs/{$run}/replan"]];
        foreach ([43, 45, 44, 46] as $u) { // 超管、同范围、别的范围、员工
            foreach ($paths as [$m, $path]) {
                $body = ['speed' => 'slow', 'reason' => 'pause', 'batch_id' => 'x', 'lease' => ['token' => 't', 'epoch' => 1]];
                $r = $this->api($m, $path, $body, $u);
                $miss = $this->api($m, str_replace("runs/{$run}", 'runs/999999', $path), $body, $u);
                $this->assertSame([$miss->getStatusCode(), $miss->getContent()], [$r->getStatusCode(), $r->getContent()], "{$u} {$m} {$path}");
                $this->assertStringNotContainsString('"session_id":'.$session, (string) $r->getContent());
            }
            $this->assertStringNotContainsString('"session_id":'.$session, (string) $this->api('GET', 'runs?system_app_id='.self::APP, [], $u)->getContent(), (string) $u);
            $this->assertStringNotContainsString('"session_id":'.$session, (string) $this->api('GET', 'systems/'.self::APP, [], $u)->getContent(), (string) $u);
        }
        $this->assertContains(CubeRun::query()->find($run)->status, CubeRun::ACTIVE, '别人停不掉');
        // 拿别人的会话去预览、开搭：跟没有这段对话一样
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/'.self::APP.'/preview', ['session_id' => $session], 45));
        // 本人照常
        $this->api('GET', "runs/{$run}", [], 42)->assertOk()->assertJsonPath('data.run.session_id', $session);
        $this->api('POST', "runs/{$run}/stop", [], 42)->assertOk();
    }

    public function test_s11_3_taking_the_ai_permission_away_stops_the_run(): void
    {
        $x = $this->executor();
        $x->start();
        $this->assertContains(CubeRun::query()->find($x->run)->status, CubeRun::ACTIVE);
        $this->old('PUT', 'acl/grants', 43, ['grants' => [['user_id' => 44, 'role' => 'editor'], ['user_id' => 45, 'role' => 'editor'], ['user_id' => 42, 'role' => 'viewer']]])->assertOk();
        $run = CubeRun::query()->find($x->run);
        $this->assertSame('stopped', $run->status);
        $this->assertNotNull($run->finished_at);
    }

    public function test_s11_3_taking_the_scope_away_stops_the_run_at_the_next_call(): void
    {
        $x = $this->executor();
        $x->start();
        $this->world->user(7, 42, 'admin', []);
        $this->refused('CUBE_FORBIDDEN', 403, $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease]));
        $this->assertSame('stopped', CubeRun::query()->find($x->run)->status);
    }

    public function test_s11_3_a_grant_row_deleted_in_the_database_stops_the_run_at_the_next_call(): void
    {
        $x = $this->executor();
        $x->start();
        \App\Models\AiAclGrant::query()->where('user_id', 42)->delete();
        $r = $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease]);
        $this->assertSame([403, 'AI_FORBIDDEN'], [$r->getStatusCode(), $r->json('code')]);
        $this->assertSame('stopped', CubeRun::query()->find($x->run)->status);
    }

    /**
     * R1（2026-12-17）：「手动+自动」是 AI 应用权限里单独一项（aiCubeBuild）；旧名单的「只读」折算后没有这一项，
     * 所以降成只读 = 收回手动+自动：连只读的轮询也 403，并当场停掉他的执行。有这一项（旧名单「编辑」）时照常。
     */
    public function test_s11_3_a_viewer_is_stopped_too_and_others_are_not_touched(): void
    {
        $x = $this->executor();
        $x->start();
        $this->api('GET', "runs/{$x->run}")->assertOk();
        $this->assertContains(CubeRun::query()->find($x->run)->status, CubeRun::ACTIVE, '有手动+自动时轮询照常');
        \App\Models\AiAclGrant::query()->where('user_id', 42)->update(['role' => 'viewer']);
        $r = $this->api('GET', "runs/{$x->run}");
        $this->assertSame([403, 'AI_FORBIDDEN'], [$r->getStatusCode(), $r->json('code')], '只读没有手动+自动');
        $this->assertSame('stopped', CubeRun::query()->find($x->run)->status);
        $this->assertSame(403, $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease])->getStatusCode());
    }

    /** 请求根本到不了这边的路径（离开企业、账号停用、库里删授权）：靠每 5 分钟的巡查 */
    public function test_s11_3_the_sweep_stops_runs_whose_starter_lost_access_without_calling(): void
    {
        $gone = function (string $how): void {
            match ($how) {
                '离开企业' => (function () { unset($this->world->s['users'][42]); })(),
                '账号停用' => (function () { $this->world->s['users'][42]['status'] = 'frozen'; })(),
                '库里删授权' => \App\Models\AiAclGrant::query()->where('user_id', 42)->delete(),
                '权限还在' => null,
            };
        };
        foreach (['离开企业', '账号停用', '库里删授权', '权限还在'] as $how) {
            $this->startOver();
            \App\Models\AiAclGrant::query()->updateOrCreate(['company_id' => 7, 'user_id' => 42], ['role' => 'editor', 'granted_by' => 43]);
            $this->world->user(7, 42, 'admin', [900], true, '小周');
            $x = $this->executor();
            $x->start();
            $gone($how);
            $this->freshCache();
            $this->artisan('ai:cube-prune', ['--sweep' => true])->assertSuccessful();
            $this->assertContains(CubeRun::query()->find($x->run)->status, CubeRun::ACTIVE, $how.'：执行权还没失效，不动');
            \App\Domain\CubeBuild\Models\CubeSystem::query()->update(['lease_expires_at' => now()->subMinutes(10)]);
            $this->artisan('ai:cube-prune', ['--sweep' => true])->assertSuccessful();
            $status = CubeRun::query()->find($x->run)->status;
            $how === '权限还在' ? $this->assertContains($status, CubeRun::ACTIVE, $how) : $this->assertSame('stopped', $status, $how);
        }
    }

    public function test_s11_3_the_boss_keeps_running_when_his_grant_row_goes(): void
    {
        $x = $this->executor(43);
        $x->start();
        \App\Models\AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 43, 'role' => 'editor', 'granted_by' => 43]);
        $this->old('PUT', 'acl/grants', 43, ['grants' => [['user_id' => 42, 'role' => 'editor']]])->assertOk();
        $this->assertContains(CubeRun::query()->find($x->run)->status, CubeRun::ACTIVE);
    }

    public function test_s11_5_links_and_event_attributes_are_refused(): void
    {
        foreach (['javascript:alert(1)', 'JaVa Script :x', 'vbscript:x', '<a href="x" onclick="y">', 'x onerror=alert(1)', '"onmouseover =x', 'data:text/html,abc',
            '&#106;avascript:x', '&lt;script', '<style>', '<link rel=x>',
            // 复测补的：实体一律拒，「<字母」开头的标签一律拒
            '&#x3C;b&#x3E;', '&#60', '&lt', '&LT;', '&gt;', '&amp;lt;', '&quot;', '&nbsp;', '&colon;', '&Tab;', '&NewLine;',
            '<a href=x>', '<details open>', 'a&lta', 'x&gtb', '&ampx', '<video src=x>', '<marquee>', '</p>', '<!--x-->', '<?php', '< b>', 'd a t a:text/html,x'] as $bad) {
            $this->assertNotNull(ActionCatalog::checkParams('field.setDescription', ['field' => 'f1', 'value' => $bad]), $bad);
        }
        foreach (['填写设备的存放位置', '单价<1000 时自动通过', 'one = 1', 'Phone: 123', '数量 * 单价', 'A&B 公司', '研发 & 生产', 'IF([数量]<[库存], "够", "不够")', 'R&D 部门', '金额<预算', '[姓名]&"-"&[部门]'] as $ok) {
            $this->assertNull(ActionCatalog::checkParams('field.setDescription', ['field' => 'f1', 'value' => $ok]), $ok);
        }
    }

    public function test_retest_1_unbinding_is_only_for_the_binder_or_the_boss_and_leaves_a_trace(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        foreach ([45, 46, 44] as $u) {
            $this->assertSame(403, $this->api('POST', 'systems/900/unbind', ['session_id' => $session], $u)->getStatusCode(), (string) $u);
        }
        $this->assertSame(1, CubeBinding::query()->count());
        $this->assertSame(404, $this->old('GET', "sessions/{$session}/fields", 46)->getStatusCode(), '解绑没成，守卫照管（R1：不是创建人一律 404）');
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/900/unbind', ['session_id' => $session + 99], 43));

        // 超管解除别人的绑定：成功，会话里留一句提醒
        $this->api('POST', 'systems/900/unbind', ['session_id' => $session], 43)->assertOk();
        $this->assertSame(0, CubeBinding::query()->count());
        $note = (string) \App\Models\AiGenMessage::query()->where('session_id', $session)->latest('id')->value('content');
        $this->assertStringContainsString('已被', $note);
        $this->assertStringContainsString('只有你自己能看', $note, 'R1 复测 L2：文案跟「会话只给创建人」一致');

        // 本人解除自己的：成功，不留提醒
        $mine = app(SessionService::class)->create(7, 42, '', SessionMode::Studio, '再来');
        $this->api('POST', 'systems/900/open', ['session_id' => $mine->id])->assertCreated();
        $this->api('POST', 'systems/900/unbind', ['session_id' => $mine->id], 42)->assertOk();
        $this->assertSame(0, \App\Models\AiGenMessage::query()->where('session_id', $mine->id)->count());
    }

    public function test_retest_1_when_the_system_is_deleted_only_the_binder_and_the_boss_keep_the_session(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        unset($this->world->s['systems'][900]);
        $this->freshCache();
        $this->old('GET', "sessions/{$session}", 42)->assertOk();
        // R1：企业超管也只看自己的
        $this->assertSame(404, $this->old('GET', "sessions/{$session}", 43)->getStatusCode());
        $this->assertSame(404, $this->old('GET', "sessions/{$session}", 45)->getStatusCode());
        $this->assertSame(404, $this->old('GET', "sessions/{$session}", 44)->getStatusCode());
    }

    public function test_round3_deleting_the_session_releases_the_binding(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        $this->assertSame(404, $this->old('DELETE', "sessions/{$session}", 45)->getStatusCode());
        $this->assertSame(1, CubeBinding::query()->count());
        $this->old('DELETE', "sessions/{$session}", 42)->assertOk();
        $this->assertSame(0, CubeBinding::query()->count());
    }

    public function test_round3_the_boss_can_clear_a_binding_after_the_system_is_gone_and_the_prune_clears_the_rest(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        unset($this->world->s['systems'][900]);
        $this->freshCache();
        $this->assertSame(403, $this->api('POST', 'systems/900/unbind', ['session_id' => $session], 45)->getStatusCode());
        $this->api('POST', 'systems/900/unbind', ['session_id' => $session], 43)->assertOk();
        $this->assertSame(0, CubeBinding::query()->count());

        // 会话被直接删掉（不走接口）留下的绑定：每天的清理删掉
        $this->world->system(7, 900, '设备系统');
        $this->freshCache();
        $again = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        AiGenSession::query()->whereKey($again)->delete();
        $this->artisan('ai:cube-prune')->assertSuccessful();
        $this->assertSame(0, CubeBinding::query()->count());
    }

    public function test_retest_2_the_usage_ledger_hides_sessions_you_cannot_read(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        AiGenSession::query()->whereKey($session)->update(['system_name' => '设备系统秘密']);
        DB::table('ai_usage_ledger')->insert(['company_id' => 7, 'user_id' => 42, 'period' => now()->format('Y-m'), 'scene' => 'other', 'ref_type' => 'gen_session', 'ref_id' => $session,
            'model' => 'x', 'total_tokens' => 10, 'points' => 1, 'created_at' => now()]);
        $row = fn (int $u) => $this->old('GET', 'quota/ledger', $u)->assertOk()->json('data.0');
        // R1：会话只给创建人——超管 43、同范围的 45 也看不到标题和编号
        foreach ([44, 46, 43, 45] as $u) {
            $r = $row($u);
            $this->assertSame([null, null, 1.0], [$r['ref_id'], $r['title'], (float) $r['points']], (string) $u);
            $this->assertSame([null, null], [$r['ref_type'], $r['user_id']], 'R1 复测 L1：来源类型和用的人也不给');
            $this->assertStringNotContainsString('秘密', json_encode($this->old('GET', 'quota/ledger', $u)->json(), JSON_UNESCAPED_UNICODE));
        }
        foreach ([42] as $u) {
            $this->assertSame([$session, '设备系统秘密'], [$row($u)['ref_id'], $row($u)['title']], (string) $u);
        }
    }

    public function test_s11_6_only_your_own_session_can_be_bound(): void
    {
        $theirs = app(SessionService::class)->create(7, 45, '', SessionMode::Studio, '小郑的');
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/900/open', ['session_id' => $theirs->id]));
        $this->assertSame(0, CubeBinding::query()->count());
        $mine = app(SessionService::class)->create(7, 42, '', SessionMode::Studio, '小周的');
        $this->api('POST', 'systems/900/open', ['session_id' => $mine->id])->assertCreated()->assertJsonPath('data.session_id', $mine->id);
    }
}
