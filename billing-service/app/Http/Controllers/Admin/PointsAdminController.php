<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\Points\PointPrices;
use App\Billing\Points\PointsMode;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台「点数」（/api/v1/billing/admin/points/*，平台管理员）：价目表（调价带生效时间，涨价提前 30 天）、
 * 套餐每月送多少点、点数包、按动作的月度汇总（含成本核算器回填的真实成本）。
 */
class PointsAdminController extends Controller
{
    public function __construct(
        private readonly PointPrices $prices,
        private readonly Catalog $catalog,
        private readonly AuditLogger $audit,
    ) {}

    private function operator(Request $r): int
    {
        return (int) $r->attributes->get('user_id', 0);
    }

    public function prices(): JsonResponse
    {
        $history = DB::table('point_prices')->orderBy('sort')->orderBy('action')->orderByDesc('effective_at')->orderByDesc('id')->get()
            ->map(fn ($r) => PointPrices::present($r) + ['status' => (int) $r->status, 'created_by' => (int) $r->created_by])->all();

        return Api::ok([
            'mode' => PointsMode::on(),
            'current' => $this->prices->table(),
            'history' => $history,
            'raise_notice_days' => (int) config('points.raise_notice_days', 30),
        ]);
    }

    public function schedulePrice(Request $request): JsonResponse
    {
        $in = $request->validate([
            'action' => 'required|string|max:48',
            'name' => 'sometimes|nullable|string|max:64',
            'category' => 'sometimes|nullable|string|max:32',
            'unit' => 'sometimes|nullable|string|max:16',
            'points' => 'required|integer|min:0|max:100000',
            'min_points' => 'sometimes|integer|min:0|max:100000',
            'extra_per_chars' => 'sometimes|integer|min:0|max:10000000',
            'extra_points' => 'sometimes|integer|min:0|max:100000',
            'extra_max' => 'sometimes|integer|min:0|max:100000',
            'billable' => 'sometimes|boolean',
            'note' => 'sometimes|nullable|string|max:255',
            'sort' => 'sometimes|integer|min:0|max:100000',
            'effective_at' => 'sometimes|nullable|date',
        ]);
        $in = array_filter($in, static fn ($v) => $v !== null && $v !== '') + (array_key_exists('note', $in) ? ['note' => $in['note']] : []);
        $before = $this->prices->current((string) $in['action']);
        $row = $this->prices->schedule($in, $this->operator($request));
        $this->audit->log($request, 'points.price.schedule', 'point_price', (int) $row->id, $before ? PointPrices::present($before) : null, PointPrices::present($row));

        return Api::ok(PointPrices::present($row));
    }

    public function cancelPrice(Request $request, int $id): JsonResponse
    {
        $this->prices->cancel($id);
        $this->audit->log($request, 'points.price.cancel', 'point_price', $id, null, null);

        return Api::ok(['cancelled' => true]);
    }

    public function monthly(): JsonResponse
    {
        $editions = DB::table('editions')->orderBy('rank')->get(['code', 'name', 'rank', 'sellable']);
        $values = DB::table('point_monthly')->pluck('points', 'edition_code')->all();

        return Api::ok(['items' => $editions->map(fn ($e) => [
            'edition_code' => $e->code, 'name' => $e->name, 'sellable' => (bool) $e->sellable,
            'points' => array_key_exists($e->code, $values) ? (int) $values[$e->code] : 0,
        ])->values()->all()]);
    }

    public function updateMonthly(Request $request): JsonResponse
    {
        $in = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.edition_code' => 'required|string|max:32',
            'items.*.points' => 'required|integer|min:-1|max:100000000',
        ]);
        $before = DB::table('point_monthly')->pluck('points', 'edition_code')->all();
        foreach ($in['items'] as $it) {
            if (! DB::table('editions')->where('code', $it['edition_code'])->exists()) {
                throw BillingException::invalid('UNKNOWN_EDITION', '没有这个版本：'.$it['edition_code']);
            }
            DB::table('point_monthly')->updateOrInsert(['edition_code' => $it['edition_code']], [
                'points' => (int) $it['points'], 'updated_by' => $this->operator($request), 'updated_at' => now(), 'created_at' => now(),
            ]);
        }
        $after = DB::table('point_monthly')->pluck('points', 'edition_code')->all();
        $this->audit->log($request, 'points.monthly.update', 'point_monthly', 'all', $before, $after);

        return $this->monthly();
    }

    public function packs(): JsonResponse
    {
        $rows = DB::table('packs')->where('meter_key', PointsMode::METER)->orderBy('sort')->orderBy('id')->get();

        return Api::ok(['items' => $rows->map(fn ($p) => [
            'code' => $p->code, 'name' => $p->name, 'points' => (int) $p->amount, 'price_cents' => (int) $p->price_cents,
            'validity' => $p->validity, 'min_edition_rank' => (int) $p->min_edition_rank, 'status' => (int) $p->status, 'sort' => (int) $p->sort,
        ])->all()]);
    }

    public function updatePacks(Request $request): JsonResponse
    {
        $in = $request->validate([
            'items' => 'required|array|min:1|max:20',
            'items.*.code' => ['required', 'string', 'max:48', 'regex:/^[A-Z0-9_]{3,48}$/'],
            'items.*.name' => 'required|string|max:64',
            'items.*.points' => 'required|integer|min:1|max:100000000',
            'items.*.price_cents' => 'required|integer|min:1|max:100000000000',
            'items.*.status' => 'required|in:0,1',
            'items.*.sort' => 'sometimes|integer|min:0|max:100000',
        ]);
        $before = DB::table('packs')->where('meter_key', PointsMode::METER)->get()->keyBy('code')->map(fn ($p) => [(int) $p->amount, (int) $p->price_cents, (int) $p->status])->all();
        foreach ($in['items'] as $it) {
            $existing = DB::table('packs')->where('code', $it['code'])->first();
            if ($existing !== null && $existing->meter_key !== PointsMode::METER) {
                throw BillingException::conflict('PACK_CODE_TAKEN', '这个编码已经被别的资源包占用：'.$it['code']);
            }
            DB::table('packs')->updateOrInsert(['code' => $it['code']], [
                'name' => $it['name'], 'meter_key' => PointsMode::METER, 'amount' => (int) $it['points'], 'price_cents' => (int) $it['price_cents'],
                // 点数包 12 个月有效，套餐到期不作废；免费版也能买
                'validity' => '12M', 'min_edition_rank' => 0, 'status' => (int) $it['status'], 'sort' => (int) ($it['sort'] ?? ($existing->sort ?? 100)),
                'updated_at' => now(), 'created_at' => $existing->created_at ?? now(),
            ]);
        }
        $this->catalog->flush();
        $after = DB::table('packs')->where('meter_key', PointsMode::METER)->get()->keyBy('code')->map(fn ($p) => [(int) $p->amount, (int) $p->price_cents, (int) $p->status])->all();
        $this->audit->log($request, 'points.packs.update', 'pack', 'points', $before, $after);

        return $this->packs();
    }

    /** 按动作的月度汇总：次数、扣了多少点、退回几次、成本核算器回填的真实成本 */
    public function report(Request $request): JsonResponse
    {
        $in = $request->validate(['month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?\d{2}$/']]);
        $m = preg_replace('/\D/', '', (string) ($in['month'] ?? now()->format('Ym')));
        $from = Carbon::create((int) substr($m, 0, 4), (int) substr($m, 4, 2), 1, 0, 0, 0);
        $rows = DB::table('point_events')->where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth())
            ->whereIn('kind', ['CHARGE', 'RELEASE'])->where('exempt', false)
            ->select('action', 'kind', DB::raw('COUNT(*) as n'), DB::raw('SUM(points) as points'), DB::raw('SUM(COALESCE(cost_micros,0)) as cost'), DB::raw('SUM(CASE WHEN cost_micros IS NULL THEN 0 ELSE 1 END) as costed'))
            ->groupBy('action', 'kind')->get();
        $names = DB::table('point_prices')->pluck('name', 'action')->all();
        $out = [];
        foreach ($rows as $r) {
            $k = (string) ($r->action ?? '');
            $out[$k] ??= ['action' => $r->action, 'name' => $names[$k] ?? ($k ?: '其他'), 'charges' => 0, 'points' => 0.0, 'refunds' => 0, 'cost_micros' => 0, 'costed' => 0];
            if ($r->kind === 'CHARGE') {
                $out[$k]['charges'] += (int) $r->n;
                $out[$k]['points'] += -(float) $r->points;
                $out[$k]['cost_micros'] += (int) $r->cost;
                $out[$k]['costed'] += (int) $r->costed;
            } else {
                $out[$k]['refunds'] += (int) $r->n;
            }
        }

        return Api::ok(['month' => $from->format('Y-m'), 'items' => array_values($out)]);
    }
}
