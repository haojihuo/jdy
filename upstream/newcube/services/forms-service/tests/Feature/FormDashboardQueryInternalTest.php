<?php

namespace Tests\Feature;

use App\Domain\Forms\FormDashboardQueryService;
use ReflectionMethod;
use Tests\TestCase;

class FormDashboardQueryInternalTest extends TestCase
{
    public function test_field_distinct_requires_definition_id(): void
    {
        $response = $this->postJson('/api/v1/internal/forms/dashboard-query/field-distinct', [
            'field_ids' => ['name'],
        ], [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);
    }

    public function test_table_page_requires_field_ids_or_subform_specs(): void
    {
        $response = $this->postJson('/api/v1/internal/forms/dashboard-query/table', [
            'definition_id' => 1,
        ], [
            'X-Company-Id' => '1',
        ]);

        $response->assertStatus(422);
    }

    public function test_field_distinct_accepts_subform_specs_payload(): void
    {
        // tenant/mongo 未就绪时会 503；此处只校验带 subform_specs 的请求体可通过校验层
        config(['tenant.enabled' => false]);

        $response = $this->postJson('/api/v1/internal/forms/dashboard-query/field-distinct', [
            'definition_id' => 1,
            'field_ids' => ['scores.chinese', 'class_name'],
            'subform_specs' => [
                [
                    'container_code' => 'scores',
                    'container_field_id' => 'sf_scores',
                    'value_keys' => ['chinese'],
                ],
            ],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
        ]);

        // disabled tenant → 503；若将来开启 tenant 而无 mongo，也非 422
        $this->assertNotEquals(422, $response->status());
    }

    public function test_table_page_accepts_dotted_filters_in_request_body(): void
    {
        config(['tenant.enabled' => false]);

        $response = $this->postJson('/api/v1/internal/forms/dashboard-query/table', [
            'definition_id' => 1,
            'field_ids' => ['class_name'],
            'filters' => [
                ['fieldId' => 'scores.chinese', 'operator' => 'gte', 'value' => [60]],
                ['fieldId' => 'class_name', 'operator' => 'eq', 'value' => ['1班']],
            ],
            'subform_specs' => [
                [
                    'container_code' => 'scores',
                    'container_field_id' => 'sf_scores',
                    'value_keys' => ['chinese', 'math'],
                ],
            ],
        ], [
            'X-Company-Id' => '1',
            'X-System-Id' => '3',
        ]);

        $this->assertNotEquals(422, $response->status());
    }

    public function test_aggregate_decimal_strips_binary_tails_without_forcing_two_places(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $method = new ReflectionMethod($service, 'asAggregateNumber');

        $fullSum = 1000 + 2600.5 + 1000 + 0.1 + 0.2;
        $fullAvg = $fullSum / 5;
        $filteredSum = 0.1 + 0.2;
        $filteredAvg = $filteredSum / 2;

        $this->assertSame('4600.8', json_encode($method->invoke($service, $fullSum, 'sum')));
        $this->assertSame('920.16', json_encode($method->invoke($service, $fullAvg, 'avg')));
        $this->assertSame('0.3', json_encode($method->invoke($service, $filteredSum, 'sum')));
        $this->assertSame('0.15', json_encode($method->invoke($service, $filteredAvg, 'avg')));
        $this->assertSame(0, $method->invoke($service, 0.0, 'sum'));
        $this->assertSame('0', json_encode($method->invoke($service, null, 'avg')));
        $this->assertSame('-1.25', json_encode($method->invoke($service, -1.25, 'sum')));
        $this->assertSame('1.23456789', json_encode($method->invoke($service, 1.234567891234, 'sum')));
        $this->assertSame(9007199254740991, $method->invoke($service, 9007199254740991, 'sum'));
        $this->assertSame(3, $method->invoke($service, 3, 'count'));

        if (class_exists(\MongoDB\BSON\Decimal128::class)) {
            $decimal = new \MongoDB\BSON\Decimal128('0.30000000000000004');
            $this->assertSame('0.3', json_encode($method->invoke($service, $decimal, 'sum')));
        }
    }

    public function test_sum_total_keeps_null_for_empty_fields_and_zero_for_real_zero(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $total = new ReflectionMethod($service, 'resolveMetricTotal');

        $this->assertNull($total->invoke($service, ['m0' => 0, 'n0' => 0], 'sum', 0));
        $this->assertNull($total->invoke($service, ['m0' => 0, 'n0' => 0], 'sum', 0));
        $this->assertSame(0, $total->invoke($service, ['m0' => 0, 'n0' => 1], 'sum', 0));
        $this->assertSame(0, $total->invoke($service, ['m0' => 0, 'n0' => 2], 'sum', 0));
        $this->assertSame(8, $total->invoke($service, ['m0' => 8, 'n0' => 2], 'sum', 0));
        $this->assertSame(0, $total->invoke($service, [], 'sum', 0));
        $this->assertSame(1, $total->invoke($service, ['m1' => 1], 'count', 1));
        $this->assertSame(0, $total->invoke($service, [], 'count', 0));
        $this->assertSame(0, $total->invoke($service, ['m0' => null], 'avg', 0));
    }

    public function test_empty_amount_opportunity_keeps_count_and_null_sums(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $total = new ReflectionMethod($service, 'resolveMetricTotal');
        $row = [
            'm0' => 0,
            'n0' => 0,
            'm1' => 0,
            'n1' => 0,
            'm2' => 1,
        ];

        $this->assertNull($total->invoke($service, $row, 'sum', 0));
        $this->assertNull($total->invoke($service, $row, 'sum', 1));
        $this->assertSame(1, $total->invoke($service, $row, 'count', 2));
    }

    public function test_mixed_metrics_keep_main_and_subform_grains_separate(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $partition = new ReflectionMethod($service, 'partitionAggregateGrains');
        $specs = [
            $this->subformSpec('items', 'sf-items'),
            $this->subformSpec('fees', 'sf-fees'),
        ];
        $dimensions = [$this->dimension('supplier')];
        $mixed = $partition->invoke($service, $dimensions, [
            $this->metric('amount', 'sum'),
            $this->metric('items.score', 'sum'),
            $this->metric('fees.cost', 'sum'),
        ], $specs);

        $this->assertNull($mixed[0]['expand']);
        $this->assertFalse($mixed[0]['once']);
        $this->assertSame([0], $mixed[0]['indexes']);
        $this->assertSame('items', $mixed[1]['expand']['container_code']);
        $this->assertSame('sf-items', $mixed[1]['expand']['container_field_id']);
        $this->assertSame([1], $mixed[1]['indexes']);
        $this->assertSame('fees', $mixed[2]['expand']['container_code']);
        $this->assertSame([2], $mixed[2]['indexes']);

        $mainOnly = $partition->invoke($service, $dimensions, [$this->metric('amount', 'sum')], $specs);
        $this->assertCount(1, $mainOnly);
        $this->assertNull($mainOnly[0]['expand']);

        $subOnly = $partition->invoke($service, $dimensions, [$this->metric('items.score', 'sum')], $specs);
        $this->assertCount(1, $subOnly);
        $this->assertSame('items', $subOnly[0]['expand']['container_code']);

        $bySubformDimension = $partition->invoke(
            $service,
            [$this->dimension('items.subject')],
            [$this->metric('amount', 'sum')],
            $specs
        );
        $this->assertTrue($bySubformDimension[0]['once']);
        $this->assertSame('items', $bySubformDimension[0]['expand']['container_code']);

        $crossed = $partition->invoke(
            $service,
            [$this->dimension('items.subject'), $this->dimension('fees.name')],
            [$this->metric('amount', 'sum')],
            $specs
        );
        $this->assertNull($crossed[0]['expand']);
        $this->assertFalse($crossed[0]['once']);
    }

    public function test_mixed_metric_rows_merge_by_dimension_key_without_repeating_main_sum(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $merge = new ReflectionMethod($service, 'mergeAggregateGrainRows');
        $sort = new ReflectionMethod($service, 'sortAndLimitAggregateRows');
        $metrics = [
            $this->metric('amount', 'sum'),
            $this->metric('items.score', 'sum'),
        ];
        $rows = $merge->invoke($service, [
            ['indexes' => [0], 'rows' => [
                $this->aggregateRow('主子表求和测试', ['主子表求和测试'], [280]),
                $this->aggregateRow('无子行', ['无子行'], [80]),
                $this->aggregateRow('PO-A', ['PO-A'], [120]),
                $this->aggregateRow('PO-B', ['PO-B'], [120]),
            ]],
            ['indexes' => [1], 'rows' => [
                $this->aggregateRow('主子表求和测试', ['主子表求和测试'], [120]),
                $this->aggregateRow('同名', ['供应商', '甲'], [60]),
            ]],
        ], $metrics);

        $this->assertSame([280, 120], $rows[0]['values']);
        $this->assertSame([80, 0], $rows[1]['values']);
        $this->assertSame([120, 0], $rows[2]['values']);
        $this->assertSame([120, 0], $rows[3]['values']);
        $this->assertSame([0, 60], $rows[4]['values']);

        $sameLabel = $merge->invoke($service, [
            ['indexes' => [0], 'rows' => [
                $this->aggregateRow('A / 一', ['A', '一'], [120]),
            ]],
            ['indexes' => [1], 'rows' => [
                $this->aggregateRow('A / 一', ['A', '二'], [60]),
            ]],
        ], $metrics);
        $this->assertCount(2, $sameLabel);
        $this->assertSame([120, 0], $sameLabel[0]['values']);
        $this->assertSame([0, 60], $sameLabel[1]['values']);

        $purchase = $merge->invoke($service, [
            ['indexes' => [0], 'rows' => [
                $this->aggregateRow('PO01', ['PO01'], [120]),
            ]],
            ['indexes' => [1], 'rows' => [
                $this->aggregateRow('PO01', ['PO01'], [120]),
            ]],
        ], $metrics);
        $this->assertSame([120, 120], $purchase[0]['values']);

        $limited = $sort->invoke($service, $rows, 'metric_desc', 1);
        $this->assertCount(1, $limited);
        $this->assertSame('主子表求和测试', $limited[0]['label']);
        $this->assertSame([280, 120], $limited[0]['values']);

        $withNull = $merge->invoke($service, [
            ['indexes' => [0], 'rows' => [
                $this->aggregateRow('空金额', ['空金额'], [null]),
            ]],
            ['indexes' => [1], 'rows' => [
                $this->aggregateRow('空金额', ['空金额'], [0]),
            ]],
        ], [
            $this->metric('amount', 'sum'),
            $this->metric('items.score', 'sum'),
        ]);
        $this->assertNull($withNull[0]['values'][0]);
        $this->assertSame(0, $withNull[0]['values'][1]);
    }

    public function test_empty_sum_total_stays_null_for_single_and_mixed_metrics(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $totalsOf = new ReflectionMethod($service, 'totalsByMetricField');
        $pack = new ReflectionMethod($service, 'packAggregateResult');
        $comparison = [
            'mode' => 'none',
            'time_field' => '',
            'granularity' => 'year_month',
            'display' => 'series',
        ];
        $single = [$this->metric('amount', 'sum')];
        $singleTotals = $totalsOf->invoke($service, $single, [null]);
        $this->assertNull($singleTotals['amount']);
        $this->assertSame(['amount' => 0], $totalsOf->invoke($service, $single, [0]));
        $singlePacked = $pack->invoke($service, [
            $this->aggregateRow('空金额', ['空金额'], [null]),
        ], $single, $singleTotals, $comparison);
        $this->assertNull($singlePacked['series'][0]['values'][0]);
        $this->assertNull($singlePacked['totals']['amount']);

        $mixed = [$this->metric('amount', 'sum'), $this->metric('items.score', 'sum')];
        $mixedTotals = $totalsOf->invoke($service, $mixed, [null, 0]);
        $this->assertNull($mixedTotals['amount']);
        $this->assertSame(0, $mixedTotals['items.score']);
        $this->assertSame(0, $totalsOf->invoke($service, $mixed, [null])['items.score']);
        $mixedPacked = $pack->invoke($service, [
            $this->aggregateRow('空金额', ['空金额'], [null, 0]),
        ], $mixed, $mixedTotals, $comparison);
        $this->assertNull($mixedPacked['series'][0]['values'][0]);
        $this->assertSame(0, $mixedPacked['series'][1]['values'][0]);
        $this->assertNull($mixedPacked['totals']['amount']);
        $this->assertSame(0, $mixedPacked['totals']['items.score']);
    }

    public function test_mixed_metric_topn_allows_more_than_unordered_category_cap(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $bounds = new ReflectionMethod($service, 'aggregateGroupFetchBounds');
        $sort = new ReflectionMethod($service, 'sortAndLimitAggregateRows');
        $cap = 2000 * 2;

        $deferred = $bounds->invoke($service, 0, false, true);
        $this->assertNull($deferred['mongoLimit']);
        $this->assertNull($deferred['rejectAbove']);
        $unordered = $bounds->invoke($service, 0, false, false);
        $this->assertSame($cap + 1, $unordered['mongoLimit']);
        $this->assertSame($cap, $unordered['rejectAbove']);
        $directTop = $bounds->invoke($service, 5, false, false);
        $this->assertSame(5, $directTop['mongoLimit']);
        $this->assertNull($directTop['rejectAbove']);

        $rows = [];
        for ($index = 0; $index < 5000; $index++) {
            $rows[] = $this->aggregateRow('分类'.$index, ['分类'.$index], [$index, $index]);
        }
        $limited = $sort->invoke($service, $rows, 'metric_desc', 5);
        $this->assertCount(5, $limited);
        $this->assertSame(
            [4999, 4998, 4997, 4996, 4995],
            array_map(static fn (array $row): int => $row['values'][0], $limited)
        );

        $totalsOf = new ReflectionMethod($service, 'totalsByMetricField');
        $totals = $totalsOf->invoke($service, [
            $this->metric('amount', 'sum'),
            $this->metric('items.score', 'sum'),
        ], [490, 120]);
        $this->assertSame(490, $totals['amount']);
        $this->assertSame(120, $totals['items.score']);
        $this->assertNotSame(490, array_sum(array_map(
            static fn (array $row): int => $row['values'][0],
            $limited
        )));
    }

    /**
     * @return array{container_code: string, container_field_id: string, value_keys: list<string>}
     */
    private function subformSpec(string $code, string $fieldId): array
    {
        return [
            'container_code' => $code,
            'container_field_id' => $fieldId,
            'value_keys' => ['score'],
        ];
    }

    /**
     * @return array{fieldId: string, dateGranularity: string, dateFormat: string}
     */
    private function dimension(string $fieldId): array
    {
        return ['fieldId' => $fieldId, 'dateGranularity' => '', 'dateFormat' => ''];
    }

    /**
     * @return array{fieldId: string, aggregation: string, name: string}
     */
    private function metric(string $fieldId, string $aggregation): array
    {
        return ['fieldId' => $fieldId, 'aggregation' => $aggregation, 'name' => $fieldId];
    }

    /**
     * @param  list<mixed>  $parts
     * @param  list<float|int|null>  $values
     * @return array{label: string, base: string, period_key: string, parts: list<mixed>, values: list<float|int|null>}
     */
    private function aggregateRow(string $label, array $parts, array $values): array
    {
        return [
            'label' => $label,
            'base' => '',
            'period_key' => '',
            'parts' => $parts,
            'values' => $values,
        ];
    }
}
