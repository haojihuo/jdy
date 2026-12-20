<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\TierCatalog;
use App\Modules\Core\Services\TierEngine;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * V2 合作等级（product/20 V6）：
 *   GET /api/v1/partner/tier-catalog    四个等级的门槛、默认分成比例、权益（入驻页「免费申请」展示用；企业任何成员可看）
 *   GET /api/v1/partner/tier            当前伙伴的等级概要（伙伴中心概览）：等级、有效推广组织数、距下一级还差几家、待生效的降级、时间线
 */
class TierController extends Controller
{
    public function __construct(private readonly TierCatalog $catalog, private readonly TierEngine $engine) {}

    public function catalog(): JsonResponse
    {
        return Api::ok([
            'tiers' => $this->catalog->all(),
            'entitlement_defs' => $this->catalog->entitlementDefs(),
            'window_months' => $this->engine->windowMonths(),
            'downgrade_grace_days' => $this->engine->graceDays(),
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $subject = $request->attributes->get('partner_subject');
        if (! is_array($subject) || (array) $request->attributes->get('partner_staff_roles', []) === []) {
            return Api::ok(['is_partner' => false, 'tier' => null, 'tiers' => $this->catalog->all(), 'entitlement_defs' => $this->catalog->entitlementDefs()]);
        }

        return Api::ok($this->engine->summary((int) $subject['id']) + ['entitlement_defs' => $this->catalog->entitlementDefs()]);
    }
}
