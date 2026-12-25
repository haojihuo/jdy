<?php

namespace App\Http\Controllers;

use App\Billing\Catalog;
use App\Billing\EntitlementService;
use App\Billing\Partner\AttributionService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\TryRun\TryRunSandboxes;
use App\Billing\UsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 内部接口（§5.2）：各自研服务调，X-Billing-Internal-Token + X-Company-Id + X-User-Id + X-Service-Name。
 */
class InternalController extends Controller
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly UsageService $usage,
        private readonly AttributionService $attribution,
    ) {}

    /**
     * 计费归属（product/13 H7 / H8）：只有带 X-Delegate-Id 的请求才采信 payer_company_id（再经 partner-service 校验）；
     * 没有委托头时请求里的 payer_company_id 一律忽略（沙箱企业按登记的别名改记）。
     *
     * @return array<string, mixed>
     */
    private function attribution(Request $request, int $cid): array
    {
        $payer = $request->input('payer_company_id');

        return $this->attribution->resolve(
            $cid,
            (int) $request->attributes->get('user_id', 0),
            $request->headers->get('X-Delegate-Id'),
            is_numeric($payer) ? (int) $payer : null,
        );
    }

    /** @param array<string, mixed> $attr @param array<string, mixed> $data */
    private static function withAttribution(array $data, array $attr): array
    {
        if (($attr['source'] ?? 'SELF') !== 'SELF') {
            $data['billed_company_id'] = (int) $attr['company_id'];
            $data['attribution'] = $attr['source'];
        }

        return $data;
    }

    private function companyId(Request $request): int
    {
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少 X-Company-Id');
        }

        return $cid;
    }

    public function entitlements(int $companyId): JsonResponse
    {
        if ($companyId <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '企业号不对');
        }

        // AI 搭建发布前要按已用数预告，当场问一次；其余调用方用最近一次的数
        return Api::ok($this->entitlements->snapshot($companyId, request()->attributes->get('service') === 'ai-service'));
    }

    /**
     * 只问不扣。放行：HTTP 200 + data.allowed=true。
     * 不放行：默认按 §5.1 的错误码和 HTTP 状态返回（402 QUOTA_EXCEEDED / 403 FEATURE_NOT_IN_PLAN / 409 CONCURRENCY_LIMIT /
     * 402 INSUFFICIENT_BALANCE），body 为 {code, message, data}，调用方原样透给前端即可。
     * 传 strict=false 时改为 HTTP 200 + {allowed:false, reason_code, http_status, ...data}。
     * 功能开关：meter 传 f_xxx，或者用 feature 字段传。
     */
    public function check(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required_without:feature|nullable|string|max:48',
            'feature' => 'required_without:meter|nullable|string|max:48',
            'qty' => ['sometimes', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'current' => 'sometimes|nullable|integer|min:0',
            'strict' => 'sometimes|boolean',
        ]);
        $meter = (string) ($in['meter'] ?? '') !== '' ? (string) $in['meter'] : (string) $in['feature'];
        $r = $this->entitlements->check($this->companyId($request), $meter, UsageService::ceilQty($in['qty'] ?? 1), isset($in['current']) ? (int) $in['current'] : null);
        if (! $r['allowed'] && ($in['strict'] ?? true)) {
            $data = $r;
            unset($data['allowed'], $data['reason_code'], $data['http_status'], $data['message'], $data['exempt'], $data['enforced']);

            return Api::fail($r['reason_code'], $r['message'], $r['http_status'], $data);
        }

        return Api::ok($r);
    }

    /** 一组用量一起问：哪一档全都放得下（应用商店安装自检）。body {needs: {计量项 / 功能键: 总量}} → {edition: {code, name} | null} */
    public function fit(Request $request, Catalog $catalog): JsonResponse
    {
        $in = $request->validate(['needs' => 'required|array|min:1|max:50', 'needs.*' => 'integer|min:0']);
        $e = $catalog->fittingEdition($in['needs'], $this->entitlements->rank($this->entitlements->context($this->companyId($request))));

        return Api::ok(['edition' => $e === null ? null : ['code' => $e->code, 'name' => $e->name]]);
    }

    public function reserve(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            'qty' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'ttl_seconds' => 'sometimes|integer|min:1|max:'.(int) config('billing.reservation_ttl_max'),
            'idempotency_key' => 'required|string|max:128',
            'payer_company_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $attr = $this->attribution($request, $this->companyId($request));
        $qty = UsageService::ceilQty($in['qty']);
        $this->attribution->enforceCap($attr, $in['meter'], $qty);

        return Api::ok(self::withAttribution($this->usage->reserve(
            (int) $attr['company_id'], $in['meter'], $qty,
            (int) ($in['ttl_seconds'] ?? config('billing.reservation_ttl')), $in['idempotency_key'],
            (string) $request->attributes->get('service', ''),
            ['origin_company_id' => $attr['origin_company_id'], 'delegation_id' => $attr['delegation_id']],
        ), $attr));
    }

    public function commit(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            // 最多 4 位小数（ai_points）
            'qty' => ['required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,4})?$/'],
            'reservation_id' => 'sometimes|nullable|integer|min:1',
            'keep_reservation' => 'sometimes|boolean',
            'allow_over' => 'sometimes|boolean',
            'strict' => 'sometimes|boolean',
            'idempotency_key' => 'required|string|max:128',
            'user_id' => 'sometimes|nullable|integer|min:0',
            'ref_type' => 'sometimes|nullable|string|max:48',
            'ref_id' => 'sometimes|nullable|string|max:128',
            'detail' => 'sometimes|nullable|array',
            'payer_company_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $in['qty'] = (string) $request->input('qty');
        if (! isset($in['user_id'])) {
            $in['user_id'] = (int) $request->attributes->get('user_id', 0);
        }
        unset($in['payer_company_id']);
        $attr = $this->attribution($request, $this->companyId($request));
        if (! empty($in['strict']) && empty($in['reservation_id'])) {
            // 事后记账默认不拒；只有「先扣后做」（strict 且不带预留）才按客户出的上限拒
            $this->attribution->enforceCap($attr, $in['meter'], UsageService::ceilQty($in['qty']));
        }
        $in['origin_company_id'] = $attr['origin_company_id'];
        $in['delegation_id'] = $attr['delegation_id'];

        return Api::ok(self::withAttribution($this->usage->commit((int) $attr['company_id'], $in, (string) $request->attributes->get('service', '')), $attr));
    }

    public function release(Request $request): JsonResponse
    {
        $in = $request->validate(['reservation_id' => 'required|integer|min:1']);

        return Api::ok($this->usage->release($this->companyId($request), (int) $in['reservation_id']));
    }

    public function acquire(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            'slot_key' => 'required|string|max:128',
            'ttl_seconds' => 'sometimes|integer|min:1|max:86400',
        ]);

        return Api::ok($this->usage->acquire($this->companyId($request), $in['meter'], $in['slot_key'], (int) ($in['ttl_seconds'] ?? 1800)));
    }

    public function releaseSlot(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            'slot_key' => 'required|string|max:128',
        ]);

        return Api::ok($this->usage->releaseSlot($this->companyId($request), $in['meter'], $in['slot_key']));
    }

    public function stockReport(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            // 可以带小数（最多 4 位，MB 等），向上取整存；不能为负
            'value' => ['required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,4})?$/'],
        ]);

        // 已经收回的试用间：附件服务每晚会把删掉的附件也算上再报一次，收下就会天天记存储成本
        if (TryRunSandboxes::isVoid($this->companyId($request))) {
            return Api::ok(['meter' => $in['meter'], 'ignored' => true]);
        }

        return Api::ok($this->usage->stockReport($this->companyId($request), $in['meter'], (string) $request->input('value'), (string) $request->attributes->get('service', '')));
    }
}
