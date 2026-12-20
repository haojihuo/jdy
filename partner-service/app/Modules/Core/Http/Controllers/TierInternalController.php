<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Contracts\PartnerTier;
use App\Modules\Core\Services\TierEngine;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 服务间读合作等级（product/20 §3：billing 计提时快照等级与比例）。中间件 partner.internal（X-Partner-Internal-Token，网关不对外转发）。
 *   GET /api/v1/internal/partner/tiers/at?subject_id=<主体>&at=<ISO8601，可省 = 现在>
 *   GET /api/v1/internal/partner/tiers/at?company_id=<伙伴企业>&at=…            按伙伴自己的企业找主体
 *     → data: {subject_id, code, first_rate_bp, renew_rate_bp, app_rate_bp, name, rank, config_version, since, at}
 *        不是合作伙伴（或当时还不是 / 已退出）：code = NONE，比例 0
 *   GET /api/v1/internal/partner/tiers/subjects/{subjectId}   当前等级概要（不含时间线）
 */
class TierInternalController extends Controller
{
    public function at(Request $request, PartnerTier $tier): JsonResponse
    {
        $request->validate(['subject_id' => 'nullable|integer|min:1', 'company_id' => 'nullable|integer|min:1', 'at' => 'nullable|string|max:40']);
        $sid = (int) $request->query('subject_id', 0);
        if ($sid <= 0 && (int) $request->query('company_id', 0) > 0) {
            $sid = (int) (DB::table('pt_subjects')->where('company_id', (int) $request->query('company_id'))->value('id') ?? 0);
            if ($sid <= 0) {
                return Api::ok(['subject_id' => null, 'at' => Clock::now()->toIso8601String()] + $tier->tierAt(0, Clock::now()));
            }
        }
        if ($sid <= 0) {
            throw PartnerException::validation(['subject_id' => ['subject_id 或 company_id 必填其一']]);
        }
        try {
            $at = $request->filled('at') ? CarbonImmutable::parse((string) $request->query('at'))->setTimezone(Clock::TZ) : Clock::now();
        } catch (Throwable) {
            throw PartnerException::validation(['at' => ['时间格式不对，用 ISO8601']]);
        }

        return Api::ok(['subject_id' => $sid, 'at' => $at->toIso8601String()] + $tier->tierAt($sid, $at));
    }

    public function subject(int $subjectId, TierEngine $engine): JsonResponse
    {
        return Api::ok($engine->summary($subjectId, false));
    }
}
