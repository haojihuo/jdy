<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Weixin\WeixinConfigService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * WeChat service � enterprise Official Account config (admin API).
 */
class WeixinConfigController extends Controller
{
    public function __construct(
        private readonly WeixinConfigService $weixinConfig,
    ) {}

    /**
     * GET /api/v1/weixin/config
     */
    public function show(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        try {
            return response()->json($this->weixinConfig->getForCompany($companyId));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Invalid request', 'errors' => $e->errors()], 422);
        }
    }

    /**
     * PUT /api/v1/weixin/config
     */
    public function update(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $data = $request->validate([
            'appid' => 'sometimes|nullable|string|max:64',
            'appsecret' => 'sometimes|nullable|string|max:128',
            'token' => 'sometimes|nullable|string|max:128',
            'msg_template_id' => 'sometimes|nullable|string|max:128',
            'enable_visitor' => 'sometimes|boolean',
            'enable_cube' => 'sometimes|boolean',
            'address' => 'sometimes|nullable|string|max:255',
            'lng' => 'sometimes|nullable|numeric|between:-180,180',
            'lat' => 'sometimes|nullable|numeric|between:-90,90',
        ]);

        try {
            return response()->json($this->weixinConfig->updateForCompany($companyId, $data));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Invalid request', 'errors' => $e->errors()], 422);
        }
    }

    private function resolveCompanyId(Request $request): int|JsonResponse
    {
        $raw = $request->header('X-Company-Id', $request->query('company_id'));
        $companyId = (int) $raw;
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        return $companyId;
    }
}
