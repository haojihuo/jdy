<?php

namespace Tests\Feature;

use App\Insight\Access\FormAccess;
use App\Insight\Access\LocalAggregator;
use App\Insight\Access\ScopeResolver;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 数据范围：与网关 resolvePublishAccessHeaders 的头完全一致；拿不到权限一律按无权处理；
 * 本地聚合器的输出要跟 forms 内部聚合接口同形。
 */
class ScopeResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.company_url' => 'http://company.test']);
    }

    public function test_full_scope_user_maps_to_internal_path_and_headers_match_gateway(): void
    {
        Http::fake([
            'company.test/*' => Http::response([
                'data_scope' => 'manage_all', 'created_by_user_ids' => null,
                'can_create' => true, 'can_read' => true, 'can_mutate' => true, 'is_super_admin' => true,
            ]),
        ]);

        $access = app(ScopeResolver::class)->resolve(7, 42, 18, 102);

        $this->assertTrue($access->isFullScope());
        $this->assertSame('全部数据', $access->label());
        $this->assertSame([
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => 'manage_all',
            'X-Form-Created-By-In' => '*',
            'X-Form-Can-Create' => '1',
            'X-Form-Can-Read' => '1',
            'X-Form-Can-Mutate' => '1',
            'X-Form-Is-Super-Admin' => '1',
        ], $access->toFormHeaders());

        Http::assertSent(fn ($request) => $request->hasHeader('X-Company-Id', '7')
            && $request->hasHeader('X-User-Id', '42')
            && str_contains($request->url(), '/system-apps/18/columns/102/publish/effective-access'));
    }

    public function test_limited_scope_user_gets_csv_header_and_is_cached(): void
    {
        Http::fake([
            'company.test/*' => Http::response([
                'data_scope' => 'department', 'created_by_user_ids' => [42, '43', 0, 42],
                'can_create' => true, 'can_read' => true, 'can_mutate' => false,
            ]),
        ]);

        $resolver = app(ScopeResolver::class);
        $access = $resolver->resolve(7, 42, 18, 102);
        $resolver->resolve(7, 42, 18, 102);
        app(ScopeResolver::class)->resolve(7, 42, 18, 102); // 新实例走 Cache

        $this->assertFalse($access->isFullScope());
        $this->assertFalse($access->isEmptyScope());
        $this->assertSame([42, 43], $access->createdByUserIds);
        $this->assertSame('42,43', $access->toFormHeaders()['X-Form-Created-By-In']);
        $this->assertSame('本部门数据', $access->label());
        Http::assertSentCount(1);
    }

    public function test_forbidden_and_errors_never_grant_access(): void
    {
        Http::fake([
            'company.test/*/columns/1/*' => Http::response(['message' => '无权访问'], 403),
            'company.test/*/columns/2/*' => Http::response(['message' => 'boom'], 500),
            'company.test/*/columns/3/*' => Http::response(['data_scope' => 'self', 'created_by_user_ids' => [], 'can_read' => true]),
            'company.test/*/columns/4/*' => Http::response(['data_scope' => 'self', 'created_by_user_ids' => [42], 'can_read' => false]),
        ]);

        $resolver = app(ScopeResolver::class);

        $this->assertTrue($resolver->resolve(7, 42, 18, 1)->isEmptyScope());
        $this->assertFalse($resolver->resolve(7, 42, 18, 1)->canRead);
        $this->assertTrue($resolver->resolve(7, 42, 18, 2)->isEmptyScope());
        $this->assertSame('', $resolver->resolve(7, 42, 18, 3)->toFormHeaders()['X-Form-Created-By-In']);
        $this->assertTrue($resolver->resolve(7, 42, 18, 3)->isEmptyScope());
        $this->assertTrue($resolver->resolve(7, 42, 18, 4)->isEmptyScope());
        $this->assertSame('0', $resolver->resolve(7, 42, 18, 4)->toFormHeaders()['X-Form-Can-Read']);

        $this->assertSame(FormAccess::denied()->toFormHeaders()['X-Form-Created-By-In'], '');
    }

    public function test_local_aggregator_matches_server_shape(): void
    {
        $items = [
            ['status' => 'submitted', 'root_values' => ['d' => '2026-10-01 08:00', 'line' => '一线', 'qty' => 100, 'op' => ['name' => '张三']]],
            ['status' => 'submitted', 'root_values' => ['d' => '2026-10-01 18:00', 'line' => '二线', 'qty' => '50', 'op' => ['name' => '李四']]],
            ['status' => 'draft', 'root_values' => ['d' => '2026-10-02', 'line' => '一线', 'qty' => 30, 'op' => ['name' => '张三']]],
            ['status' => 'submitted', 'root_values' => ['d' => '2026-10-02', 'line' => '一线', 'qty' => 20, 'op' => ['name' => '王五']]],
            ['status' => 'submitted', 'root_values' => ['d' => '2026-09-30', 'line' => '', 'qty' => 'abc']],
        ];

        $agg = new LocalAggregator;

        $byDay = $agg->aggregate(
            $items,
            [['fieldId' => 'd', 'dateGranularity' => 'year_month_day']],
            [['fieldId' => 'qty', 'aggregation' => 'sum', 'name' => '产量'], ['fieldId' => 'op', 'aggregation' => 'distinct_count'], ['fieldId' => 'qty', 'aggregation' => 'count']],
            ['d' => 'date_time'],
        );

        $this->assertSame(['2026-09-30', '2026-10-01', '2026-10-02'], $byDay['categories']);
        $this->assertSame([0, 150, 50], $byDay['series'][0]['values']);
        $this->assertSame('产量', $byDay['series'][0]['name']);
        $this->assertSame([0, 2, 2], $byDay['series'][1]['values']);
        $this->assertSame([1, 2, 2], $byDay['series'][2]['values']);
        $this->assertSame(200, $byDay['totals']['qty']);
        $this->assertSame([], $byDay['periods']);
        $this->assertSame('none', $byDay['comparison']['mode']);

        // 排除草稿 + 按度量倒序 + 两个维度
        $byLine = $agg->aggregate(
            $items,
            [['fieldId' => 'line'], ['fieldId' => 'd', 'dateGranularity' => 'year_month']],
            [['fieldId' => 'qty', 'aggregation' => 'avg']],
            ['d' => 'date_time'],
            ['field' => 'qty', 'order' => 'desc'],
            10,
            excludeDrafts: true,
        );

        $this->assertSame(['一线 / 2026-10', '二线 / 2026-10', '未分类 / 2026-09'], $byLine['categories']);
        $this->assertSame([60, 50, 0], $byLine['series'][0]['values']);

        $this->assertSame(['line' => ['一线', '二线'], 'op' => ['张三', '李四', '王五']], $agg->distinct($items, ['line', 'op']));
    }
}
