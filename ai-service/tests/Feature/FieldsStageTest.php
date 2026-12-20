<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Stages\RelationsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

class FieldsStageTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function fields(): FieldsService
    {
        return $this->app->make(FieldsService::class);
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** Drive a session to a confirmed outline with two form columns. */
    private function sessionAtFields(): AiGenSession
    {
        $this->deepseek->pushJson([
            'domain' => 'crm',
            'app' => ['name' => 'Sales'],
            'modules' => [
                ['key' => 'customer', 'name' => 'Customers'],
                ['key' => 'contract', 'name' => 'Contracts', 'needsApproval' => true],
                ['key' => 'aftersale', 'name' => 'Service', 'recommended' => false],
            ],
            'questions' => [],
        ]);

        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM for customers and contracts');

        $clarify = $this->app->make(ClarifyService::class);
        $clarify->generate($session);
        $clarify->submitAnswers($session, ['customer', 'contract'], [], true, 42);

        $this->deepseek->pushJson([
            'app' => ['name' => 'Sales CRM'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => 'Sales', 'node_type' => 'group'],
                ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'customer'],
                ['key' => 'frm_contract', 'name' => '销售合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales', 'module' => 'contract'],
            ],
        ]);

        $outline = $this->app->make(OutlineService::class);
        $outline->generate($session);
        $outline->updateColumns($session->refresh(), $this->blueprintOf($session)->columns(), null, true, 42);

        return $session->refresh();
    }

    private function customerFields(): array
    {
        return [
            'title' => '客户档案',
            'fields' => [
                ['key' => 'customer_name', 'label' => '客户名称', 'type' => 'input_text', 'required' => true],
                ['key' => 'customer_code', 'label' => '客户编码', 'type' => 'serial_number'],
                ['key' => 'phone', 'label' => '联系电话', 'type' => 'input_text'],
                ['key' => 'level', 'label' => '客户等级', 'type' => 'select', 'options' => ['战略客户', '重点客户', '普通客户']],
                ['key' => 'owner', 'label' => '负责人', 'type' => 'member_picker'],
                ['key' => 'signed_at', 'label' => '建档日期', 'type' => 'date', 'format' => 'YYYY-MM-DD'],
            ],
        ];
    }

    private function contractFields(): array
    {
        return [
            'title' => '销售合同',
            'fields' => [
                ['key' => 'contract_no', 'label' => '合同编号', 'type' => 'serial_number'],
                [
                    'key' => 'customer', 'label' => '关联客户', 'type' => 'select_data',
                    'relation' => [
                        'targetFormKey' => 'frm_customer',
                        'displayFields' => ['客户名称', '客户编码'],
                        'fillMappings' => [['from' => '联系电话', 'to' => 'contact_phone']],
                    ],
                ],
                ['key' => 'contact_phone', 'label' => '联系电话', 'type' => 'input_text'],
                ['key' => 'amount', 'label' => '合同金额', 'type' => 'money'],
                ['key' => 'signed_at', 'label' => '签订日期', 'type' => 'date_time'],
                ['key' => 'items', 'label' => '合同明细', 'type' => 'subform', 'children' => [
                    ['key' => 'product', 'label' => '产品名称', 'type' => 'input_text'],
                    ['key' => 'qty', 'label' => '数量', 'type' => 'number', 'precision' => 0],
                    ['key' => 'price', 'label' => '单价', 'type' => 'number', 'semantic' => 'money'],
                ]],
            ],
        ];
    }

    public function test_generation_requires_a_confirmed_outline(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM for customers');

        $this->expectException(StageConflictException::class);

        $this->fields()->generate($session);
    }

    public function test_each_form_gets_its_own_call_and_its_own_document(): void
    {
        $session = $this->sessionAtFields();

        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());

        $this->fields()->generate($session);
        $session->refresh();

        $this->assertSame(Stage::Fields, $session->stage);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->status);

        $blueprint = $this->blueprintOf($session);

        // clarify + outline + 两张表单 = 4 次调用
        $this->assertCount(4, $this->deepseek->calls);
        $this->assertCount(2, $blueprint->forms());

        $customer = $blueprint->form('frm_customer');

        $this->assertSame('客户档案', $customer['formSchema']['title']);
        $this->assertSame('triple', $customer['formSchema']['layoutMode']);
        $this->assertArrayHasKey('runtimeState', $customer);
        $this->assertCount(6, $customer['fieldSchema']);
    }

    public function test_the_prompt_lists_the_other_forms_so_relations_can_point_at_them(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());

        $this->fields()->generate($session);

        $customerPrompt = $this->deepseek->calls[2]['messages'][1]['content'];

        $this->assertStringContainsString('frm_contract', $customerPrompt);
        // 不该把自己也列进「其它表单」
        $this->assertStringNotContainsString('- frm_customer', $customerPrompt);
    }

    public function test_flow_form_prompts_ask_for_approval_friendly_fields(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());

        $this->fields()->generate($session);

        $contractPrompt = $this->deepseek->calls[3]['messages'][1]['content'];

        $this->assertStringContainsString('流程表单', $contractPrompt);
    }

    public function test_subform_children_land_as_flat_rows_with_a_parent_id(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());

        $this->fields()->generate($session);

        $fields = $this->blueprintOf($session)->fields('frm_contract');
        $subform = null;

        foreach ($fields as $field) {
            if ($field['type'] === 'subform') {
                $subform = $field;
            }
        }

        $this->assertNotNull($subform);

        $children = array_values(array_filter($fields, fn (array $f): bool => ($f['parentId'] ?? null) === $subform['id']));

        $this->assertCount(3, $children);
        $this->assertSame(['product', 'qty', 'price'], array_column($children, 'code'));

        // order 在整张表单内全局递增
        $orders = array_column($fields, 'order');
        $this->assertSame(range(1, count($fields)), $orders);
    }

    public function test_aliased_types_are_corrected_without_a_repair_round(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());

        $this->fields()->generate($session);

        $customer = $this->blueprintOf($session)->fields('frm_customer');
        $byCode = array_column($customer, null, 'code');

        // date 不是真类型，映射到 date_time
        $this->assertSame('date_time', $byCode['signed_at']['type']);

        $contract = array_column($this->blueprintOf($session)->fields('frm_contract'), null, 'code');

        // money 不是真类型，映射到 number 并带上千分位
        $this->assertSame('number', $contract['amount']['type']);
        $this->assertSame(2, $contract['amount']['specialSettings']['precision']);
        $this->assertTrue($contract['amount']['specialSettings']['showThousandsSeparator']);
    }

    public function test_one_failing_form_does_not_lose_the_others(): void
    {
        $session = $this->sessionAtFields();
        config(['deepseek.max_repair_rounds' => 0]);

        $this->deepseek
            ->pushJson($this->customerFields())
            ->pushError(DeepSeekException::http(429, 'rate limited'));

        $this->fields()->generate($session);

        $blueprint = $this->blueprintOf($session);

        $this->assertNotSame([], $blueprint->fields('frm_customer'));
        $this->assertSame([], $blueprint->fields('frm_contract'));

        $failures = $blueprint->get('field_failures');
        $this->assertArrayHasKey('frm_contract', $failures);
        $this->assertArrayNotHasKey('frm_customer', $failures);
    }

    public function test_only_the_requested_forms_are_regenerated(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);

        $callsBefore = count($this->deepseek->calls);

        $this->deepseek->pushJson($this->customerFields());
        $this->fields()->generate($session->refresh(), ['frm_customer']);

        $this->assertCount($callsBefore + 1, $this->deepseek->calls);
        // 没被重跑的表单字段必须还在
        $this->assertNotSame([], $this->blueprintOf($session)->fields('frm_contract'));
    }

    public function test_a_thin_form_is_repaired(): void
    {
        $session = $this->sessionAtFields();

        $this->deepseek
            ->pushJson(['title' => '客户档案', 'fields' => [
                ['key' => 'name', 'label' => '名称', 'type' => 'input_text'],
            ]])
            ->pushJson($this->contractFields())
            ->pushJson($this->customerFields());

        $this->fields()->generate($session);

        $blueprint = $this->blueprintOf($session);

        $this->assertCount(6, $blueprint->fields('frm_customer'));
        $this->assertSame([], $blueprint->get('field_failures'));
    }

    public function test_confirm_is_blocked_while_a_form_has_no_fields(): void
    {
        $session = $this->sessionAtFields();
        config(['deepseek.max_repair_rounds' => 0]);

        $this->deepseek
            ->pushJson($this->customerFields())
            ->pushError(DeepSeekException::http(500, 'boom'));

        $this->fields()->generate($session);

        try {
            $this->fields()->confirm($session->refresh(), 42);
            $this->fail('a form without fields must block confirmation');
        } catch (StageConflictException $e) {
            $this->assertStringContainsString('销售合同', $e->getMessage());
            $this->assertSame(422, $e->status);
        }
    }

    public function test_confirm_advances_once_every_form_has_fields(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);

        $this->fields()->confirm($session->refresh(), 42);

        $this->assertSame(Stage::Relations, $session->refresh()->stage);
    }

    public function test_human_edits_replace_one_form_and_clear_its_error(): void
    {
        $session = $this->sessionAtFields();
        config(['deepseek.max_repair_rounds' => 0]);

        $this->deepseek
            ->pushJson($this->customerFields())
            ->pushError(DeepSeekException::http(500, 'boom'));
        $this->fields()->generate($session);

        $this->fields()->updateForm($session->refresh(), 'frm_contract', $this->contractFields()['fields'], '销售合同', false, 42);

        $blueprint = $this->blueprintOf($session);

        $this->assertNotSame([], $blueprint->fields('frm_contract'));
        $this->assertSame([], $blueprint->get('field_failures'));
    }

    // ---------- 阶段 5：关联 ----------

    /** Drive to confirmed fields, then resolve relations. */
    private function resolveRelations(AiGenSession $session): Blueprint
    {
        $this->app->make(RelationsService::class)->resolve($session->refresh(), 42);

        return $this->blueprintOf($session);
    }

    public function test_relations_resolve_to_field_ids_without_another_model_call(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $callsBefore = count($this->deepseek->calls);

        $blueprint = $this->resolveRelations($session);

        // 纯查表，不该再问模型
        $this->assertCount($callsBefore, $this->deepseek->calls);

        $contract = array_column($blueprint->fields('frm_contract'), null, 'code');
        $settings = $contract['customer']['specialSettings'];

        $this->assertSame('frm_customer', $settings['__targetFormKey']);
        $this->assertSame('客户档案', $settings['sourceFormName']);
        $this->assertSame(['客户名称', '客户编码'], $settings['selectedDisplayFields']);

        // mappingRules 两端都是字段 id，不是 code
        $this->assertCount(1, $settings['mappingRules']);
        $rule = $settings['mappingRules'][0];

        $customerPhoneId = array_column($blueprint->fields('frm_customer'), null, 'code')['phone']['id'];

        $this->assertSame($customerPhoneId, $rule['sourceFieldId']);
        $this->assertSame($contract['contact_phone']['id'], $rule['targetFieldId']);
        $this->assertSame('联系电话', $rule['sourceDisplayPath']);
        $this->assertTrue($settings['processConfigured']);

        // 中间态键不能留在 mappingRules 旁边
        $this->assertArrayNotHasKey('__mappingRules', $settings);
    }

    /** 对话里加一张表单会重跑关联：已有的自动带出规则不能被清空 */
    public function test_resolving_relations_again_keeps_the_fill_rules(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);
        $customer = static fn (Blueprint $b): array => array_column($b->fields('frm_contract'), null, 'code')['customer']['specialSettings'];

        $first = $this->resolveRelations($session);
        $again = $this->resolveRelations($session);

        $this->assertCount(1, $customer($first)['mappingRules']);
        $this->assertEquals($customer($first), $customer($again));
        $this->assertEquals($first->get('relations'), $again->get('relations'));

        // 目标表单重做过、字段 id 变了：按名字换成新的；字段真没了才去掉
        $rerun = function (Blueprint $b, callable $change) use ($session): Blueprint {
            $forms = $b->forms();
            $forms['frm_customer']['fieldSchema'] = array_values(array_filter(array_map($change, $forms['frm_customer']['fieldSchema'])));
            $saved = $this->app->make(BlueprintRepository::class)->save($session->refresh(), Stage::Relations, $b->with('forms', $forms), 'human', 42);
            $this->assertNotNull($saved);

            return $this->resolveRelations($session);
        };
        $renewed = $rerun($again, static fn (array $f): array => ($f['code'] ?? '') === 'phone' ? ['id' => 'fld_new_phone'] + $f : $f);
        $this->assertSame('fld_new_phone', $customer($renewed)['mappingRules'][0]['sourceFieldId']);

        // 编号还在、却已经是另一个字段：跟着名字走，不能带出别的内容
        $codes = array_column($renewed->fields('frm_customer'), 'id', 'code');
        $other = array_key_first(array_diff_key($codes, ['phone' => 1]));
        $swapped = $rerun($renewed, static fn (array $f): array => match ($f['code'] ?? '') {
            'phone' => ['id' => $codes[$other]] + $f,
            $other => ['id' => $codes['phone']] + $f,
            default => $f,
        });
        $this->assertSame($codes[$other], $customer($swapped)['mappingRules'][0]['sourceFieldId']);

        // 只是改了名字：还认得是它
        $renamed = $rerun($swapped, static fn (array $f): array => ($f['code'] ?? '') === 'phone' ? ['label' => '手机'] + $f : $f);
        $this->assertSame($codes[$other], $customer($renamed)['mappingRules'][0]['sourceFieldId']);

        $gone = $rerun($renamed, static fn (array $f): ?array => ($f['code'] ?? '') === 'phone' ? null : $f);
        $this->assertSame([], $customer($gone)['mappingRules']);
        $this->assertFalse($customer($gone)['processConfigured']);
    }

    public function test_relations_summary_is_recorded_on_the_blueprint(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $blueprint = $this->resolveRelations($session);
        $relations = $blueprint->get('relations');

        $this->assertCount(1, $relations);
        $this->assertSame('frm_contract', $relations[0]['from_form_key']);
        $this->assertSame('frm_customer', $relations[0]['to_form_key']);
        $this->assertSame(1, $relations[0]['mapping_count']);
    }

    public function test_a_wrong_target_key_falls_back_to_matching_by_name(): void
    {
        $session = $this->sessionAtFields();

        $contract = $this->contractFields();
        // 模型写成了中文表单名而不是 key
        $contract['fields'][1]['relation']['targetFormKey'] = '客户档案';

        $this->deepseek->pushJson($this->customerFields())->pushJson($contract);
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $blueprint = $this->resolveRelations($session);
        $settings = array_column($blueprint->fields('frm_contract'), null, 'code')['customer']['specialSettings'];

        $this->assertSame('frm_customer', $settings['__targetFormKey']);
    }

    public function test_an_unresolvable_target_degrades_to_a_manual_data_source(): void
    {
        $session = $this->sessionAtFields();

        $contract = $this->contractFields();
        $contract['fields'][1]['relation']['targetFormKey'] = 'frm_does_not_exist';
        $contract['fields'][1]['label'] = '关联对象';

        $this->deepseek->pushJson($this->customerFields())->pushJson($contract);
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $blueprint = $this->resolveRelations($session);
        $settings = array_column($blueprint->fields('frm_contract'), null, 'code')['customer']['specialSettings'];

        // 留着字段，但数据源标记为待人工选择
        $this->assertArrayNotHasKey('__targetFormKey', $settings);
        $this->assertSame('请选择数据源表单', $settings['sourceFormName']);
        $this->assertSame([], $blueprint->get('relations'));

        $codes = array_column($blueprint->get('relation_notes'), 'code');
        $this->assertContains('relation.unresolved', $codes);
    }

    public function test_a_mapping_to_an_unknown_field_is_dropped_with_a_warning(): void
    {
        $session = $this->sessionAtFields();

        $contract = $this->contractFields();
        $contract['fields'][1]['relation']['fillMappings'] = [
            ['from' => '联系电话', 'to' => 'contact_phone'],
            ['from' => '不存在的字段', 'to' => 'contact_phone'],
        ];

        $this->deepseek->pushJson($this->customerFields())->pushJson($contract);
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $blueprint = $this->resolveRelations($session);
        $settings = array_column($blueprint->fields('frm_contract'), null, 'code')['customer']['specialSettings'];

        $this->assertCount(1, $settings['mappingRules']);
        $this->assertContains('relation.mapping_unresolved', array_column($blueprint->get('relation_notes'), 'code'));
    }

    public function test_display_fields_fall_back_to_the_targets_first_columns(): void
    {
        $session = $this->sessionAtFields();

        $contract = $this->contractFields();
        $contract['fields'][1]['relation']['displayFields'] = ['根本不存在的列'];

        $this->deepseek->pushJson($this->customerFields())->pushJson($contract);
        $this->fields()->generate($session);
        $this->fields()->confirm($session->refresh(), 42);

        $blueprint = $this->resolveRelations($session);
        $settings = array_column($blueprint->fields('frm_contract'), null, 'code')['customer']['specialSettings'];

        // 对不上的列丢掉，退化成目标表单前两个可录入字段
        $this->assertSame(['客户名称', '客户编码'], $settings['selectedDisplayFields']);
    }

    public function test_relations_require_confirmed_fields(): void
    {
        $session = $this->sessionAtFields();
        $this->deepseek->pushJson($this->customerFields())->pushJson($this->contractFields());
        $this->fields()->generate($session);

        $this->expectException(StageConflictException::class);

        // 字段阶段还没确认
        $this->app->make(RelationsService::class)->resolve($session->refresh(), 42);
    }
}
