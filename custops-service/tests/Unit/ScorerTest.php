<?php

namespace Tests\Unit;

use App\Snapshot\RowBuilder;
use App\Snapshot\Scorer;
use App\Support\Times;
use Tests\TestCase;

class ScorerTest extends TestCase
{
    private function row(array $raw, array $meta = []): array
    {
        return app(RowBuilder::class)->build(50, $meta + ['id' => 50, 'name' => 'x', 'cert_status' => 'approved'], $raw, []);
    }

    public function test_percentile(): void
    {
        $s = new Scorer();
        $this->assertSame(50.0, $s->percentile(5, []));
        $this->assertSame(50.0, $s->percentile(2, [1, 2, 3]));
        $this->assertSame(100.0 * 2.5 / 3, $s->percentile(3, [1, 2, 3]));
    }

    public function test_high_risk_when_paid_expiring_and_inactive(): void
    {
        $now = Times::now();
        $row = $this->row([
            'billing' => ['is_paid' => true, 'expires_at' => $now->addDays(10)->toIso8601String(), 'overage_pending_cents' => 0],
            'partner' => ['active_days_30d' => 1, 'active_days_prev_30d' => 10, 'mau' => 1, 'last_active_day' => $now->subDays(20)->toDateString()],
            'users' => ['members_active' => 10],
        ]);
        $s = (new Scorer())->score($row, ['records_30d' => [], 'ai_points_month' => []], $now);
        $this->assertSame('high', $s['risk']);
        $this->assertSame('dormant', $s['activity']);
        foreach (['expire_30d', 'low_activity', 'activity_drop', 'inactive_14d'] as $r) {
            $this->assertContains($r, $s['risk_reasons']);
        }
        $this->assertArrayNotHasKey('_score_inputs', $s);
    }

    public function test_lost_and_estimated_activity_from_users(): void
    {
        $now = Times::now();
        $row = $this->row(['users' => ['members_active' => 3, 'last_entered_at' => $now->subDays(3)->toIso8601String()]]);
        $s = (new Scorer())->score($row, ['records_30d' => [], 'ai_points_month' => []], $now);
        $this->assertSame(45, $s['activity_score']);
        $this->assertSame('low', $s['activity']);

        $row = $this->row(['users' => ['members_active' => 3, 'last_entered_at' => $now->subDays(45)->toIso8601String()]]);
        $s = (new Scorer())->score($row, ['records_30d' => [], 'ai_points_month' => []], $now);
        $this->assertSame('lost', $s['activity']);
    }

    public function test_potential_high_for_engaged_free_company_hitting_quota(): void
    {
        $now = Times::now();
        $row = $this->row([
            'billing' => ['is_paid' => false, 'is_trial' => false, 'quota_max_ratio' => 0.9],
            'partner' => ['active_days_30d' => 25, 'mau' => 8, 'last_active_day' => $now->toDateString()],
            'users' => ['members_active' => 10],
        ]);
        $s = (new Scorer())->score($row, ['records_30d' => [], 'ai_points_month' => []], $now);
        $this->assertSame('high', $s['potential']);
        $this->assertSame('active', $s['activity']);
        $this->assertSame('low', $s['risk']);
        $this->assertNotNull($s['health_score']);
    }
}
