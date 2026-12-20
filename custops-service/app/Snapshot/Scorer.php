<?php

namespace App\Snapshot;

use App\Scoring\RuleSet;
use App\Support\Times;
use Carbon\CarbonImmutable;

/**
 * 画像评分（A2 §3.3、C0 §4.4）。纯计算，不碰库。X3 起所有阈值 / 权重来自规则（App\Scoring\RuleSet；生效版本存 cs_score_rules，
 * 改规则要双人复核），下面括号里是 v1 的缺省值：
 *
 *  A 活跃度 = days_points(60)×min(1, 活跃天数30d/active_days_full(20)) + (100−days_points)×min(1, (MAU/成员数)/active_rate_full(0.5))；
 *            partner 取不到时按 users.last_entered_at 估：≤1 天 fallback_1d(60)、≤7 天 fallback_7d(45)、≤30 天 fallback_30d(20)、更久 0；两者都没有 → null（unknown）
 *  activity：A=null → unknown；最近活跃为空或 ≥lost_days(30) 天 → lost；A≥active_min(60) active；≥low_min(30) low；更低 dormant
 *  U 使用深度 = records_30d 与 ai_points_month 在全平台的分位分（P50≈50）的平均；取不到的项不参与，都取不到 0
 *  B 搭建广度 = 100×(forms_share(0.6)×min(1, 表单数/forms_full(10)) + (1−forms_share)×min(1, 系统数/systems_full(3)))
 *  P 付费 = 付费 paid(60) + 无欠费 no_overage(20) + 到期>expire_safe_days(30) 天（或永不过期）expire_safe(20)；billing 取不到 0
 *  E 体验 = max(0, 100 − 未结投诉×complaint_penalty(30) − 近 90 天失败安装任务×failed_task_penalty(10))
 *  health = Σ weights × 子分（A 为 null 时 health 也为 null，颜色 gray）；颜色 green_min(70) / yellow_min(40)
 *  risk：high = 付费且到期≤expire_high_days(30) 且 A<expire_high_activity_below(40) / 活跃天数 ≤ 上期×activity_drop_ratio(0.5) /
 *        连续 inactive_high_days(14) 天无活跃 / 有高等级未结投诉；
 *        medium = 到期≤expire_medium_days(60) / A∈[medium_activity_min(40), medium_activity_max(60)) / 欠费 / 有未结投诉 / 有失败安装任务；否则 low
 *  potential：四项 = [免费或试用, 有升级信号（存量配额≥quota_ratio(0.8) / AI 点本月用尽 / 成员≥members_min(10)）, A≥activity_min(60), 已认证]；
 *        全满足 high；免费或试用且四项里满足 ≥medium_min_met(2) 项 medium；否则 low
 */
final class Scorer
{
    /**
     * 子分按固定顺序 A U B P E 输出（MySQL 的 json 列会按键长 / 字母重排对象键，读回来要排回去）；不认识的键丢掉。
     *
     * @return array<string, int|null>|null
     */
    public static function orderParts(mixed $parts): ?array
    {
        if (! is_array($parts)) {
            return null;
        }
        $out = [];
        foreach (['A', 'U', 'B', 'P', 'E'] as $k) {
            if (array_key_exists($k, $parts)) {
                $out[$k] = $parts[$k] === null ? null : (int) $parts[$k];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row RowBuilder 的输出
     * @param array{records_30d: list<float>, ai_points_month: list<float>} $population 全平台分布（已排序升序）
     * @param array<string, mixed>|null $rules 规则（RuleSet 形状）；null = RuleSet::defaults()
     * @return array<string, mixed> 加上评分字段（含 score_parts 子分、rules_version），去掉 _score_inputs
     */
    public function score(array $row, array $population, ?CarbonImmutable $now = null, ?array $rules = null, ?int $version = null): array
    {
        $now ??= Times::now();
        $r = $rules ?? RuleSet::defaults();
        $g = static fn (string $path) => RuleSet::get($r, $path);
        $in = (array) ($row['_score_inputs'] ?? []);

        // ---- A
        $a = null;
        $members = (int) ($row['members_total'] ?? 0);
        if ($in['has_partner'] ?? false) {
            if ($row['active_days_30d'] !== null) {
                $rate = $members > 0 && $row['members_active_30d'] !== null ? $row['members_active_30d'] / $members : 0.0;
                $daysPts = (float) $g('activity.days_points');
                $a = $daysPts * min(1, $row['active_days_30d'] / max(1, (int) $g('activity.active_days_full')))
                    + (100 - $daysPts) * min(1, $rate / max(0.01, (float) $g('activity.active_rate_full')));
            }
        }
        if ($a === null && ($in['users_last_entered_at'] ?? null) instanceof CarbonImmutable) {
            $days = $in['users_last_entered_at']->diffInDays($now, false);
            $a = $days <= 1 ? $g('activity.fallback_1d') : ($days <= 7 ? $g('activity.fallback_7d') : ($days <= 30 ? $g('activity.fallback_30d') : 0));
        }
        $a = $a === null ? null : (int) round($a);

        $last = $row['last_active_at'] !== null ? Times::parse((string) $row['last_active_at']) : null;
        $inactiveDays = $last !== null ? (int) floor($last->diffInDays($now, false)) : null;
        if ($a === null) {
            $activity = 'unknown';
        } elseif ($inactiveDays === null || $inactiveDays >= (int) $g('activity.lost_days')) {
            $activity = 'lost';
        } else {
            $activity = $a >= $g('activity.active_min') ? 'active' : ($a >= $g('activity.low_min') ? 'low' : 'dormant');
        }

        // ---- U
        $parts = [];
        foreach (['records_30d', 'ai_points_month'] as $k) {
            if ($row[$k] !== null) {
                $parts[] = $this->percentile((float) $row[$k], $population[$k] ?? []);
            }
        }
        $u = $parts === [] ? 0.0 : array_sum($parts) / count($parts);

        // ---- B
        $share = (float) $g('build.forms_share');
        $b = 100 * ($share * min(1, ((int) ($row['forms_total'] ?? 0)) / max(1, (int) $g('build.forms_full')))
            + (1 - $share) * min(1, ((int) ($row['systems'] ?? 0)) / max(1, (int) $g('build.systems_full'))));

        // ---- P
        $daysLeft = Times::daysLeft($row['expires_at']);
        $overage = (int) ($row['overage_pending_cents'] ?? 0);
        $p = ($row['is_paid'] ? $g('pay.paid') : 0) + ($overage <= 0 ? $g('pay.no_overage') : 0)
            + (($daysLeft === null || $daysLeft > $g('pay.expire_safe_days')) ? $g('pay.expire_safe') : 0);
        if (! ($in['has_billing'] ?? false)) {
            $p = 0;
        }

        // ---- E
        $complaints = (int) ($row['complaints_open'] ?? 0);
        $failed = (int) ($in['tasks_failed_90d'] ?? 0);
        $e = max(0, 100 - $complaints * $g('experience.complaint_penalty') - $failed * $g('experience.failed_task_penalty'));

        $health = $a === null ? null : (int) round(
            $g('weights.A') * $a + $g('weights.U') * $u + $g('weights.B') * $b + $g('weights.P') * $p + $g('weights.E') * $e
        );
        $health = $health === null ? null : max(0, min(100, $health));
        $color = $health === null ? 'gray' : ($health >= $g('color.green_min') ? 'green' : ($health >= $g('color.yellow_min') ? 'yellow' : 'red'));

        // ---- risk
        $reasons = [];
        $high = false;
        $isPaid = (bool) $row['is_paid'];
        if ($daysLeft !== null && $daysLeft <= $g('risk.expire_high_days')) {
            $reasons[] = 'expire_30d';
            if ($isPaid && $a !== null && $a < $g('risk.expire_high_activity_below')) {
                $high = true;
                $reasons[] = 'low_activity';
            }
        } elseif ($daysLeft !== null && $daysLeft <= $g('risk.expire_medium_days')) {
            $reasons[] = 'expire_60d';
        }
        $prev = $in['active_days_prev_30d'] ?? null;
        if ($prev !== null && $prev > 0 && $row['active_days_30d'] !== null && $row['active_days_30d'] <= $prev * $g('risk.activity_drop_ratio')) {
            $high = true;
            $reasons[] = 'activity_drop';
        }
        if ($inactiveDays !== null && $inactiveDays >= $g('risk.inactive_high_days')) {
            $high = true;
            $reasons[] = 'inactive_14d';
        }
        if ((int) ($in['complaints_open_high'] ?? 0) > 0) {
            $high = true;
            $reasons[] = 'complaint_high';
        } elseif ($complaints > 0) {
            $reasons[] = 'complaint_open';
        }
        if ($a !== null && $a >= $g('risk.medium_activity_min') && $a < $g('risk.medium_activity_max') && ! in_array('low_activity', $reasons, true)) {
            $reasons[] = 'low_activity';
        }
        if ($overage > 0) {
            $reasons[] = 'overage';
        }
        if ($failed > 0) {
            $reasons[] = 'install_failed';
        }
        $risk = $high ? 'high' : ($reasons !== [] ? 'medium' : 'low');

        // ---- potential
        $freeOrTrial = ! $isPaid || (bool) $row['is_trial'];
        $ratio = $in['quota_max_ratio'] ?? null;
        $aiLimit = $in['ai_points_limit'] ?? null;
        $signal = ($ratio !== null && $ratio >= $g('potential.quota_ratio'))
            || ($aiLimit !== null && $aiLimit > 0 && (int) ($row['ai_points_month'] ?? 0) >= $aiLimit)
            || $members >= $g('potential.members_min');
        $met = (int) $freeOrTrial + (int) $signal + (int) ($a !== null && $a >= $g('potential.activity_min')) + (int) ($row['cert_status'] === 'approved');
        $potential = $met === 4 ? 'high' : (($freeOrTrial && $met >= $g('potential.medium_min_met')) ? 'medium' : 'low');

        unset($row['_score_inputs']);

        return $row + [
            'activity' => $activity,
            'activity_score' => $a,
            'health_score' => $health,
            'health_color' => $color,
            'risk' => $risk,
            'risk_reasons' => array_values(array_unique($reasons)),
            'potential' => $potential,
            'score_parts' => ['A' => $a, 'U' => (int) round($u), 'B' => (int) round($b), 'P' => (int) round($p), 'E' => (int) round($e)],
            'rules_version' => $version ?? (int) config('custops.score.version', 1),
        ];
    }

    /** 分位分（0–100）：比它小的占比 + 一半相等的占比；人群为空给 50 */
    public function percentile(float $v, array $sorted): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 50.0;
        }
        $less = 0;
        $equal = 0;
        foreach ($sorted as $x) {
            if ($x < $v) {
                $less++;
            } elseif ($x == $v) {
                $equal++;
            }
        }

        return 100.0 * ($less + 0.5 * $equal) / $n;
    }
}
