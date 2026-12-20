<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataFactoryScheduledRunGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_cron_callback_secret' => 'cron-secret',
        ]);
    }

    public function test_browser_get_without_secret_is_401_and_does_not_proxy(): void
    {
        Http::fake();

        $this->getJson('/api/v1/data-factory/flows/12/scheduled-run?app_id=1')
            ->assertStatus(401)
            ->assertJsonPath('ok', false);

        Http::assertNothingSent();
    }

    public function test_wrong_secret_is_401(): void
    {
        Http::fake();

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'nope',
        ])->getJson('/api/v1/data-factory/flows/12/scheduled-run?app_id=1')
            ->assertStatus(401);

        Http::assertNothingSent();
    }

    public function test_valid_secret_forwards_company_and_secret_headers(): void
    {
        Http::fake([
            'datafactory.stub/*' => Http::response(['ok' => true, 'data' => ['id' => 99]], 200),
        ]);

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ])->getJson('/api/v1/data-factory/flows/12/scheduled-run?app_id=1')
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'datafactory.stub/api/v1/flows/12/scheduled-run')) {
                return false;
            }
            if (! str_contains($request->url(), 'app_id=1')) {
                return false;
            }

            return ($request->header('X-Company-Id')[0] ?? '') === '7'
                && ($request->header('X-Cron-Secret')[0] ?? '') === 'cron-secret';
        });
    }
}
