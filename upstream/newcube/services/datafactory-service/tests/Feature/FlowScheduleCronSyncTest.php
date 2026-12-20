<?php

namespace Tests\Feature;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use App\Models\DfFlowSchedule;
use App\Services\DataFactory\Cron\CronScheduleMapper;
use App\Services\DataFactory\Cron\CronServerSyncException;
use App\Services\DataFactory\FlowScheduleService;
use App\Services\Flow\FlowDeleteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Manual handshake (after deploy):
 * 1. Enable every_5m -> timingtask one row, task URL has no secret, status=enabled.
 * 2. Cron GET with X-Cron-Secret + X-Company-Id -> scheduled run log.
 * 3. Paste task URL in a browser -> 401, no new run.
 * 4. Disable schedule -> status=disabled, cron stops firing.
 * 5. Manual POST /run still works with user Bearer.
 */
class FlowScheduleCronSyncTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH = 'Bearer 133|test-user-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.cron.sync_enabled' => true,
            'datafactory.cron.server_base_url' => 'http://cron.stub',
            'datafactory.cron.server_timeout' => 2,
            'datafactory.cron.callback_base_url' => 'https://gw.example',
            'datafactory.cron.callback_secret' => 'cron-secret',
        ]);
        Http::fake([
            'company.stub/*' => Http::response([
                'unlimited' => true,
                'limits' => ['data_factory_cards' => PHP_INT_MAX],
            ], 200),
        ]);
    }

    /**
     * Per-test cron stub. Laravel Http::fake() merges and first-match wins,
     * so a setUp 200 stub would hide a later 500 stub on the same URL.
     *
     * @param  array<string, mixed>  $body
     */
    private function fakeCronAddFactoryMessage(array $body = ['ok' => true], int $status = 200): void
    {
        Http::fake([
            'cron.stub/Api.addfactorymessage' => Http::response($body, $status),
        ]);
    }

    public function test_enable_posts_json_array_with_flow_id_and_enabled_status(): void
    {
        $this->fakeCronAddFactoryMessage();
        $flow = $this->makeFlow(7);

        app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
            'is_enabled' => true,
            'preset_key' => 'every_5m',
        ], null, self::AUTH);

        Http::assertSent(function (Request $request) use ($flow): bool {
            if (! str_contains($request->url(), 'cron.stub/Api.addfactorymessage')) {
                return false;
            }
            $auth = $request->header('Authorization')[0] ?? '';
            if ($auth !== self::AUTH) {
                return false;
            }
            $data = $request->data();
            if (! is_array($data) || array_is_list($data)) {
                return false;
            }

            return ($data['cid'] ?? null) === '7'
                && ($data['taskid'] ?? null) === (string) $flow->id
                && ($data['status'] ?? null) === CronScheduleMapper::STATUS_ENABLED
                && ($data['type'] ?? null) === CronScheduleMapper::TYPE_CYCLE
                && ($data['minute'] ?? null) === '5'
                && ($data['week'] ?? null) === '*'
                && ($data['task'] ?? null) === 'https://gw.example/api/v1/data-factory/flows/'.$flow->id.'/scheduled-run?app_id=1'
                && ! str_contains((string) ($data['task'] ?? ''), 'secret');
        });

        $local = DfFlowSchedule::query()->where('flow_id', $flow->id)->first();
        self::assertNotNull($local);
        self::assertSame(1, (int) $local->is_enabled);
    }

    public function test_disable_posts_disabled_status(): void
    {
        $this->fakeCronAddFactoryMessage();
        $flow = $this->makeFlow(7);
        app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
            'is_enabled' => true,
            'preset_key' => 'hourly',
        ], null, self::AUTH);

        app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
            'is_enabled' => false,
            'preset_key' => 'hourly',
        ], null, self::AUTH);

        $payloads = [];
        Http::assertSent(function (Request $request) use (&$payloads): bool {
            if (! str_contains($request->url(), 'cron.stub/Api.addfactorymessage')) {
                return false;
            }
            $data = $request->data();
            $payloads[] = is_array($data) ? ($data['status'] ?? null) : null;

            return true;
        });
        self::assertContains(CronScheduleMapper::STATUS_ENABLED, $payloads);
        self::assertContains(CronScheduleMapper::STATUS_DISABLED, $payloads);
    }

    public function test_remote_failure_does_not_leave_enabled_local_row(): void
    {
        $this->fakeCronAddFactoryMessage(['ok' => false, 'code' => 'add_failed'], 500);
        $flow = $this->makeFlow(7);

        try {
            app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
                'is_enabled' => true,
                'preset_key' => 'every_5m',
            ], null, self::AUTH);
            self::fail('expected CronServerSyncException');
        } catch (CronServerSyncException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        self::assertNull(DfFlowSchedule::query()->where('flow_id', $flow->id)->first());
    }

    public function test_missing_authorization_fails_sync(): void
    {
        $flow = $this->makeFlow(7);

        try {
            app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
                'is_enabled' => true,
                'preset_key' => 'every_5m',
            ], null, '');
            self::fail('expected CronServerSyncException');
        } catch (CronServerSyncException $e) {
            self::assertNotSame('', $e->getMessage());
        }

        self::assertNull(DfFlowSchedule::query()->where('flow_id', $flow->id)->first());
    }

    public function test_weekly_monday_syncs_week_field_via_http(): void
    {
        $this->fakeCronAddFactoryMessage();
        $flow = $this->makeFlow(7);

        $this->withHeaders([
            'X-Company-Id' => '7',
            'Authorization' => self::AUTH,
        ])
            ->postJson('/api/v1/flows/'.$flow->id.'/schedule', [
                'app_id' => 1,
                'is_enabled' => true,
                'preset_key' => 'weekly_mon_1',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'cron.stub/Api.addfactorymessage')) {
                return false;
            }
            $data = $request->data();

            return is_array($data)
                && ! array_is_list($data)
                && ($data['type'] ?? null) === CronScheduleMapper::TYPE_TIMED
                && ($data['hour'] ?? null) === '1'
                && ($data['minute'] ?? null) === '0'
                && ($data['week'] ?? null) === '1';
        });
    }

    public function test_delete_flow_pushes_disabled_before_local_delete(): void
    {
        $this->fakeCronAddFactoryMessage();
        $flow = $this->makeFlow(7);
        app(FlowScheduleService::class)->save(1, (int) $flow->id, 7, 9, [
            'is_enabled' => true,
            'preset_key' => 'every_10m',
        ], null, self::AUTH);

        app(FlowDeleteService::class)->delete(1, (int) $flow->id, 7, null, false, '127.0.0.1', self::AUTH);

        $lastStatus = null;
        Http::assertSent(function (Request $request) use ($flow, &$lastStatus): bool {
            if (! str_contains($request->url(), 'cron.stub/Api.addfactorymessage')) {
                return false;
            }
            $data = $request->data();
            if (is_array($data) && ($data['taskid'] ?? null) === (string) $flow->id) {
                $lastStatus = $data['status'] ?? null;
            }

            return true;
        });
        self::assertSame(CronScheduleMapper::STATUS_DISABLED, $lastStatus);
        self::assertNull(DfFlow::query()->find($flow->id));
    }

    public function test_local_scanner_is_noop_when_cron_sync_enabled(): void
    {
        $this->artisan('data-factory:run-schedules')->assertSuccessful();
        self::assertSame(0, DfFlowRun::query()->count());
    }

    private function makeFlow(int $companyId): DfFlow
    {
        return DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => $companyId,
            'flow_code' => 'flow_cron_'.substr(uniqid(), -8),
            'flow_name' => 'cron flow',
            'flow_type' => 'etl',
            'status' => 1,
        ]);
    }
}
