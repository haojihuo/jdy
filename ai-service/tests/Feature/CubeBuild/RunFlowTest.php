<?php

namespace Tests\Feature\CubeBuild;

use Tests\Support\CubeBlueprints;
use App\Models\AiGenSession;
use App\Domain\CubeBuild\Plan\BlueprintCubePlanner;
use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Contracts\ReplanResult;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\SystemReader;
use App\Domain\CubeBuild\Models\CubeObject;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CubeSim\CubeApi;
use Tests\Support\CubeSim\HeadlessExecutor;
use Tests\Support\CubeSim\SimRefused;
use Tests\TestCase;

/** 契约样例从头搭到尾，以及中途出各种岔子时结果仍然对：不重复建、不漏、不覆盖人的改动 */
class RunFlowTest extends TestCase
{
    use CubeApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCube();
    }

    private function assertSystemComplete(): void
    {
        $this->assertCount(1, $this->world->writes('flow'));
        $this->assertCount(4, $this->world->writes('column'), '分组或表单建重了');
        foreach (['设备档案' => 6, '维修申请' => 8, '巡检记录' => 4] as $name => $fields) {
            $this->assertCount($fields, $this->world->fields($this->world->named($name)), $name.' 的字段数不对');
            $this->assertSame($this->world->named('设备管理', true), $this->world->s['columns'][$this->world->named($name)]['parent_id']);
        }
    }

    public function test_the_sample_run_is_built_from_start_to_finish(): void
    {
        $x = $this->executor();
        $x->start();
        $this->assertSame('done', $x->build());
        $this->assertSystemComplete();
        $this->assertCount(3, $this->world->writes('definition'));
        $this->assertSame([], [...$this->world->writes('publish'), ...$this->world->writes('enable'), ...$this->world->writes('delete')]);

        $run = $this->api('GET', "runs/{$x->run}")->assertOk()->json('data.run');
        $this->assertSame(['done', 76, 76, 5, 5], [$run['status'], $run['progress']['steps_done'], $run['progress']['steps_total'], $run['progress']['batches_done'], $run['progress']['batches_total']]);

        $device = $this->world->named('设备档案');
        $repair = $this->world->fields($this->world->named('维修申请'));
        $this->assertSame($device, $repair[0]['specialSettings']['sourceFormId']);
        $cost = array_values(array_filter($repair, static fn ($f) => $f['label'] === '预计费用'))[0]['id'];
        $flow = json_encode($this->world->s['flows'][$this->world->named('维修申请')]['flow']);
        $this->assertStringContainsString('"field_id":"'.$cost.'"', $flow, '审批条件没有对上真实字段');
        $this->assertStringNotContainsString('$ref', $flow);

        $summary = $this->api('GET', "runs/{$x->run}/summary")->assertOk()->json('data');
        $this->assertCount(5, $summary['built']);
        $this->assertSame([], $summary['todo']);
        $this->assertContains('approval', array_column($summary['checks'], 'go'));
        $this->assertCount(3, array_filter($summary['checks'], static fn ($c) => $c['go'] === 'publish'));
    }

    /** 真的排步骤（D2）配真的协议：图纸 → 步骤 → 凭证 → 落库，中途每一种保存丢一次回音 */
    public function test_the_real_planner_goes_through_the_same_protocol(): void
    {
        $this->app->instance(CubePlanner::class, $this->app->make(BlueprintCubePlanner::class));
        $session = AiGenSession::query()->create([
            'company_id' => 7, 'user_id' => 42, 'mode' => 'studio', 'stage' => 'intent', 'status' => 'active', 'phase' => 'ready',
            'title' => '设备维修', 'intent_text' => '设备维修', 'token_usage' => [], 'working_json' => CubeBlueprints::three(),
        ]);
        $this->api('POST', 'systems/'.self::APP.'/open', ['session_id' => $session->id])->assertCreated();
        foreach (['POST system-apps/900/columns', 'POST forms/designer/definitions', 'POST approval-flows'] as $m) {
            $this->world->fault($m, 'lost');
        }
        $x = $this->executor();
        $list = $x->start();
        $this->assertSame('done', $x->build());
        $this->assertSame([], CubeBatch::query()->whereNot('status', 'done')->get(['title', 'status', 'error'])->toArray());
        $this->assertCount(count($list['forms']), $this->world->writes('definition'));
        $this->assertCount(count($list['groups']) + count($list['forms']), $this->world->writes('column'));
        $this->assertCount(count($list['flows']), $this->world->writes('flow'));
        $this->assertNotSame([], $list['flows']);
        foreach ($this->world->s['defs'] as $def) {
            $ids = array_column($def['schema']['fieldSchema'], 'id');
            $this->assertNotSame([], $ids);
            $this->assertSame($ids, array_values(array_unique($ids)));
        }
        $this->assertStringNotContainsString('$ref', json_encode([$this->world->s['defs'], $this->world->s['flows']]));
        $this->assertSame([], [...$this->world->writes('publish'), ...$this->world->writes('enable'), ...$this->world->writes('delete')]);
    }

    public function test_events_can_be_read_page_by_page_without_loss(): void
    {
        $x = $this->executor();
        $x->start();
        $x->build();
        $all = [];
        for ($after = 0; ($page = $this->api('GET', "runs/{$x->run}/events?after={$after}&limit=3")->json('data'))['events'] !== []; $after = $page['next_after']) {
            $all = [...$all, ...$page['events']];
        }
        $this->assertSame($this->api('GET', "runs/{$x->run}/events")->json('data.events'), $all);
        $this->assertCount(5, array_filter($all, static fn ($e) => $e['type'] === 'batch.done'));
    }

    public function test_a_second_run_does_not_build_again(): void
    {
        $x = $this->executor();
        $x->start();
        $x->build();
        $again = $this->executor();
        $again->lease = $x->lease;
        $again->start();
        $this->assertNotSame($x->run, $again->run);
        $this->assertSame('done', $again->build());
        $this->assertSystemComplete();
        $this->assertSame([], array_filter(array_column($again->batches, 'kind'), static fn ($k) => $k !== 'approval'));
    }

    // ---------- 刷新 ----------

    /** 在每一个落库步骤之前、以及画到一半时刷新，最后都一样 */
    public function test_refreshing_at_any_point_never_builds_twice_or_loses_anything(): void
    {
        foreach ([1, 2, 3, 12, 23, 24, 40, 52, 70, 76] as $stopAt) {
            $this->startOver();
            $x = $this->executor();
            $x->start();
            $n = 0;
            $x->before = static function () use (&$n, $stopAt): ?string {
                return ++$n === $stopAt ? 'halt' : null;
            };
            $this->assertSame('halt', $x->build(), "第 {$stopAt} 步");
            $x->before = null;
            $x->reload();
            $this->assertSame('done', $x->build(true), "第 {$stopAt} 步刷新后没搭完");
            $this->assertSystemComplete();
            $this->assertCount(3, $this->world->writes('definition'));
        }
    }

    public function test_after_a_refresh_saved_steps_are_not_redone_and_the_form_is_reopened(): void
    {
        $x = $this->executor();
        $x->start();
        $this->upTo($x, 'form.save', '维修申请');
        $x->reload();
        $batch = $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease, 'fresh' => true])->json('data.batch');
        $this->assertTrue($batch['recovered']);
        $todo = array_values(array_filter($batch['steps'], static fn ($s) => $s['status'] === 'issued'));
        $this->assertSame('tree.openForm', $todo[0]['action']);
        $this->assertSame($this->world->named('维修申请'), $todo[0]['params']['column_id']);
        $this->assertNotContains('tree.newForm', array_column($todo, 'action'));
        $this->assertNull($batch['fields']['cost']['id'], '没保存过的字段编号应该作废');
    }

    // ---------- 结果不明 ----------

    public function test_a_save_whose_answer_got_lost_is_checked_before_anything_is_redone(): void
    {
        foreach (['POST system-apps/*/columns' => '分组', 'PUT *name' => '改名', 'POST forms/*' => '表单', 'POST approval-flows' => '审批流'] as $match => $what) {
            $this->startOver();
            $this->world->fault($match, 'lost');
            $x = $this->executor();
            $x->sleep = fn () => $this->travel(20)->seconds();
            $x->start();
            $this->keepAlive($x);
            $this->assertSame('done', $x->build(), $what);
            $this->assertSystemComplete();
            $this->assertCount(3, $this->world->writes('definition'), $what.'：存重了');
        }
    }

    public function test_a_save_that_never_arrived_is_redone_once(): void
    {
        foreach (['POST system-apps/*/columns', 'POST forms/*', 'POST approval-flows'] as $match) {
            $this->startOver();
            $this->world->fault($match, 'down');
            $x = $this->executor();
            $waits = 0;
            $x->sleep = function () use (&$waits, $x): void {
                $waits++;
                $this->travel(20)->seconds();
                $x->acquire();
                $this->api('POST', "runs/{$x->run}/resume", ['lease' => $x->lease])->assertOk();
            };
            $x->start();
            $this->assertSame('done', $x->build(), $match);
            $this->assertSame(1, $waits, '刚发出去就断定没成了');
            $this->assertSystemComplete();
            $this->assertCount(3, $this->world->writes('definition'));
        }
    }

    private function keepAlive(HeadlessExecutor $x): void
    {
        $x->before = function () use ($x): void {
            $this->api('POST', 'systems/900/lease/renew', ['lease' => $x->lease])->assertOk();
        };
    }

    // ---------- 回执 ----------

    public function test_receipts_count_once_and_late_ones_change_nothing(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'form.save', '设备档案');
        $add = array_values(array_filter($batch['steps'], static fn ($s) => $s['action'] === 'field.add'))[0];
        $send = fn (array $receipts, ?array $lease = null) => $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $lease ?? $x->lease, 'receipts' => $receipts]);
        $was = CubeBatch::query()->where('title', '设备档案')->value('fields_json');

        $r = $send([['id' => $add['id'], 'status' => 'done', 'refs' => ['equipment_no' => 'fdFAKE']], ['id' => $add['id'], 'status' => 'failed', 'error' => ['code' => 'INVALID']], ['id' => 'r1b99s9v1', 'status' => 'done']]);
        $this->assertSame(['duplicate', 'duplicate', 'unknown'], array_column($r->assertOk()->json('data.results'), 'result'));
        $this->assertEquals($was, CubeBatch::query()->where('title', '设备档案')->value('fields_json'));

        $this->api('POST', "runs/{$x->run}/stop")->assertOk();
        $save = end($batch['steps']);
        $r = $send([['id' => $save['id'], 'status' => 'done']]);
        $this->assertSame('late', $r->json('data.results.0.result'));
        $this->assertSame('stop', $r->json('data.next.action'));
        $this->assertSame('void', CubeStep::query()->where('uid', $save['id'])->value('status'));
    }

    public function test_a_write_is_only_done_when_the_gateway_said_so(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        foreach (['done', 'skipped', 'taken_over'] as $status) {
            $r = $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $step['id'], 'status' => $status, 'observed' => ['definition_id' => 77]]]]);
            $this->assertSame(['unverified', 'verify'], [$r->json('data.results.0.result'), $r->json('data.next.action')], $status);
        }
        $v = $this->api('POST', "runs/{$x->run}/steps/{$step['id']}/verify", ['lease' => $x->lease])->assertOk()->json('data');
        $this->assertSame('not_done', $v['state']);
        $this->assertSame('issued', CubeStep::query()->where('uid', $step['id'])->value('status'));
        $this->assertSame('done', $x->build());
        $this->assertSystemComplete();
    }

    public function test_verify_puts_the_real_ids_on_the_outside(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'tree.newForm');
        $t = $this->ticket($x, $step)->json('data.ticket');
        $x->save($step, $t);
        $v = $this->api('POST', "runs/{$x->run}/steps/{$step['id']}/verify", ['lease' => $x->lease])->json('data');
        $this->assertSame('done', $v['state']);
        $this->assertSame($x->open, $v['column_id']);
        $this->assertSame($x->open, $v['observed']['column_id']);
    }

    public function test_the_user_can_put_a_form_aside(): void
    {
        $x = $this->executor();
        $x->start();
        $x->before = function (array $batch, array $step) use ($x): ?array {
            if ($batch['title'] === '设备档案' || $step['action'] !== 'field.setSource' || $batch['title'] !== '维修申请') {
                return null;
            }
            $x->flush();
            $r = $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $step['id'], 'status' => 'failed', 'error' => ['code' => 'SKIPPED_BY_USER']]]])->assertOk();
            $this->assertSame('next_batch', $r->json('data.next.action'));

            return ['next_batch'];
        };
        $this->assertSame('done', $x->build());
        $todo = $this->api('GET', "runs/{$x->run}")->json('data.todo');
        $this->assertSame(['维修申请' => 'parked', '维修申请 · 审批流' => 'blocked'], array_column($todo, 'status', 'title'));
        $this->assertCount(4, $this->world->fields($this->world->named('巡检记录')), '后面不相干的应该照搭');
    }

    public function test_a_target_that_cannot_be_found_is_retried_then_replanned_then_parked(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch, $step] = $this->upTo($x, 'field.setSource', '维修申请');
        $fail = fn () => $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $step['id'], 'status' => 'failed', 'error' => ['code' => 'TARGET_NOT_FOUND']]]])->json('data.next');
        $this->assertSame([['retry', 1000], ['retry', 3000]], [array_values(array_intersect_key($fail(), ['action' => 1, 'wait_ms' => 1])), array_values(array_intersect_key($fail(), ['action' => 1, 'wait_ms' => 1]))]);
        $this->assertSame('replan', $fail()['action']);
        $replan = fn () => $this->api('POST', "runs/{$x->run}/replan", ['lease' => $x->lease, 'batch_id' => $batch['id'], 'reason' => 'failed', 'current' => $x->current()]);
        $replan()->assertOk();
        $this->assertSame(['retry', 'retry', 'next_batch'], [$fail()['action'], $fail()['action'], $fail()['action']]);
        $this->assertSame('parked', CubeBatch::query()->where('title', '维修申请')->value('status'));

        CubeRun::query()->update(['free_replans' => 3]);
        $this->refused('CUBE_REPLAN_LIMIT', 409, $replan());
    }

    // ---------- 和人撞上 ----------

    public function test_a_save_by_someone_else_leads_to_a_replan_and_keeps_his_field(): void
    {
        foreach (['领凭证之前' => false, '领了凭证之后' => true] as $when => $after) {
            $this->startOver();
            $x = $this->executor();
            $x->start();
            [$batch, $step] = $this->upTo($x, 'form.save', '设备档案');
            $column = $x->open;
            $human = ['id' => 'fdhuman1', 'label' => '人加的', 'type' => 'input_text', 'specialSettings' => ['only' => 'human']];
            $this->planner->onReplan = function ($run, $b, $reason, $current) use ($column): ReplanResult {
                $this->assertSame('conflict', $reason);
                $this->assertSame(['人加的'], array_column($current['fields'], 'label'));

                return ReplanResult::batch(['fields' => ['equipment_no' => ['label' => '设备编号', 'type' => 'input_text', 'parent' => null]], 'steps' => [
                    ['action' => 'tree.openForm', 'params' => ['column_id' => $column], 'say' => '重新打开'],
                    ['action' => 'field.add', 'params' => ['field' => 'equipment_no', 'type' => 'input_text'], 'say' => '加设备编号'],
                    ['action' => 'field.setLabel', 'params' => ['field' => 'equipment_no', 'value' => '设备编号'], 'say' => '改名'],
                    ['action' => 'form.save', 'params' => [], 'say' => '保存'],
                ]], ['有人刚保存过，照他的接着搭']);
            };
            $ticket = $after ? $this->ticket($x, $step)->assertOk()->json('data.ticket') : null;
            $this->world->define($column, '设备档案', [$human]);
            if ($after) {
                [$status, $json] = $x->save($step, $ticket);
                $this->assertSame([409, 'CUBE_BASE_STALE'], [$status, $json['code']], $when);
            } else {
                $this->refused('CUBE_BASE_STALE', 409, $this->ticket($x, $step));
            }
            $this->assertSame([$human], $this->world->fields($column), '别人存的被覆盖了');

            $x->play($x->replan($batch, 'conflict'));
            $this->assertSame([$human['id'], '设备编号'], [$this->world->fields($column)[0]['id'], $this->world->fields($column)[1]['label']]);
            $this->assertSame($human, $this->world->fields($column)[0], '人加的字段内容变了');
            $this->assertSame(2, CubeRun::query()->value('plan_version'));
            $this->assertContains('有人刚保存过，照他的接着搭', $x->changes);
            $fields = CubeObject::query()->where('obj_key', 'equipment')->value('fields_json');
            $this->assertSame(['fdhuman1', true], [$fields['human_1']['id'] ?? null, $fields['human_1']['human'] ?? null], '没有记住人加的字段');

            $old = end($batch['steps']);
            $r = $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $old['id'], 'status' => 'done']]]);
            $this->assertSame('late', $r->json('data.results.0.result'), '旧计划的回执不该算数');
        }
    }

    public function test_what_the_human_put_on_the_canvas_is_never_thrown_away_by_a_replan(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'form.save', '设备档案');
        $x->canvas[] = ['id' => 'fdmine', 'label' => '人刚拖的', 'type' => 'input_text', 'specialSettings' => []];
        $column = $x->open;
        $this->planner->onReplan = static fn () => ReplanResult::batch(['fields' => [], 'steps' => [
            ['action' => 'tree.openForm', 'params' => ['column_id' => $column], 'say' => '重新打开'], ['action' => 'form.save', 'params' => [], 'say' => '保存'],
        ]]);
        $r = $this->api('POST', "runs/{$x->run}/replan", ['lease' => $x->lease, 'batch_id' => $batch['id'], 'reason' => 'failed', 'current' => $x->current()])->assertOk();
        $this->assertStringContainsString('人刚拖的', $r->json('data.question'));
        $this->assertSame('paused', $r->json('data.run.status'));
    }

    public function test_a_replan_that_breaks_the_rules_is_parked_not_executed(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'form.save', '设备档案');
        foreach ([['action' => 'approval.enable', 'params' => []], ['action' => 'field.remove', 'params' => ['field' => 'someone']], ['action' => 'form.save', 'params' => ['schema' => ['fieldSchema' => []]]]] as $bad) {
            CubeBatch::query()->where('title', '设备档案')->update(['status' => 'claimed']);
            $this->planner->onReplan = static fn () => ReplanResult::batch(['fields' => [], 'steps' => [$bad + ['say' => '试试']]]);
            $r = $this->api('POST', "runs/{$x->run}/replan", ['lease' => $x->lease, 'batch_id' => $batch['id'], 'reason' => 'takeover', 'current' => $x->current()])->assertOk();
            $this->assertSame('next_batch', $r->json('data.next.action'));
            $this->assertSame('parked', CubeBatch::query()->where('title', '设备档案')->value('status'));
        }
        $this->assertSame([], $this->world->writes('definition'));
    }

    public function test_a_form_deleted_by_a_human_is_not_built_back(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '设备档案');
        $this->world->erase($x->open);
        $this->refused('CUBE_BASE_STALE', 409, $this->ticket($x, $step));
        $x->reload();
        $x->build(true);
        $this->assertNotContains('设备档案', array_column($this->world->s['columns'], 'name'));
        $this->assertStringContainsString('设备档案', implode('', $x->changes));
        $this->assertSame(['设备档案' => 'void', '维修申请' => 'blocked', '巡检记录' => 'blocked', '维修申请 · 审批流' => 'blocked'], CubeBatch::query()->where('kind', '!=', 'structure')->orderBy('seq')->pluck('status', 'title')->all());
    }

    /** 搭到审批流时，人启用了旧版又点「新增版本」：接着搭要写到新版本上，不能卡住，也不能碰启用中的那版 */
    public function test_a_new_flow_version_made_by_the_human_is_picked_up(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch, $step] = $this->upTo($x, 'approval.save_draft');
        $column = $x->flow['column'];
        $this->world->s['flows'][$column] = ['id' => 5, 'version' => 1, 'status' => 'active', 'updated_at' => 'a', 'flow' => ['nodes' => []]];
        $this->world->s['drafts'][$column] = [['id' => 6, 'version' => 2, 'status' => 'draft', 'updated_at' => 'b', 'flow' => ['nodes' => []]]];
        // 比启用中那版还旧的设计中版本不能碰
        $this->world->s['drafts'][$column][0]['version'] = 0;
        $this->assertSame('active', $this->app->make(SystemReader::class)->flow(7, 42, 900, $column)['status']);
        $this->world->s['drafts'][$column][0]['version'] = 2;
        $this->refused('CUBE_BASE_STALE', 409, $this->ticket($x, $step));
        $this->planner->onReplan = static fn () => ReplanResult::ask('审批流被改过了，接着搭吗？');
        $r = $this->api('POST', "runs/{$x->run}/replan", ['lease' => $x->lease, 'batch_id' => $batch['id'], 'reason' => 'conflict'])->assertOk();
        $this->assertSame('审批流被改过了，接着搭吗？', $r->json('data.question'));
        $this->refused('CUBE_RUN_STATE', 409, $this->ticket($x, $step));
        $this->api('POST', "runs/{$x->run}/resume", ['lease' => $x->lease])->assertOk();
        $ticket = $this->ticket($x, $step, 6)->assertOk()->json('data.ticket');
        $at = ['system_id' => 900, 'column_id' => $column];
        $this->refused('CUBE_TICKET_INVALID', 403, $this->consume($ticket, 'POST', 'approval-flows', $at + ['id' => 5]));
        $this->consume($ticket, 'POST', 'approval-flows', $at + ['id' => 6])->assertOk();
    }

    public function test_a_group_the_human_just_made_is_used_instead_of_a_second_one(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'tree.addGroup');
        $mine = $this->world->column(900, '设备管理', 'group');
        $r = $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $step['id'], 'status' => 'skipped', 'refs' => ['g_equipment' => $mine]]]]);
        $this->assertSame('verify', $r->assertOk()->json('data.next.action'));
        $this->assertSame(['done', $mine], array_values(array_intersect_key($this->api('POST', "runs/{$x->run}/steps/{$step['id']}/verify", ['lease' => $x->lease])->json('data'), ['state' => 1, 'column_id' => 1])));
        $this->assertSame('done', $x->build());
        $this->assertSame($mine, $this->world->s['columns'][$this->world->named('维修申请')]['parent_id']);
        $this->assertCount(3, $this->world->writes('column'));
        $this->assertSame('human', CubeObject::query()->where('obj_key', 'g_equipment')->value('origin'));
    }

    public function test_what_ai_wrote_is_returned_as_is_after_a_refresh(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'approval.set_branch');
        $written = ['nd1.field.fd-2' => 'readonly', 'nd1.empty' => 'pause'];
        $step = array_values(array_filter($batch['steps'], static fn ($s) => $s['action'] === 'approval.set_branch'))[0];
        $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $step['id'], 'status' => 'done', 'written' => $written]]])->assertOk();
        $this->assertEquals($written, $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease])->json('data.batch.written'));
    }

    // ---------- 撤回、停止 ----------

    public function test_retracting_a_built_form_asks_the_human_to_delete_it(): void
    {
        $x = $this->executor();
        $x->start();
        $this->upTo($x, 'tree.newForm', '维修申请');
        $batches = CubeBatch::query()->orderBy('seq')->get();
        $url = "runs/{$x->run}/batches/";
        $built = $this->api('POST', $url.$batches[1]->uid().'/retract', ['lease' => $x->lease])->assertOk()->json('data');
        $this->assertSame(['user_delete', $this->world->named('设备档案')], [$built['cleanup'], $built['column_id']]);
        $canvas = $this->api('POST', $url.$batches[2]->uid().'/retract', ['lease' => $x->lease])->assertOk()->json('data');
        $this->assertSame('canvas', $canvas['cleanup']);
        $this->assertSame([], $this->world->writes('delete'), 'AI 不能替人删');
        $this->refused('CUBE_RUN_STATE', 409, $this->api('POST', $url.$batches[2]->uid().'/retract', ['lease' => $x->lease]));
        $x->build();
        $this->assertNotContains('维修申请', array_column($this->world->s['columns'], 'name'), '撤回过的又搭了');
    }

    public function test_an_undone_canvas_step_is_not_redone_after_a_refresh(): void
    {
        $x = $this->executor();
        $x->start();
        [$batch] = $this->upTo($x, 'form.save', '设备档案');
        $done = array_values(array_filter($batch['steps'], static fn ($s) => $s['action'] === 'field.setLabel' && $s['params']['field'] === 'remark'))[0];
        $r = $this->api('POST', "runs/{$x->run}/receipts", ['lease' => $x->lease, 'receipts' => [['id' => $done['id'], 'status' => 'undone']]]);
        $this->assertSame('accepted', $r->json('data.results.0.result'));
        $x->reload();
        $batch = $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease, 'fresh' => true])->json('data.batch');
        $this->assertSame('undone', array_column($batch['steps'], 'status', 'id')[$done['id']]);
    }

    public function test_stop_takes_effect_at_once_and_what_was_saved_stays(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'form.save', '维修申请');
        $ticket = $this->ticket($x, $step)->assertOk()->json('data.ticket');
        $this->api('POST', "runs/{$x->run}/stop")->assertOk()->assertJsonPath('data.run.status', 'stopped');
        [$status, $json] = $x->save($step, $ticket);
        $this->assertSame([409, 'CUBE_RUN_STATE'], [$status, $json['code']]);
        $this->assertCount(1, $this->world->writes('definition'));
        $this->api('POST', "runs/{$x->run}/claim", ['lease' => $x->lease])->assertJsonPath('data.wait.reason', 'done');
        $this->api('POST', "runs/{$x->run}/stop")->assertOk();

        // 再开一次：接着用那张空表单，不再建第二张
        $again = $this->executor();
        $again->lease = $x->lease;
        $again->start();
        $this->assertSame('done', $again->build());
        $this->assertSystemComplete();
    }

    /** 点停止的那一刻保存已经放行了：东西确实在系统里，下次不再建一份 */
    public function test_a_save_already_on_its_way_when_stopped_is_remembered(): void
    {
        $x = $this->executor();
        $x->start();
        [, $step] = $this->upTo($x, 'tree.newForm', '设备档案');
        $ticket = $this->ticket($x, $step)->json('data.ticket');
        $body = ['node_type' => 'form', 'parent_id' => $this->world->named('设备管理', true)];
        $grant = $this->consume($ticket, 'POST', 'system-apps/900/columns', $body)->assertOk()->json('data');
        $this->api('POST', "runs/{$x->run}/stop")->assertOk();
        [, $made] = $this->world->handle('POST', 'system-apps/900/columns', $grant['inject'] + $body, 7, 42);
        $this->report($ticket, $grant['op'], 201, ['column_id' => $made['id']])->assertOk();

        $again = $this->executor();
        $again->lease = $x->lease;
        $again->start();
        $this->assertSame('done', $again->build());
        $this->assertSystemComplete();
        $this->assertSame($made['id'], $this->world->named('设备档案'));
    }

    public function test_losing_the_lease_throws_in_the_executor(): void
    {
        $x = $this->executor();
        $x->start();
        $this->executor()->acquire('tab-fedcba9876543210', true);
        $this->expectExceptionObject(new SimRefused('CUBE_LEASE_LOST', 409, 'AI 搭建已经转到别的页面，这个页面停下了。要在这里继续，请点「在这里继续」。'));
        $x->build();
    }
}
