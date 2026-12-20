<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Default: module quota checks succeed (unlimited) so existing flow tests keep working.
        // Individual quota tests override Http::fake().
        config(['datafactory.company_url' => 'http://company.stub']);
        config(['datafactory.forms_url' => 'http://forms.stub']);
        Http::fake([
            'company.stub/api/v1/internal/plan-quota-limits*' => function (Request $request) {
                $header = $request->header('X-Company-Id');
                $companyId = (int) (is_array($header) ? ($header[0] ?? 0) : $header);

                return Http::response([
                    'company_id' => $companyId,
                    'plan_id' => 10,
                    'unlimited' => true,
                    'limits' => [
                        'data_factory_cards' => PHP_INT_MAX,
                    ],
                ], 200);
            },
        ]);
    }
}
