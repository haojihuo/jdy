<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Weixin\WeixinDomainVerifyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * WeChat domain-verify files: admin CRUD plus the public file endpoint the
 * WeChat crawler hits while adding a JS-safe / webpage-auth domain.
 */
class WeixinDomainVerifyController extends Controller
{
    public function __construct(
        private readonly WeixinDomainVerifyService $domainVerify,
    ) {}

    /**
     * GET /api/v1/weixin/domain-verify
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        try {
            return response()->json(['items' => $this->domainVerify->listForCompany($companyId)]);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * PUT /api/v1/weixin/domain-verify
     */
    public function update(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $data = $request->validate([
            'filename' => 'required|string|max:128',
            'content' => 'required|string|max:255',
            'biz_type' => 'sometimes|nullable|string|max:32',
        ]);

        try {
            return response()->json($this->domainVerify->saveForCompany(
                $companyId,
                (string) $data['filename'],
                (string) $data['content'],
                isset($data['biz_type']) ? (string) $data['biz_type'] : null,
            ));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * DELETE /api/v1/weixin/domain-verify/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        try {
            $this->domainVerify->deleteForCompany($companyId, $id);
        } catch (ValidationException $e) {
            $status = array_key_exists('id', $e->errors()) ? 404 : 422;

            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
                'errors' => $e->errors(),
            ], $status);
        }

        return response()->json(['message' => 'ok']);
    }

    /**
     * GET /api/v1/weixin/domain-verify/file/{filename}
     *
     * Public: WeChat sends no auth and expects the raw file body.
     */
    public function file(string $filename): Response
    {
        $content = $this->domainVerify->findContentByFilename($filename);
        if ($content === null) {
            return response('Not Found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response($content, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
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

    private function validationError(ValidationException $e): JsonResponse
    {
        return response()->json([
            'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
            'errors' => $e->errors(),
        ], 422);
    }
}
