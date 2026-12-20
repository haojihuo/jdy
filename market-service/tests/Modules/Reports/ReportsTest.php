<?php

namespace Tests\Modules\Reports;

use App\Modules\Reports\Services\Reports;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    public function test_track_dedupes_and_aggregate_runs(): void
    {
        $r = app(Reports::class);
        $r->track('DETAIL', 5, 1, 'k');
        $r->track('DETAIL', 5, 1, 'k');
        $this->assertSame(1, DB::table('mkr_funnel_events')->count());
        $this->artisan('market:reports-aggregate', ['--day' => date('Y-m-d')])->assertExitCode(0);
        $this->getJson('/api/v1/market/admin/reports/funnel', $this->admin())->assertOk()->assertJsonPath('data.stages.1.count', 1);
        $this->getJson('/api/v1/market/admin/reports/overview', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/market/admin/reports/ranking?dim=partner', $this->admin())->assertOk();
    }
}
