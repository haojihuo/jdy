<?php

namespace Tests\Unit;

use App\Domain\Forms\FormReadonlyValueGuard;
use PHPUnit\Framework\TestCase;

class FormReadonlyValueGuardTest extends TestCase
{
    private FormReadonlyValueGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = new FormReadonlyValueGuard;
    }

    public function test_strips_readonly_root_field_and_keeps_editable_ones(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'amount', 'type' => 'number', 'readonly' => true],
            ['id' => 'f2', 'code' => 'title', 'type' => 'text', 'readonly' => false],
        ];

        [$root, $subforms] = $this->guard->strip($schema, ['amount' => 999, 'title' => 'ok'], null);

        $this->assertSame(['title' => 'ok'], $root);
        $this->assertNull($subforms);
    }

    public function test_strips_by_id_and_name_when_code_is_used_differently(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => '', 'name' => 'legacy_name', 'type' => 'text', 'readonly' => true],
        ];

        [$root] = $this->guard->strip($schema, ['legacy_name' => 'x', 'f1' => 'y', 'other' => 'z'], null);

        $this->assertSame(['other' => 'z'], $root);
    }

    public function test_fields_inside_readonly_tabs_are_stripped(): void
    {
        $schema = [
            ['id' => 'tabs1', 'code' => 'tabs1', 'type' => 'tabs', 'readonly' => true],
            ['id' => 'f1', 'code' => 'inner', 'type' => 'text', 'readonly' => false, 'parentId' => 'tabs1'],
            ['id' => 'f2', 'code' => 'outer', 'type' => 'text', 'readonly' => false],
        ];

        [$root] = $this->guard->strip($schema, ['inner' => 'hack', 'outer' => 'ok'], null);

        $this->assertSame(['outer' => 'ok'], $root);
    }

    public function test_readonly_subform_submission_is_dropped(): void
    {
        $schema = [
            ['id' => 'sf1', 'code' => 'lines', 'type' => 'subform', 'readonly' => true],
            ['id' => 'c1', 'code' => 'qty', 'type' => 'number', 'parentId' => 'sf1'],
            ['id' => 'sf2', 'code' => 'items', 'type' => 'subform', 'readonly' => false],
        ];

        [, $subforms] = $this->guard->strip($schema, [], [
            'sf1' => [['qty' => 1]],
            'sf2' => [['name' => 'a']],
        ]);

        $this->assertSame(['sf2' => [['name' => 'a']]], $subforms);
    }

    public function test_readonly_subform_column_values_are_kept(): void
    {
        $schema = [
            ['id' => 'sf1', 'code' => 'lines', 'type' => 'subform', 'readonly' => false],
            ['id' => 'c1', 'code' => 'qty', 'type' => 'number', 'readonly' => true, 'parentId' => 'sf1'],
        ];
        $rows = ['sf1' => [['qty' => 3]]];

        [$root, $subforms] = $this->guard->strip($schema, ['qty' => 5], $rows);

        $this->assertSame(['qty' => 5], $root);
        $this->assertSame($rows, $subforms);
    }

    public function test_create_keeps_readonly_field_with_dynamic_default(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'applicant', 'type' => 'member_picker', 'readonly' => true,
                'specialSettings' => ['defaultCurrentAccount' => true]],
            ['id' => 'f2', 'code' => 'applied_at', 'type' => 'date_time', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultCurrentTime' => true]],
            ['id' => 'f3', 'code' => 'region', 'type' => 'input_text', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'linkage', 'defaultLinkage' => [
                    'sourceSystemId' => 1, 'sourceColumnId' => 2, 'sourceFieldId' => 'x',
                ]]],
            ['id' => 'f4', 'code' => 'locked', 'type' => 'input_text', 'readonly' => true],
        ];
        $values = [
            'applicant' => ['id' => 7, 'name' => '张三'],
            'applied_at' => '2026-10-21 10:00',
            'region' => '华东',
            'locked' => 'hack',
        ];

        [$root] = $this->guard->stripForCreate($schema, $values, []);

        unset($values['locked']);
        $this->assertSame($values, $root);
    }

    public function test_create_resets_tampered_static_default_and_keeps_matching_one(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'status', 'type' => 'input_text', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '待处理']],
            ['id' => 'f2', 'code' => 'qty', 'type' => 'number', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '10']],
            ['id' => 'f3', 'code' => 'tags', 'type' => 'checkbox', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => 'a,b']],
        ];

        [$root] = $this->guard->stripForCreate($schema, ['status' => '已完成', 'qty' => 10, 'tags' => ['a']], []);

        $this->assertSame(['status' => '待处理', 'qty' => 10, 'tags' => ['a', 'b']], $root);
    }

    public function test_create_does_not_fill_a_static_default_that_was_not_submitted(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'status', 'type' => 'input_text', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '待处理']],
        ];

        [$root] = $this->guard->stripForCreate($schema, ['other' => 1], []);

        $this->assertSame(['other' => 1], $root);
    }

    public function test_default_needs_the_same_activation_as_the_runtime(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'leftover', 'type' => 'input_text', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'none', 'defaultValue' => '残留']],
            ['id' => 'f3', 'code' => 'calc', 'type' => 'number', 'readonly' => true,
                'specialSettings' => ['defaultFormulaText' => '[a]+1']],
        ];

        [$root] = $this->guard->stripForCreate($schema, ['leftover' => 'x', 'calc' => 3], []);

        $this->assertSame(['calc' => 3], $root);
    }

    public function test_formula_fields_are_kept_on_create_and_update(): void
    {
        $schema = [
            ['id' => 'tabs1', 'code' => 'tabs1', 'type' => 'tabs', 'readonly' => true],
            ['id' => 'f1', 'code' => 'total', 'type' => 'number', 'readonly' => true,
                'specialSettings' => ['formulaText' => '[a]+1']],
            ['id' => 'f2', 'code' => 'inner_total', 'type' => 'number', 'parentId' => 'tabs1',
                'specialSettings' => ['formulaText' => '[a]*2']],
            ['id' => 'f3', 'code' => 'locked', 'type' => 'input_text', 'readonly' => true],
        ];
        $values = ['total' => 2, 'inner_total' => 4, 'locked' => 'hack'];

        [$created] = $this->guard->stripForCreate($schema, $values, []);
        [$updated] = $this->guard->strip($schema, $values, null);

        $this->assertSame(['total' => 2, 'inner_total' => 4], $created);
        $this->assertSame(['total' => 2, 'inner_total' => 4], $updated);
    }

    public function test_readonly_subform_with_leftover_formula_text_is_still_dropped(): void
    {
        $schema = [
            ['id' => 'sf1', 'code' => 'lines', 'type' => 'subform', 'readonly' => true,
                'specialSettings' => ['formulaText' => '[a]']],
        ];

        [, $subforms] = $this->guard->strip($schema, [], ['sf1' => [['qty' => 1]]]);

        $this->assertSame([], $subforms);
    }

    public function test_update_still_strips_readonly_fields_with_defaults(): void
    {
        $schema = [
            ['id' => 'f1', 'code' => 'status', 'type' => 'input_text', 'readonly' => true,
                'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '待处理']],
        ];

        [$root] = $this->guard->strip($schema, ['status' => '待处理', 'note' => 'x'], null);

        $this->assertSame(['note' => 'x'], $root);
    }

    public function test_empty_schema_or_null_values_pass_through(): void
    {
        $this->assertSame([['a' => 1], null], $this->guard->strip([], ['a' => 1], null));

        $schema = [['id' => 'f1', 'code' => 'a', 'type' => 'text', 'readonly' => true]];
        $this->assertSame([null, null], $this->guard->strip($schema, null, null));
    }

    public function test_create_filters_retired_and_missing_option_defaults(): void
    {
        foreach (['checkbox', 'multi_select', 'select', 'radio'] as $type) {
            $multi = in_array($type, ['checkbox', 'multi_select'], true);
            $field = ['id' => 'field_8', 'type' => $type, 'readonly' => true,
                'specialSettings' => [
                    'defaultMode' => 'custom',
                    'defaultValue' => $multi ? ['old', 'missing', 'active'] : 'old',
                    'options' => [['value' => 'old', 'label' => 'Old'], ['value' => 'active', 'label' => 'Active']],
                    'retiredOptionValues' => ['old'],
                ]];
            foreach ([null, [], 'tampered'] as $submitted) {
                [$root] = $this->guard->stripForCreate([$field], ['field_8' => $submitted], []);
                $this->assertSame($multi ? ['active'] : null, $root['field_8']);
            }
            [$root] = $this->guard->stripForCreate([$field], [], []);
            $this->assertSame([], $root);

            $field['specialSettings']['options'] = [];
            [$root] = $this->guard->stripForCreate([$field], ['field_8' => []], []);
            $this->assertSame($multi ? [] : null, $root['field_8']);

            $field['specialSettings']['defaultValue'] = $multi ? ['active'] : 'active';
            $field['specialSettings']['options'] = [['value' => 'active', 'label' => 'Renamed']];
            [$root] = $this->guard->stripForCreate([$field], ['field_8' => null], []);
            $this->assertSame($multi ? ['active'] : 'active', $root['field_8']);
        }
    }

    public function test_option_filter_does_not_change_edit_or_editable_values(): void
    {
        $field = ['id' => 'field_8', 'type' => 'checkbox', 'readonly' => false,
            'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => ['old'],
                'options' => [['value' => 'active']], 'retiredOptionValues' => ['old']]];
        $values = ['field_8' => ['old']];
        $this->assertSame($values, $this->guard->stripForCreate([$field], $values, [])[0]);
        $this->assertSame($values, $this->guard->strip([$field], $values, [])[0]);
        $field['readonly'] = true;
        $this->assertSame([], $this->guard->strip([$field], $values, [])[0]);

        unset($field['specialSettings']['options']);
        $this->assertSame(['field_8' => []], $this->guard->stripForCreate([$field], $values, [])[0]);
    }
}
