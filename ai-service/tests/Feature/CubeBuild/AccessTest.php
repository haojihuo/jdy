<?php

namespace Tests\Feature\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBinding;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\CubeBuild\Models\CubeSystem;
use App\Domain\CubeBuild\Models\CubeTicket;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Models\AiAclGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\CubeSim\CubeApi;
use Tests\Support\CubeSim\HeadlessExecutor;
use Tests\TestCase;

/** 谁能用、什么时候能用：占用、换企业、换系统、换会话、收回权限、许可重放、开关 */
class AccessTest extends TestCase
{
    use CubeApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCube();
    }

    /** 除 status 以外的每一条接口，都用能通过校验的参数 @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    private function everything(HeadlessExecutor $x, string $step, string $batch): array
    {
        $lease = ['lease' => $x->lease];
        $session = CubeBinding::query()->value('session_id');
        $run = "runs/{$x->run}";
        $all = [
            ['GET', 'systems/{A}', []], ['POST', 'systems/{A}/open', []], ['POST', 'systems/{A}/unbind', ['session_id' => $session]],
            ['GET', 'systems/{A}/snapshot', []], ['POST', 'systems/{A}/lease', ['tab' => 'tab-0123456789abcdef', 'takeover' => true]],
            ['POST', 'systems/{A}/lease/renew', $lease], ['POST', 'systems/{A}/lease/release', $lease], ['POST', 'systems/{A}/lease/request', []],
            ['POST', 'systems/{A}/preview', ['session_id' => $session]],
            ['POST', 'runs', ['system_app_id' => self::APP, 'session_id' => $session, 'client_id' => 'client-00001'] + $lease], ['GET', 'runs?system_app_id={A}', []],
            ['GET', $run, []], ['POST', $run.'/claim', $lease], ['POST', "{$run}/steps/{$step}/ticket", $lease], ['POST', "{$run}/steps/{$step}/verify", $lease],
            ['POST', $run.'/receipts', $lease + ['receipts' => [['id' => $step, 'status' => 'failed', 'error' => ['code' => 'INVALID']]]]],
            ['POST', $run.'/replan', $lease + ['batch_id' => $batch, 'reason' => 'takeover']], ['POST', $run.'/pause', $lease + ['reason' => 'pause']], ['POST', $run.'/resume', $lease],
            ['POST', $run.'/stop', []], ['POST', $run.'/speed', ['speed' => 'slow']], ['POST', "{$run}/batches/{$batch}/retract", $lease], ['POST', "{$run}/batches/{$batch}/retry", $lease],
            ['GET', $run.'/events', []], ['GET', $run.'/summary', []],
        ];
        $routes = array_filter(iterator_to_array(Route::getRoutes()), static fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/ai/cube-build/'));
        $this->assertCount(count($routes) - 1, $all, '有接口没放进越权检查');

        return array_combine(array_map(static fn ($c) => $c[0].' '.$c[1], $all), $all);
    }

    private function rows(): string
    {
        // 申请执行权之前的编号、步骤状态、凭证、搭建状态：被拒之后一个都不能变
        return json_encode([CubeSystem::query()->get(), CubeStep::query()->get(['uid', 'status', 'attempts']), CubeTicket::query()->get(), CubeRun::query()->get(), CubeBinding::query()->get(), $this->world->s['writes']]);
    }

    public function test_every_endpoint_refuses_outsiders_and_changes_nothing(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch, $step] = $this->upTo($x, 'form.save', '设备档案');
        $before = $this->rows();
        $who = ['别的企业的超管' => [80, 8, 404], '没有这个系统的搭建范围' => [44, 7, 403], '普通员工' => [46, 7, 403], '没有 AI 编辑权限' => [47, 7, 403]];
        $this->world->user(7, 47, 'admin', [self::APP]);
        foreach ($this->everything($x, $step['id'], $batch['id']) as $name => [$method, $path, $body]) {
            foreach ($who as $label => [$user, $company, $status]) {
                $r = $this->api($method, str_replace('{A}', '900', $path), $body, $user, $company);
                // 放手和停止不看搭建权限，但也不能动别人的
                $want = $path === 'systems/{A}/lease/release' && $user !== 47 ? 409 : $status;
                // R1：runs/{run} 下的接口先按会话归属：不是发起人就当没有这次搭建（404，跟乱填编号一样），排在权限检查之前
                // （47 没有 AI 搭建权限，中间件先拦，对任何编号都一样 403）
                if (str_starts_with($path, 'runs/') && $company === 7 && $user !== 47) {
                    $want = 404;
                }
                $this->assertSame($want, $r->getStatusCode(), "{$label} → {$name}：".$r->getContent());
            }
            $this->assertSame($before, $this->rows(), $name.' 被拒了却改了东西');
        }
    }

    public function test_a_guessed_number_looks_the_same_as_a_foreign_one(): void
    {
        $x = $this->executor();
        $x->start();
        $this->assertSame($this->api('GET', 'systems/990')->getContent(), $this->api('GET', 'systems/123456')->getContent());
        $this->assertSame($this->api('GET', "runs/{$x->run}", [], 80, 8)->getContent(), $this->api('GET', 'runs/999999', [], 80, 8)->getContent());
    }

    public function test_numbers_from_another_system_session_or_run_do_not_mix(): void
    {
        $this->world->user(7, 42, 'admin', [900, 901]);
        $x = $this->executor();
        $x->start();
        [$batch, $step] = $this->upTo($x, 'form.save', '设备档案');
        $y = $this->executor(42, 7, 901);
        $y->start('tab-second-system-1');

        // 用 901 的执行权和搭建，去碰 900 的步骤、批
        $lease = ['lease' => $y->lease];
        $this->refused('CUBE_STEP_INVALID', 422, $this->api('POST', "runs/{$y->run}/steps/{$step['id']}/ticket", $lease));
        $this->refused('CUBE_STEP_INVALID', 422, $this->api('POST', "runs/{$y->run}/batches/{$batch['id']}/retract", $lease));
        $this->refused('CUBE_LEASE_LOST', 409, $this->api('POST', "runs/{$x->run}/steps/{$step['id']}/ticket", $lease));
        $this->refused('CUBE_LEASE_LOST', 409, $this->api('POST', "runs/{$x->run}/claim", $lease));
        $r = $this->api('POST', "runs/{$y->run}/receipts", $lease + ['receipts' => [['id' => $step['id'], 'status' => 'done']]]);
        $this->assertSame('unknown', $r->json('data.results.0.result'));

        // 拿 900 的会话在 901 里预览、开始、解绑、绑定
        $session = CubeBinding::query()->where('system_app_id', 900)->value('session_id');
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/901/preview', ['session_id' => $session]));
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'runs', $lease + ['system_app_id' => 901, 'session_id' => $session, 'client_id' => 'client-00002']));
        $this->api('POST', "runs/{$y->run}/stop")->assertOk();
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/901/unbind', ['session_id' => $session]));
        $this->assertSame(2, CubeBinding::query()->count(), '拿别的会话编号把绑定解掉了');
        $this->api('POST', 'systems/901/unbind', ['session_id' => CubeBinding::query()->where('system_app_id', 901)->value('session_id')])->assertOk();
        $this->refused('CUBE_RUN_STATE', 409, $this->api('POST', 'systems/901/open', ['session_id' => $session]));
        // 别的企业的会话
        $foreign = app(SessionService::class)->create(8, 80, '别人的', SessionMode::Studio);
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', 'systems/901/open', ['session_id' => $foreign->id]));
    }

    public function test_taking_away_any_permission_stops_the_next_call_and_a_ticket_already_issued(): void
    {
        $take = [
            '可搭建范围' => fn () => $this->world->user(7, 42, 'admin', []),
            '维护权限' => fn () => $this->world->user(7, 42, 'admin', [900], false),
            '降为员工' => fn () => $this->world->user(7, 42, 'employee', [900]),
            'AI 编辑权限' => fn () => AiAclGrant::query()->where('user_id', 42)->update(['role' => 'viewer']),
            '系统删了' => function (): void {
                unset($this->world->s['systems'][900]);
            },
        ];
        foreach ($take as $what => $fn) {
            $this->startOver();
            $x = $this->executor();
            $x->start();
            [, $step] = $this->upTo($x, 'form.save', '设备档案');
            $ticket = $this->ticket($x, $step)->assertOk()->json('data.ticket');
            $fn();
            [$status] = $x->save($step, $ticket);
            $this->assertContains($status, [403, 404], $what);
            $this->assertSame([], $this->world->writes('definition'), $what.'收回以后还存进去了');
            $this->assertContains($this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease])->getStatusCode(), [403, 404], $what);
        }
    }

    public function test_when_permission_cannot_be_checked_nothing_is_let_through(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $ticket = $this->ticket($x, $step)->json('data.ticket');
        $this->world->down = true;
        $this->refused('CUBE_CHECK_FAILED', 503, $this->consume($ticket, 'POST', 'forms/designer/definitions', ['system_id' => 900, 'column_id' => $x->open]));
        $this->assertNull(CubeTicket::query()->latest('id')->value('used_json'));
    }

    public function test_the_creator_may_build_his_own_system_outside_his_scope(): void
    {
        $this->world->system(7, 902, '自己建的', 44);
        $this->api('GET', 'systems/902', [], 44)->assertOk();
        // 有了表单以后，平台不让他看发布情况，就不能搭，也要说清楚原因
        $this->world->column(902, '已有的');
        $this->refused('CUBE_FORBIDDEN', 403, $this->api('GET', 'systems/902', [], 44));
        $this->world->user(7, 44, 'admin', [], false);
        $this->refused('CUBE_FORBIDDEN', 403, $this->api('GET', 'systems/902', [], 44));
    }

    public function test_a_delegate_cannot_use_it(): void
    {
        $this->refused('CUBE_DELEGATE_FORBIDDEN', 403, $this->api('GET', 'systems/900', [], 42, 7, ['X-Delegate-Id' => '5']));
        $this->assertFalse($this->api('GET', 'status', [], 42, 7, ['X-Delegate-Id' => '5'])->json('data.can_use'));
    }

    public function test_systems_that_are_in_use_or_made_elsewhere_are_refused(): void
    {
        $id = $this->world->column(900, '在用的', 'form', []);
        $this->world->s['published'][] = $id;
        $this->assertSame('CUBE_SYSTEM_PUBLISHED', $this->api('GET', 'systems/900')->assertOk()->json('data.block.code'));
        $this->refused('CUBE_SYSTEM_PUBLISHED', 409, $this->api('POST', 'systems/900/open'));
        $this->world->s['published'] = [];
        for ($i = 0; $i < 40; $i++) {
            $this->world->column(900, '表单'.$i);
        }
        $this->refused('CUBE_TOO_MANY_FORMS', 409, $this->api('POST', 'systems/900/open'));
    }

    public function test_publishing_midway_stops_ai_from_touching_that_form(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $this->world->s['published'][] = $x->open;
        $this->refused('CUBE_SYSTEM_PUBLISHED', 409, $this->ticket($x, $step));
    }

    // ---------- 执行权 ----------

    public function test_only_one_page_can_build_at_a_time(): void
    {
        $x = $this->executor();
        $x->start();
        $tab = ['tab' => 'tab-another-page-01'];
        $r = $this->api('POST', 'systems/900/lease', $tab, 45);
        $this->refused('CUBE_LEASE_HELD', 409, $r);
        $this->assertSame(['小周', false, false], [$r->json('holder.holder_name'), $r->json('holder.is_me'), $r->json('holder.can_takeover')]);
        $this->refused('CUBE_LEASE_HELD', 409, $this->api('POST', 'systems/900/lease', $tab + ['takeover' => true], 45));
        $this->assertSame([false, true, true], array_map(fn ($u) => $this->api('GET', 'systems/900', [], $u)->json('data.lease.can_takeover'), [45, 42, 43]));

        $this->assertTrue($this->api('POST', 'systems/900/lease/request', [], 45)->json('data.sent'));
        $events = $this->api('GET', "runs/{$x->run}/events")->json('data.events');
        $this->assertSame('小郑', end($events)['data']['user_name']);

        // 自己开第二个页面：不点「在这里继续」就不抢
        $this->refused('CUBE_LEASE_HELD', 409, $this->api('POST', 'systems/900/lease', $tab));
        $second = $this->api('POST', 'systems/900/lease', $tab + ['takeover' => true])->assertOk()->json('data');
        $this->assertSame($x->lease['epoch'] + 1, $second['epoch']);
        $this->assertSame('paused', CubeRun::query()->value('status'), '换了页面就该停着等人点');
        $this->refused('CUBE_LEASE_LOST', 409, $this->api('POST', 'systems/900/lease/renew', ['lease' => $x->lease]));
        // 超管接手
        $this->api('POST', 'systems/900/lease', ['tab' => 'tab-the-boss-000001', 'takeover' => true], 43)->assertOk();
    }

    public function test_a_page_that_slept_cannot_write_after_waking_up(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $ticket = $this->ticket($x, $step)->json('data.ticket');
        $this->travel(31)->seconds();
        // 没人接手，只是过期了：也不能写
        [$status, $json] = $x->save($step, $ticket);
        $this->assertSame([409, 'CUBE_LEASE_LOST'], [$status, $json['code']]);
        // 同事接手以后醒来
        $this->api('POST', 'systems/900/lease', ['tab' => 'tab-another-page-01'], 45)->assertOk();
        foreach (['claim' => [], 'pause' => ['reason' => 'pause'], 'resume' => [], 'receipts' => ['receipts' => [['id' => $step['id'], 'status' => 'done']]]] as $path => $body) {
            $this->refused('CUBE_LEASE_LOST', 409, $this->api('POST', "runs/{$x->run}/{$path}", ['lease' => $x->lease] + $body));
        }
        $this->refused('CUBE_LEASE_LOST', 409, $this->ticket($x, $step));
        $this->assertSame([], $this->world->writes('definition'));
    }

    public function test_a_lease_token_is_useless_to_anyone_else(): void
    {
        $x = $this->executor();
        $x->start();
        // R1：同事拿着令牌也不行——别人的搭建记录直接当不存在
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease], 45));
        foreach ([['user' => 42, 'lease' => ['token' => 'wrong', 'epoch' => $x->lease['epoch']]], ['user' => 42, 'lease' => ['epoch' => $x->lease['epoch'] + 1] + $x->lease]] as $c) {
            $this->refused('CUBE_LEASE_LOST', 409, $this->api('POST', "runs/{$x->run}/claim", ['lease' => $c['lease']], $c['user']));
        }
        $this->assertStringNotContainsString($x->lease['token'], CubeSystem::query()->get()->toJson(), '令牌明文存进库了');
    }

    // ---------- 凭证 ----------

    public function test_a_ticket_works_once_for_exactly_one_thing(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $column = $x->open;
        $grant = $this->ticket($x, $step)->assertOk()->json('data');
        $t = $grant['ticket'];
        $this->assertSame(["PUT system-apps/900/columns/{$column}/name", 'POST forms/designer/definitions'], $grant['allow']);
        $body = ['system_id' => 900, 'column_id' => $column];
        $def = 'forms/designer/definitions';
        $no = fn ($r) => $this->refused('CUBE_TICKET_INVALID', 403, $r);

        $no($this->consume($t, 'POST', $def, ['system_id' => 901, 'column_id' => $column]));
        $no($this->consume($t, 'POST', $def, ['system_id' => 900, 'column_id' => $column + 1]));
        $no($this->consume($t, 'PUT', "system-apps/900/columns/{$column}/name", ['name' => '别的名字']));
        $no($this->consume($t, 'POST', 'system-apps/900/columns', ['node_type' => 'form', 'parent_id' => null]));
        $no($this->consume($t, 'POST', "system-apps/900/columns/{$column}/publish", []));
        $no($this->consume($t, 'POST', 'approval-flows/3/enable', []));
        $no($this->consume($t, 'POST', $def, $body, 45));
        $no($this->consume($t, 'POST', $def, $body, 42, 8));
        $no($this->consume($t.'x', 'POST', $def, $body));
        $no($this->consume('999.'.explode('.', $t)[1], 'POST', $def, $body));
        $this->refused('CUBE_BASE_STALE', 409, $this->consume($t, 'POST', $def, $body + ['base_definition_id' => 5]));

        $this->consume($t, 'POST', $def, $body)->assertOk();
        $no($this->consume($t, 'POST', $def, $body));
        $this->assertStringNotContainsString(explode('.', $t)[1], CubeTicket::query()->get()->toJson());

        // 没用过的机会不能回报成功，别人也不能替你回报
        $no($this->report($t, 0, 200, ['name' => 'x']));
        $no($this->report($t, 1, 201, ['definition_id' => 5], 45));
        $no($this->report($t, 7, 201, ['definition_id' => 5]));
    }

    public function test_tickets_expire_and_a_new_one_cancels_the_old(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $body = ['system_id' => 900, 'column_id' => $x->open];
        $old = $this->ticket($x, $step)->json('data.ticket');
        $new = $this->ticket($x, $step)->json('data.ticket');
        $this->refused('CUBE_TICKET_INVALID', 403, $this->consume($old, 'POST', 'forms/designer/definitions', $body));
        for ($i = 0; $i < 13; $i++) {
            $this->travel(10)->seconds();
            $this->api('POST', 'systems/900/lease/renew', ['lease' => $x->lease])->assertOk();
        }
        $this->refused('CUBE_TICKET_INVALID', 403, $this->consume($new, 'POST', 'forms/designer/definitions', $body));
    }

    public function test_tickets_are_refused_out_of_turn_and_for_steps_that_write_nothing(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'form.rename', '设备档案');
        $this->refused('CUBE_STEP_INVALID', 422, $this->ticket($x, end($batch['steps'])));
        $this->refused('CUBE_STEP_INVALID', 422, $this->ticket($x, $batch['steps'][2]));
        $this->refused('CUBE_STEP_INVALID', 422, $this->ticket($x, $batch['steps'][0]));
        $this->refused('CUBE_STEP_INVALID', 422, $this->ticket($x, ['id' => 'r1b2s999v1']));
        $this->api('POST', "runs/{$x->run}/pause", ['lease' => $x->lease, 'reason' => 'pause'])->assertOk();
        $this->refused('CUBE_RUN_STATE', 409, $this->ticket($x, $batch['steps'][1]));
    }

    public function test_the_ticket_desk_only_talks_to_the_gateway(): void
    {
        foreach (['', 'wrong'] as $token) {
            $this->assertSame(403, $this->consume('1.x', 'POST', 'approval-flows', [], 42, 7, $token)->getStatusCode());
        }
        $this->assertSame(403, $this->postJson('/api/v1/ai/internal/cube/tickets/report', [], ['X-Company-Id' => '7', 'X-User-Id' => '43'])->getStatusCode());
    }

    public function test_an_approval_flow_that_is_in_use_is_never_written(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'approval.save_draft');
        $column = $x->flow['column'];
        $ticket = $this->ticket($x, $step)->assertOk()->json('data.ticket');
        $this->world->s['flows'][$column] = ['id' => 5, 'status' => 'active', 'updated_at' => 'x', 'flow' => ['nodes' => [['id' => 'human']]]];
        [$status, $json] = $x->save($step, $ticket);
        $this->assertSame([409, 'CUBE_BASE_STALE'], [$status, $json['code']]);
        $this->refused('CUBE_BASE_STALE', 409, $this->ticket($x, $step));
        $this->assertSame([], $this->world->writes('flow'));
    }

    // ---------- 人建的 ----------

    public function test_forms_made_by_a_human_can_be_referenced_but_never_written(): void
    {
        $mine = $this->world->column(900, '设备档案', 'form', [['id' => 'fdh1', 'label' => '设备编号', 'type' => 'input_text', 'custom' => ['a' => 1]]]);
        $plan = $this->planner->sample['batches'];
        // 规划方说「设备档案用人建的那张」，却又想打开它去改
        $this->planner->sample['batches'] = [$plan[0], ['adopt' => [['kind' => 'form', 'key' => 'equipment', 'column_id' => $mine, 'name' => '设备档案']], 'depends_on' => [],
            'steps' => [['action' => 'tree.openForm', 'params' => ['column_id' => $mine], 'say' => '打开'], ['action' => 'form.save', 'params' => [], 'say' => '保存']]] + $plan[1]];
        $this->app->instance(\App\Domain\CubeBuild\Contracts\CubePlanner::class, new class($this->planner) implements \App\Domain\CubeBuild\Contracts\CubePlanner
        {
            public function __construct(private readonly \Tests\Support\CubeSim\SamplePlanner $in) {}

            public function preview(\App\Models\AiGenSession $s, array $snap): array
            {
                return $this->in->preview($s, $snap);
            }

            public function nextBatches(CubeRun $run, array $snap, array $have): \App\Domain\CubeBuild\Contracts\PlanChunk
            {
                $c = $this->in->nextBatches($run, $snap, $have);
                $out = array_map(fn ($b) => $b['title'] === '设备档案' ? $b + ['adopt' => $this->in->sample['batches'][1]['adopt']] : $b, $c->batches);

                return new \App\Domain\CubeBuild\Contracts\PlanChunk($out, $c->complete);
            }

            public function replan(CubeRun $run, \App\Domain\CubeBuild\Models\CubeBatch $b, string $r, ?array $cur, array $snap): \App\Domain\CubeBuild\Contracts\ReplanResult
            {
                return $this->in->replan($run, $b, $r, $cur, $snap);
            }
        });
        $was = $this->world->s['defs'][$mine];
        $x = $this->executor();
        $x->start();
        try {
            $x->build();
        } catch (\Tests\Support\CubeSim\SimRefused $e) {
            $this->assertSame('CUBE_FORBIDDEN', $e->errorCode);
        }
        $this->assertSame($was, $this->world->s['defs'][$mine]);
        $this->assertSame([], [...$this->world->writes('definition'), ...$this->world->writes('rename')]);
        $this->assertSame('human', \App\Domain\CubeBuild\Models\CubeObject::query()->where('real_id', $mine)->value('origin'));
    }

    public function test_adopting_needs_a_real_column_of_this_system(): void
    {
        $x = $this->executor();
        $x->start();
        $run = CubeRun::query()->firstOrFail();
        $other = $this->world->column(901, '别的系统的表单', 'form', []);
        $group = $this->world->column(900, '分组', 'group');
        $store = app(\App\Domain\CubeBuild\BatchStore::class);
        $snap = app(\App\Domain\CubeBuild\RunService::class)->snapshot(7, 42, 900, $run->session_id);
        $store->adopt($run, [
            ['kind' => 'form', 'key' => 'a', 'column_id' => $other], ['kind' => 'form', 'key' => 'b', 'column_id' => $group], ['kind' => 'form', 'key' => 'c', 'column_id' => 987654],
            ['kind' => 'flow', 'key' => 'd', 'column_id' => $group], ['kind' => 'form', 'key' => '坏', 'column_id' => $group], '乱写的',
        ], $snap);
        $this->assertSame(0, \App\Domain\CubeBuild\Models\CubeObject::query()->where('origin', 'human')->count());
    }

    // ---------- 开关、旧入口 ----------

    public function test_with_the_switch_off_everything_is_gone_even_a_ticket_already_issued(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch, $step] = $this->upTo($x, 'form.save', '设备档案');
        $t = $this->ticket($x, $step)->json('data.ticket');
        $all = $this->everything($x, $step['id'], $batch['id']);
        config(['cube_build.enabled' => false]);
        $before = $this->rows();
        foreach ($all as $name => [$method, $path, $body]) {
            $this->refused('CUBE_DISABLED', 404, $this->api($method, str_replace('{A}', '900', $path), $body));
        }
        $this->refused('CUBE_DISABLED', 404, $this->consume($t, 'POST', 'forms/designer/definitions', ['system_id' => 900, 'column_id' => $x->open]));
        $this->assertSame($before, $this->rows());
        $this->api('GET', 'status')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.can_use', false);
    }

    public function test_the_switch_is_off_unless_someone_turns_it_on(): void
    {
        $this->assertFalse((require base_path('config/cube_build.php'))['enabled']);
    }

    public function test_status_tells_each_person_whether_he_can_use_it(): void
    {
        $can = fn (int $u) => $this->api('GET', 'status', [], $u)->json('data.can_use');
        $this->assertSame([true, true, false], [$can(42), $can(43), $can(46)]);
        $this->assertNull($can(47), '没有 AI 工作台权限的人连状态都问不到');
    }

    public function test_a_bound_session_cannot_go_through_the_old_doors(): void
    {
        $session = $this->api('POST', 'systems/900/open')->assertCreated()->json('data.session_id');
        $this->assertSame(0, (int) \App\Models\AiGenSession::query()->find($session)->target_system_app_id, '写了目标系统，系统会从列表里消失');
        $this->assertSame($session, $this->api('POST', 'systems/900/open')->assertOk()->json('data.session_id'));
        $h = ['X-Company-Id' => '7', 'X-User-Id' => '43'];
        foreach ([['sessions/'.$session.'/publish', []], ['sessions/'.$session.'/sync', []], ['sessions/'.$session.'/demo-data', []], ['sessions/'.$session.'/import-runs', []]] as [$path, $body]) {
            $internal = str_ends_with($path, 'import-runs') ? ['X-Ai-Internal-Token' => 'test-internal-token'] : [];
            foreach ([true, false] as $on) {
                config(['cube_build.enabled' => $on]);
                $r = $this->postJson('/api/v1/ai/'.$path, $body, $h + $internal);
                $this->assertGreaterThanOrEqual(400, $r->getStatusCode(), $path);
                // R1：会话只给创建人。43 不是创建人：业务口拿到的跟「没有这个会话」一样；内部口（import-runs）照旧由绑定拦
                if ($internal === []) {
                    $miss = $this->postJson('/api/v1/ai/'.preg_replace("#^sessions/{$session}(?=/|\$)#", 'sessions/999999', $path), $body, $h);
                    $this->assertSame([$miss->getStatusCode(), $miss->json('code')], [$r->getStatusCode(), $r->json('code')], $path.'：'.$r->getContent());
                } else {
                    $this->assertStringContainsString('CUBE_SESSION_BOUND', (string) $r->getContent(), $path.'：'.$r->getContent());
                }
            }
        }
        $this->assertSame([], $this->world->s['writes']);
    }

    public function test_calls_are_rate_limited_but_stop_always_works(): void
    {
        $x = $this->executor();
        $x->start();
        $this->freshCache();
        config(['cube_build.rate_per_minute' => 5]);
        for ($i = 0; $i < 5; $i++) {
            $this->api('GET', "runs/{$x->run}/events")->assertOk();
        }
        $this->refused('CUBE_RATE_LIMITED', 429, $this->api('GET', "runs/{$x->run}/events"));
        $this->api('GET', 'systems/900', [], 45)->assertOk();
        $this->api('POST', "runs/{$x->run}/stop")->assertOk();
        $this->api('POST', 'systems/900/lease/release', ['lease' => $x->lease])->assertOk();
    }

    public function test_only_the_one_who_started_or_the_boss_can_stop(): void
    {
        $x = $this->executor();
        $x->start();
        // R1：同事、企业超管都当没有这次搭建；只有发起人自己停
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/stop", [], 45));
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/stop", [], 43));
        $this->refused('CUBE_NOT_FOUND', 404, $this->api('POST', "runs/{$x->run}/stop", [], 80, 8));
        $this->api('POST', "runs/{$x->run}/stop", [], 42)->assertOk()->assertJsonPath('data.run.status', 'stopped');
    }

    // ---------- 开始 ----------

    public function test_pressing_start_twice_gives_one_run(): void
    {
        $x = $this->executor();
        $x->start();
        $session = CubeBinding::query()->value('session_id');
        $body = ['system_app_id' => 900, 'session_id' => $session, 'lease' => $x->lease];
        $this->refused('CUBE_RUN_ACTIVE', 409, $this->api('POST', 'runs', $body + ['client_id' => 'client-second']));
        $first = CubeRun::query()->value('client_id');
        $this->api('POST', 'runs', $body + ['client_id' => $first])->assertOk()->assertJsonPath('data.run.id', $x->run);
        $this->assertSame(1, CubeRun::query()->count());
    }

    public function test_too_few_points_stops_the_start_unless_fewer_forms_are_chosen(): void
    {
        $this->planner->sample['checklist']['points'] = ['min' => 54, 'max' => 64, 'balance' => 30, 'enough' => false, 'affordable_forms' => 1];
        $lease = $this->api('POST', 'systems/900/lease', ['tab' => 'tab-0123456789abcdef'])->json('data');
        $body = ['system_app_id' => 900, 'session_id' => $this->api('POST', 'systems/900/open')->json('data.session_id'), 'lease' => $lease, 'client_id' => 'client-00001'];
        $this->refused('CUBE_POINTS_LOW', 409, $this->api('POST', 'runs', $body));
        $this->refused('CUBE_POINTS_LOW', 409, $this->api('POST', 'runs', $body + ['max_forms' => 2]));
        $this->api('POST', 'runs', $body + ['max_forms' => 41])->assertStatus(422);
        $this->api('POST', 'runs', $body + ['max_forms' => 1])->assertCreated();
        $this->assertSame(1, CubeRun::query()->first()->checklist_json['max_forms']);
        $this->assertSame(3, count($this->api('GET', 'systems/900')->json('data.resume.checklist.forms')));
    }
}
