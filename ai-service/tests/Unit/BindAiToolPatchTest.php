<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ModifyOps;
use App\Tools\Binding\ToolCatalog;
use App\Tools\Definition\ToolDefinition;
use PHPUnit\Framework\TestCase;

/**
 * 在 AI 生成系统里把 AI 小工具挂到表单上（bind_ai_tool / unbind_ai_tool）。
 *
 * 产出必须是前端 binding.ts 认的 AiBinding；缺的字段要建出来；类型对不上要驳回且原因能回灌。
 */
class BindAiToolPatchTest extends TestCase
{
    private function blueprint(): Blueprint
    {
        $field = static fn (string $id, string $code, string $label, string $type = 'input_text', array $settings = []): array => [
            'id' => $id, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'parentId' => null, 'order' => (int) substr($id, 4), 'specialSettings' => $settings,
        ];

        return Blueprint::fromArray([
            'app' => ['name' => '安全生产'],
            'columns' => [
                ['key' => 'g_dev', 'name' => '设备', 'node_type' => 'group', 'parent_key' => null, 'module' => null],
                ['key' => 'f_dev', 'name' => '设备档案', 'node_type' => 'form', 'parent_key' => 'g_dev', 'module' => 'device'],
                ['key' => 'f_hz', 'name' => '隐患上报', 'node_type' => 'flow_form', 'parent_key' => 'g_dev', 'module' => 'hazard'],
            ],
            'forms' => [
                'f_dev' => ['fieldSchema' => [
                    $field('fld_1', 'device_name', '设备名称'),
                    $field('fld_2', 'model', '规格型号'),
                    $field('fld_3', 'photo', '铭牌照片', 'image_upload'),
                    $field('fld_4', 'remark', '备注', 'textarea'),
                ]],
                'f_hz' => ['fieldSchema' => [
                    $field('fld_1', 'desc', '隐患描述', 'textarea'),
                    $field('fld_2', 'level', '风险等级', 'select', ['options' => [['label' => '高'], ['label' => '中'], ['label' => '低']]]),
                ]],
            ],
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function tools(): array
    {
        $nameplate = ToolDefinition::fromArray([
            'inputs' => [
                ['key' => 'photo', 'label' => '铭牌照片', 'type' => 'images', 'required' => true],
                ['key' => 'hint', 'label' => '补充说明', 'type' => 'text'],
            ],
            'outputs' => [
                ['key' => 'device_name', 'label' => '设备名称', 'type' => 'text'],
                ['key' => 'model', 'label' => '规格型号', 'type' => 'text'],
                ['key' => 'made_date', 'label' => '出厂日期', 'type' => 'date'],
                ['key' => 'device_type', 'label' => '设备类别', 'type' => 'enum', 'enum' => ['压力容器', '起重机械', '其它']],
            ],
            'logic' => ['mode' => 'prompt', 'template' => '识别铭牌 {{hint}}'],
        ]);
        $hazard = ToolDefinition::fromArray([
            'inputs' => [['key' => 'text', 'label' => '隐患描述', 'type' => 'long_text', 'required' => true]],
            'outputs' => [
                ['key' => 'level', 'label' => '风险等级', 'type' => 'enum', 'enum' => ['高', '中', '低']],
                ['key' => 'measure', 'label' => '整改措施', 'type' => 'long_text'],
            ],
            'logic' => ['mode' => 'prompt', 'template' => '{{text}}'],
        ]);
        $dynamic = ToolDefinition::fromArray([
            'inputs' => [['key' => 'image', 'label' => '图片', 'type' => 'images', 'required' => true]],
            'outputs' => [],
            'dynamic_outputs' => true,
            'logic' => ['mode' => 'prompt', 'template' => '提取'],
        ]);

        return [
            3 => ['id' => 3, 'name' => '设备铭牌识别', 'description' => '读铭牌', 'category' => 'recognize', 'version' => 2, 'definition' => $nameplate, 'has_judgement' => $nameplate->hasJudgementOutput()],
            4 => ['id' => 4, 'name' => '隐患分级', 'description' => '定级', 'category' => 'classify', 'version' => 1, 'definition' => $hazard, 'has_judgement' => true],
            5 => ['id' => 5, 'name' => '图片智能提取', 'description' => '通用', 'category' => 'extract', 'version' => 1, 'definition' => $dynamic, 'has_judgement' => false],
        ];
    }

    private function patcher(array $tools = null): BlueprintPatcher
    {
        return new BlueprintPatcher(new PatternCatalog, tools: $tools ?? $this->tools());
    }

    private function fieldById(Blueprint $bp, string $form, string $id): array
    {
        foreach ($bp->fields($form) as $f) {
            if ($f['id'] === $id) {
                return $f;
            }
        }
        $this->fail("字段 {$id} 不存在");
    }

    public function test_ops_are_allowed_by_shape_validator(): void
    {
        $this->assertContains('bind_ai_tool', ModifyOps::ALLOWED);
        $this->assertContains('unbind_ai_tool', ModifyOps::ALLOWED);
        $this->assertStringContainsString('bind_ai_tool', ModifyOps::outputSpec());
    }

    public function test_bind_reuses_existing_host_and_matches_outputs_by_label_creating_the_rest(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3'],
        ]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $result['applied']);
        $this->assertSame(['f_dev'], $result['effects']['forms_changed']);

        $bp = $result['blueprint'];
        $fields = $bp->fields('f_dev');
        // 原 4 个 + 新建 出厂日期、设备类别
        $this->assertCount(6, $fields);
        $labels = array_column($fields, 'label');
        $this->assertContains('出厂日期', $labels);
        $this->assertContains('设备类别', $labels);
        $made = $fields[4];
        $this->assertSame('date_time', $made['type']);
        $this->assertSame('YYYY-MM-DD', $made['specialSettings']['format']);
        $type = $fields[5];
        $this->assertSame('select', $type['type']);
        $this->assertSame(['压力容器', '起重机械', '其它'], array_column($type['specialSettings']['options'], 'label'));
        // 新字段 id 不和已有撞
        $this->assertSame(['fld_1', 'fld_2', 'fld_3', 'fld_4', 'fld_5', 'fld_6'], array_column($fields, 'id'));

        $host = $this->fieldById($bp, 'f_dev', 'fld_3');
        $bindings = $host['specialSettings']['aiBindings'];
        $this->assertCount(1, $bindings);
        $b = $bindings[0];
        $this->assertSame(3, $b['toolId']);
        $this->assertSame('设备铭牌识别', $b['toolName']);
        $this->assertSame('auto_on_upload', $b['trigger'], '图片工具默认上传后自动跑');
        $this->assertSame('preview', $b['confirm']);
        $this->assertSame(2, $b['toolVersion'], '含判断类出参（enum）→ 锁版本');
        $this->assertSame(['source' => 'self'], $b['inputs']['photo']);
        $this->assertArrayNotHasKey('hint', $b['inputs'], '选填入参没指定就不绑');
        $this->assertSame([
            ['paramKey' => 'device_name', 'targetFieldId' => 'fld_1', 'mode' => 'fill_empty'],
            ['paramKey' => 'model', 'targetFieldId' => 'fld_2', 'mode' => 'fill_empty'],
            ['paramKey' => 'made_date', 'targetFieldId' => 'fld_5', 'mode' => 'fill_empty'],
            ['paramKey' => 'device_type', 'targetFieldId' => 'fld_6', 'mode' => 'fill_empty'],
        ], $b['outputs']);

        $notes = array_column($result['notes'], 'message', 'code');
        $this->assertStringContainsString('新建：出厂日期、设备类别', $notes['modify.ai_tool_bound']);
        $this->assertStringContainsString('已锁定 v2', $notes['modify.ai_tool_bound']);
    }

    public function test_bind_creates_host_image_field_when_none_given_and_maps_optional_input(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_hz', 'toolId' => 3, 'hostFieldId' => null, 'hostLabel' => '现场照片', 'trigger' => 'button',
                'inputs' => ['hint' => 'fld_1'],
                'outputs' => [['paramKey' => 'device_name', 'targetFieldId' => null, 'mode' => 'overwrite']]],
        ]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $fields = $result['blueprint']->fields('f_hz');
        $this->assertCount(4, $fields);
        $host = $fields[2];
        $this->assertSame('image_upload', $host['type']);
        $this->assertSame('现场照片', $host['label']);
        $b = $host['specialSettings']['aiBindings'][0];
        $this->assertSame('button', $b['trigger']);
        $this->assertSame(['source' => 'field', 'fieldId' => 'fld_1'], $b['inputs']['hint']);
        $this->assertSame([['paramKey' => 'device_name', 'targetFieldId' => 'fld_4', 'mode' => 'overwrite']], $b['outputs']);
        $this->assertSame('设备名称', $fields[3]['label']);
    }

    /** 5174 实测：模型只报了 hostLabel「现场照片」而表单里已经有同名图片字段，还把出参按名字列出来 → 不能建重复字段 */
    public function test_bind_with_host_label_and_output_labels_reuses_existing_fields_instead_of_duplicating(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => null, 'hostLabel' => '铭牌照片',
                'outputs' => [
                    ['paramKey' => 'device_name', 'targetFieldId' => null, 'label' => '设备名称'],
                    ['paramKey' => 'model', 'targetFieldId' => null],
                    ['paramKey' => 'made_date', 'targetFieldId' => null, 'label' => '出厂日期'],
                ]],
        ]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $fields = $result['blueprint']->fields('f_dev');
        $this->assertCount(5, $fields, '承载字段复用 fld_3，设备名称 / 规格型号复用，只新建出厂日期');
        $this->assertSame(1, count(array_filter($fields, static fn (array $f): bool => $f['label'] === '铭牌照片')));
        $host = $this->fieldById($result['blueprint'], 'f_dev', 'fld_3');
        $b = $host['specialSettings']['aiBindings'][0];
        $this->assertSame([
            ['paramKey' => 'device_name', 'targetFieldId' => 'fld_1', 'mode' => 'fill_empty'],
            ['paramKey' => 'model', 'targetFieldId' => 'fld_2', 'mode' => 'fill_empty'],
            ['paramKey' => 'made_date', 'targetFieldId' => 'fld_5', 'mode' => 'fill_empty'],
        ], $b['outputs']);
        $notes = array_column($result['notes'], 'message', 'code');
        $this->assertStringContainsString('新建：出厂日期', $notes['modify.ai_tool_bound']);
        $this->assertStringNotContainsString('铭牌照片、', $notes['modify.ai_tool_bound']);
    }

    /** 图片工具、hostLabel 和已有图片字段名字对不上，但全表只有一个图片字段 → 用它，不另建 */
    public function test_bind_falls_back_to_sole_image_field_when_label_differs(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => null, 'hostLabel' => '设备照片', 'outputs' => [['paramKey' => 'model', 'targetFieldId' => 'fld_2']]],
        ]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertCount(4, $result['blueprint']->fields('f_dev'), '没有新建任何字段');
        $host = $this->fieldById($result['blueprint'], 'f_dev', 'fld_3');
        $this->assertSame(3, $host['specialSettings']['aiBindings'][0]['toolId']);
    }

    public function test_text_tool_binds_to_textarea_and_reuses_existing_select_for_enum(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_hz', 'toolId' => 4, 'hostFieldId' => 'fld_1'],
        ]);

        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $fields = $result['blueprint']->fields('f_hz');
        $this->assertCount(3, $fields, '风险等级复用已有下拉，只新建整改措施');
        $b = $fields[0]['specialSettings']['aiBindings'][0];
        $this->assertSame('button', $b['trigger'], '文本工具默认按钮触发');
        $this->assertSame('AI 填写', $b['label']);
        $this->assertSame('fld_2', $b['outputs'][0]['targetFieldId']);
        $this->assertSame('textarea', $fields[2]['type']);
    }

    public function test_rebinding_same_tool_on_same_host_replaces_instead_of_duplicating(): void
    {
        $first = $this->patcher()->apply($this->blueprint(), [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3']]);
        $second = $this->patcher()->apply($first['blueprint'], [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3', 'outputs' => [['paramKey' => 'model', 'targetFieldId' => 'fld_2']]],
        ]);
        $this->assertTrue($second['validation']->passed());
        $bindings = $this->fieldById($second['blueprint'], 'f_dev', 'fld_3')['specialSettings']['aiBindings'];
        $this->assertCount(1, $bindings);
        $this->assertCount(1, $bindings[0]['outputs']);
    }

    public function test_unbind_removes_binding_and_rejects_when_nothing_bound(): void
    {
        $bound = $this->patcher()->apply($this->blueprint(), [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3']]);
        $result = $this->patcher()->apply($bound['blueprint'], [['op' => 'unbind_ai_tool', 'formKey' => 'f_dev', 'fieldId' => 'fld_3', 'toolId' => 3]]);
        $this->assertTrue($result['validation']->passed());
        $this->assertArrayNotHasKey('aiBindings', $this->fieldById($result['blueprint'], 'f_dev', 'fld_3')['specialSettings']);

        $again = $this->patcher()->apply($result['blueprint'], [['op' => 'unbind_ai_tool', 'formKey' => 'f_dev', 'fieldId' => 'fld_3']]);
        $this->assertFalse($again['validation']->passed());
    }

    public function test_rejections_are_specific_and_retryable(): void
    {
        $cases = [
            '未知工具' => [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 99], '没有 toolId=99', 'toolId 只能取'],
            '承载字段类型不符' => [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_1'], '喂不了工具的主入参', 'hostFieldId 给 null'],
            '目标字段接不住' => [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3', 'outputs' => [['paramKey' => 'made_date', 'targetFieldId' => 'fld_3']]], '不能写回承载字段', ''],
            '出参不存在' => [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3, 'hostFieldId' => 'fld_3', 'outputs' => [['paramKey' => 'nope', 'targetFieldId' => null]]], '没有出参 nope', 'device_name'],
            '动态出参缺目标' => [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 5, 'hostFieldId' => 'fld_3'], 'outputs 不能为空', 'targetFieldId'],
            '不是表单' => [['op' => 'bind_ai_tool', 'formKey' => 'g_dev', 'toolId' => 3], '不是表单', ''],
        ];
        foreach ($cases as $name => [$op, $message, $hint]) {
            $result = $this->patcher()->apply($this->blueprint(), [$op]);
            $this->assertSame(0, $result['applied'], $name);
            $issue = $result['validation']->toArray()['issues'][0];
            $this->assertStringContainsString($message, $issue['message'], $name);
            if ($hint !== '') {
                $this->assertStringContainsString($hint, (string) ($issue['hint'] ?? ''), $name);
            }
        }
    }

    public function test_no_tools_means_clear_rejection(): void
    {
        $result = $this->patcher([])->apply($this->blueprint(), [['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 3]]);
        $this->assertSame(0, $result['applied']);
        $this->assertStringContainsString('现在不能往表单上挂 AI 小工具', $result['validation']->toArray()['issues'][0]['message']);
    }

    public function test_dynamic_tool_binds_listed_targets(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_dev', 'toolId' => 5, 'hostFieldId' => 'fld_3', 'outputs' => [['targetFieldId' => 'fld_1'], ['targetFieldId' => 'fld_2', 'paramKey' => 'model']]],
        ]);
        $this->assertTrue($result['validation']->passed(), json_encode($result['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $b = $this->fieldById($result['blueprint'], 'f_dev', 'fld_3')['specialSettings']['aiBindings'][0];
        $this->assertNull($b['toolVersion']);
        $this->assertSame([
            ['paramKey' => 'f1', 'targetFieldId' => 'fld_1', 'mode' => 'fill_empty'],
            ['paramKey' => 'model', 'targetFieldId' => 'fld_2', 'mode' => 'fill_empty'],
        ], $b['outputs']);
    }

    public function test_selection_scope_applies_to_bind(): void
    {
        $result = $this->patcher()->apply($this->blueprint(), [
            ['op' => 'bind_ai_tool', 'formKey' => 'f_hz', 'toolId' => 4, 'hostFieldId' => 'fld_1'],
        ], ['kind' => 'column', 'ids' => ['f_dev'], 'formKey' => 'f_dev']);
        $this->assertSame(0, $result['applied']);
        $this->assertStringContainsString('不在用户选中的范围内', $result['validation']->toArray()['issues'][0]['message']);
    }

    public function test_catalog_prompt_text_lists_params_and_judgement(): void
    {
        $text = ToolCatalog::promptText($this->tools());
        $this->assertStringContainsString('toolId=3「设备铭牌识别」', $text);
        $this->assertStringContainsString('photo（铭牌照片·多张图片·必填）', $text);
        $this->assertStringContainsString('device_type（设备类别·单选·判断类）', $text);
        $this->assertStringContainsString('dynamic', $text);
        $this->assertSame('', ToolCatalog::promptText([]));
    }
}
