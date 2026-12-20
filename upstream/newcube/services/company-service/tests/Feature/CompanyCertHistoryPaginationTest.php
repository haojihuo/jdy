<?php

namespace Tests\Feature;

use App\Domain\CompanyCert\CompanyCertService;
use App\Http\Controllers\CompanyCertController;
use App\Models\CompanyCertApplication;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CompanyCertHistoryPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 仅使用进程内测试库，不连接业务数据库。
        config([
            'database.default' => 'cert_history_test',
            'database.connections.cert_history_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('cert_history_test');
        $migration = require database_path('migrations/2026_06_24_100002_create_company_cert_applications_table.php');
        $migration->up();
        Schema::table('company_cert_applications', function (Blueprint $table): void {
            $table->string('legal_representative')->nullable();
            $table->string('business_address')->nullable();
        });
    }

    private function seedHistory(int $companyId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            CompanyCertApplication::query()->create([
                'company_id' => $companyId,
                'applicant_user_id' => 5,
                'action' => 'update_info',
                'source' => 'manual',
                'status' => 'approved',
                'submitted_at' => '2026-10-21 08:00:00',
                'submitted_company_name' => '分页测试企业',
                'before_snapshot' => ['company_name' => '变更前企业'],
            ]);
        }
    }

    public function test_pagination_returns_true_total_and_records_beyond_one_hundred(): void
    {
        $this->seedHistory(12, 115);
        $this->seedHistory(99, 4);
        $service = app(CompanyCertService::class);

        $first = $service->listMyApplications(12);
        $second = $service->listMyApplications(12, 2, 10);
        $last = $service->listMyApplications(12, 12, 10);

        $this->assertSame(115, $first['total']);
        $this->assertSame(1, $first['page']);
        $this->assertSame(10, $first['per_page']);
        $this->assertSame(range(115, 106), array_column($first['items'], 'id'));
        $this->assertSame(range(105, 96), array_column($second['items'], 'id'));
        $this->assertSame([5, 4, 3, 2, 1], array_column($last['items'], 'id'));
        $this->assertSame([12], array_values(array_unique(array_column($first['items'], 'company_id'))));
        $this->assertSame('变更前企业', $first['items'][0]['before_snapshot']['company_name']);
    }

    public function test_order_prefers_submission_time_before_id(): void
    {
        $this->seedHistory(12, 3);
        CompanyCertApplication::query()->whereKey(1)->update(['submitted_at' => '2026-10-22 08:00:00']);

        $result = app(CompanyCertService::class)->listMyApplications(12);
        $this->assertSame([1, 3, 2], array_column($result['items'], 'id'));
    }

    public function test_empty_company_and_out_of_range_page_keep_correct_total(): void
    {
        $this->seedHistory(12, 12);
        $service = app(CompanyCertService::class);
        $empty = $service->listMyApplications(99);
        $pastEnd = $service->listMyApplications(12, 3);
        $this->assertSame([], $empty['items']);
        $this->assertSame(0, $empty['total']);
        $this->assertSame([], $pastEnd['items']);
        $this->assertSame(12, $pastEnd['total']);
    }

    public function test_controller_applies_default_and_requested_page_sizes(): void
    {
        $this->seedHistory(12, 23);
        $controller = app(CompanyCertController::class);
        $request = Request::create('/api/v1/company-cert/me/applications');
        $request->headers->set('X-Company-Id', '12');
        $default = $controller->indexMyApplications($request)->getData(true);
        $this->assertCount(10, $default['items']);
        $this->assertSame(23, $default['total']);

        $request = Request::create('/api/v1/company-cert/me/applications?page=2&per_page=20');
        $request->headers->set('X-Company-Id', '12');
        $result = $controller->indexMyApplications($request)->getData(true);
        $this->assertCount(3, $result['items']);
        $this->assertSame(2, $result['page']);
        $this->assertSame(20, $result['per_page']);
    }

    public function test_controller_rejects_invalid_pagination(): void
    {
        foreach (['page=0', 'page=-1', 'page=abc', 'page=1.5', 'per_page=0', 'per_page=101'] as $query) {
            $request = Request::create('/api/v1/company-cert/me/applications?'.$query);
            $request->headers->set('X-Company-Id', '12');
            try {
                app(CompanyCertController::class)->indexMyApplications($request);
                $this->fail('非法分页参数应被拒绝：'.$query);
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
    }

    public function test_service_clamps_page_and_size(): void
    {
        $this->seedHistory(12, 115);
        $service = app(CompanyCertService::class);
        $result = $service->listMyApplications(12, 0, 1000);
        $this->assertSame(1, $result['page']);
        $this->assertSame(100, $result['per_page']);
        $this->assertCount(100, $result['items']);
        $this->assertSame(1, $service->listMyApplications(12, 1, 0)['per_page']);
    }
}
