<?php

namespace Tests\Unit;

use App\Models\DfNodeInputConfig;
use App\Services\Flow\InputFieldSelection;
use PHPUnit\Framework\TestCase;

final class InputFieldSelectionTest extends TestCase
{
    public function test_absent_key_stores_null_and_load_omits_the_field(): void
    {
        $stored = InputFieldSelection::forStorage(['datasetCode' => 'cube_2_1']);

        $this->assertNull($stored);
        $config = InputFieldSelection::applyToClientConfig($stored, [
            'datasetCode' => 'cube_2_1',
            'select_field_codes' => ['field_1'],
        ]);
        $this->assertArrayNotHasKey('select_field_codes', $config);
        $this->assertSame('cube_2_1', $config['datasetCode']);
    }

    public function test_explicit_null_is_unconfigured_not_an_empty_selection(): void
    {
        $this->assertNull(InputFieldSelection::forStorage(['select_field_codes' => null]));
        $this->assertNull(InputFieldSelection::forStorage(['selectFieldCodes' => null]));
    }

    public function test_explicit_empty_array_round_trips_twice(): void
    {
        $stored = InputFieldSelection::forStorage(['select_field_codes' => []]);

        $this->assertSame([], $stored);
        $once = InputFieldSelection::applyToClientConfig($stored, ['datasetCode' => 'cube_2_1']);
        $twice = InputFieldSelection::applyToClientConfig(
            InputFieldSelection::forStorage($once),
            $once,
        );
        $this->assertSame([], $once['select_field_codes']);
        $this->assertSame([], $twice['select_field_codes']);
        $this->assertSame('cube_2_1', $twice['datasetCode']);
    }

    public function test_camel_case_empty_array_is_also_explicit(): void
    {
        $this->assertSame([], InputFieldSelection::forStorage(['selectFieldCodes' => []]));
    }

    public function test_partial_and_full_selection_keep_the_same_codes(): void
    {
        $partial = ['field_1', 'field_3'];
        $all = ['field_1', 'field_2', 'field_3', 'field_4'];

        $this->assertSame($partial, InputFieldSelection::forStorage(['select_field_codes' => $partial]));
        $this->assertSame($all, InputFieldSelection::forStorage(['select_field_codes' => $all]));

        $loaded = InputFieldSelection::applyToClientConfig($partial, []);
        $this->assertSame($partial, $loaded['select_field_codes']);
    }

    public function test_array_cast_keeps_sql_null_distinct_from_json_empty_array(): void
    {
        $model = new DfNodeInputConfig;

        $this->assertNull($model->fromJson(null));
        $this->assertSame([], $model->fromJson('[]'));

        $model->select_fields_json = null;
        $this->assertNull($model->getAttributes()['select_fields_json']);

        $model->select_fields_json = [];
        $this->assertSame('[]', $model->getAttributes()['select_fields_json']);

        $model->select_fields_json = ['field_2'];
        $this->assertSame('["field_2"]', $model->getAttributes()['select_fields_json']);
    }
}
