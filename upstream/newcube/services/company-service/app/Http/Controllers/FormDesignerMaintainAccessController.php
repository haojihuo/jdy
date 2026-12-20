<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormDesignerMaintainAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/form-designer/maintain-access
 *
 * Any logged-in member may query this. edit allows the designer settings page and writes.
 */
class FormDesignerMaintainAccessController extends Controller
{
    public function __construct(
        private readonly FormDesignerMaintainAccessService $access,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', $request->query('company_id', 0));
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $userId = (int) $request->header('X-User-Id', 0);
        $access = $userId > 0
            ? $this->access->resolve($companyId, $userId)
            : FormDesignerMaintainAccessService::ACCESS_NONE;

        return response()->json(['access' => $access]);
    }
}
