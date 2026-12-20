<?php

namespace Tests\Unit;

use App\Scoring\RuleSet;
use App\Snapshot\RowBuilder;
use App\Snapshot\Scorer;
use App\Support\CustopsException;
use App\Support\Times;
use Tests\TestCase;

/** X3：评分规则的校验 / 补全 / diff，以及 Scorer 按规则计算（缺省规则 = 第一波写死的口径） */
class RuleSetTest extends TestCase
{
    private function errors(array $input): array
    {
        try {
            RuleSet::normalize($input);
        } catch (CustopsException $e) {
            $this->assertSame(422, $e->status);

            return array_keys($e->data['errors']);
        }
        $this->fail('应当校验失败');
    }

    public function test_defaults_are_valid_and_cover_schema(): void
    {
        $d = RuleSet::defaults();
        $this->assertSame($d, RuleSet::normalize($d));
        $this->assertSame(count(RuleSet::SCHEMA), count(RuleSet::flatten($d)));
        $this->assertSame([], RuleSet::diff($d, RuleSet::normalize([])));
    }

    public function test_partial_input_merges_onto_base_and_accepts_flat_keys(): void
    {
        $n = RuleSet::normalize(['color.green_min' => '80', 'risk' => ['inactive_high_days' => 21]]);
        $this->assertSame(80, $n['color']['green_min']);
        $this->assertSame(21, $n['risk']['inactive_high_days']);
        $this->assertSame(40, $n['color']['yellow_min']);
        $diff = RuleSet::diff(RuleSet::defaults(), $n);
        $this->assertSame(['color.green_min', 'risk.inactive_high_days'], array_column($diff, 'key'));
        $this->assertSame('绿色下限', $diff[0]['label']);
    }

    public function test_validation_rules(): void
    {
        $this->assertSame(['bogus', 'weights.Z'], $this->errors(['bogus' => 1, 'weights' => ['Z' => 0.1]]));
        $this->assertSame(['activity.active_days_full'], $this->errors(['activity' => ['active_days_full' => 2.5]]));
        $this->assertSame(['activity.lost_days'], $this->errors(['activity' => ['lost_days' => 3]]));
        $this->assertSame(['color.green_min'], $this->errors(['color' => ['green_min' => 'abc']]));
        $this->assertSame(['weights'], $this->errors(['weights' => ['A' => 0.30]]));
        $this->assertSame(['pay'], $this->errors(['pay' => ['paid' => 70]]));
        $this->assertSame(['activity.low_min'], $this->errors(['activity' => ['low_min' => 60]]));
        $this->assertSame(['risk.expire_medium_days'], $this->errors(['risk' => ['expire_medium_days' => 20]]));
        $this->assertSame(['risk.medium_activity_min'], $this->errors(['risk' => ['medium_activity_min' => 60]]));
        // 权重之和允许 0.001 的误差
        $ok = RuleSet::normalize(['weights' => ['A' => 0.3333, 'U' => 0.3333, 'B' => 0.3334, 'P' => 0, 'E' => 0]]);
        $this->assertSame(0.3334, $ok['weights']['B']);
    }

    public function test_scorer_follows_rules(): void
    {
        $now = Times::now();
        $row = app(RowBuilder::class)->build(50, ['id' => 50, 'name' => 'x', 'cert_status' => 'approved'], [
            'billing' => ['is_paid' => true, 'expires_at' => $now->addDays(45)->toIso8601String(), 'overage_pending_cents' => 0],
            'partner' => ['active_days_30d' => 10, 'mau' => 5, 'last_active_day' => $now->subDays(10)->toDateString()],
            'users' => ['members_active' => 10],
            'company' => ['systems' => 3, 'columns_by_type' => ['form' => 10, 'flow_form' => 0]],
        ], []);
        $pop = ['records_30d' => [], 'ai_points_month' => []];
        $s = new Scorer();

        $v1 = $s->score($row, $pop, $now);
        // A = 60×10/20 + 40×(0.5/0.5) = 70；inactive 10 天 < 14；到期 45 天 → expire_60d
        $this->assertSame(70, $v1['activity_score']);
        $this->assertSame('active', $v1['activity']);
        $this->assertSame('medium', $v1['risk']);
        $this->assertSame(['expire_60d'], $v1['risk_reasons']);
        $this->assertSame(['A' => 70, 'U' => 0, 'B' => 100, 'P' => 100, 'E' => 100], $v1['score_parts']);
        $this->assertSame((int) round(0.35 * 70 + 0.15 * 100 + 0.15 * 100 + 0.10 * 100), $v1['health_score']);
        $this->assertSame(1, $v1['rules_version']);

        $rules = RuleSet::normalize([
            'activity' => ['active_days_full' => 10, 'days_points' => 100, 'active_min' => 90],
            'risk' => ['inactive_high_days' => 7, 'expire_medium_days' => 40],
            'weights' => ['A' => 1, 'U' => 0, 'B' => 0, 'P' => 0, 'E' => 0],
        ]);
        $v2 = $s->score($row, $pop, $now, $rules, 2);
        $this->assertSame(100, $v2['activity_score']);
        $this->assertSame('active', $v2['activity']);
        $this->assertSame(100, $v2['health_score']);
        $this->assertSame('green', $v2['health_color']);
        $this->assertSame('high', $v2['risk'], '连续 10 天无活跃 ≥ 7 天 → 高');
        $this->assertSame(['inactive_14d'], $v2['risk_reasons'], '到期 45 天 > 40 天不再提示');
        $this->assertSame(2, $v2['rules_version']);
    }
}
