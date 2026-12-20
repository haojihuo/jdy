<?php

namespace Tests\Feature;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Models\DfFlowSchedule;
use App\Services\DataFactory\FlowRunnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FlowScheduledRunHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.cron.callback_secret' => 'cron-secret',
            'datafactory.require_company_header' => false,
        ]);
        Bus::fake();
        Queue::fake();
    }

    public function test_missing_secret_is_401_and_creates_no_run(): void
    {
        $flow = $this->makeScheduledFlow(7);

        $this->withHeaders(['X-Company-Id' => '7'])
            ->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(401);

        self::assertSame(0, DfFlowRun::query()->where('flow_id', $flow->id)->count());
    }

    public function test_wrong_secret_is_401(): void
    {
        $flow = $this->makeScheduledFlow(7);

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'nope',
        ])->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(401);
    }

    public function test_company_mismatch_is_403(): void
    {
        $flow = $this->makeScheduledFlow(7);

        $this->withHeaders([
            'X-Company-Id' => '8',
            'X-Cron-Secret' => 'cron-secret',
        ])->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(403);
    }

    public function test_disabled_schedule_is_404(): void
    {
        $flow = $this->makeScheduledFlow(7, false);

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ])->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(404);
    }

    public function test_valid_headers_create_scheduled_run(): void
    {
        $flow = $this->makeScheduledFlow(7);

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ])->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $run = DfFlowRun::query()->where('flow_id', $flow->id)->first();
        self::assertNotNull($run);
        self::assertSame('schedule', $run->trigger_source);
        self::assertSame('scheduled', $run->run_type);
    }

    public function test_in_flight_run_returns_409(): void
    {
        $flow = $this->makeScheduledFlow(7);
        app(FlowRunnerService::class)->createPendingMaterializeRun(
            1,
            (int) $flow->id,
            'manual',
            'manual',
            7,
            null,
            null,
        );

        $this->withHeaders([
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ])->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(409);
    }

    public function test_second_callback_while_pending_does_not_create_another_run(): void
    {
        $flow = $this->makeScheduledFlow(7);
        $headers = [
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ];
        $this->withHeaders($headers)
            ->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertOk();
        $this->withHeaders($headers)
            ->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertStatus(409);
        self::assertSame(1, DfFlowRun::query()->where('flow_id', $flow->id)->count());
    }

    public function test_second_callback_after_success_creates_another_run_current_behavior(): void
    {
        $flow = $this->makeScheduledFlow(7);
        $headers = [
            'X-Company-Id' => '7',
            'X-Cron-Secret' => 'cron-secret',
        ];
        $this->withHeaders($headers)
            ->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertOk();
        $run = DfFlowRun::query()->where('flow_id', $flow->id)->first();
        self::assertNotNull($run);
        $run->status = 'success';
        $run->save();

        $this->withHeaders($headers)
            ->getJson('/api/v1/flows/'.$flow->id.'/scheduled-run?app_id=1')
            ->assertOk();
        self::assertSame(2, DfFlowRun::query()->where('flow_id', $flow->id)->count());
    }

    private function makeScheduledFlow(int $companyId, bool $enabled = true): DfFlow
    {
        $flow = DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => $companyId,
            'flow_code' => 'flow_cb_'.substr(uniqid(), -8),
            'flow_name' => 'callback flow',
            'flow_type' => 'etl',
            'status' => 1,
        ]);
        DfFlowSchedule::query()->create([
            'app_id' => 1,
            'company_id' => $companyId,
            'flow_id' => $flow->id,
            'is_enabled' => $enabled ? 1 : 0,
            'preset_key' => 'every_5m',
        ]);

        return $flow;
    }
}
