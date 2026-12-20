<?php

namespace Tests\Feature;

use App\Domain\Forms\FormInstanceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class FormInstanceStaleUpdateTest extends TestCase
{
    private const CONN = 'stale_test';

    private const TABLE = 'form_instance_index_test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.self::CONN => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);
        Schema::connection(self::CONN)->create(self::TABLE, function ($t): void {
            $t->id();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge(self::CONN);
        parent::tearDown();
    }

    public function test_update_maps_stale_version_to_409(): void
    {
        $service = Mockery::mock(FormInstanceService::class);
        $service->shouldReceive('updateInstance')
            ->once()
            ->withArgs(fn (...$args) => ($args[9] ?? null) === '2026-11-03T10:39:16+08:00')
            ->andThrow(new \RuntimeException(FormInstanceService::ERR_INSTANCE_STALE));
        $this->app->instance(FormInstanceService::class, $service);

        $this->patchJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('a', 24),
            'root_values' => ['field_5' => 2],
            'expected_updated_at' => '2026-11-03T10:39:16+08:00',
        ], ['X-Company-Id' => '1'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSTANCE_STALE')
            ->assertJsonPath('message', FormInstanceService::ERR_INSTANCE_STALE);
    }

    public function test_update_without_expected_version_passes_null(): void
    {
        $service = Mockery::mock(FormInstanceService::class);
        $service->shouldReceive('updateInstance')
            ->once()
            ->withArgs(fn (...$args) => count($args) === 10 && $args[9] === null)
            ->andReturn(['mongo_instance_id' => str_repeat('a', 24)]);
        $this->app->instance(FormInstanceService::class, $service);

        $this->patchJson('/api/v1/forms/instances', [
            'definition_id' => 1,
            'mongo_instance_id' => str_repeat('a', 24),
            'root_values' => ['field_5' => 2],
        ], ['X-Company-Id' => '1'])
            ->assertOk();
    }

    public function test_claim_accepts_matching_version_and_bumps_updated_at(): void
    {
        $idx = $this->insertRow('2026-11-03 10:39:16');
        Carbon::setTestNow('2026-11-03 10:39:52');

        $this->claim($idx, Carbon::parse('2026-11-03 10:39:16')->format('c'));

        $this->assertSame('2026-11-03 10:39:52', $this->currentUpdatedAt($idx));
    }

    public function test_claim_rejects_stale_version(): void
    {
        $idx = $this->insertRow('2026-11-03 10:39:44');

        $this->expectExceptionMessage(FormInstanceService::ERR_INSTANCE_STALE);
        $this->claim($idx, Carbon::parse('2026-11-03 10:39:16')->format('c'));
    }

    public function test_claim_rejects_when_row_changed_after_read(): void
    {
        $idx = $this->insertRow('2026-11-03 10:39:16');
        DB::connection(self::CONN)->table(self::TABLE)
            ->where('id', $idx->id)
            ->update(['updated_at' => '2026-11-03 10:39:44']);

        $this->expectExceptionMessage(FormInstanceService::ERR_INSTANCE_STALE);
        $this->claim($idx, Carbon::parse('2026-11-03 10:39:16')->format('c'));
    }

    public function test_claim_rejects_invalid_datetime(): void
    {
        $idx = $this->insertRow('2026-11-03 10:39:16');

        $this->expectException(\InvalidArgumentException::class);
        $this->claim($idx, 'not-a-date');
    }

    private function insertRow(string $updatedAt): object
    {
        $id = DB::connection(self::CONN)->table(self::TABLE)->insertGetId([
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ]);

        return DB::connection(self::CONN)->table(self::TABLE)->where('id', $id)->first();
    }

    private function currentUpdatedAt(object $idx): string
    {
        return (string) DB::connection(self::CONN)->table(self::TABLE)->where('id', $idx->id)->value('updated_at');
    }

    private function claim(object $idx, string $expected): void
    {
        $service = $this->app->make(FormInstanceService::class);
        $method = new \ReflectionMethod($service, 'claimInstanceVersion');
        $method->invoke($service, self::CONN, self::TABLE, $idx, $expected);
    }
}
