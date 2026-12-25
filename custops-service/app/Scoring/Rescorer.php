<?php

namespace App\Scoring;

use App\Snapshot\RowBuilder;
use App\Snapshot\Scorer;
use App\Support\Times;
use Illuminate\Support\Facades\DB;

/**
 * 不扇出、只用快照里存的各源原始条目（cs_customer_snapshot.raw）按某份规则重算评分（X3）：
 *   - preview()：规则版本页「试算」与提交待审单时，算出新旧分布对比（不写库）；
 *   - apply()：规则复核通过后立即按新规则重算并写回快照与当天的 cs_health_daily（企业数超过 rescore_limit 时跳过，等夜间快照）。
 * 分位分（U）的人群 = 全部快照行，与夜间快照一致。
 */
final class Rescorer
{
    private const KEYS = ['health_score', 'health_color', 'activity', 'activity_score', 'risk', 'potential'];

    public function __construct(private readonly RowBuilder $builder, private readonly Scorer $scorer, private readonly HealthStore $health)
    {
    }

    public function count(): int
    {
        return DB::table('cs_customer_snapshot')->count();
    }

    /**
     * @param array<string, mixed> $rules
     * @return array<string, mixed> {total, changed, before{...}, after{...}, samples[]}
     */
    public function preview(array $rules, int $version): array
    {
        $rows = $this->compute($rules, $version);
        $visible = array_filter($rows, fn ($x) => $x['hidden_kind'] === null);
        $before = $this->distribution(array_column($visible, 'before'));
        $after = $this->distribution(array_column($visible, 'after'));
        $changed = [];
        foreach ($visible as $cid => $x) {
            $diff = false;
            foreach (self::KEYS as $k) {
                $diff = $diff || $x['before'][$k] !== $x['after'][$k];
            }
            if ($diff) {
                $changed[] = ['company_id' => $cid, 'name' => $x['name'], 'before' => $x['before'], 'after' => $x['after'],
                    '_delta' => abs((int) ($x['after']['health_score'] ?? 0) - (int) ($x['before']['health_score'] ?? 0))];
            }
        }
        usort($changed, fn ($p, $q) => [$q['_delta'], $p['company_id']] <=> [$p['_delta'], $q['company_id']]);
        $samples = array_map(function ($c) {
            unset($c['_delta']);

            return $c;
        }, array_slice($changed, 0, 20));

        return ['total' => count($visible), 'changed' => count($changed), 'before' => $before, 'after' => $after, 'samples' => $samples,
            'computed_at' => Times::iso(Times::now())];
    }

    /** @param array<string, mixed> $rules 规则生效后重算并写回；返回重算的企业数（超上限返回 -1，等夜间快照） */
    public function apply(array $rules, int $version): int
    {
        $limit = (int) config('custops.score.rescore_limit', 5000);
        if ($this->count() > $limit) {
            return -1;
        }
        $now = Times::now();
        $day = $now->toDateString();
        $n = 0;
        foreach ($this->compute($rules, $version, true) as $cid => $x) {
            if ($x['gone']) {
                continue;   // 已拆的沙箱：留着旧行，不再重算、不再记每日统计
            }
            $s = $x['scored'];
            DB::table('cs_customer_snapshot')->where('company_id', $cid)->update([
                'activity' => $s['activity'], 'activity_score' => $s['activity_score'], 'health_score' => $s['health_score'],
                'health_color' => $s['health_color'], 'risk' => $s['risk'], 'potential' => $s['potential'],
                'risk_reasons' => json_encode($s['risk_reasons']), 'score_parts' => json_encode($s['score_parts']),
                'rules_version' => $version, 'updated_at' => Times::db($now),
            ]);
            $this->health->put($cid, $s, $day, $now);
            $n++;
        }

        return $n;
    }

    /**
     * @return array<int, array{name: string, hidden_kind: ?string, gone: bool, before: array<string, mixed>, after: array<string, mixed>, scored?: array<string, mixed>}>
     */
    private function compute(array $rules, int $version, bool $keepScored = false): array
    {
        $snap = DB::table('cs_customer_snapshot')->orderBy('company_id')->get();
        $built = [];
        foreach ($snap as $r) {
            $r = (array) $r;
            $raw = is_string($r['raw'] ?? null) ? json_decode($r['raw'], true) : null;
            $gaps = is_string($r['data_gaps'] ?? null) ? json_decode($r['data_gaps'], true) : null;
            $built[(int) $r['company_id']] = [$r, $this->builder->build((int) $r['company_id'], RowBuilder::metaFromRow($r), is_array($raw) ? $raw : [], is_array($gaps) ? $gaps : [])];
        }
        $pop = ['records_30d' => [], 'ai_points_month' => []];
        foreach ($built as [$old, $row]) {
            if ($row['hidden_kind'] === 'sandbox' || $old['hidden_kind'] === 'sandbox') {
                continue;   // 沙箱不参与真客户的分位（和 Snapshot\Collector 一致）
            }
            foreach ($pop as $k => $_) {
                if ($row[$k] !== null) {
                    $pop[$k][] = (float) $row[$k];
                }
            }
        }
        foreach ($pop as $k => $_) {
            sort($pop[$k]);
        }
        $now = Times::now();
        $out = [];
        foreach ($built as $cid => [$old, $row]) {
            $s = $this->scorer->score($row, $pop, $now, $rules, $version);
            $item = [
                'name' => (string) $old['name'],
                'hidden_kind' => $old['hidden_kind'],
                'gone' => $old['hidden_kind'] === 'sandbox' && $old['company_status'] === 'cancelled',
                'before' => $this->pick($old),
                'after' => $this->pick($s),
            ];
            if ($keepScored) {
                $item['scored'] = $s;
            }
            $out[$cid] = $item;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function pick(array $r): array
    {
        return [
            'health_score' => $r['health_score'] === null ? null : (int) $r['health_score'],
            'health_color' => (string) $r['health_color'],
            'activity' => (string) $r['activity'],
            'activity_score' => $r['activity_score'] === null ? null : (int) $r['activity_score'],
            'risk' => (string) $r['risk'],
            'potential' => (string) $r['potential'],
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function distribution(array $rows): array
    {
        $d = [
            'health_color' => ['green' => 0, 'yellow' => 0, 'red' => 0, 'gray' => 0],
            'risk' => ['high' => 0, 'medium' => 0, 'low' => 0],
            'potential' => ['high' => 0, 'medium' => 0, 'low' => 0],
            'activity' => ['active' => 0, 'low' => 0, 'dormant' => 0, 'lost' => 0, 'unknown' => 0],
        ];
        $sum = 0;
        $n = 0;
        foreach ($rows as $r) {
            foreach (array_keys($d) as $k) {
                if (isset($d[$k][$r[$k]])) {
                    $d[$k][$r[$k]]++;
                }
            }
            if ($r['health_score'] !== null) {
                $sum += $r['health_score'];
                $n++;
            }
        }
        $d['health_avg'] = $n === 0 ? null : round($sum / $n, 1);

        return $d;
    }
}
