<?php

namespace Tests\Unit;

use App\Services\DataFactory\Cube\CubeCatalogFieldPlan;
use PHPUnit\Framework\TestCase;

class CubeCatalogFieldPlanTest extends TestCase
{
    public function test_adds_only_the_new_main_field(): void
    {
        $stored = $this->storedMain();
        $layout = $this->layoutFor($stored);
        $live = array_merge($this->liveMain(), [
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ]);

        $plan = CubeCatalogFieldPlan::decide('cube_menu', $stored, null, $live, null, $layout);

        $this->assertSame(['field_7'], array_column($plan['inserts'], 'field_code'));
        $this->assertSame(4, $plan['inserts'][0]['sort_no']);
        $this->assertSame('main', $plan['inserts'][0]['table_type']);
        $this->assertSame('field_7', $plan['preview_layout']['column_keys'][4]);
        $this->assertSame('H24-D37', $plan['preview_layout']['column_display_names']['field_7']);
        $this->assertSame('main', $plan['preview_layout']['table_types']['field_7']);
        $this->assertContains('field_7', $plan['preview_layout']['main_fields']);
        $this->assertSame('H24-D37', $plan['preview_layout']['header_rows'][0][4]);
        $this->assertNotContains('select_fields_json', array_keys($plan));
    }

    public function test_seen_but_unselected_field_is_not_inserted_again(): void
    {
        $stored = $this->storedMain();
        $live = array_merge($this->liveMain(), [
            $this->live('field_5', 'Skipped', 'string', 'main'),
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ]);
        $seen = ['field_1', 'field_2', 'field_3', 'field_4', 'field_5'];

        $plan = CubeCatalogFieldPlan::decide('cube_menu', $stored, $seen, $live, null, $this->layoutFor($stored));

        $this->assertSame(['field_7'], array_column($plan['inserts'], 'field_code'));
        $this->assertContains('field_5', $plan['catalog_seen_codes']);
        $this->assertContains('field_7', $plan['catalog_seen_codes']);
    }

    public function test_other_subform_field_stays_out_of_this_source(): void
    {
        $stored = $this->storedMain();
        $live = array_merge($this->liveMain(), [
            $this->live('field_7', 'H24-D37', 'string', 'main'),
            $this->live('field_9', 'Other', 'string', 'sub', 'sub_b'),
            $this->live('field_8', 'Bound', 'string', 'sub', 'sub_a'),
        ]);

        $plan = CubeCatalogFieldPlan::decide('cube_menu', $stored, null, $live, 'sub_a', $this->layoutFor($stored));

        $codes = array_column($plan['inserts'], 'field_code');
        $this->assertSame(['field_7', 'field_8'], $codes);
        $this->assertNotContains('field_9', $codes);
        $this->assertSame('sub', $plan['inserts'][1]['table_type']);
        $this->assertContains('field_8', $plan['preview_layout']['sub_fields']);
        $this->assertNotContains('field_9', $plan['preview_layout']['sub_fields']);
    }

    public function test_missing_live_field_is_not_removed(): void
    {
        $stored = $this->storedMain();
        $live = [
            $this->live('field_1', 'A', 'string', 'main'),
            $this->live('field_2', 'B', 'string', 'main'),
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ];

        $plan = CubeCatalogFieldPlan::decide('cube_menu', $stored, null, $live, null, $this->layoutFor($stored));

        $this->assertSame(['field_7'], array_column($plan['inserts'], 'field_code'));
        $this->assertSame(['field_1', 'field_2', 'field_3', 'field_4'], array_slice($plan['preview_layout']['column_keys'], 0, 4));
        $this->assertSame('main', $plan['preview_layout']['table_types']['field_3']);
        $this->assertSame([0, 1, 2, 3], array_column($stored, 'sort_no'));
    }

    public function test_repeating_the_plan_does_not_duplicate_fields_or_columns(): void
    {
        $stored = $this->storedMain();
        $layout = $this->layoutFor($stored);
        $live = array_merge($this->liveMain(), [
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ]);

        $first = CubeCatalogFieldPlan::decide('cube_menu', $stored, null, $live, null, $layout);
        $storedAgain = $stored;
        foreach ($first['inserts'] as $row) {
            $storedAgain[] = [
                'field_code' => $row['field_code'],
                'sort_no' => $row['sort_no'],
                'table_type' => $row['table_type'],
            ];
        }
        $second = CubeCatalogFieldPlan::decide(
            'cube_menu',
            $storedAgain,
            $first['catalog_seen_codes'],
            $live,
            null,
            $first['preview_layout'],
        );

        $this->assertSame([], $second['inserts']);
        $this->assertSame($first['catalog_seen_codes'], $second['catalog_seen_codes']);
        $this->assertSame($first['preview_layout']['column_keys'], $second['preview_layout']['column_keys']);
        $this->assertSame($first['preview_layout']['header_rows'], $second['preview_layout']['header_rows']);
    }

    public function test_legacy_source_treats_existing_codes_as_seen_and_initializes_the_set_once(): void
    {
        $stored = $this->storedMain();
        $live = array_merge($this->liveMain(), [
            $this->live('field_5', 'Skipped', 'string', 'main'),
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ]);

        $first = CubeCatalogFieldPlan::decide('cube_menu', $stored, null, $live, null, $this->layoutFor($stored));

        $this->assertTrue($first['legacy']);
        $this->assertSame(['field_5', 'field_7'], array_column($first['inserts'], 'field_code'));
        $this->assertSame(
            ['field_1', 'field_2', 'field_3', 'field_4', 'field_5', 'field_7'],
            $first['catalog_seen_codes'],
        );

        $storedAgain = $stored;
        foreach ($first['inserts'] as $row) {
            $storedAgain[] = ['field_code' => $row['field_code'], 'sort_no' => $row['sort_no']];
        }
        $second = CubeCatalogFieldPlan::decide(
            'cube_menu',
            $storedAgain,
            $first['catalog_seen_codes'],
            $live,
            null,
            $first['preview_layout'],
        );

        $this->assertFalse($second['legacy']);
        $this->assertSame([], $second['inserts']);
        $this->assertSame($first['catalog_seen_codes'], $second['catalog_seen_codes']);
    }

    public function test_new_field_keeps_existing_order_and_table_marks(): void
    {
        $stored = [
            ['field_code' => 'field_1', 'sort_no' => 10, 'table_type' => 'main'],
            ['field_code' => 'field_4', 'sort_no' => 30, 'table_type' => 'main'],
        ];
        $layout = [
            'column_keys' => ['field_1', 'field_4'],
            'column_display_names' => ['field_1' => 'A', 'field_4' => 'D'],
            'main_fields' => ['field_1', 'field_4'],
            'sub_fields' => [],
            'table_types' => ['field_1' => 'main', 'field_4' => 'main'],
            'header_rows' => [['A', 'D']],
            'expanded' => false,
        ];
        $live = [
            $this->live('field_1', 'Renamed', 'string', 'main'),
            $this->live('field_4', 'D', 'string', 'main'),
            $this->live('field_7', 'H24-D37', 'string', 'main'),
        ];

        $plan = CubeCatalogFieldPlan::decide('cube_menu', $stored, ['field_1', 'field_4'], $live, null, $layout);

        $this->assertSame(31, $plan['inserts'][0]['sort_no']);
        $this->assertSame(['field_1', 'field_4', 'field_7'], $plan['preview_layout']['column_keys']);
        $this->assertSame('main', $plan['preview_layout']['table_types']['field_1']);
        $this->assertSame('A', $plan['preview_layout']['column_display_names']['field_1']);
        $this->assertFalse($plan['preview_layout']['expanded']);
        $this->assertSame(10, $stored[0]['sort_no']);
        $this->assertSame(30, $stored[1]['sort_no']);
    }

    public function test_non_cube_source_inserts_nothing(): void
    {
        $stored = $this->storedMain();
        $plan = CubeCatalogFieldPlan::decide(
            'mysql',
            $stored,
            null,
            [$this->live('field_7', 'H24-D37', 'string', 'main')],
            null,
            $this->layoutFor($stored),
        );

        $this->assertFalse($plan['applies']);
        $this->assertSame([], $plan['inserts']);
        $this->assertNull($plan['catalog_seen_codes']);
    }

    public function test_registration_seen_codes_include_unchecked_fields_of_the_bound_scope(): void
    {
        $available = array_merge($this->liveMain(), [
            $this->live('field_5', 'Skipped', 'string', 'main'),
            $this->live('field_9', 'Other', 'string', 'sub', 'sub_b'),
        ]);

        $this->assertSame(
            ['field_1', 'field_2', 'field_3', 'field_4', 'field_5'],
            CubeCatalogFieldPlan::registrationSeenCodes($available, null),
        );
    }

    public function test_fields_and_preview_sync_before_reading_the_catalog(): void
    {
        $root = dirname(__DIR__, 2);
        $fields = file_get_contents($root.'/app/Http/Controllers/DataSourceController.php');
        $preview = file_get_contents($root.'/app/Services/Flow/DataSourcePreviewReader.php');
        $this->assertIsString($fields);
        $this->assertIsString($preview);

        $fieldsCall = strpos($fields, 'syncCatalog(');
        $fieldsQuery = strpos($fields, 'DfDataSourceField::query');
        $previewCall = strpos($preview, 'syncCatalog(');
        $previewQuery = strpos($preview, 'DfDataSourceField::query');
        $this->assertNotFalse($fieldsCall);
        $this->assertNotFalse($fieldsQuery);
        $this->assertNotFalse($previewCall);
        $this->assertNotFalse($previewQuery);
        $this->assertLessThan($fieldsQuery, $fieldsCall);
        $this->assertLessThan($previewQuery, $previewCall);
    }

    /**
     * @return list<array{field_code: string, sort_no: int, table_type: string}>
     */
    private function storedMain(): array
    {
        $rows = [];
        foreach (['field_1', 'field_2', 'field_3', 'field_4'] as $i => $code) {
            $rows[] = ['field_code' => $code, 'sort_no' => $i, 'table_type' => 'main'];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function liveMain(): array
    {
        return [
            $this->live('field_1', 'A', 'string', 'main'),
            $this->live('field_2', 'B', 'string', 'main'),
            $this->live('field_3', 'C', 'number', 'main'),
            $this->live('field_4', 'D', 'date', 'main'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function live(string $code, string $name, string $type, string $table, ?string $subformId = null): array
    {
        return [
            'field_code' => $code,
            'field_name' => $name,
            'field_type' => $type,
            'table_type' => $table,
            'subform_id' => $subformId,
        ];
    }

    /**
     * @param  list<array{field_code: string, sort_no: int, table_type: string}>  $stored
     * @return array<string, mixed>
     */
    private function layoutFor(array $stored): array
    {
        $keys = array_column($stored, 'field_code');
        $names = [];
        $types = [];
        foreach ($keys as $key) {
            $names[$key] = $key;
            $types[$key] = 'main';
        }

        return [
            'column_keys' => $keys,
            'column_display_names' => $names,
            'main_fields' => $keys,
            'sub_fields' => [],
            'table_types' => $types,
            'header_rows' => [$keys],
            'expanded' => false,
        ];
    }
}
