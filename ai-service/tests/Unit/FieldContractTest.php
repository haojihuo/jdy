<?php

namespace Tests\Unit;

use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use PHPUnit\Framework\TestCase;

class FieldContractTest extends TestCase
{
    // ---------- 类型词表 ----------

    public function test_vocabulary_has_exactly_the_twenty_two_designer_types(): void
    {
        $this->assertCount(22, FieldTypeVocabulary::allTypes());
    }

    public function test_date_is_not_a_real_type_and_maps_to_date_time(): void
    {
        // 这是最容易踩的坑：设计器没有 date 类型
        $this->assertFalse(FieldTypeVocabulary::isValid('date'));
        $this->assertSame('date_time', FieldTypeVocabulary::normalize('date'));
    }

    public function test_numeric_semantics_all_collapse_to_number(): void
    {
        foreach (['money', 'currency', 'integer', 'decimal', 'percent', 'float'] as $alias) {
            $this->assertSame('number', FieldTypeVocabulary::normalize($alias), "别名 {$alias} 应映射到 number");
        }
    }

    public function test_camel_case_and_hyphenated_type_names_are_accepted(): void
    {
        $this->assertSame('input_text', FieldTypeVocabulary::normalize('inputText'));
        $this->assertSame('input_text', FieldTypeVocabulary::normalize('input-text'));
        $this->assertSame('multi_select', FieldTypeVocabulary::normalize('multiSelect'));
        $this->assertSame('subform', FieldTypeVocabulary::normalize('childTable'));
    }

    public function test_layout_noise_is_recognised_as_droppable(): void
    {
        $this->assertNull(FieldTypeVocabulary::normalize('group'));
        $this->assertTrue(FieldTypeVocabulary::isKnownDropped('group'));

        // 真正没见过的类型不能被当成布局噪音，必须能区分出来
        $this->assertNull(FieldTypeVocabulary::normalize('quantum_field'));
        $this->assertFalse(FieldTypeVocabulary::isKnownDropped('quantum_field'));
    }

    public function test_containers_cannot_be_subform_children(): void
    {
        $this->assertFalse(FieldTypeVocabulary::canBeSubformChild('subform'));
        $this->assertFalse(FieldTypeVocabulary::canBeSubformChild('tabs'));
        $this->assertTrue(FieldTypeVocabulary::canBeSubformChild('input_text'));
    }

    // ---------- code 生成 ----------

    public function test_code_generator_enforces_the_field_code_guard_rules(): void
    {
        $codes = new FieldCodeGenerator;

        // 以下划线开头会被 FieldCodeGuard 拒绝
        $this->assertSame('private_note', $codes->generate('_private_note'));

        // 中文 key 清洗后为空，回落到前缀
        $this->assertSame('input_text', $codes->generate('客户名称', '客户名称', 'input_text'));

        // 数字开头不适合当键名
        $this->assertSame('f_1st_contact', $codes->generate('1st_contact'));
    }

    public function test_code_generator_dedupes_within_a_form(): void
    {
        $codes = new FieldCodeGenerator;

        $this->assertSame('customer_name', $codes->generate('customer_name'));
        $this->assertSame('customer_name_2', $codes->generate('customer_name'));
        $this->assertSame('customer_name_3', $codes->generate('customerName'));
    }

    public function test_code_generator_avoids_reserved_keys(): void
    {
        $codes = new FieldCodeGenerator;

        $this->assertSame('id_field', $codes->generate('id'));
        $this->assertSame('status_field', $codes->generate('status'));
    }

    public function test_code_generator_respects_pre_existing_codes(): void
    {
        $codes = new FieldCodeGenerator(['customer_name']);

        $this->assertSame('customer_name_2', $codes->generate('customer_name'));
    }

    // ---------- 规范化 ----------

    public function test_normalizer_flattens_a_subform_tree_into_parent_id_rows(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'order_no', 'label' => '订单编号', 'type' => 'input_text', 'required' => true],
            [
                'key' => 'items',
                'label' => '订单明细',
                'type' => 'subform',
                'children' => [
                    ['key' => 'sku', 'label' => '物料', 'type' => 'input_text'],
                    ['key' => 'qty', 'label' => '数量', 'type' => 'number', 'precision' => 2],
                ],
            ],
        ]);

        $fields = $result['fields'];

        $this->assertCount(4, $fields);
        $this->assertNull($fields[0]['parentId']);

        $subform = $fields[1];
        $this->assertSame('subform', $subform['type']);
        $this->assertNull($subform['parentId']);

        // 子字段必须指向子表单的 id
        $this->assertSame($subform['id'], $fields[2]['parentId']);
        $this->assertSame($subform['id'], $fields[3]['parentId']);
        $this->assertSame(2, $fields[3]['specialSettings']['precision']);
    }

    public function test_normalizer_numbers_order_globally_not_per_parent(): void
    {
        // 设计器 inflateFields() 先按 order 全局排序再组树，每个父节点各自从 1
        // 开始编号会让子字段插到根字段中间
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'a', 'label' => 'A', 'type' => 'input_text'],
            ['key' => 'items', 'label' => '明细', 'type' => 'subform', 'children' => [
                ['key' => 'x', 'label' => 'X', 'type' => 'input_text'],
                ['key' => 'y', 'label' => 'Y', 'type' => 'input_text'],
            ]],
            ['key' => 'b', 'label' => 'B', 'type' => 'input_text'],
        ]);

        $orders = array_column($result['fields'], 'order');

        $this->assertSame([1, 2, 3, 4, 5], $orders);
        $this->assertSame($orders, array_unique($orders));
    }

    public function test_normalizer_emits_every_property_the_designer_persists(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'a', 'label' => 'A', 'type' => 'input_text'],
        ]);

        // 缺键会让设计器打开表单时属性面板出现空白项
        foreach ([
            'id', 'parentId', 'order', 'code', 'label', 'type', 'typeLabel',
            'layoutSpan', 'effectiveSpan', 'required', 'readonly', 'visible',
            'description', 'subformWidth', 'tabId', 'specialSettings',
        ] as $property) {
            $this->assertArrayHasKey($property, $result['fields'][0], "fieldSchema 缺少 {$property}");
        }
    }

    public function test_normalizer_accepts_the_narrow_spans_the_designer_supports(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'a', 'label' => 'A', 'type' => 'input_text', 'span' => '1/4'],
            ['key' => 'b', 'label' => 'B', 'type' => 'input_text', 'span' => '3/4'],
            ['key' => 'c', 'label' => 'C', 'type' => 'input_text', 'span' => 'nonsense'],
        ]);

        $this->assertSame('1/4', $result['fields'][0]['layoutSpan']);
        $this->assertSame('3/4', $result['fields'][1]['effectiveSpan']);
        // 无效值回落到该类型的默认宽度
        $this->assertSame('1/3', $result['fields'][2]['layoutSpan']);
    }

    public function test_normalizer_produces_unique_non_empty_codes_for_every_field(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['label' => '客户名称', 'type' => 'input_text'],
            ['label' => '客户名称', 'type' => 'input_text'],
            ['label' => '分割线', 'type' => 'divider'],
        ]);

        $codes = array_column($result['fields'], 'code');

        $this->assertCount(3, $codes);
        $this->assertSame($codes, array_unique($codes), 'code 必须同表单唯一');

        foreach ($codes as $code) {
            $this->assertNotSame('', $code);
            $this->assertStringStartsNotWith('_', $code);
        }
    }

    public function test_normalizer_rejects_nested_subforms(): void
    {
        $result = (new FieldNormalizer)->normalize([
            [
                'key' => 'outer', 'label' => '外层子表', 'type' => 'subform',
                'children' => [
                    ['key' => 'inner', 'label' => '内层子表', 'type' => 'subform', 'children' => [
                        ['key' => 'x', 'label' => 'X', 'type' => 'input_text'],
                    ]],
                ],
            ],
        ]);

        $types = array_column($result['fields'], 'type');

        $this->assertSame(['subform'], $types, '嵌套子表单应被丢弃');
        $this->assertNotEmpty($result['notes']);
    }

    public function test_normalizer_keeps_the_designer_placeholder_options_and_warns(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'level', 'label' => '客户等级', 'type' => 'select'],
        ]);

        $options = $result['fields'][0]['specialSettings']['options'];

        $this->assertCount(3, $options, '选择型字段必须有选项，否则设计器里是个空下拉');
        $this->assertSame('选项1', $options[0]['label']);
        $this->assertSame('field.options.empty', $result['notes'][0]['code']);
    }

    public function test_normalizer_shapes_options_as_label_and_colour(): void
    {
        // 设计器的选项取值就是 label 本身，没有独立的 value 字段
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'level', 'label' => '等级', 'type' => 'radio', 'options' => ['高', '中', '低']],
        ]);

        $options = $result['fields'][0]['specialSettings']['options'];

        $this->assertSame(['高', '中', '低'], array_column($options, 'label'));

        foreach ($options as $option) {
            $this->assertSame(['label', 'color'], array_keys($option));
            $this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{6}$/', $option['color']);
        }
    }

    public function test_normalizer_drops_option_values_but_keeps_explicit_colours(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'level', 'label' => '等级', 'type' => 'select', 'options' => [
                ['label' => '重要', 'value' => 'vip', 'color' => '#123456'],
                ['value' => '普通'],
            ]],
        ]);

        $options = $result['fields'][0]['specialSettings']['options'];

        $this->assertSame('#123456', $options[0]['color']);
        $this->assertArrayNotHasKey('value', $options[0]);
        // 只给了 value 没给 label 时，value 就是用户看到的文案
        $this->assertSame('普通', $options[1]['label']);
    }

    public function test_normalizer_keeps_relation_target_as_a_blueprint_key(): void
    {
        $result = (new FieldNormalizer)->normalize([
            [
                'key' => 'customer', 'label' => '关联客户', 'type' => 'select_data',
                'relation' => [
                    'targetFormKey' => 'frm_customer',
                    'displayFields' => ['客户名称', '客户编码'],
                    'fillMappings' => [['from' => 'phone', 'to' => 'contact_phone']],
                ],
            ],
        ]);

        $settings = $result['fields'][0]['specialSettings'];

        // 真实的 sourceColumnId 只有导入建出栏目后才知道，此刻只能存蓝图 key
        $this->assertSame('frm_customer', $settings['__targetFormKey']);
        $this->assertSame(['客户名称', '客户编码'], $settings['selectedDisplayFields']);
        $this->assertSame("客户名称\n客户编码", $settings['displayFieldsText']);
        $this->assertSame([['from' => 'phone', 'to' => 'contact_phone']], $settings['__mappingRules']);
        // 设计器认的键是 mappingRules，默认空数组必须在
        $this->assertSame([], $settings['mappingRules']);
    }

    public function test_normalizer_uses_the_exact_attachment_setting_keys(): void
    {
        // maxSizeMB 写成 maxSizeMb 不会报错，只是大小限制静默失效
        $settings = (new FieldNormalizer)->normalize([
            ['key' => 'files', 'label' => '附件', 'type' => 'attachment'],
        ])['fields'][0]['specialSettings'];

        $this->assertSame(20, $settings['maxSizeMB']);
        $this->assertSame(9, $settings['maxCount']);
        $this->assertArrayHasKey('allowedTypes', $settings);
    }

    public function test_normalizer_maps_money_semantics_to_a_formatted_number(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'amount', 'label' => '合同金额', 'type' => 'money'],
        ]);

        $field = $result['fields'][0];
        $settings = $field['specialSettings'];

        $this->assertSame('number', $field['type']);
        $this->assertSame(2, $settings['precision']);
        $this->assertTrue($settings['showThousandsSeparator']);
    }

    public function test_normalizer_coerces_unknown_date_formats(): void
    {
        $result = (new FieldNormalizer)->normalize([
            ['key' => 'a', 'label' => '日期A', 'type' => 'date_time', 'format' => 'DD/MM/YYYY HH:mm:ss'],
            ['key' => 'b', 'label' => '日期B', 'type' => 'date_time', 'format' => 'YYYY年MM月DD日'],
        ]);

        $this->assertSame('YYYY-MM-DD HH:mm', $result['fields'][0]['specialSettings']['format']);
        $this->assertSame('YYYY-MM-DD', $result['fields'][1]['specialSettings']['format']);
    }
}
