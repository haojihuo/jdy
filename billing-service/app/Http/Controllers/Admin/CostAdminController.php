<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Cost\CostAlerts;
use App\Billing\Cost\CostCollector;
use App\Billing\Cost\CostDefaults;
use App\Billing\Cost\CostReport;
use App\Billing\Cost\CostSettings;
use App\Billing\Cost\CostSources;
use App\Billing\Cost\Money;
use App\Billing\Cost\PriceCatalog;
use App\Billing\Cost\RateBook;
use App\Billing\Support\Api;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台端「成本核算」（路由 routes/cost.php）。读接口全部只读；写的只有本模块自己的单价、参考价目、分摊规则、设置、预警状态，都记审计。
 * 金额回「元」（保留 2～4 位小数），点数回原值。
 */
class CostAdminController extends Controller
{
    public function __construct(
        private readonly CostReport $report,
        private readonly CostSettings $settings,
        private readonly CostCollector $collector,
        private readonly CostAlerts $alerts,
        private readonly AuditLogger $audit,
    ) {
        CostDefaults::ensure();
    }

    private function ym(Request $request): string
    {
        $request->validate(['month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?(0[1-9]|1[0-2])$/']]);

        return CostReport::month($request->query('month'));
    }

    public function overview(Request $request): JsonResponse
    {
        return Api::ok($this->report->overview($this->ym($request)));
    }

    public function companies(Request $request): JsonResponse
    {
        $request->validate(['sort' => 'sometimes|nullable|in:cost,revenue,margin']);

        return Api::ok($this->report->companies($this->ym($request), (string) ($request->query('sort') ?: 'cost')));
    }

    public function company(Request $request, string $id): JsonResponse
    {
        return Api::ok($this->report->company($this->ym($request), (int) $id));
    }

    public function actions(Request $request): JsonResponse
    {
        $ym = $this->ym($request);

        return Api::ok($this->report->actions($ym) + ['price_source' => (new PriceCatalog)->source(), 'points_mode' => $this->report->pointsMode($ym)]);
    }

    public function models(Request $request): JsonResponse
    {
        return Api::ok($this->report->models($this->ym($request)));
    }

    public function services(Request $request): JsonResponse
    {
        return Api::ok($this->report->services($this->ym($request)));
    }

    public function plans(Request $request): JsonResponse
    {
        return Api::ok($this->report->plans($this->ym($request)));
    }

    public function sources(Request $request): JsonResponse
    {
        return Api::ok(['items' => CostSources::withStats($this->ym($request)), 'last_sync' => $this->settings->get('sync.last')]);
    }

    // ---------------------------------------------------------------- 单价

    public function rates(): JsonResponse
    {
        $today = now()->format('Y-m-d');
        $used = DB::table('cost_entries')->where('day', '>=', now()->subDays(30)->format('Y-m-d'))->groupBy('rate_key')
            ->selectRaw('rate_key, COUNT(*) as n, SUM(cost_micros) as cost')->get()->keyBy('rate_key');
        $out = [];
        foreach (DB::table('cost_rates')->orderBy('category')->orderBy('rate_key')->orderByDesc('effective_from')->orderByDesc('id')->get()->groupBy('rate_key') as $key => $list) {
            $current = $list->first(fn ($r) => (string) $r->effective_from <= $today) ?? $list->last();
            $pending = $list->filter(fn ($r) => (string) $r->effective_from > $today)->sortBy('effective_from')->first();
            $out[] = [
                'rate_key' => $key, 'current' => self::rateOut($current), 'pending' => $pending !== null ? self::rateOut($pending) : null,
                'history' => $list->map(fn ($r) => self::rateOut($r))->values()->all(),
                'used_30d' => ['entries' => (int) ($used[$key]->n ?? 0), 'cost_yuan' => Money::yuan((int) ($used[$key]->cost ?? 0), 4)],
            ];
        }
        $order = ['model' => 0, 'api' => 1, 'storage' => 2, 'self' => 3];
        usort($out, fn ($a, $b) => [$order[$a['current']['category']] ?? 9, $a['rate_key']] <=> [$order[$b['current']['category']] ?? 9, $b['rate_key']]);

        return Api::ok(['items' => $out]);
    }

    /** @return array<string, mixed> */
    private static function rateOut(object $r): array
    {
        return [
            'id' => (int) $r->id, 'rate_key' => $r->rate_key, 'category' => $r->category, 'name' => $r->name, 'pricing' => $r->pricing, 'unit_label' => $r->unit_label,
            'in_miss_yuan' => Money::yuan((int) $r->in_miss_micros, 6), 'in_hit_yuan' => Money::yuan((int) $r->in_hit_micros, 6),
            'out_yuan' => Money::yuan((int) $r->out_micros, 6), 'unit_yuan' => Money::yuan((int) $r->unit_micros, 6),
            'peak_multiplier' => (float) $r->peak_multiplier, 'peak_windows' => $r->peak_windows, 'effective_from' => (string) $r->effective_from,
            'is_estimate' => (bool) $r->is_estimate, 'source_note' => $r->source_note, 'created_by' => (int) $r->created_by, 'created_at' => (string) $r->created_at,
        ];
    }

    /** @return array<string, mixed> */
    private function rateInput(Request $request): array
    {
        $in = $request->validate([
            'rate_key' => ['required', 'string', 'max:64', 'regex:/^(model|api|storage|self):[A-Za-z0-9._\-]{1,56}$/'],
            'name' => 'sometimes|nullable|string|max:64',
            'pricing' => 'sometimes|nullable|in:tokens,unit',
            'unit_label' => 'sometimes|nullable|string|max:32',
            'in_miss_yuan' => 'sometimes|nullable|numeric|min:0|max:100000',
            'in_hit_yuan' => 'sometimes|nullable|numeric|min:0|max:100000',
            'out_yuan' => 'sometimes|nullable|numeric|min:0|max:100000',
            'unit_yuan' => 'sometimes|nullable|numeric|min:0|max:100000',
            'peak_multiplier' => 'sometimes|nullable|numeric|min:1|max:10',
            'peak_windows' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[1-7]-[1-7]\s+\d{2}:\d{2}-\d{2}:\d{2}(,\d{2}:\d{2}-\d{2}:\d{2})*$/'],
            'effective_from' => 'sometimes|nullable|date_format:Y-m-d',
            'is_estimate' => 'sometimes|boolean',
            'source_note' => 'sometimes|nullable|string|max:255',
        ]);
        $key = (string) $in['rate_key'];
        $prev = DB::table('cost_rates')->where('rate_key', $key)->orderByDesc('effective_from')->orderByDesc('id')->first();
        $category = explode(':', $key, 2)[0];
        $pricing = (string) ($in['pricing'] ?? $prev->pricing ?? ($category === 'model' ? 'tokens' : 'unit'));
        $pick = static fn (string $f, string $col) => array_key_exists($f, $in) && $in[$f] !== null ? Money::micros((float) $in[$f]) : (int) ($prev->{$col} ?? 0);

        return [
            'rate_key' => $key, 'category' => $category === 'self' ? 'self' : $category, 'name' => (string) ($in['name'] ?? $prev->name ?? $key),
            'pricing' => $pricing, 'unit_label' => (string) ($in['unit_label'] ?? $prev->unit_label ?? ($pricing === 'tokens' ? '元/百万词元' : '元/次')),
            'in_miss_micros' => $pick('in_miss_yuan', 'in_miss_micros'), 'in_hit_micros' => $pick('in_hit_yuan', 'in_hit_micros'),
            'out_micros' => $pick('out_yuan', 'out_micros'), 'unit_micros' => $pick('unit_yuan', 'unit_micros'),
            'peak_multiplier' => (float) ($in['peak_multiplier'] ?? $prev->peak_multiplier ?? 1),
            'peak_windows' => array_key_exists('peak_windows', $in) ? ($in['peak_windows'] ?: null) : ($prev->peak_windows ?? null),
            'effective_from' => (string) ($in['effective_from'] ?? now()->format('Y-m-d')),
            'is_estimate' => (bool) ($in['is_estimate'] ?? $prev->is_estimate ?? true),
            'source_note' => $in['source_note'] ?? $prev->source_note ?? null,
        ];
    }

    /** 新的一版单价写进去 → 从生效日起重算 → 比较改前改后 → 出调价建议 */
    private function applyRate(Request $request, array $row): array
    {
        $before = CostAlerts::actionWindow($row['rate_key']);
        $old = DB::table('cost_rates')->where('rate_key', $row['rate_key'])->where('effective_from', $row['effective_from'])->first();
        $now = now();
        $uid = (int) $request->attributes->get('user_id', 0);
        if ($old !== null) {
            DB::table('cost_rates')->where('id', $old->id)->update($row + ['created_by' => $uid, 'updated_at' => $now]);
        } else {
            DB::table('cost_rates')->insert($row + ['created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]);
        }
        $from = min($row['effective_from'], now()->format('Y-m-d'));
        $re = $this->collector->recomputeRate($row['rate_key'], $from);
        $impact = $this->alerts->rateChanged($row['rate_key'], $row['name'], $row['effective_from'], $before);

        return ['recomputed' => $re, 'impact' => $impact, 'old' => $old];
    }

    public function saveRate(Request $request): JsonResponse
    {
        $row = $this->rateInput($request);
        $out = DB::transaction(fn () => $this->applyRate($request, $row));
        $this->audit->log($request, 'cost.rate.save', 'cost_rate', $row['rate_key'], $out['old'], $row);
        // 重算到的每个月都重新查一遍预警（补了单价的「没有单价」会自动关）
        $m = \Illuminate\Support\Carbon::parse(min($row['effective_from'], now()->format('Y-m-d')))->startOfMonth();
        for ($i = 0; $i < 12 && $m->format('Ym') <= now()->format('Ym'); $i++, $m->addMonth()) {
            $this->alerts->evaluate($m->format('Ym'));
        }

        return Api::ok(['recomputed' => $out['recomputed'], 'impact' => $out['impact']], '单价已保存，已按新单价重算');
    }

    /** 试算：在事务里真的改一遍、算出影响，然后整个回滚，什么也不留下 */
    public function previewRate(Request $request): JsonResponse
    {
        $row = $this->rateInput($request);
        // 试算最多往回看 30 天，免得一次回滚太大
        $row['effective_from'] = max($row['effective_from'], now()->subDays(30)->format('Y-m-d'));
        DB::beginTransaction();
        try {
            $out = $this->applyRate($request, $row);
        } finally {
            DB::rollBack();
        }

        return Api::ok(['impact' => $out['impact'], 'entries' => $out['recomputed']['entries']]);
    }

    // ---------------------------------------------------------------- 参考价目表

    public function priceTable(): JsonResponse
    {
        $cat = new PriceCatalog;
        $items = array_values(array_map(fn ($a) => [
            'action_key' => $a->action_key, 'name' => $a->name, 'category' => $a->category, 'basis' => $a->basis, 'points' => $a->points,
            'min_points' => $a->min_points, 'extra_per' => $a->extra_per, 'extra_points' => $a->extra_points, 'extra_max' => $a->extra_max,
            'unit_label' => $a->unit_label, 'note' => $a->note, 'price_source' => $a->price_source,
        ], $cat->all()));

        return Api::ok(['items' => $items, 'source' => $cat->source(), 'editable' => $cat->source() === 'cost_actions']);
    }

    public function savePrice(Request $request, string $key): JsonResponse
    {
        if (PriceCatalog::pointPricesReady()) {
            return Api::fail('COST_PRICE_OWNED_BY_POINTS', '统一点数的价目表已经启用，请到「点数价目」里调价（这里只读）', 409);
        }
        $in = $request->validate([
            'points' => 'required|numeric|min:0|max:100000',
            'min_points' => 'sometimes|numeric|min:0|max:100000',
            'extra_per_10k' => 'sometimes|numeric|min:0|max:1000',
            'note' => 'sometimes|nullable|string|max:255',
        ]);
        $row = DB::table('cost_actions')->where('action_key', $key)->first();
        if ($row === null) {
            return Api::fail('NOT_FOUND', '价目表里没有这个动作', 404);
        }
        if ($row->basis === 'free' && (float) $in['points'] > 0) {
            return Api::fail('VALIDATION_FAILED', '这是不扣点的动作，不能设点数', 422);
        }
        $upd = ['points' => $in['points'], 'updated_by' => (int) $request->attributes->get('user_id', 0), 'updated_at' => now()];
        foreach (['min_points', 'extra_per_10k', 'note'] as $f) {
            if (array_key_exists($f, $in)) {
                $upd[$f] = $in[$f];
            }
        }
        DB::table('cost_actions')->where('id', $row->id)->update($upd);
        $n = $this->collector->repriceAction($key, now()->startOfMonth()->format('Y-m-d'));
        $this->audit->log($request, 'cost.price.save', 'cost_action', $key, $row, $upd);
        $this->alerts->evaluate(now()->format('Ym'));

        return Api::ok(['repriced_runs' => $n], '已保存，本月的动作已按新点数重估');
    }

    // ---------------------------------------------------------------- 分摊规则 / 设置

    public function allocation(Request $request): JsonResponse
    {
        $request->validate(['rule' => 'sometimes|nullable|in:calls,users,even', 'include_internal' => 'sometimes|nullable|in:0,1,true,false']);
        $rule = $request->query('rule') ?: null;
        $inc = $request->query('include_internal');
        $inc = $inc === null || $inc === '' ? null : filter_var($inc, FILTER_VALIDATE_BOOLEAN);

        return Api::ok([
            'fixed_costs' => $this->settings->get('fixed_costs'),
            'allocation_rule' => $this->settings->get('allocation_rule'),
            'allocate_internal' => (bool) $this->settings->get('allocate_internal'),
            'preview' => $this->report->allocationPreview($this->ym($request), $rule, $inc),
        ]);
    }

    public function saveAllocation(Request $request): JsonResponse
    {
        $in = $request->validate([
            'fixed_costs' => 'required|array|max:20',
            'fixed_costs.*.name' => 'required|string|max:32',
            'fixed_costs.*.monthly_yuan' => 'required|numeric|min:0|max:10000000',
            'fixed_costs.*.is_estimate' => 'sometimes|boolean',
            'fixed_costs.*.note' => 'sometimes|nullable|string|max:120',
            'allocation_rule' => 'required|in:calls,users,even',
            'allocate_internal' => 'required|boolean',
        ]);
        $before = ['fixed_costs' => $this->settings->get('fixed_costs'), 'allocation_rule' => $this->settings->get('allocation_rule'), 'allocate_internal' => $this->settings->get('allocate_internal')];
        $uid = (int) $request->attributes->get('user_id', 0);
        $fixed = array_map(fn (array $f): array => ['name' => $f['name'], 'monthly_yuan' => round((float) $f['monthly_yuan'], 2),
            'is_estimate' => (bool) ($f['is_estimate'] ?? false), 'note' => $f['note'] ?? ''], $in['fixed_costs']);
        $this->settings->put('fixed_costs', $fixed, $uid);
        $this->settings->put('allocation_rule', $in['allocation_rule'], $uid);
        $this->settings->put('allocate_internal', (bool) $in['allocate_internal'], $uid);
        $this->audit->log($request, 'cost.allocation.save', 'cost_settings', 'allocation', $before, $in);

        return Api::ok(null, '分摊规则已保存');
    }

    public function settings(): JsonResponse
    {
        return Api::ok($this->settings->all() + ['points_mode' => $this->report->pointsMode(), 'price_source' => (new PriceCatalog)->source()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $in = $request->validate([
            'point_yuan' => 'sometimes|numeric|min:0.001|max:10',
            'target_multiple' => 'sometimes|numeric|min:1|max:50',
            'company_alert_yuan' => 'sometimes|numeric|min:0|max:10000000',
        ]);
        $before = $this->settings->all();
        $uid = (int) $request->attributes->get('user_id', 0);
        foreach ($in as $k => $v) {
            $this->settings->put($k, (float) $v, $uid);
        }
        $this->audit->log($request, 'cost.settings.save', 'cost_settings', 'settings', $before, $in);
        $this->alerts->evaluate(now()->format('Ym'));

        return Api::ok($this->settings->all(), '已保存');
    }

    // ---------------------------------------------------------------- 预警 / 报表 / 同步

    public function alerts(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|in:open,done,all', 'kind' => 'sometimes|nullable|string|max:32', 'page' => 'sometimes|integer|min:1']);
        $q = DB::table('cost_alerts');
        $status = $in['status'] ?? 'open';
        if ($status !== 'all') {
            $q->where('status', $status);
        }
        if (! empty($in['kind'])) {
            $q->where('kind', $in['kind']);
        }
        $total = (clone $q)->count();
        $page = (int) ($in['page'] ?? 1);
        $rows = $q->orderByRaw("CASE level WHEN 'danger' THEN 0 WHEN 'warn' THEN 1 ELSE 2 END")->orderByDesc('updated_at')->offset(($page - 1) * 50)->limit(50)->get();

        return Api::ok(['items' => $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'kind' => $r->kind, 'month' => CostReport::label((string) $r->month), 'subject' => $r->subject, 'level' => $r->level,
            'title' => $r->title, 'message' => $r->message, 'data' => json_decode((string) $r->data, true), 'status' => $r->status,
            'handled_by' => (int) $r->handled_by, 'handled_at' => $r->handled_at, 'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at,
        ])->all(), 'total' => $total, 'counts' => DB::table('cost_alerts')->where('status', 'open')->groupBy('level')->selectRaw('level, COUNT(*) as n')->pluck('n', 'level')]);
    }

    public function doneAlert(Request $request, int $id): JsonResponse
    {
        $row = DB::table('cost_alerts')->where('id', $id)->first();
        if ($row === null) {
            return Api::fail('NOT_FOUND', '没有这条预警', 404);
        }
        DB::table('cost_alerts')->where('id', $id)->update(['status' => 'done', 'handled_by' => (int) $request->attributes->get('user_id', 0), 'handled_at' => now(), 'updated_at' => now()]);
        $this->audit->log($request, 'cost.alert.done', 'cost_alert', $id, ['status' => $row->status], ['status' => 'done']);

        return Api::ok(null, '已标记处理');
    }

    public function reports(): JsonResponse
    {
        return Api::ok(['items' => DB::table('cost_reports')->orderByDesc('month')->limit(24)->get()->map(function ($r) {
            $s = json_decode((string) $r->summary, true);

            return ['month' => CostReport::label((string) $r->month), 'generated_at' => (string) $r->generated_at, 'overview' => $s['overview'] ?? null];
        })->all()]);
    }

    /** 导出：页面拿这份数据在浏览器里生成 Excel（每个视图一张表） */
    public function export(Request $request): JsonResponse
    {
        $ym = $this->ym($request);
        $ov = $this->report->overview($ym);
        $c = $ov['cards'];
        $pct = static fn ($v) => $v === null ? '—' : round($v * 100, 1).'%';
        $sheets = [];
        $sheets[] = ['name' => '总览', 'columns' => ['项目', '数值', '说明'], 'rows' => [
            ['月份', $ov['month'], ''],
            ['点数（收费企业）', $c['points'], match ($ov['points_mode']) { 'ledger' => '统一点数扣点流水', 'mixed' => $ov['ledger_since'].' 以前按价目表估，之后按实扣', default => '按价目表估算' }],
            ['点数收入（元）', $c['revenue_yuan'], '点数 × 每点 '.$ov['settings']['point_yuan'].' 元'],
            ['变动成本·收费企业（元）', $c['charging_cost_yuan'], '模型 + 第三方接口'],
            ['动作毛利（元）', $c['margin_yuan'], '点数收入 − 变动成本'],
            ['毛利率', $pct($c['margin_rate']), '目标：收入 ≥ 成本 × '.$ov['settings']['target_multiple']],
            ['内部企业用掉（元）', $c['internal_cost_yuan'], '平台、内部无限版、沙箱，不收费'],
            ['存储成本（元）', $c['storage_cost_yuan'], ''],
            ['固定成本（元）', $c['fixed_cost_yuan'], '服务器、CDN 等；当月按已过天数折算'],
            ['订单实收（元）', $c['cash_yuan'], '套餐、点数包等到账'],
            ['全口径利润（元）', $c['all_in_profit_yuan'], '实收 − 变动 − 存储 − 固定'],
        ]];
        $sheets[] = ['name' => '按企业', 'columns' => ['企业编号', '企业', '套餐', '收费', '动作次数', '点数', '点数收入', '变动成本', '存储', '固定分摊', '总成本', '动作毛利', '倍数', '实收', '全口径'],
            'rows' => array_map(fn ($r) => [$r['company_id'], $r['name'], $r['edition_name'], $r['charging'] ? '是' : '否', $r['runs'], $r['points'], $r['revenue_yuan'], $r['variable_cost_yuan'],
                $r['storage_cost_yuan'], $r['fixed_alloc_yuan'], $r['total_cost_yuan'], $r['margin_yuan'], $r['multiple'], $r['cash_yuan'], $r['all_in_yuan']], $this->report->companies($ym)['items'])];
        $sheets[] = ['name' => '按动作', 'columns' => ['动作', '现价（点）', '次数', '点数', '点数收入', '成本', '每次成本', '倍数', '毛利率', '建议点数', '建议'],
            'rows' => array_map(fn ($r) => [$r['name'], $r['current_points'], $r['runs'], $r['points'], $r['revenue_yuan'], $r['cost_yuan'], $r['avg_cost_yuan'], $r['multiple'],
                $pct($r['margin_rate']), $r['suggested_points'], $r['suggestion']], $this->report->actions($ym)['items'])];
        $sheets[] = ['name' => '按模型', 'columns' => ['模型', '调用次数', '高峰次数', '输入词元', '命中缓存', '输出词元', '成本', '每次', '每万词元', '分到的收入', '倍数', '单价估算'],
            'rows' => array_map(fn ($r) => [$r['model'], $r['calls'], $r['peak_calls'], $r['tokens_in'], $r['tokens_hit'], $r['tokens_out'], $r['cost_yuan'], $r['avg_call_yuan'],
                $r['per_10k_tokens_yuan'], $r['revenue_yuan'], $r['multiple'], $r['is_estimate'] ? '估算' : ''], $this->report->models($ym)['items'])];
        $sheets[] = ['name' => '按套餐', 'columns' => ['套餐', '企业数', '动作次数', '点数', '点数收入', '变动成本', '存储', '固定分摊', '实收'],
            'rows' => array_map(fn ($r) => [$r['plan'], $r['companies'], $r['runs'], $r['points'], $r['revenue_yuan'], $r['variable_cost_yuan'], $r['storage_cost_yuan'], $r['fixed_alloc_yuan'], $r['cash_yuan']], $this->report->plans($ym)['items'])];
        $sheets[] = ['name' => '按服务', 'columns' => ['服务', '明细条数', '动作次数', '点数', '点数收入', '成本', '倍数'],
            'rows' => array_map(fn ($r) => [$r['service'], $r['entries'], $r['runs'], $r['points'], $r['revenue_yuan'], $r['cost_yuan'], $r['multiple']], $this->report->services($ym)['items'])];
        $sheets[] = ['name' => '按天', 'columns' => ['日期', '成本', '点数', '点数折合'],
            'rows' => array_map(fn ($r) => [$r['day'], $r['cost_yuan'], $r['points'], $r['points_yuan']], $ov['daily'])];
        $sheets[] = ['name' => '月度趋势', 'columns' => ['月份', '点数收入', '变动成本（收费企业）', '变动成本（全部）', '毛利', '毛利率'],
            'rows' => array_map(fn ($r) => [$r['month'], $r['revenue_yuan'], $r['cost_yuan'], $r['all_cost_yuan'], $r['margin_yuan'], $pct($r['margin_rate'])], $ov['trend'])];
        $this->audit->log($request, 'cost.export', 'cost_report', $ym, null, ['sheets' => count($sheets)]);

        return Api::ok(['month' => $ov['month'], 'filename' => '成本核算-'.$ov['month'].'.xlsx', 'sheets' => $sheets]);
    }

    public function sync(Request $request): JsonResponse
    {
        $lock = Cache::lock('cost:sync', 120);
        if (! $lock->get()) {
            return Api::fail('COST_SYNC_RUNNING', '正在同步，稍等一会儿再点', 409);
        }
        try {
            $s = $this->collector->sync(5);
            $s['alerts'] = $this->alerts->evaluate(now()->format('Ym'));
        } catch (Throwable $e) {
            Log::error('cost.sync_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return Api::fail('COST_SYNC_FAILED', '同步失败，请看 billing 日志', 500);
        } finally {
            $lock->release();
        }

        return Api::ok($s, '已同步');
    }

    // ---------------------------------------------------------------- 埋点上报（内部）

    public function ingestEvent(Request $request): JsonResponse
    {
        $now = now();
        $in = $request->validate([
            'company_id' => 'sometimes|integer|min:0',
            'rate_key' => ['required', 'string', 'max:64', 'regex:/^(model|api|storage|self):[A-Za-z0-9._\-]{1,56}$/'],
            'qty' => 'sometimes|numeric|min:0',
            'action_key' => 'sometimes|nullable|string|max:48|regex:/^[a-z0-9_]+$/',
            'idempotency_key' => 'required|string|max:80',
            // 只收最近 40 天到现在（允许 5 分钟时钟误差）
            'occurred_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:'.$now->copy()->subDays(40)->toDateTimeString(), 'before_or_equal:'.$now->copy()->addMinutes(5)->toDateTimeString()],
            'user_id' => 'sometimes|integer|min:0',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:128',
        ]);
        $service = (string) $request->attributes->get('service', '');
        if ($service === '') {
            return Api::fail('BILLING_FORBIDDEN', '成本上报口令不对', 403);
        }
        // 单次数量上限按单价类别：第三方接口一次最多 1 万次（条、张、段），别的 10 万
        $cat = explode(':', (string) $in['rate_key'], 2)[0];
        $max = $cat === 'api' ? 10000 : 100000;
        if ((float) ($in['qty'] ?? 1) > $max) {
            return Api::fail('VALIDATION_FAILED', "数量太大：这类成本一次最多报 {$max}", 422);
        }
        $cid = (int) ($in['company_id'] ?? 0);
        if ($cid > 0 && ! DB::table('subscriptions')->where('company_id', $cid)->exists() && ! DB::table('company_settings')->where('company_id', $cid)->exists()) {
            return Api::fail('VALIDATION_FAILED', '没有这家企业（平台自己付的填 0）', 422);
        }
        $ok = $this->collector->ingestEvent($in + ['service' => $service]);

        return Api::ok(['recorded' => $ok], $ok ? '已记' : '已经记过');
    }
}
