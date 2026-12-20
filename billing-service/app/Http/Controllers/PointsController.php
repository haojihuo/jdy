<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Points\PointEvents;
use App\Billing\Points\PointPrices;
use App\Billing\Points\PointsMode;
use App\Billing\Points\PointsService;
use App\Billing\Points\PointsTopup;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 企业端「点数」（网关 /api/v1/billing/points/*）：只看 / 只改自己企业（企业号来自网关上下文，不收请求里的企业号）。
 *  - 概览、价目表、点数包：全员可看；
 *  - 明细：有财务权限的人看全企业，其他人只看自己的；
 *  - 自动续点开关：超级管理员；代客户买点数包：服务商企业有财务权限的人。
 */
class PointsController extends Controller
{
    public function __construct(
        private readonly PointsService $points,
        private readonly PointPrices $prices,
        private readonly AuditLogger $audit,
    ) {}

    private function cid(Request $r): int
    {
        return (int) $r->attributes->get('company_id');
    }

    public function overview(Request $request): JsonResponse
    {
        $data = $this->points->overview($this->cid($request));
        if (! $request->attributes->get('finance')) {
            unset($data['auto_topup']['price_cents']);
        }

        return Api::ok($data + ['can_manage' => (bool) $request->attributes->get('finance'), 'is_super' => $request->attributes->get('role') === 'super_admin']);
    }

    public function prices(): JsonResponse
    {
        $packs = DB::table('packs')->where('meter_key', PointsMode::METER)->where('status', 1)->orderBy('sort')->orderBy('id')->get()
            ->map(fn ($p) => [
                'code' => $p->code, 'name' => $p->name, 'points' => (int) $p->amount, 'price_cents' => (int) $p->price_cents,
                'cents_per_point' => round((int) $p->price_cents / max(1, (int) $p->amount), 2), 'validity' => $p->validity,
            ])->all();

        return Api::ok(['prices' => $this->prices->table(), 'packs' => $packs, 'mode' => PointsMode::on()]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $f = $request->validate([
            'month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?\d{2}$/'],
            'user_id' => 'sometimes|nullable|integer|min:0',
            'action' => 'sometimes|nullable|string|max:48',
            'kind' => 'sometimes|nullable|in:HOLD,CHARGE,RELEASE,PURCHASE,TOPUP,MIGRATE,GRANT',
            'with_holds' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        if (! $request->attributes->get('finance')) {
            $f['user_id'] = (int) $request->attributes->get('user_id');
        }

        return $f;
    }

    public function events(Request $request): JsonResponse
    {
        return Api::ok($this->points->events($this->cid($request), $this->filters($request)));
    }

    /** 导出明细（CSV，Excel 能直接打开） */
    public function export(Request $request): StreamedResponse
    {
        $f = $this->filters($request);
        $cid = $this->cid($request);
        $f['limit'] = 500;
        $name = 'points-'.($f['month'] ?? now()->format('Ym')).'.csv';

        return response()->streamDownload(function () use ($cid, $f): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['时间', '成员', '类型', '干了什么', '点数', '冻结 / 退回', '之后可用']);
            for ($page = 1; $page <= 200; $page++) {
                $r = $this->points->events($cid, ['page' => $page] + $f);
                foreach ($r['items'] as $e) {
                    fputcsv($out, [
                        Carbon::parse($e['created_at'])->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'), $e['user_id'] ?: '系统',
                        $e['kind_label'], $e['description'], $e['points'], $e['held'], $e['balance_after'] ?? '',
                    ]);
                }
                if (count($r['items']) < $r['limit']) {
                    break;
                }
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function quote(Request $request): JsonResponse
    {
        $in = $request->validate([
            'action' => 'required|string|max:48',
            'units' => 'sometimes|numeric|min:0|max:100000',
        ]);

        return Api::ok($this->points->quote($this->cid($request), $in['action'], (float) ($in['units'] ?? 1)));
    }

    /** 自动续点开关（超级管理员） */
    public function settings(Request $request): JsonResponse
    {
        $in = $request->validate([
            'auto_topup' => 'required|boolean',
            'pack_code' => 'sometimes|nullable|string|max:48',
        ]);
        $cid = $this->cid($request);
        $code = isset($in['pack_code']) && $in['pack_code'] !== '' ? strtoupper((string) $in['pack_code']) : null;
        if ($code !== null && ! DB::table('packs')->where('code', $code)->where('meter_key', PointsMode::METER)->where('status', 1)->exists()) {
            throw BillingException::invalid('UNKNOWN_PACK', '没有这个点数包');
        }
        $before = PointsTopup::settings($cid);
        DB::table('point_settings')->updateOrInsert(['company_id' => $cid], [
            'auto_topup' => (bool) $in['auto_topup'], 'topup_pack_code' => $code, 'updated_by' => (int) $request->attributes->get('user_id'),
            'updated_at' => now(), 'created_at' => $before->created_at ?? now(),
        ]);
        $this->audit->log($request, 'points.settings', 'company', $cid, ['auto_topup' => (bool) $before->auto_topup], ['auto_topup' => (bool) $in['auto_topup'], 'pack_code' => $code]);

        return Api::ok(['auto_topup' => (bool) $in['auto_topup'], 'pack_code' => PointsTopup::packCode(PointsTopup::settings($cid))]);
    }

    /** 服务商给自己绑定的客户代买点数包 */
    public function proxyOrder(Request $request): JsonResponse
    {
        $in = $request->validate([
            'customer_company_id' => 'required|integer|min:1',
            'pack_code' => 'required|string|max:48',
            'qty' => 'sometimes|integer|min:1|max:100',
            'pay_from' => ['sometimes', 'nullable', 'regex:/^(MAIN|PREPAID)$/i'],
            'idempotency_key' => 'required|string|max:80',
        ]);
        $r = $this->points->proxyPurchase($this->cid($request), (int) $request->attributes->get('user_id'), $in);
        if (! $r['duplicate']) {
            $this->audit->log($request, 'points.proxy_order', 'order', $r['order_no'], null, $r);
        }

        return Api::ok($r);
    }

    /** 服务商代买过的单（付款方是自己） */
    public function proxyOrders(Request $request): JsonResponse
    {
        $rows = DB::table('orders')->where('company_id', $this->cid($request))->where('ref_type', 'POINTS_PROXY')->orderByDesc('id')->limit(100)->get();

        return Api::ok(['items' => $rows->map(function ($o) {
            $b = json_decode((string) $o->breakdown, true) ?: [];

            return [
                'order_no' => $o->order_no, 'customer_company_id' => (int) ($b['proxy']['beneficiary_company_id'] ?? 0), 'pack_code' => $o->pack_code,
                'points' => (int) ($b['amount'] ?? 0), 'amount_cents' => (int) $o->payable_cents, 'pay_from' => $b['proxy']['pay_from'] ?? null,
                'paid_at' => $o->paid_at ? Carbon::parse($o->paid_at)->toIso8601String() : null,
            ];
        })->all()]);
    }
}
