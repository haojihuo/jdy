<?php

namespace Tests\Unit;

use App\Domain\Org\CompanyOrgClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyOrgClientTest extends TestCase
{
    public function test_it_reads_requested_member_names_across_pages_with_company_header(): void
    {
        config(['services.company.url' => 'http://company.test']);
        Http::fake([
            'http://company.test/api/v1/org/members*' => Http::sequence()
                ->push(['items' => array_fill(0, 100, ['user_id' => 99, 'display_name' => '其他成员'])])
                ->push(['items' => [['user_id' => 2, 'display_name' => '张三']]]),
        ]);

        $names = app(CompanyOrgClient::class)->memberNameMap(7, [2], 'Bearer test-token');

        $this->assertSame(['2' => '张三'], $names);
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader('Accept', 'application/json')
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request->hasHeader('X-Company-Id', '7');
        });
    }

    public function test_it_flattens_requested_department_names_with_company_header(): void
    {
        config(['services.company.url' => 'http://company.test']);
        Http::fake([
            'http://company.test/api/v1/org/depts/tree' => Http::response([
                'items' => [
                    [
                        'id' => 1,
                        'name' => '总部',
                        'children' => [
                            ['id' => 2, 'name' => '研发部', 'children' => []],
                        ],
                    ],
                ],
            ]),
        ]);

        $names = app(CompanyOrgClient::class)->departmentNameMap(7, [2]);

        $this->assertSame(['2' => '研发部'], $names);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://company.test/api/v1/org/depts/tree'
                && $request->hasHeader('Accept', 'application/json')
                && $request->hasHeader('X-Company-Id', '7');
        });
    }
}
