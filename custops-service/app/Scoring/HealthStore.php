<?php

namespace App\Scoring;

use App\Support\Times;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * cs_health_daily：企业 × 日的评分快照（X3 / A2 §3.3「分数每日快照存 cs_health_daily，便于趋势与回溯」）。
 * 同一天多次写（夜间快照、单家刷新、规则生效后重算）以最后一次为准，并记当时的规则版本。
 */
final class HealthStore
{
    /** @param array<string, mixed> $scored Scorer::score 的输出 */
    public function put(int $companyId, array $scored, string $day, CarbonImmutable $now): void
    {
        DB::table('cs_health_daily')->updateOrInsert(
            ['company_id' => $companyId, 'day' => $day],
            [
                'rules_version' => (int) ($scored['rules_version'] ?? 1),
                'health_score' => $scored['health_score'],
                'health_color' => (string) $scored['health_color'],
                'activity' => (string) $scored['activity'],
                'activity_score' => $scored['activity_score'],
                'risk' => (string) $scored['risk'],
                'potential' => (string) $scored['potential'],
                'risk_reasons' => json_encode(array_values((array) ($scored['risk_reasons'] ?? []))),
                'parts' => json_encode((array) ($scored['score_parts'] ?? [])),
                'updated_at' => Times::db($now),
                'created_at' => Times::db($now),
            ]
        );
    }

    /**
     * 某企业近 N 天（含今天）的评分趋势，按日升序；没快照的日子不出现。
     *
     * @return list<array<string, mixed>>
     */
    public function trend(int $companyId, int $days): array
    {
        $from = Times::now()->subDays(max(1, $days) - 1)->toDateString();

        return DB::table('cs_health_daily')->where('company_id', $companyId)->where('day', '>=', $from)->orderBy('day')->get()
            ->map(function ($r) {
                $parts = is_string($r->parts) ? json_decode($r->parts, true) : null;
                $reasons = is_string($r->risk_reasons) ? json_decode($r->risk_reasons, true) : null;

                return [
                    'date' => substr((string) $r->day, 0, 10),
                    'rules_version' => (int) $r->rules_version,
                    'health_score' => $r->health_score === null ? null : (int) $r->health_score,
                    'health_color' => $r->health_color,
                    'activity' => $r->activity,
                    'activity_score' => $r->activity_score === null ? null : (int) $r->activity_score,
                    'risk' => $r->risk,
                    'potential' => $r->potential,
                    'risk_reasons' => is_array($reasons) ? array_values($reasons) : [],
                    'parts' => \App\Snapshot\Scorer::orderParts($parts),
                ];
            })->all();
    }

    public function purge(): int
    {
        $keep = (int) config('custops.score.health_keep_days', 400);

        return DB::table('cs_health_daily')->where('day', '<', Times::now()->subDays($keep)->toDateString())->delete();
    }
}
