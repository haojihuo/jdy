<?php

namespace App\Modules\Distribution\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Core\Services\BillingClient;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 伙伴端「分销中心」的佣金部分（/api/v1/partner/distribution/*，partner.web）。主体只从网关上下文推导，不收前端传的主体 id。
 *   GET overview     分销佣金汇总（冷静期 / 待出账 / 账单中 / 已结算 / 追偿 / 已冲销）
 *   GET commissions  分销佣金明细（= billing 佣金明细 revenue_type=DISTRIBUTION）
 * 数据在 billing（经伙伴专用口令取）；选品、链接、点击 / 下单统计在 market /api/v1/market/partner/distribution/*。
 */
final class PartnerController
{
    public function __construct(private readonly BillingClient $billing) {}

    private function subject(Request $r): int
    {
        if (! config('distribution.enabled', true)) {
            throw PartnerException::featureDisabled('distribution');
        }
        $s = $r->attributes->get('partner_subject');
        if (is_array($s)) {
            PartnerContext::requireStaff($r);

            return (int) $s['id'];
        }
        $p = $r->attributes->get('partner_person');
        if (is_array($p)) {
            return (int) $p['id'];
        }
        throw PartnerException::notFound();
    }

    public function overview(Request $r): JsonResponse
    {
        $sid = $this->subject($r);

        return Api::ok($this->billing->send('GET', '/commission/subjects/'.$sid.'/distribution', 0));
    }

    public function commissions(Request $r): JsonResponse
    {
        $sid = $this->subject($r);
        $in = $r->validate([
            'status' => 'sometimes|nullable|string|max:16', 'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date',
            'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = array_filter($in + ['revenue_type' => 'DISTRIBUTION'], fn ($v) => $v !== null && $v !== '');

        return Api::ok($this->billing->send('GET', '/commission/subjects/'.$sid.'/items?'.http_build_query($q), 0));
    }
}
