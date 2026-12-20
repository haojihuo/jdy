<?php

namespace App\Modules\MarketListing\Http\Controllers;

use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\MarketListing\Services\MarketWorks;
use App\Modules\MarketListing\Services\SellerContexts;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** /api/v1/internal/partner/market/**（MB）：只有 market-service 调。伙伴身份一律由 market 按 X-Company-Id 推导后传 subject_id / company_id */
final class MarketInternalController extends Controller
{
    public function __construct(private readonly SellerContexts $contexts, private readonly MarketWorks $works) {}

    /** P1：不是伙伴 → 404 PARTNER_NOT_FOUND（market 的 SellerContext 按「不是伙伴」处理） */
    public function sellerContext(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'user_id' => 'nullable|integer|min:0']);
        $ctx = $this->contexts->seller((int) $b['company_id'], (int) ($b['user_id'] ?? 0));
        if ($ctx === null) {
            throw new PartnerException('PARTNER_NOT_FOUND', '当前企业不是合作伙伴', 404);
        }

        return Api::ok($ctx);
    }

    public function pricingContext(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'membership_id' => 'nullable|integer|min:0']);

        return Api::ok($this->contexts->pricing((int) $b['subject_id'], isset($b['membership_id']) ? (int) $b['membership_id'] : null));
    }

    /** P3：上架配额（STOCK）。超限 402 LISTING_QUOTA_EXCEEDED {key, limit, used}（契约 §2 的码） */
    public function quota(Request $r, string $op, PartnerEntitlements $ent): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'key' => 'required|string|in:'.implode(',', (array) config('market_listing.quota_keys')),
            'idempotency_key' => 'required|string|max:128', 'qty' => 'nullable|integer|min:1|max:100']);
        if ($op === 'release') {
            $ent->release((int) $b['subject_id'], $b['key'], $b['idempotency_key']);

            return Api::ok(['released' => true] + $ent->check((int) $b['subject_id'], $b['key'], 0));
        }
        try {
            return Api::ok($ent->acquire((int) $b['subject_id'], $b['key'], $b['idempotency_key'], (int) ($b['qty'] ?? 1)));
        } catch (PartnerException $e) {
            if ($e->errorCode === 'PARTNER_QUOTA_EXCEEDED') {
                throw new PartnerException('LISTING_QUOTA_EXCEEDED', $e->getMessage(), 402, ['key' => $b['key'], 'limit' => $e->data['limit'] ?? 0, 'used' => $e->data['used'] ?? 0]);
            }
            throw $e;
        }
    }

    public function categories(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1']);

        return Api::ok(['subject_id' => (int) $b['subject_id'], 'category_ids' => $this->contexts->categories((int) $b['subject_id'])]);
    }

    /** 平台在 market 后台改主营类目白名单（market 只在平台管理员请求时代理调用，operator_id 记审计） */
    public function setCategories(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'category_ids' => 'present|array|max:200', 'category_ids.*' => 'integer|min:1', 'operator_id' => 'required|integer|min:1']);

        return Api::ok(['subject_id' => (int) $b['subject_id'], 'category_ids' => $this->contexts->setCategories((int) $b['subject_id'], $b['category_ids'], (int) $b['operator_id'])]);
    }

    public function works(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1']);

        return Api::ok(['items' => $this->works->listFor((int) $b['subject_id'])]);
    }

    public function work(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'nullable|integer|min:1', 'company_id' => 'nullable|integer|min:1']);
        if (empty($b['subject_id']) && empty($b['company_id'])) {
            throw PartnerException::validation(['subject_id' => ['subject_id 与 company_id 至少给一个']]);
        }

        return Api::ok($this->works->show($id, isset($b['subject_id']) ? (int) $b['subject_id'] : null, isset($b['company_id']) ? (int) $b['company_id'] : null));
    }

    public function createWork(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'source_delegation_id' => 'required|integer|min:1', 'title' => 'nullable|string|max:128',
            'package_hash' => 'nullable|string|size:64', 'package_file_id' => 'nullable|string|max:64']);

        return Api::ok($this->works->create((int) $b['subject_id'], $b));
    }

    public function workPackage(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'package_hash' => 'required|string|size:64', 'package_file_id' => 'nullable|string|max:64']);

        return Api::ok($this->works->setPackage($id, (int) $b['subject_id'], $b['package_hash'], $b['package_file_id'] ?? null));
    }

    public function consentRequest(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'package_hash' => 'nullable|string|size:64']);

        return Api::ok($this->works->requestConsent($id, (int) $b['subject_id'], $b['package_hash'] ?? null));
    }

    /** 客户同意 / 拒绝：market 代理企业端请求，body 带 company_id、user_id（来自网关可信头）。兼容 MA 的 decision = AGREE|REJECT */
    public function consent(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'user_id' => 'required|integer|min:1', 'decision' => 'required|string|in:AGREE,REJECT,agree,reject',
            'package_hash' => 'nullable|string|max:64', 'note' => 'nullable|string|max:500']);

        return Api::ok($this->works->decide($id, (int) $b['company_id'], (int) $b['user_id'], $b['decision'], $b['package_hash'] ?? null));
    }

    public function verifyWork(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'package_hash' => 'required|string|size:64']);

        return Api::ok($this->works->verify($id, (int) $b['subject_id'], $b['package_hash']));
    }
}
