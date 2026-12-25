<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use App\Docgen\Notify\RuleNotifier;
use App\Models\DgJobItem;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 「成员所在的部门」查不到、而那一项又是必填时：
 *   生成草稿 → 留空照样生成，草稿的操作记录和办理记录里写明哪一项没填、为什么；
 *   直接提交 → 照旧算没成，一张都不生成。
 * 另外把客户手工配过的几种规则各走一遍，证明除了上面那一种，别的都不带说明、内容照旧。
 */
class DocgenDraftDeptTest extends TestCase
{
    use RefreshDatabase;

    private const R1 = 'abababababababababab0001';

    private const R2 = 'abababababababababab0002';

    private const SNAP = 'efefefefefefefefefef0001';

    private const NOTE = '「整改人部门」没有自动填：查不到「整改人」的人在哪个部门，请补上再提交';

    private FakePlatform $platform;

    private bool $orgDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        // 排在前面的先答；返回 null 就交给假平台
        Http::fake(fn (Request $r) => $this->orgDown && str_contains($r->url(), '/org/members/') ? Http::response(['message' => 'down'], 503) : null);
        $this->platform = new FakePlatform;
        $this->platform->install();
        foreach ([190 => 220, 191 => 221] as $definition) {
            $this->extra($definition, 'made_on', 'date_time', '生成日期');
            $this->extra($definition, 'origin', 'input_text', '来源');
        }
    }

    private function extra(int $definition, string $code, string $type, string $label, array $more = []): void
    {
        $this->platform->definitions[1][$definition]['fields'][] = $more + [
            'id' => $code, 'code' => $code, 'label' => $label, 'type' => $type, 'parentId' => null, 'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];
    }

    private function deptRequired(): void
    {
        foreach ($this->platform->definitions[1][221]['fields'] as $i => $f) {
            if ($f['id'] === 'handler_dept') {
                $this->platform->definitions[1][221]['fields'][$i]['required'] = true;
            }
        }
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => '1',
        ]);
    }

    private function enabled(array $input): int
    {
        $id = $this->api('POST', '/rules', $input)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertOk();

        return $id;
    }

    private function work(): void
    {
        app(TriggerScanner::class)->scan(300);
        $triggers = app(TriggerRunner::class);
        while (($t = $triggers->claim()) !== null) {
            $triggers->run($t);
        }
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
    }

    /** 手工勾选几条 → 预览 → 全部生成 */
    private function byHand(int $ruleId, array $records): TestResponse
    {
        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => $records])->assertOk();
        $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => array_column($preview->json('items'), 'key')])->assertCreated();
        $this->work();

        return $preview;
    }

    private function member(int $orgId): array
    {
        return ['id' => (string) $orgId, 'name' => '成员'.$orgId];
    }

    private function map(string $target, string $kind, string $from = ''): array
    {
        $key = ['root' => 'field', 'row' => 'field', 'const' => 'value', 'finisher' => 'among', 'member_dept' => 'of'][$kind] ?? null;

        return ['target' => $target, 'source' => ['kind' => $kind] + ($key !== null ? [$key => $from] : [])];
    }

    /** 整改单 → 检查单：固定值、生成日期、照抄、照整改人填部门 */
    private function rule(string $submit, array $config = [], array $top = []): array
    {
        return $top + [
            'name' => '整改办结生成检查单',
            'source_system_id' => 4, 'source_column_id' => 190, 'target_system_id' => 4, 'target_column_id' => 191,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => $config + [
                'mappings' => [
                    $this->map('title', 'root', 'title'), $this->map('handler', 'root', 'handler'), $this->map('origin', 'const', '整改单'),
                    $this->map('made_on', 'now'), $this->map('handler_dept', 'member_dept', 'handler'),
                ],
                'manual' => ['enabled' => false], 'auto' => ['enabled' => true, 'on' => 'approved'],
                'actor' => ['mode' => 'source_creator'], 'submit_mode' => $submit, 'max_items' => 50,
            ],
        ];
    }

    private function rectify(string $id, ?int $handler, array $more = []): void
    {
        $this->platform->addRecord(1, 190, $id, 2, $more + ['title' => '配电箱'.substr($id, -1), 'handler' => $handler === null ? null : $this->member($handler)]);
        $this->platform->finishFlow(1, 4, 190, $id, 'approved', null, 3);
    }

    private function trigger(int $ruleId): array
    {
        return $this->api('GET', "/rules/{$ruleId}/triggers")->assertOk()->json('items.0');
    }

    private function item(): DgJobItem
    {
        return DgJobItem::acrossCompanies()->orderByDesc('id')->firstOrFail();
    }

    /** 建出来的每一张都没带说明，明细和办理记录里也没有 */
    private function noNotes(int $count): void
    {
        $this->assertCount($count, $this->platform->creates);
        foreach ($this->platform->creates as $c) {
            $this->assertArrayNotHasKey('note', $c);
        }
        foreach (DgJobItem::acrossCompanies()->get() as $i) {
            $this->assertArrayNotHasKey('notes', $i->payload);
            $this->assertNull($i->error);
        }
        $this->assertSame(0, DgTrigger::acrossCompanies()->whereNotNull('reason')->count());
    }

    public function test_draft_is_made_with_the_department_left_empty_and_says_so(): void
    {
        $this->deptRequired();
        $rule = $this->enabled($this->rule('draft'));
        $this->rectify(self::R1, 102);      // 成员 102 没有主部门
        $this->work();

        $this->assertCount(1, $this->platform->creates);
        $made = $this->platform->creates[0];
        $this->assertSame('draft', $made['submit_mode']);
        $this->assertSame($this->member(102), $made['root_values']['handler']);
        $this->assertArrayNotHasKey('handler_dept', $made['root_values']);
        $this->assertSame(self::NOTE, $made['note']);                   // 表单服务记进这张草稿的操作记录
        $this->assertSame('done', $this->item()->status);
        $this->assertSame(self::NOTE, $this->item()->error);            // 生成明细里看得到
        $row = $this->trigger($rule);
        $this->assertSame(['done', self::NOTE], [$row['status'], $row['reason']]);   // 办理记录：生成了，但有一栏要补
    }

    public function test_nobody_chosen_is_said_differently(): void
    {
        $this->deptRequired();
        $this->enabled($this->rule('draft'));
        $this->rectify(self::R1, null);
        $this->work();
        $this->assertSame('「整改人部门」没有自动填：「整改人」还没有人，请补上再提交', $this->platform->creates[0]['note'] ?? null);
    }

    public function test_made_by_hand_as_a_draft_too(): void
    {
        $this->deptRequired();
        $rule = $this->enabled($this->rule('draft', ['manual' => ['enabled' => true], 'auto' => ['enabled' => false, 'on' => 'approved'], 'actor' => ['mode' => 'trigger']]));
        $this->rectify(self::R1, 102);
        $this->rectify(self::R2, 103);
        $this->byHand($rule, [self::R1, self::R2])->assertJsonPath('new_count', 2);

        $this->assertCount(2, $this->platform->creates);
        $this->assertSame(self::NOTE, $this->platform->creates[0]['note']);
        $this->assertArrayNotHasKey('note', $this->platform->creates[1]);           // 查得到部门的那张照常填、不带说明
        $this->assertSame(['id' => '7', 'name' => '设备部'], $this->platform->creates[1]['root_values']['handler_dept']);
    }

    /** 提交后生成、再发通知的规则：发完通知、或通知被跳过，「哪一栏没填」都不能被盖掉 */
    public function test_note_survives_the_notice_step(): void
    {
        $this->deptRequired();
        $id = $this->enabled($this->rule('draft'));
        $this->rectify(self::R1, 102);
        $this->work();
        $again = function () use ($id): array {
            DgTrigger::acrossCompanies()->update(['kind' => DgTrigger::KIND_SUBMITTED, 'stage' => DgTrigger::STAGE_NOTIFY, 'status' => DgTrigger::STATUS_PENDING, 'reason' => null, 'locked_at' => null]);
            app(TriggerRunner::class)->run(DgTrigger::acrossCompanies()->firstOrFail());
            $row = $this->trigger($id);

            return [$row['status'], $row['notify']['status'] ?? null, $row['reason']];
        };
        $this->assertSame(['done', 'skipped', self::NOTE.'；单据已经生成；规则已经停用、删除或关掉了通知，没有发通知'], $again());

        $rule = DgRule::acrossCompanies()->whereKey($id)->firstOrFail();
        $config = $rule->config;
        $config['auto'] = ['enabled' => true, 'on' => 'submitted'] + $config['auto'];
        $config['notify'] = ['enabled' => true, 'title' => '有新单', 'content' => '请看', 'to' => ['submitter' => true], 'link' => 'source'];
        DB::table('dg_rules')->where('id', $id)->update(['config' => json_encode($config)]);
        $this->mock(RuleNotifier::class)->shouldReceive('send')->once()->andReturn(['outcome' => 'sent', 'count' => 2, 'note' => '', 'progress' => null]);
        $this->assertSame(['done', 'sent', self::NOTE], $again());
        $this->assertCount(1, $this->platform->creates);
    }

    public function test_submitting_directly_still_fails(): void
    {
        $this->deptRequired();
        $rule = $this->enabled($this->rule('submit'));
        $this->rectify(self::R1, 102);
        $this->work();

        $this->assertCount(0, $this->platform->creates);
        $row = $this->trigger($rule);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('目标表单的必填字段「整改人部门」没有内容可填（不知道「整改人」', $row['reason']);
    }

    public function test_company_service_down_is_not_taken_as_no_department(): void
    {
        $this->deptRequired();
        $rule = $this->enabled($this->rule('draft'));
        $this->rectify(self::R1, 102);
        $this->orgDown = true;
        $this->work();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame('pending', $this->trigger($rule)['status']);     // 晚点再试，不当成「没有部门」
    }

    /** 客户手工配过的几种（草稿和直接提交、自动和手工、一条一张和一行一张、规则表、实际办理人、回写、整表带、几条合一张） */
    public function test_other_kinds_of_rules_stay_as_they_were(): void
    {
        $lookup = [
            'system_id' => 4, 'column_id' => 195,
            'where' => [['field' => 'enabled', 'source' => ['kind' => 'const', 'value' => '启用']]],
            'order' => ['field' => 'priority', 'dir' => 'desc'], 'takes' => [['target' => 'late_days', 'field' => 'limit_days']],
        ];
        $this->platform->addAssignRule(1, 'f0000000000000000000000b', ['limit_days' => 5, 'assignees' => [$this->member(103)]]);
        $this->rectify(self::R1, 103, ['result' => '已整改', 'handlers' => [$this->member(102), $this->member(103)], 'deadline' => '2026-12-01', 'done_at' => '2026-12-04']);
        $this->rectify(self::R2, 102, ['result' => '已整改', 'handlers' => [$this->member(102)]]);     // 没有主部门，但那一项不是必填
        $common = $this->rule('submit')['config']['mappings'];
        $met = ['conditions' => [['field' => 'result', 'op' => 'eq', 'value' => '已整改']]];
        $hand = ['manual' => ['enabled' => true], 'auto' => ['enabled' => false, 'on' => 'approved'], 'actor' => ['mode' => 'trigger']];
        $finisher = $common;
        $finisher[1] = $this->map('handler', 'finisher', 'handlers');
        $plain = array_slice($common, 0, 4);
        $back = ['writebacks' => [['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [['field' => 'stage', 'value' => ['kind' => 'const', 'value' => '待检查']]]]]];
        $n = 0;
        $this->travel(5)->seconds();     // 上面办结的都在启用规则之前，不算
        foreach ([
            '照人填部门+规则表+条件' => [$this->rule('submit', $met + ['lookups' => [$lookup]]), true],
            '照人填部门+规则表+实际办理人' => [$this->rule('submit', ['mappings' => $finisher, 'lookups' => [$lookup]]), true],
            '照人填部门+条件' => [$this->rule('submit', $met), true],
            '照人填部门+规则表' => [$this->rule('submit', ['lookups' => [$lookup]]), true],
            '照人填部门，草稿' => [$this->rule('draft', $met), true],
            '规则表+回写' => [$this->rule('submit', ['mappings' => $plain, 'lookups' => [$lookup]] + $back), true],
            '草稿+条件' => [$this->rule('draft', ['mappings' => $plain] + $met), true],
            '草稿，手工' => [$this->rule('draft', ['mappings' => $plain] + $met + $hand), false],
            '草稿，以字段里的人的名义' => [$this->rule('draft', ['mappings' => $plain, 'actor' => ['mode' => 'field', 'field' => 'handler']]), true],
        ] as $name => [$input, $auto]) {
            $id = $this->enabled(['name' => $name] + $input);
            if ($auto) {
                // 启用以后才办结的才算
                foreach ([self::R1, self::R2] as $r) {
                    $this->platform->finishFlow(1, 4, 190, $r, 'approved', now()->timestamp + 1, 3);
                }
                $this->travel(2)->seconds();
                $this->work();
            } else {
                $this->byHand($id, [self::R1, self::R2]);
            }
            $this->api('POST', "/rules/{$id}/disable")->assertOk();
            $this->travel(5)->seconds();
            $n += 2;
            $this->noNotes($n);
        }
    }

    public function test_one_document_per_row_and_whole_table_stay_as_they_were(): void
    {
        // 一行一张，带规则表和照人填部门
        $this->extra(200, 'reporter_dept', 'department_picker', '上报人部门');
        $rows = [['h_description' => '配电箱门未关', 'h_category' => '电气安全', 'h_risk_level' => '较大'], ['h_description' => '灭火器过期', 'h_category' => '消防安全', 'h_risk_level' => '一般']];
        $this->platform->addSnap(1, self::SNAP, 1, $rows, ['reporter' => $this->member(103)]);
        foreach (['submit', 'draft'] as $i => $mode) {
            $input = FakePlatform::ruleInput(['name' => '一行一张'.$mode, 'config' => ['submit_mode' => $mode]]);
            $input['config']['mappings'][] = $this->map('reporter_dept', 'member_dept', 'reporter');
            $id = $this->enabled($input);
            $this->byHand($id, [self::SNAP]);
            $this->api('POST', "/rules/{$id}/disable")->assertOk();
            $this->noNotes(($i + 1) * 2);
        }
        $this->assertSame(['id' => '7', 'name' => '设备部'], $this->platform->creates[0]['root_values']['reporter_dept']);

        // 子表整表带 + 规则表，直接提交和草稿
        foreach (['submit', 'draft'] as $i => $mode) {
            $id = $this->enabled(FakePlatform::reportToDispatch(['name' => '整表带'.$mode, 'config' => ['submit_mode' => $mode]]));
            $this->platform->addReport(1, 'abcabcabcabcabcabcabc00'.$i, 1, $rows);
            $this->platform->finishFlow(1, 4, 196, 'abcabcabcabcabcabcabc00'.$i, 'approved', now()->timestamp + 1);
            $this->travel(2)->seconds();
            $this->work();
            $this->api('POST', "/rules/{$id}/disable")->assertOk();
            $this->travel(5)->seconds();
            $this->noNotes(5 + $i);
        }
    }

    public function test_several_records_into_one_stay_as_they_were(): void
    {
        $this->extra(221, 'book', 'subform', '台账');
        $this->extra(221, 'b_pick', 'select_data', '来源单', ['parentId' => 'book', 'specialSettings' => ['sourceSystemId' => 4, 'sourceColumnId' => 190, 'formDisplayFields' => ['title'], 'formDisplayFieldIds' => ['title']]]);
        $this->extra(221, 'b_seq', 'number', '序号', ['parentId' => 'book']);
        $this->extra(221, 'b_title', 'input_text', '内容', ['parentId' => 'book']);
        $this->rectify(self::R1, 103);
        $this->rectify(self::R2, 102);
        $id = $this->enabled($this->rule('submit', [
            'mappings' => [$this->map('title', 'const', '排查台账'), $this->map('made_on', 'now')],
            'manual' => ['enabled' => true], 'auto' => ['enabled' => false, 'on' => 'approved'], 'actor' => ['mode' => 'trigger'],
            'merge' => [
                'subform' => 'book', 'key' => 'b_pick', 'seq' => 'b_seq', 'columns' => [['target' => 'b_title', 'source' => ['kind' => 'root', 'field' => 'title']]],
                'aggregates' => [['kind' => 'count', 'target' => 'late_days']], 'repeat' => true,
            ],
        ], ['split_mode' => 'group']));
        $this->byHand($id, [self::R1, self::R2]);
        $this->noNotes(1);
        $this->assertCount(2, $this->platform->creates[0]['subform_values']['book']);
    }
}
