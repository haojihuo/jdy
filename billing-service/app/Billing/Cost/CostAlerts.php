<?php

namespace App\Billing\Cost;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 自动预警与建议：
 *  - 动作毛利低于目标（收入 < 成本 × 目标倍数）→ 预警 + 建议点数（按成本 × 倍数取整）
 *  - 收费企业当月成本超过它扣的点数折合的收入；某家企业当月成本特别高
 *  - 账本里有模型没定价（先按兜底价算了）
 *  - 采集来源读不到（比如 AI 账本没授权）
 *  - 单价改了：重算后哪些动作跌破目标、建议调到几点
 *  - 每月 1 号出上月报表
 * 同一类、同一月、同一对象只有一条（再次触发是更新它）。人点了「已处理」的不再自动打开；条件消失的自动关掉。
 */
final class CostAlerts
{
    public function __construct(
        private readonly CostReport $report,
        private readonly CostSettings $settings,
    ) {}

    /** @return int 这次新开 / 更新的条数 */
    public function evaluate(string $ym): int
    {
        $n = 0;
        $target = $this->settings->targetMultiple();
        $seen = [];

        foreach ($this->report->actions($ym)['items'] as $a) {
            if (! in_array($a['status'], ['low', 'loss'], true)) {
                continue;
            }
            $loss = $a['status'] === 'loss';
            $title = $loss
                ? "「{$a['name']}」在亏本：收的点数折合 {$a['revenue_yuan']} 元，成本 {$a['cost_yuan']} 元"
                : "「{$a['name']}」毛利不够：收入是成本的 {$a['multiple']} 倍（目标 {$target} 倍）";
            $msg = "本月 {$a['runs']} 次，平均每次成本 {$a['avg_cost_yuan']} 元、扣 {$a['avg_points']} 点。";
            if ($a['suggested_points'] !== null) {
                $msg .= "建议：每{$a['unit_label']}从 {$a['current_points']} 点调到 {$a['suggested_points']} 点（按成本 × {$target} 取整）。";
            }
            $n += $this->upsert('action_margin', $ym, $a['action_key'], $loss ? 'danger' : 'warn', $title, $msg, [
                'action_key' => $a['action_key'], 'multiple' => $a['multiple'], 'current_points' => $a['current_points'],
                'suggested_points' => $a['suggested_points'], 'runs' => $a['runs'],
            ]);
            $seen['action_margin'][] = $a['action_key'];
        }

        $highYuan = (float) $this->settings->get('company_alert_yuan', 50);
        foreach ($this->report->companies($ym)['items'] as $c) {
            if ($c['charging'] && $c['status'] === 'loss' && $c['variable_cost_yuan'] > 0) {
                $n += $this->upsert('company_loss', $ym, (string) $c['company_id'], 'danger',
                    "「{$c['name']}」本月成本超过了它扣的点数：成本 {$c['variable_cost_yuan']} 元，点数折合 {$c['revenue_yuan']} 元",
                    "套餐：{$c['edition_name']}。看看是不是有异常使用（反复重试、超长对话），或者这家用的动作定价偏低。",
                    ['company_id' => $c['company_id'], 'cost' => $c['variable_cost_yuan'], 'revenue' => $c['revenue_yuan']]);
                $seen['company_loss'][] = (string) $c['company_id'];
            }
            if ($highYuan > 0 && $c['variable_cost_yuan'] >= $highYuan) {
                $n += $this->upsert('company_high_cost', $ym, (string) $c['company_id'], 'info',
                    "「{$c['name']}」本月真实成本已到 {$c['variable_cost_yuan']} 元（提醒线 {$highYuan} 元）",
                    $c['charging'] ? "点数折合收入 {$c['revenue_yuan']} 元。" : '这家不收费（'.$c['edition_name'].'），成本由平台承担。',
                    ['company_id' => $c['company_id'], 'cost' => $c['variable_cost_yuan']]);
                $seen['company_high_cost'][] = (string) $c['company_id'];
            }
        }

        foreach (DB::table('cost_entries')->where('month', $ym)->where('priced', false)->groupBy('model', 'rate_key')
            ->selectRaw('model, rate_key, COUNT(*) as n, SUM(cost_micros) as cost')->get() as $r) {
            $what = $r->model ?: $r->rate_key;
            $how = $r->model ? '先按兜底价算了（'.Money::yuan((int) $r->cost, 2).' 元）' : '成本先记 0';
            $n += $this->upsert('unpriced', $ym, (string) $what, 'warn', "「{$what}」没有单价，本月 {$r->n} 笔{$how}",
                '到「单价配置」里给它加一条单价，保存后会自动重算。', ['model' => $r->model, 'rate_key' => $r->rate_key, 'count' => (int) $r->n]);
            $seen['unpriced'][] = (string) $what;
        }

        $last = $this->settings->get('sync.last');
        if (is_array($last) && ($last['ai_ok'] ?? true) === false) {
            $n += $this->upsert('source_down', $ym, 'ai', 'danger', 'AI 模型账本读不到，模型成本没有更新',
                '原因：'.mb_substr((string) ($last['ai_error'] ?? ''), 0, 200).'。通常是 billing 的数据库账号没有 ai 库那两张表的只读权限（见交接单 §5）。', []);
            $seen['source_down'][] = 'ai';
        }

        // 条件已经不成立、而且没人处理过的：自动关掉
        foreach (['action_margin', 'company_loss', 'company_high_cost', 'unpriced', 'source_down'] as $kind) {
            DB::table('cost_alerts')->where('kind', $kind)->where('month', $ym)->where('status', 'open')
                ->whereNotIn('subject', $seen[$kind] ?? ['__none__'])
                ->update(['status' => 'done', 'handled_by' => 0, 'handled_at' => now(), 'updated_at' => now()]);
        }

        return $n;
    }

    /**
     * 单价改了：比较改前改后最近 30 天这些动作的成本，跌破目标的给建议点数，写一条预警。
     *
     * @param  array<string, array{runs: int, points: float, cost: int}>  $before  action_key => 改前
     * @return list<array<string, mixed>>
     */
    public function rateChanged(string $rateKey, string $rateName, string $effectiveFrom, array $before): array
    {
        $after = self::actionWindow($rateKey);
        $pm = $this->settings->pointMicros();
        $target = $this->settings->targetMultiple();
        $names = (new PriceCatalog)->all();
        $impact = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $b = $before[$key] ?? ['runs' => 0, 'points' => 0.0, 'cost' => 0];
            $a = $after[$key] ?? $b;
            $rev = (int) round($a['points'] * $pm);
            $multBefore = Money::multiple((int) round($b['points'] * $pm), $b['cost']);
            $multAfter = Money::multiple($rev, $a['cost']);
            $act = $names[$key] ?? null;
            $free = $act === null || $act->basis === 'free';
            $current = (float) ($act->points ?? 0);
            $suggest = null;
            if (! $free && $current > 0 && $a['cost'] > 0 && $multAfter !== null && $multAfter < $target) {
                $suggest = $rev > 0
                    ? max(1, (int) ceil($current * $target * $a['cost'] / $rev))
                    : ($a['runs'] > 0 && $pm > 0 ? max(1, (int) ceil($a['cost'] / $a['runs'] * $target / $pm)) : null);
            }
            $impact[] = [
                'action_key' => $key, 'name' => $act->name ?? $key, 'runs' => $a['runs'],
                'cost_before_yuan' => Money::yuan($b['cost'], 4), 'cost_after_yuan' => Money::yuan($a['cost'], 4),
                'multiple_before' => $multBefore, 'multiple_after' => $multAfter, 'free' => $free,
                'current_points' => $current, 'suggested_points' => $suggest,
            ];
        }
        $need = array_values(array_filter($impact, fn (array $i): bool => $i['suggested_points'] !== null));
        $ym = now()->format('Ym');
        $title = $need === []
            ? "「{$rateName}」单价已改（{$effectiveFrom} 起），已重算，价目表不用动"
            : "「{$rateName}」单价已改（{$effectiveFrom} 起），".count($need).' 个动作要调价';
        $msg = $need === [] ? '最近 30 天受影响的动作毛利都还在目标以上。'
            : implode('；', array_map(fn (array $i): string => "「{$i['name']}」{$i['current_points']} → {$i['suggested_points']} 点（现在 {$i['multiple_after']} 倍）", $need)).'。方案 44：涨价要提前 30 天公告。';
        $this->upsert('rate_change', $ym, mb_substr($rateKey.'@'.$effectiveFrom, 0, 96), $need === [] ? 'info' : 'warn', $title, $msg, ['rate_key' => $rateKey, 'impact' => $impact], true);

        return $impact;
    }

    /** @return array<string, array{runs: int, points: float, cost: int}> 最近 30 天里用到这个单价的动作 */
    public static function actionWindow(string $rateKey): array
    {
        $from = now()->subDays(30)->format('Y-m-d');
        $model = str_starts_with($rateKey, 'model:') ? substr($rateKey, 6) : null;
        $runKeys = DB::table('cost_entries')->where('day', '>=', $from)->where(function ($w) use ($rateKey, $model): void {
            $w->where('rate_key', $rateKey);
            if ($model !== null) {
                $w->orWhere('model', $model);
            }
        })->distinct()->pluck('run_key')->all();
        $out = [];
        foreach (array_chunk($runKeys, 500) as $chunk) {
            foreach (DB::table('cost_runs')->whereIn('run_key', $chunk)->groupBy('action_key')->selectRaw('action_key, COUNT(*) as runs, SUM(points) as points, SUM(cost_micros) as cost')->get() as $r) {
                $k = (string) $r->action_key;
                $out[$k] = ['runs' => ($out[$k]['runs'] ?? 0) + (int) $r->runs, 'points' => ($out[$k]['points'] ?? 0) + (float) $r->points, 'cost' => ($out[$k]['cost'] ?? 0) + (int) $r->cost];
            }
        }

        return $out;
    }

    /** 每月报表：存一份上月的汇总快照（页面可以随时导出 Excel） */
    public function monthlyReport(string $ym): array
    {
        $summary = [
            'overview' => $this->report->overview($ym)['cards'],
            'actions' => $this->report->actions($ym)['items'],
            'companies' => array_slice($this->report->companies($ym)['items'], 0, 50),
            'models' => $this->report->models($ym)['items'],
            'plans' => $this->report->plans($ym)['items'],
            'services' => $this->report->services($ym)['items'],
            'settings' => $this->settings->all(),
        ];
        $now = now();
        $json = json_encode($summary, JSON_UNESCAPED_UNICODE);
        if (DB::table('cost_reports')->where('month', $ym)->update(['summary' => $json, 'generated_at' => $now, 'updated_at' => $now]) === 0) {
            DB::table('cost_reports')->insertOrIgnore(['month' => $ym, 'summary' => $json, 'generated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
        $c = $summary['overview'];
        $rate = $c['margin_rate'] !== null ? round($c['margin_rate'] * 100, 1).'%' : '—';
        $this->upsert('monthly_report', $ym, 'report', 'info', CostReport::label($ym).' 成本月报已出',
            "点数收入 {$c['revenue_yuan']} 元，变动成本 {$c['charging_cost_yuan']} 元，毛利率 {$rate}；内部企业用掉 {$c['internal_cost_yuan']} 元。到「成本核算 → 总览」选这个月可以导出 Excel。", [], true);

        return $summary;
    }

    /** @param array<string, mixed> $data */
    private function upsert(string $kind, string $ym, string $subject, string $level, string $title, string $message, array $data, bool $reopen = false): int
    {
        $now = now();
        $row = DB::table('cost_alerts')->where('kind', $kind)->where('month', $ym)->where('subject', $subject)->first();
        $fields = ['level' => $level, 'title' => mb_substr($title, 0, 255), 'message' => $message, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_at' => $now];
        if ($row === null) {
            DB::table('cost_alerts')->insertOrIgnore($fields + ['kind' => $kind, 'month' => $ym, 'subject' => $subject, 'status' => 'open', 'created_at' => $now]);

            return 1;
        }
        // 人处理过的不再打开；系统自动关的，条件又出现就重新打开
        if ($row->status === 'done' && ((int) $row->handled_by === 0 || $reopen)) {
            $fields += ['status' => 'open', 'handled_by' => 0, 'handled_at' => null];
        }
        DB::table('cost_alerts')->where('id', $row->id)->update($fields);

        return 1;
    }

    public static function monthOf(Carbon $d): string
    {
        return $d->format('Ym');
    }
}
