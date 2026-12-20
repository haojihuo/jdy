<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DemoData\DemoDataPlan;
use App\Domain\Generation\DemoData\DemoDataService;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 演示数据：填表顺序要让被引用的表先填；模型编出来的值要被收拾成表单认得的样子；
 * 演示那一趟的运行记录不能把会话从「已发布」挪走。
 */
class DemoDataRowsTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function blueprint(): Blueprint
    {
        $field = static fn (string $id, string $code, string $label, string $type, array $settings = [], ?string $parent = null): array => [
            'id' => $id, 'parentId' => $parent, 'code' => $code, 'label' => $label, 'type' => $type,
            'required' => false, 'specialSettings' => $settings,
        ];

        return Blueprint::fromArray([
            'domain' => 'manufacturing',
            'app' => ['name' => '刀具制造ERP', 'description' => '硬质合金刀具生产企业'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础资料', 'node_type' => 'group'],
                ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_base'],
                ['key' => 'frm_material', 'name' => '物料档案', 'node_type' => 'form', 'parent_key' => 'grp_base'],
                ['key' => 'frm_so', 'name' => '销售订单', 'node_type' => 'flow_form', 'parent_key' => 'grp_base'],
                ['key' => 'dash', 'name' => '看板', 'node_type' => 'dashboard'],
            ],
            'forms' => [
                'frm_customer' => ['fieldSchema' => [
                    $field('fld_1', 'customer_code', '客户编码', 'input_text', ['maxLength' => 20]),
                    $field('fld_2', 'customer_name', '客户名称', 'input_text'),
                    $field('fld_3', 'owner', '负责人', 'member_picker'),
                    $field('fld_4', 'status_field', '状态', 'select', ['options' => [['label' => '启用'], ['label' => '停用']]]),
                ]],
                'frm_material' => ['fieldSchema' => [
                    $field('fld_1', 'material_code', '物料编码', 'input_text'),
                    $field('fld_2', 'material_name', '物料名称', 'input_text'),
                    $field('fld_3', 'price', '单价', 'number', ['precision' => 2]),
                    // 物料的默认客户：引用客户 → 物料必须排在客户后面
                    $field('fld_4', 'default_customer', '默认客户', 'select_data', ['__targetFormKey' => 'frm_customer', 'selectedDisplayFields' => ['客户名称']]),
                ]],
                'frm_so' => ['fieldSchema' => [
                    $field('fld_1', 'order_no', '订单号', 'serial_number'),
                    $field('fld_2', 'customer', '客户', 'select_data', ['__targetFormKey' => 'frm_customer']),
                    $field('fld_3', 'order_date', '下单日期', 'date_time', ['format' => 'YYYY-MM-DD']),
                    $field('fld_4', 'status_field', '状态', 'select', ['options' => [['label' => '未执行'], ['label' => '部分执行'], ['label' => '完成']]]),
                    $field('fld_5', 'tags', '标签', 'checkbox', ['options' => [['label' => '加急'], ['label' => '样品']]]),
                    $field('fld_6', 'period', '交付周期', 'date_range'),
                    $field('fld_7', 'lines', '明细', 'subform'),
                    $field('fld_8', 'material', '物料', 'select_data', ['__targetFormKey' => 'frm_material'], 'fld_7'),
                    $field('fld_9', 'qty', '数量', 'number', ['precision' => 0], 'fld_7'),
                    $field('fld_10', 'amount', '金额', 'number', ['precision' => 2], 'fld_7'),
                ]],
            ],
        ]);
    }

    private function publishedSession(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '刀具制造ERP', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, $this->blueprint(), 42);
        $sessions->confirmStage($session, 42);

        $blueprintId = (int) app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latestRecord($session->refresh())->id;

        $session->update([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'target_system_app_id' => 18,
            'published_blueprint_id' => $blueprintId,
        ]);

        return $session->refresh();
    }

    public function test_plan_orders_referenced_forms_first_and_describes_fields_compactly(): void
    {
        $plan = DemoDataPlan::build($this->blueprint());

        $keys = array_column($plan['forms'], 'key');
        $this->assertSame(['frm_customer', 'frm_material', 'frm_so'], $keys);

        $so = $plan['forms'][2];
        $this->assertSame(['frm_customer', 'frm_material'], $so['parents']);

        // 流水号不交给模型；成员字段留给网关；子表列挂在子表下
        $codes = array_column($so['fields'], 'code');
        $this->assertNotContains('order_no', $codes);
        $this->assertContains('customer', $codes);
        $this->assertCount(1, $so['subforms']);
        $this->assertSame('fld_7', $so['subforms'][0]['id']);
        $this->assertSame(['material', 'qty', 'amount'], array_column($so['subforms'][0]['fields'], 'code'));

        $customer = $plan['forms'][0];
        $this->assertSame('member_picker', $customer['fields'][2]['type']);
        $this->assertSame(['启用', '停用'], $customer['fields'][3]['options']);

        $this->assertSame([], $plan['broken_edges']);
    }

    public function test_plan_breaks_cycles_instead_of_hanging(): void
    {
        $blueprint = $this->blueprint()->with('forms.frm_customer.fieldSchema.4', [
            'id' => 'fld_9', 'parentId' => null, 'code' => 'last_order', 'label' => '最近订单', 'type' => 'select_data',
            'required' => false, 'specialSettings' => ['__targetFormKey' => 'frm_so'],
        ]);

        $plan = DemoDataPlan::build($blueprint);

        $this->assertCount(3, $plan['forms']);
        $this->assertNotEmpty($plan['broken_edges']);

        // 被打断的字段仍在计划里，但不再指向目标表单（填数时留空）
        $broken = array_key_first($plan['broken_edges']);
        $form = collect($plan['forms'])->firstWhere('key', $broken);
        $code = $plan['broken_edges'][$broken][0];
        $field = collect($form['fields'])->firstWhere('code', $code);
        $this->assertArrayNotHasKey('target_form_key', $field);
        $this->assertTrue($field['deferred']);
    }

    public function test_rows_are_normalized_against_options_dates_references_and_subforms(): void
    {
        $session = $this->publishedSession();
        $today = date('Y-m-d');

        $this->deepseek->pushJson(['rows' => [
            [
                'values' => [
                    'customer' => 2,
                    'order_date' => '2019/03/05',        // 太久以前，会挪到近半年
                    'status_field' => '部分执行中',       // 不精确，修成「部分执行」
                    'tags' => '加急，样品，其它',          // 字符串切开，丢掉不在选项内的
                    'period' => '2026-09-01 ~ 2026-08-01', // 结束早于开始 → 自动修
                ],
                'subforms' => ['fld_7' => [
                    ['material' => 1, 'qty' => '120 件', 'amount' => '¥5,616.00'],
                    ['material' => 9, 'qty' => 10, 'amount' => 468],  // 9 超出样例范围 → 留空
                ]],
            ],
            [
                'values' => ['customer' => 5, 'status_field' => '不存在的状态'],  // 大半是空的 → 整行丢掉
            ],
        ]]);

        $result = app(DemoDataService::class)->rows($session, 'frm_so', [
            'frm_customer' => [['客户名称' => '比亚迪'], ['客户名称' => '三一重工']],
            'frm_material' => [['物料名称' => '立铣刀', '单价' => 46.8]],
        ], 5);

        $this->assertCount(1, $result['rows']);
        $row = $result['rows'][0];

        $this->assertSame(2, $row['values']['customer']);
        $this->assertSame('部分执行', $row['values']['status_field']);
        $this->assertSame(['加急', '样品'], $row['values']['tags']);
        $this->assertGreaterThanOrEqual(date('Y-m-d', strtotime('-6 months')), $row['values']['order_date']);
        $this->assertLessThanOrEqual(date('Y-m-d', strtotime('+3 months')), $row['values']['order_date']);
        $this->assertSame('2026-09-01', $row['values']['period'][0]);
        $this->assertGreaterThan('2026-09-01', $row['values']['period'][1]);

        $lines = $row['subforms']['fld_7'];
        $this->assertCount(2, $lines);
        $this->assertSame(1, $lines[0]['material']);
        $this->assertSame(120, $lines[0]['qty']);
        $this->assertSame(5616.0, $lines[0]['amount']);
        $this->assertArrayNotHasKey('material', $lines[1]);
        $this->assertSame(10, $lines[1]['qty']);

        $this->assertNotEmpty($result['notes']);

        // 提示词里确实把样例按序号列出来了，且用的是已发布那版蓝图
        $prompt = (string) $this->deepseek->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('1. 客户名称=比亚迪', $prompt);
        $this->assertStringContainsString('subform_id=fld_7', $prompt);
        $this->assertStringContainsString('今天：'.$today, $prompt);
    }

    public function test_demo_run_lifecycle_does_not_touch_the_published_session(): void
    {
        $session = $this->publishedSession();
        $runs = app(ImportRunService::class);

        $run = $runs->claimDemo($session, 42);
        $this->assertSame(AiGenImportRun::KIND_DEMO, $run->kind);
        $this->assertSame(18, $run->target_system_app_id);

        // 再领一次拿到的是同一趟
        $this->assertSame($run->id, $runs->claimDemo($session, 42)->id);

        // 默认的「最近一趟」看不见演示趟，发布进度不会被它挤掉
        $this->assertNull($runs->latest($session));
        $this->assertSame($run->id, $runs->latest($session, AiGenImportRun::KIND_DEMO)?->id);

        $runs->finish($run, ImportRunStatus::Failed, ['total' => 3, 'done' => 1], [], [['code' => 'X', 'message' => 'boom']]);

        $session->refresh();
        $this->assertSame(SessionPhase::Published, $session->phaseOrDerived());
        $this->assertSame(Stage::Done, $session->stage);
        $this->assertSame(18, $session->target_system_app_id);

        // 失败之后可以再开一趟
        $this->assertNotSame($run->id, $runs->claimDemo($session, 42)->id);
    }
}
