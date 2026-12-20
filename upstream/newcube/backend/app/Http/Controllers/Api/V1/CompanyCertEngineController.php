<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\Services\Tencent\BizLicenseOcrClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * 企业认证网关：转发至 company-service（控制库 newcube_company）。
 */
class CompanyCertEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    private const OCR_TOKEN_CACHE_PREFIX = 'company_cert_ocr:';

    public function __construct(private readonly BizLicenseOcrClient $bizLicenseOcr)
    {
    }

    public function me(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company cert API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/company-cert/me';

        $r = Http::timeout(20)
            ->withHeaders($this->tenantContextHeaders($request))
            ->get($url);

        return response()->json($r->json(), $r->status());
    }

    public function indexMyApplications(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company cert API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/company-cert/me/applications';

        $data = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $r = Http::timeout(20)
            ->withHeaders($this->tenantContextHeaders($request))
            ->get($url, [
                'page' => (int) ($data['page'] ?? 1),
                'per_page' => (int) ($data['per_page'] ?? 10),
            ]);

        if (! $r->successful()) {
            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->enrichApplicantAccounts($request, $r->json()), $r->status());
    }

    public function storeApplication(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company cert API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/company-cert/applications';

        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        $ocrToken = is_string($payload['ocr_token'] ?? null) ? trim($payload['ocr_token']) : '';
        unset($payload['ocr_token'], $payload['source']);

        $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
        $licenseFileId = (int) ($payload['license_file_id'] ?? 0);
        if ($licenseFileId <= 0) {
            return response()->json([
                'message' => '请先上传营业执照',
            ], 422);
        }

        $licenseOwnershipError = $this->resolveLicenseFileOwnershipError(
            $licenseFileId,
            $context['company_id'],
        );
        if ($licenseOwnershipError !== null) {
            return $licenseOwnershipError;
        }

        if ($ocrToken === '') {
            // 仅「更新且未换执照」允许跳过 OCR：只改手填字段。
            if ($action !== 'update_info') {
                return response()->json([
                    'message' => '请先上传营业执照并点击一键代入后再提交',
                ], 422);
            }

            $payload['source'] = 'manual';
        } else {
            if (! $this->consumeOcrToken($ocrToken, $context['company_id'], $context['user_id'], $payload)) {
                return response()->json([
                    'message' => '营业执照识别凭证无效或已过期，请重新上传营业执照并一键代入',
                ], 422);
            }

            $payload['source'] = 'recognized';
        }

        $r = Http::timeout(30)
            ->withHeaders($this->tenantContextHeaders($request))
            ->post($url, $payload);

        return response()->json($r->json(), $r->status());
    }

    public function recognizeLicense(Request $request, int $fileId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company cert API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        if ($fileId <= 0) {
            return response()->json(['message' => 'invalid file id'], 422);
        }

        $ownershipError = $this->resolveLicenseFileOwnershipError($fileId, $context['company_id']);
        if ($ownershipError !== null) {
            return $ownershipError;
        }

        $ossBaseUrl = rtrim((string) config('atomic.oss_url'), '/');

        $contentResponse = Http::timeout(20)->get($ossBaseUrl.'/api/v1/oss/files/'.$fileId.'/content');
        if (! $contentResponse->successful()) {
            return response()->json(['message' => '读取营业执照内容失败'], 502);
        }

        $contentBase64 = $contentResponse->json('content_base64');
        if (! is_string($contentBase64) || $contentBase64 === '') {
            return response()->json(['message' => '营业执照内容为空'], 422);
        }

        try {
            $ocrResponse = $this->bizLicenseOcr->recognizeBase64($contentBase64);
            $fields = $this->bizLicenseOcr->mapToCertFields($ocrResponse);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($fields === []) {
            return response()->json(['message' => '未识别到有效的营业执照字段'], 422);
        }

        $ocrToken = $this->issueOcrToken(
            $context['company_id'],
            $context['user_id'],
            $fileId,
            $fields,
        );

        return response()->json([
            'license_file_id' => $fileId,
            'fields' => $fields,
            'ocr_token' => $ocrToken,
        ]);
    }

    public function indexApplications(Request $request): JsonResponse
    {
        $query = $request->query();
        $keyword = is_string($query['keyword'] ?? null) ? trim($query['keyword']) : '';
        if ($keyword !== '') {
            $userIds = $this->resolveApplicantUserIdsByKeyword($request, $keyword);
            if ($userIds !== []) {
                $query['applicant_user_ids'] = implode(',', $userIds);
            }
        }

        return $this->forwardAudit($request, 'get', '/api/v1/company-cert/applications', $query);
    }

    public function showApplication(Request $request, int $id): JsonResponse
    {
        return $this->forwardAudit($request, 'get', '/api/v1/company-cert/applications/'.$id);
    }

    public function approveApplication(Request $request, int $id): JsonResponse
    {
        return $this->forwardAudit($request, 'post', '/api/v1/company-cert/applications/'.$id.'/approve');
    }

    public function rejectApplication(Request $request, int $id): JsonResponse
    {
        return $this->forwardAudit($request, 'post', '/api/v1/company-cert/applications/'.$id.'/reject', $request->all());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function forwardAudit(Request $request, string $method, string $path, array $payload = []): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company cert API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').$path;
        $headers = $this->tenantContextHeaders($request);

        $r = Http::timeout(30)
            ->withHeaders($headers)
            ->$method($url, $payload);

        if (! $r->successful()) {
            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->enrichApplicantAccounts($request, $r->json()), $r->status());
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function enrichApplicantAccounts(Request $request, mixed $payload): mixed
    {
        if (! is_array($payload)) {
            return $payload;
        }

        if (isset($payload['items']) && is_array($payload['items'])) {
            $payload['items'] = $this->attachApplicantAccounts($request, $payload['items']);

            return $payload;
        }

        if (isset($payload['application']) && is_array($payload['application'])) {
            $payload['application'] = $this->attachApplicantAccounts($request, [$payload['application']])[0];

            return $payload;
        }

        if (isset($payload['applicant_user_id'])) {
            return $this->attachApplicantAccounts($request, [$payload])[0];
        }

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function attachApplicantAccounts(Request $request, array $items): array
    {
        $userIds = [];
        foreach ($items as $item) {
            $applicantUserId = (int) ($item['applicant_user_id'] ?? 0);
            if ($applicantUserId > 0) {
                $userIds[$applicantUserId] = true;
            }

            $reviewerUserId = (int) ($item['reviewer_user_id'] ?? 0);
            if ($reviewerUserId > 0) {
                $userIds[$reviewerUserId] = true;
            }
        }

        $accountMap = $this->fetchUsernameMap($request, array_keys($userIds));

        return array_map(function (array $item) use ($accountMap) {
            $applicantUserId = (int) ($item['applicant_user_id'] ?? 0);
            $item['applicant_account'] = $accountMap[$applicantUserId] ?? null;

            $reviewerUserId = (int) ($item['reviewer_user_id'] ?? 0);
            $item['reviewer_account'] = $reviewerUserId > 0 ? ($accountMap[$reviewerUserId] ?? null) : null;

            return $item;
        }, $items);
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, string>
     */
    private function fetchUsernameMap(Request $request, array $userIds): array
    {
        if ($userIds === [] || config('atomic.mode') !== 'remote') {
            return [];
        }

        $map = [];
        $headers = $this->authorizationHeaders($request);
        $baseUrl = rtrim((string) config('atomic.users_url'), '/');

        foreach ($userIds as $userId) {
            $r = Http::timeout(10)->withHeaders($headers)->get($baseUrl.'/api/v1/users/'.$userId);
            if (! $r->successful()) {
                continue;
            }

            $json = $r->json();
            if (is_array($json) && isset($json['username']) && is_string($json['username'])) {
                $map[(int) $userId] = $json['username'];
            }
        }

        return $map;
    }

    /**
     * @return list<int>
     */
    private function resolveApplicantUserIdsByKeyword(Request $request, string $keyword): array
    {
        if ($keyword === '' || config('atomic.mode') !== 'remote') {
            return [];
        }

        $headers = $this->authorizationHeaders($request);
        $baseUrl = rtrim((string) config('atomic.users_url'), '/');

        $r = Http::timeout(10)
            ->withHeaders($headers)
            ->get($baseUrl.'/api/v1/users', [
                'username_like' => $keyword,
                'limit' => 100,
            ]);

        if (! $r->successful()) {
            return [];
        }

        $json = $r->json();
        if (! is_array($json) || ! isset($json['user_ids']) || ! is_array($json['user_ids'])) {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', $json['user_ids']),
            fn (int $id) => $id > 0,
        ));
    }

    /**
     * 校验营业执照文件是否属于当前企业；通过返回 null，否则返回错误响应。
     */
    private function resolveLicenseFileOwnershipError(int $fileId, int $companyId): ?JsonResponse
    {
        if ($fileId <= 0) {
            return response()->json(['message' => '营业执照文件无效'], 422);
        }

        $ossBaseUrl = rtrim((string) config('atomic.oss_url'), '/');
        $detailResponse = Http::timeout(15)->get($ossBaseUrl.'/api/v1/oss/files/'.$fileId);

        if ($detailResponse->status() === 404) {
            return response()->json(['message' => '营业执照文件不存在'], 404);
        }

        if (! $detailResponse->successful()) {
            return response()->json(['message' => '读取营业执照文件失败'], 502);
        }

        $detail = $detailResponse->json();
        if (! is_array($detail)) {
            return response()->json(['message' => '读取营业执照文件失败'], 502);
        }

        $enterpriseId = (int) ($detail['enterprise_id'] ?? 0);
        if ($enterpriseId !== $companyId) {
            return response()->json(['message' => '无权使用该营业执照文件'], 403);
        }

        return null;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function issueOcrToken(int $companyId, int $userId, int $fileId, array $fields): string
    {
        $token = Str::random(64);
        $ttlMinutes = max(1, (int) config('tencent_ocr.token_ttl_minutes', 10));

        Cache::put(self::OCR_TOKEN_CACHE_PREFIX.$token, [
            'company_id' => $companyId,
            'user_id' => $userId,
            'file_id' => $fileId,
            'fields' => $fields,
        ], now()->addMinutes($ttlMinutes));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function consumeOcrToken(string $token, int $companyId, int $userId, array $payload): bool
    {
        $token = trim($token);
        if ($token === '') {
            return false;
        }

        $key = self::OCR_TOKEN_CACHE_PREFIX.$token;
        /** @var array<string, mixed>|null $data */
        $data = Cache::get($key);
        if (! is_array($data)) {
            return false;
        }

        if ((int) ($data['company_id'] ?? 0) !== $companyId) {
            return false;
        }

        if ((int) ($data['user_id'] ?? 0) !== $userId) {
            return false;
        }

        $fileId = (int) ($payload['license_file_id'] ?? 0);
        if ((int) ($data['file_id'] ?? 0) !== $fileId || $fileId <= 0) {
            return false;
        }

        $tokenFields = $data['fields'] ?? null;
        if (! is_array($tokenFields)) {
            return false;
        }

        foreach ($tokenFields as $fieldKey => $expected) {
            if (! is_string($fieldKey)) {
                return false;
            }

            $submitted = trim((string) ($payload[$fieldKey] ?? ''));
            $expectedValue = trim((string) $expected);

            if ($submitted !== $expectedValue) {
                return false;
            }
        }

        Cache::forget($key);

        return true;
    }
}
