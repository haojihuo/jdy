<?php

namespace Tests\Unit\Jdy2Billing;

use App\Http\Middleware\Jdy2BillingReportQuota;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** jdy2 overlay 新增测试：报表张数。租户库换成内存库，billing 是替身 */
class ReportQuotaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $c = TenantConnectionManager::MYSQL_CONNECTION;
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => 'http://billing.test', 'jdy2_billing.token' => 't',
            'database.connections.'.$c => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge($c);
        $this->app->instance(TenantMysqlMigrationService::class, new class extends TenantMysqlMigrationService
        {
            public function __construct() {}

            public function ensureSchema(int $companyId, bool $force = false): void {}
        });
        $d = DB::connection($c);
        $d->statement('CREATE TABLE system_columns (id INTEGER PRIMARY KEY, system_app_id INTEGER, node_type TEXT, deleted_at TEXT)');
        foreach (['dashboard_definitions', 'aggregate_definitions'] as $t) {
            $d->statement("CREATE TABLE $t (id INTEGER PRIMARY KEY AUTOINCREMENT, system_app_id INTEGER, column_id INTEGER, version INTEGER)");
        }
        // 1 = 有内容的仪表盘（两版）；2 = 空仪表盘；3 = 空聚合表；4 = 已删的仪表盘；5 = 表单；99 = 卸载后留下的孤儿定义
        $d->statement("INSERT INTO system_columns VALUES (1,7,'dashboard',NULL),(2,7,'dashboard',NULL),(3,7,'aggregate',NULL),(4,7,'dashboard','2026-01-01'),(5,7,'form',NULL)");
        $d->statement('INSERT INTO dashboard_definitions (system_app_id, column_id, version) VALUES (7,1,1),(7,1,2),(7,4,1),(8,99,1)');
    }

    private function plan(int $limit, bool $enforce = true): void
    {
        Http::fake([
            '*/entitlements/7' => Http::response(['code' => 'OK', 'data' => ['exempt' => false, 'enforce' => true, 'features' => [], 'meters' => ['max_reports' => ['type' => 'STOCK', 'limit' => $limit, 'enforce' => $enforce]]]]),
            '*/check' => Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => '报表已达上限', 'data' => ['meter' => 'max_reports']], 402),
        ]);
    }

    private function hit(int $column, string $uri = 'columns/{columnId}/dashboard/definition'): int
    {
        $path = '/api/v1/system-apps/7/'.str_replace(['{columnId}', '{id}'], (string) $column, $uri);
        $r = Request::create($path, 'POST');
        $r->headers->set('X-Company-Id', '7');
        $route = (new Route('POST', 'api/v1/system-apps/{systemAppId}/'.$uri, fn () => null))->bind($r);
        $r->setRouteResolver(fn () => $route);

        return (new Jdy2BillingReportQuota)->handle($r, fn () => response()->json([], 201))->getStatusCode();
    }

    public function test_full_blocks_new_ones_only(): void
    {
        $this->plan(1);
        $this->assertSame(201, $this->hit(1), '已有的照常改');
        $this->assertSame(402, $this->hit(2), '再设计一张');
        $this->assertSame(402, $this->hit(3, 'columns/{columnId}/aggregate/definition'), '聚合表也算');
        $this->assertSame(402, $this->hit(4, 'columns/{id}/restore'), '从回收站恢复也算');
        $this->assertSame(201, $this->hit(5, 'columns/{id}/restore'), '表单不算');
    }

    public function test_room_left_passes_and_orphans_do_not_count(): void
    {
        $this->plan(2);
        $this->assertSame(201, $this->hit(2));
    }

    public function test_switched_off_or_unlimited_passes(): void
    {
        $this->plan(1, false);
        $this->assertSame(201, $this->hit(2));
    }
}
