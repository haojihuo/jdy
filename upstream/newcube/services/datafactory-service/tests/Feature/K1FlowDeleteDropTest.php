<?php

namespace Tests\Feature;

use App\Services\Flow\FlowDeleteService;
use App\Services\Flow\OutputTableOwnershipGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * jdy2-k1（overlay/patches.d/60-k1-datafactory-aggregate.mjs）：删流时结果表归属在删流前已核过，
 * 删完流后 dropOwnedPhysicalTables(..., verified: true) 不再重核（重核时流已不在，必报 flow mismatch → 500、表留成孤表）；
 * 默认参数（其他调用方）仍先核归属。
 */
class K1FlowDeleteDropTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'datafactory.result_storage' => 'main_mysql']);
        DB::purge('sqlite');
        Schema::create('df_rt_11_2_9_abcdef', function ($t) {
            $t->id();
        });
    }

    public function test_verified_tables_are_dropped_without_rechecking(): void
    {
        $guard = Mockery::mock(OutputTableOwnershipGuard::class);
        $guard->shouldNotReceive('assertPhysicalDeleteAllowed');
        $this->app->instance(OutputTableOwnershipGuard::class, $guard);

        $dropped = app(FlowDeleteService::class)->dropOwnedPhysicalTables(11, 2, 9, ['df_rt_11_2_9_abcdef'], true);
        $this->assertSame(['df_rt_11_2_9_abcdef'], $dropped);
        $this->assertFalse(Schema::hasTable('df_rt_11_2_9_abcdef'));
    }

    public function test_default_still_checks_ownership(): void
    {
        $guard = Mockery::mock(OutputTableOwnershipGuard::class);
        $guard->shouldReceive('assertPhysicalDeleteAllowed')->once()->with(11, 2, 9, ['df_rt_11_2_9_abcdef']);
        $this->app->instance(OutputTableOwnershipGuard::class, $guard);

        $this->assertSame(['df_rt_11_2_9_abcdef'], app(FlowDeleteService::class)->dropOwnedPhysicalTables(11, 2, 9, ['df_rt_11_2_9_abcdef']));
    }
}
