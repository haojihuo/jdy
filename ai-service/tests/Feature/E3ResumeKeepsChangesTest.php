<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use App\Publish\BlueprintImporter;
use App\Publish\ImportFailure;
use App\Publish\Sync\SyncSteps;
use App\Publish\TenantWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * E3 隐患 1：建了一半之后让 AI 改已经建好的表单，再点「继续发布」，改动不能悄悄丢。
 *
 * 用真的领取接口、真的导入器、真的收尾接口走完整一趟，只把写平台那一层换成记账的替身。
 */
class E3ResumeKeepsChangesTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    /** @var array<string, array<int, mixed>> 平台收到了什么 */
    private array $wrote = [];

    /** @var array<string, ImportFailure> 哪些对象写不进去 */
    private array $refuse = [];

    private int $nextId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    public function test_a_change_to_a_built_form_is_not_lost_by_continuing_the_publish(): void
    {
        $session = $this->studio();
        $this->refuse['print:客户档案打印模板'] = new ImportFailure('prints', '客户档案打印模板', 'Bad Gateway', 502);

        $this->publish($session);
        $this->assertSame('partially_succeeded', $session->importRuns()->first()->status->value);
        $this->assertArrayHasKey('frm_customer', $session->importRuns()->first()->id_map_json['definitions']);

        // 建了一半，客户让 AI 给已经建好的「售后工单」加一项
        $this->change($session, fn (array $bp): array => $this->withField($bp, 'frm_ticket', 'visit_time', '上门时间'));

        $this->refuse = [];
        $this->wrote = [];
        $this->publish($session->refresh());
        $session->refresh();

        $this->assertSame(SessionPhase::Published, $session->phaseOrDerived());
        $this->assertSame(['客户档案打印模板'], $this->wrote['print']);

        $landed = isset($this->wrote['definition']['frm_ticket']) && $this->has($this->wrote['definition']['frm_ticket'], '上门时间');
        $this->assertTrue(
            $landed || in_array('frm_ticket', $this->pendingForms($session), true),
            '「上门时间」既没写进平台，也不会被下一次同步带上：改动丢了',
        );
        $this->assertTrue($this->state($session)['has_unpublished_changes'], '界面要显示有改动没同步');
    }

    public function test_when_only_the_failed_object_was_fixed_everything_lands_and_nothing_is_pending(): void
    {
        $session = $this->studio();
        $this->refuse['print:客户档案打印模板'] = new ImportFailure('prints', '客户档案打印模板', '模板不合规', 422);
        $this->publish($session);

        $this->change($session, function (array $bp): array {
            foreach ($bp['print_templates'] as $i => $t) {
                if ($t['name'] === '客户档案打印模板') {
                    $bp['print_templates'][$i]['data']['fixed'] = true;
                }
            }

            return $bp;
        });

        $this->refuse = [];
        $this->publish($session->refresh());
        $session->refresh();

        $this->assertTrue($this->wrote['print_data']['客户档案打印模板']['fixed'] ?? false);
        $this->assertFalse($this->state($session)['has_unpublished_changes']);
        $this->assertSame([], $this->pendingForms($session));
    }

    public function test_a_new_form_added_in_between_is_built_by_the_same_continue(): void
    {
        $session = $this->studio();
        $this->refuse['print:客户档案打印模板'] = new ImportFailure('prints', '客户档案打印模板', 'Bad Gateway', 502);
        $this->publish($session);

        $this->change($session, function (array $bp): array {
            $bp['columns'][] = ['key' => 'frm_part', 'name' => '备件台账', 'node_type' => 'form', 'parent_key' => 'grp_sales'];
            $bp['forms']['frm_part'] = $bp['forms']['frm_ticket'];

            return $bp;
        });

        $this->refuse = [];
        $this->wrote = [];
        $this->publish($session->refresh());

        $this->assertSame(['frm_part'], array_keys($this->wrote['definition']));
        $this->assertFalse($this->state($session->refresh())['has_unpublished_changes']);
    }

    public function test_a_form_deleted_in_between_stays_until_the_customer_syncs(): void
    {
        $session = $this->studio();
        $this->refuse['print:客户档案打印模板'] = new ImportFailure('prints', '客户档案打印模板', 'Bad Gateway', 502);
        $this->publish($session);
        $this->change($session, function (array $bp): array {
            $bp['columns'] = array_values(array_filter($bp['columns'], static fn (array $c): bool => $c['key'] !== 'frm_ticket'));
            unset($bp['forms']['frm_ticket']);

            return $bp;
        });

        $this->refuse = [];
        $this->publish($session->refresh());

        $deletes = array_values(array_filter($this->pending($session->refresh()), static fn (array $s): bool => $s['phase'] === 'delete'));
        $this->assertSame(['frm_ticket'], array_column($deletes, 'object_key'));
    }

    /** 审批用到了新加的那一项，而那一项所在的表单要等同步才更新：审批也留给同步，不拿新审批配旧表单 */
    public function test_an_unbuilt_flow_that_needs_a_changed_form_waits_for_the_sync(): void
    {
        $session = $this->studio();
        $this->refuse['flow:frm_contract'] = new ImportFailure('flows', 'frm_contract', '审批人没有设置', 422);
        $this->publish($session);
        $this->change($session, fn (array $bp): array => $this->withField($bp, 'frm_contract', 'approver', '审批人'));

        $this->refuse = [];
        $this->wrote = [];
        $this->publish($session->refresh());

        $this->assertArrayNotHasKey('flow', $this->wrote);
        $kinds = array_map(static fn (array $s): string => $s['kind'].':'.$s['object_key'], $this->pending($session->refresh()));
        $this->assertContains('definition:frm_contract', $kinds);
        $this->assertContains('flow:frm_contract', $kinds);
    }

    /** 上次建了草稿、启用时被退回，客户让 AI 改好了：先存新内容再启用，否则永远拿旧内容去启用、永远被退回 */
    public function test_a_rejected_flow_draft_is_updated_before_it_is_enabled_again(): void
    {
        $session = $this->studio();
        $this->refuse['enable:frm_contract'] = new ImportFailure('flows', 'frm_contract', '审批人没有设置', 422);
        $this->publish($session);
        $this->change($session, function (array $bp): array {
            $bp['approval_flows'][0]['flow']['settings']['fixedByAi'] = true;

            return $bp;
        });

        $this->refuse = [];
        $this->wrote = [];
        $this->publish($session->refresh());

        $this->assertTrue($this->wrote['flow_saved']['frm_contract']['settings']['fixedByAi'] ?? false);
        $this->assertSame(['frm_contract'], $this->wrote['enable']);
        $this->assertFalse($this->state($session->refresh())['has_unpublished_changes']);
    }

    /** 快照不进版本历史、不影响撤回 */
    public function test_the_snapshot_does_not_show_up_as_a_version(): void
    {
        $session = $this->studio();
        $this->refuse['print:客户档案打印模板'] = new ImportFailure('prints', '客户档案打印模板', 'Bad Gateway', 502);
        $this->publish($session);
        $latest = $this->change($session, fn (array $bp): array => $this->withField($bp, 'frm_ticket', 'visit_time', '上门时间'));
        $this->publish($session->refresh());

        $repo = $this->app->make(BlueprintRepository::class);
        $this->assertSame($latest, $repo->latestRecord($session->refresh())->id);
        $this->assertNotContains(0, $repo->versions($session)->pluck('version')->all());

        // 又停下、又改、再继续：前两轮的改动都还在待同步里
        $this->change($session, fn (array $bp): array => $this->withField($bp, 'frm_customer', 'wechat', '微信号'));
        $this->refuse = [];
        $this->publish($session->refresh());
        $pending = $this->pendingForms($session->refresh());
        sort($pending);
        $this->assertSame(['frm_customer', 'frm_ticket'], $pending);
    }

    public function test_a_second_click_while_running_does_not_start_another_job(): void
    {
        $session = $this->studio();
        $first = $this->postJson("/api/v1/ai/sessions/{$session->id}/import-runs", [], $this->headers())->json('data');
        $second = $this->postJson("/api/v1/ai/sessions/{$session->id}/import-runs", [], $this->headers())->json('data');

        $this->assertFalse($first['already_running']);
        $this->assertTrue($second['already_running']);
        $this->assertSame($first['run']['id'], $second['run']['id']);

        // 半小时以上没动静：那一趟的任务早没了，再点要能接着跑
        $session->importRuns()->update(['started_at' => now()->subMinutes(40)]);
        $this->assertFalse($this->postJson("/api/v1/ai/sessions/{$session->id}/import-runs", [], $this->headers())->json('data.already_running'));
    }

    // ---------- 工具 ----------

    private function studio(): AiGenSession
    {
        $session = $this->walkToImport();
        $session->forceFill(['mode' => SessionMode::Studio->value])->save();

        return $session->refresh();
    }

    private function publish(AiGenSession $session): void
    {
        $claim = $this->postJson("/api/v1/ai/sessions/{$session->id}/import-runs", [], $this->headers())->assertOk()->json('data');
        $outcome = (new BlueprintImporter)->import($this->writer(), $claim['blueprint'], $claim['run']['id_map'] ?? [], static function (): void {});
        $this->postJson("/api/v1/ai/sessions/{$session->id}/import-runs/{$claim['run']['id']}/finish", $outcome->toPayload(), $this->headers())->assertOk();
    }

    /** @param callable(array): array $edit */
    private function change(AiGenSession $session, callable $edit): int
    {
        $repo = $this->app->make(BlueprintRepository::class);
        $record = $repo->save($session, Stage::Precheck, new Blueprint($edit($repo->latest($session)->toArray())), 'ai', 42);
        $repo->confirm($record);

        return (int) $record->id;
    }

    private function withField(array $bp, string $form, string $code, string $label): array
    {
        $field = $bp['forms'][$form]['fieldSchema'][0];
        $bp['forms'][$form]['fieldSchema'][] = ['id' => 'fld_'.$code, 'code' => $code, 'label' => $label, 'type' => 'input_text'] + $field;

        return $bp;
    }

    private function has(array $schema, string $label): bool
    {
        return in_array($label, array_column($schema['fieldSchema'], 'label'), true);
    }

    /** 下一次点「同步到系统」会做的事 @return list<array<string, mixed>> */
    private function pending(AiGenSession $session): array
    {
        $claim = $this->postJson("/api/v1/ai/sessions/{$session->id}/sync-runs", [], $this->headers());
        if ($claim->status() !== 200) {
            return [];
        }
        $data = $claim->json('data');
        \App\Models\AiGenImportRun::query()->whereKey($data['run']['id'])->delete();

        return array_values(array_filter(
            SyncSteps::plan($data['blueprint'], $data['published_blueprint'], $data['run']['id_map'])['steps'],
            static fn (array $s): bool => $s['action'] !== 'publish',
        ));
    }

    /** @return list<string> */
    private function pendingForms(AiGenSession $session): array
    {
        return array_values(array_column(array_filter($this->pending($session), static fn (array $s): bool => $s['kind'] === 'definition'), 'object_key'));
    }

    private function state(AiGenSession $session): array
    {
        return $this->getJson("/api/v1/ai/sessions/{$session->id}", $this->headers())->assertOk()->json('data');
    }

    private function writer(): TenantWriter&MockInterface
    {
        $writer = Mockery::mock(TenantWriter::class)->shouldIgnoreMissing();
        $check = function (string $what): void {
            if (isset($this->refuse[$what])) {
                throw $this->refuse[$what];
            }
        };
        $id = fn (): int => $this->nextId++;
        $writer->allows('companyId')->andReturn(7);
        $writer->allows('operatorId')->andReturn(42);
        $writer->allows('createApp')->andReturnUsing($id);
        $writer->allows('createColumn')->andReturnUsing($id);
        $writer->allows('publishForm')->andReturn(true);
        $writer->allows('createDefinition')->andReturnUsing(function (int $app, int $col, array $schema, string $key) use ($id): array {
            $this->wrote['definition'][$key] = $schema;

            return ['id' => $id(), 'version' => 1];
        });
        $writer->allows('createPrintTemplate')->andReturnUsing(function (int $app, int $col, string $name, array $data) use ($id, $check): int {
            $check('print:'.$name);
            $this->wrote['print'][] = $name;
            $this->wrote['print_data'][$name] = $data;

            return $id();
        });
        $writer->allows('createApprovalFlow')->andReturnUsing(function (int $app, int $col, array $flow, string $key) use ($id, $check): int {
            $check('flow:'.$key);
            $this->wrote['flow'][] = $key;

            return $id();
        });
        $writer->allows('saveApprovalFlow')->andReturnUsing(function (int $app, int $col, int $flowId, array $flow, string $key): void {
            $this->wrote['flow_saved'][$key] = $flow;
        });
        $writer->allows('enableApprovalFlow')->andReturnUsing(function (int $app, int $flowId, string $key) use ($check): void {
            $check('enable:'.$key);
            $this->wrote['enable'][] = $key;
        });
        $writer->allows('saveDataFlow')->andReturnUsing($id);
        $writer->allows('createDashboardDefinition')->andReturnUsing($id);
        $writer->allows('createAggregateDefinition')->andReturnUsing($id);

        return $writer;
    }

    private function headers(): array
    {
        return ['X-Internal-Token' => 'test-internal-token', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }
}
