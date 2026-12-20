<?php

namespace App\Http\Controllers;

use App\Billing\Partner\AttributionService;
use App\Billing\Points\PointPrices;
use App\Billing\Points\PointsMode;
use App\Billing\Points\PointsService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 各服务按「动作」扣点（/api/v1/internal/billing/points/*，X-Billing-Internal-Token + X-Company-Id + X-User-Id + X-Service-Name）。
 * 点数由 billing 按价目表算，各服务只报「动作 + 单位数 + 幂等键」，不自己算价。
 *
 *   POST /points/hold     开工前冻结（不够 402 QUOTA_EXCEEDED，data.meter = points）；同一个幂等键重试返回同一笔冻结
 *   POST /points/settle   做成了，按冻结时锁定的价结算（同一笔冻结只结算一次）
 *   POST /points/cancel   没做成，全退
 *   POST /points/quote    只报价不冻结
 *   GET  /points/prices   当前价目表
 *   GET  /points/feed     成本核算器：按 id 顺序读点数流水（扣点 / 退回）
 *   POST /points/costs    成本核算器：给某一笔扣点回填真实成本
 * 委托（X-Delegate-Id）照 /reserve 的规则改记到付款企业。
 */
class PointsInternalController extends Controller
{
    public function __construct(
        private readonly PointsService $points,
        private readonly PointPrices $prices,
        private readonly AttributionService $attribution,
    ) {}

    private function companyId(Request $request): int
    {
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少 X-Company-Id');
        }

        return $cid;
    }

    private function service(Request $request): string
    {
        return (string) $request->attributes->get('service', '');
    }

    public function hold(Request $request): JsonResponse
    {
        $in = $request->validate([
            'action' => 'required|string|max:48',
            'units' => 'sometimes|numeric|min:0|max:100000',
            'chars' => 'sometimes|integer|min:0',
            'hold_points' => 'sometimes|integer|min:0|max:1000000',
            'idempotency_key' => 'required|string|max:120',
            'ttl_seconds' => 'sometimes|integer|min:60|max:'.(int) config('billing.reservation_ttl_max'),
            'request_id' => 'sometimes|nullable|string|max:128',
            'description' => 'sometimes|nullable|string|max:200',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:128',
            'payer_company_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $cid = $this->companyId($request);
        $payer = $request->input('payer_company_id');
        $attr = $this->attribution->resolve($cid, (int) $request->attributes->get('user_id', 0), $request->headers->get('X-Delegate-Id'), is_numeric($payer) ? (int) $payer : null);
        $in['user_id'] = (int) $request->attributes->get('user_id', 0);
        if (($attr['source'] ?? 'SELF') !== 'SELF' && trim((string) ($in['description'] ?? '')) !== '' && $attr['delegation_id'] !== null) {
            $in['description'] = mb_substr($in['description'].'（服务商代为搭建）', 0, 200);
        }
        $r = $this->points->hold((int) $attr['company_id'], $in, $this->service($request), [
            'origin_company_id' => $attr['origin_company_id'], 'delegation_id' => $attr['delegation_id'],
        ]);
        if (($attr['source'] ?? 'SELF') !== 'SELF') {
            $r['billed_company_id'] = (int) $attr['company_id'];
        }

        return Api::ok($r);
    }

    public function settle(Request $request): JsonResponse
    {
        $in = $request->validate([
            'hold_id' => 'required|integer|min:1',
            'units' => 'sometimes|numeric|min:0|max:100000',
            'chars' => 'sometimes|integer|min:0',
            'add_points' => 'sometimes|integer|min:0|max:100000',
            'description' => 'sometimes|nullable|string|max:200',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:128',
        ]);
        $in['user_id'] = (int) $request->attributes->get('user_id', 0);

        return Api::ok($this->points->settle($this->companyId($request), (int) $in['hold_id'], $in, $this->service($request)));
    }

    public function cancel(Request $request): JsonResponse
    {
        $in = $request->validate(['hold_id' => 'required|integer|min:1']);

        return Api::ok($this->points->cancel($this->companyId($request), (int) $in['hold_id']));
    }

    public function quote(Request $request): JsonResponse
    {
        $in = $request->validate([
            'action' => 'required|string|max:48',
            'units' => 'sometimes|numeric|min:0|max:100000',
            'chars' => 'sometimes|integer|min:0',
        ]);

        return Api::ok($this->points->quote($this->companyId($request), $in['action'], (float) ($in['units'] ?? 1), (int) ($in['chars'] ?? 0)));
    }

    public function prices(): JsonResponse
    {
        return Api::ok(['mode' => PointsMode::on(), 'prices' => $this->prices->table()]);
    }

    /** 成本核算器读流水：after_id 之后的扣点 / 退回（按 id 升序） */
    public function feed(Request $request): JsonResponse
    {
        $in = $request->validate([
            'after_id' => 'sometimes|integer|min:0',
            'limit' => 'sometimes|integer|min:1|max:1000',
            'kinds' => 'sometimes|string|max:64',
        ]);
        $kinds = array_values(array_filter(explode(',', strtoupper((string) ($in['kinds'] ?? 'CHARGE,RELEASE')))));
        $rows = DB::table('point_events')->where('id', '>', (int) ($in['after_id'] ?? 0))->whereIn('kind', $kinds)
            ->orderBy('id')->limit((int) ($in['limit'] ?? 200))->get();

        return Api::ok(['items' => $rows->map(fn ($e) => [
            'id' => (int) $e->id, 'company_id' => (int) $e->company_id, 'user_id' => (int) $e->user_id, 'kind' => $e->kind,
            'action' => $e->action, 'units' => (float) $e->units, 'points' => (float) $e->points, 'price_id' => $e->price_id === null ? null : (int) $e->price_id,
            'service' => $e->service, 'request_id' => $e->request_id, 'ref_type' => $e->ref_type, 'ref_id' => $e->ref_id,
            'reservation_id' => $e->reservation_id === null ? null : (int) $e->reservation_id, 'ledger_id' => $e->ledger_id === null ? null : (int) $e->ledger_id,
            'origin_company_id' => $e->origin_company_id === null ? null : (int) $e->origin_company_id, 'delegation_id' => $e->delegation_id,
            'exempt' => (bool) $e->exempt, 'cost_micros' => $e->cost_micros === null ? null : (int) $e->cost_micros,
            'created_at' => Carbon::parse($e->created_at)->toIso8601String(),
        ])->all(), 'next_after_id' => (int) ($rows->last()->id ?? ($in['after_id'] ?? 0))]);
    }

    /** 成本核算器回填真实成本：按流水 id，或按 request_id（同一请求的扣点那一笔） */
    public function cost(Request $request): JsonResponse
    {
        $in = $request->validate([
            'event_id' => 'required_without:request_id|nullable|integer|min:1',
            'request_id' => 'required_without:event_id|nullable|string|max:128',
            'cost_micros' => 'required|integer|min:0',
            'detail' => 'sometimes|nullable|array',
        ]);
        $q = DB::table('point_events')->where('kind', 'CHARGE');
        $q = ! empty($in['event_id']) ? $q->where('id', (int) $in['event_id']) : $q->where('request_id', (string) $in['request_id']);
        $n = $q->update([
            'cost_micros' => (int) $in['cost_micros'],
            'cost_detail' => isset($in['detail']) ? json_encode($in['detail'], JSON_UNESCAPED_UNICODE) : null,
            'cost_recorded_at' => now(),
        ]);

        return Api::ok(['updated' => $n]);
    }
}
