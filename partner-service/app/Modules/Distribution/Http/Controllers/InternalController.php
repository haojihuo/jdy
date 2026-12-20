<?php

namespace App\Modules\Distribution\Http\Controllers;

use App\Modules\Distribution\Services\SubjectStatus;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * billing 计提分销佣金时调（internal.token）：GET /api/v1/internal/partner/distribution/subject?subject_id=
 * → data {subject_id, partner_company_id, active, reason}
 */
final class InternalController
{
    public function subject(Request $r, SubjectStatus $status): JsonResponse
    {
        $sid = (int) $r->query('subject_id', 0);
        if ($sid <= 0) {
            throw PartnerException::validation(['subject_id' => ['required']], '缺少 subject_id');
        }

        return Api::ok($status->of($sid));
    }
}
