<?php

namespace App\Http\Controllers;

use App\Domain\CompanyCert\CompanyCertService;
use App\Domain\CompanyCert\CompanyCertTypeOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CompanyCertController extends Controller
{
    public function __construct(
        private readonly CompanyCertService $companyCert
    ) {}

    public function me(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        try {
            $payload = $this->companyCert->getMe($companyId);
            $payload['access'] = $this->companyCert->resolveAccess($companyId, $userId);

            return response()->json($payload);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function indexMyApplications(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $data = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        return response()->json($this->companyCert->listMyApplications(
            $companyId,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 10),
        ));
    }

    public function storeApplication(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($this->companyCert->resolveAccess($companyId, $userId) !== CompanyCertService::ACCESS_EDIT) {
            return response()->json(['message' => '仅企业超级管理员可提交或更新企业认证'], 403);
        }

        $data = $request->validate([
            'action' => 'required|in:first_cert,update_info',
            'source' => 'required|in:recognized,manual',
            'license_file_id' => 'required|integer|min:1',
            'company_name' => ['required', 'string', \App\Support\Jdy2\CompanyNameLimit::rule($request->input('company_name'), \App\Models\Company::query()->find($companyId))], // jdy2-xq: name limit
            'credit_code' => [
                'required',
                'string',
                'max:18',
                'regex:'.CompanyCertService::CREDIT_CODE_PATTERN,
            ],
            'legal_representative' => 'required|string|max:64',
            'business_scope' => 'required|string',
            'register_date' => 'required|date',
            'register_address' => 'required|string|max:512',
            'enterprise_type' => ['nullable', 'string', 'max:32', Rule::in(CompanyCertTypeOptions::OPTIONS)],
            'employee_count' => 'nullable|integer|min:0',
            'industry' => 'nullable|string|max:255',
            'business_address' => 'nullable|string|max:512',
            'legal_phone' => ['nullable', 'string', 'regex:/\A[0-9]{11}\z/'],
            'update_content' => [
                Rule::requiredIf(fn () => $request->input('action') === 'update_info'),
                'nullable',
                'string',
                'max:512',
            ],
        ], [
            ...\App\Support\Jdy2\CompanyNameLimit::MESSAGES,
            'credit_code.max' => '营业执照编号最多18位',
            'credit_code.regex' => '营业执照编号格式不正确（应为18位统一社会信用代码或15位工商注册号）',
            'legal_phone.string' => '法人手机号须为11位数字',
            'legal_phone.regex' => '法人手机号须为11位数字',
        ]);

        try {
            $result = $this->companyCert->submitApplication($companyId, $userId, $data);

            return response()->json($result, 201);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function indexApplications(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tab' => 'sometimes|in:pending,approved,rejected,all',
            'keyword' => 'nullable|string|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'applicant_user_ids' => 'sometimes|string|max:1024',
        ]);

        $applicantUserIds = [];
        $rawApplicantUserIds = $data['applicant_user_ids'] ?? null;
        if (is_string($rawApplicantUserIds) && $rawApplicantUserIds !== '') {
            $applicantUserIds = array_values(array_filter(
                array_map('intval', explode(',', $rawApplicantUserIds)),
                fn (int $id) => $id > 0,
            ));
        }

        return response()->json($this->companyCert->listApplications(
            (string) ($data['tab'] ?? 'pending'),
            $data['keyword'] ?? null,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 10),
            $applicantUserIds,
        ));
    }

    public function showApplication(int $id): JsonResponse
    {
        try {
            return response()->json($this->companyCert->getApplication($id));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function approveApplication(Request $request, int $id): JsonResponse
    {
        $reviewerUserId = $this->resolveUserId($request);
        if ($reviewerUserId instanceof JsonResponse) {
            return $reviewerUserId;
        }

        try {
            return response()->json($this->companyCert->approveApplication($id, $reviewerUserId));
        } catch (ValidationException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function rejectApplication(Request $request, int $id): JsonResponse
    {
        $reviewerUserId = $this->resolveUserId($request);
        if ($reviewerUserId instanceof JsonResponse) {
            return $reviewerUserId;
        }

        $data = $request->validate([
            'reject_reason' => 'required|string|max:512',
        ]);

        try {
            return response()->json($this->companyCert->rejectApplication(
                $id,
                $reviewerUserId,
                (string) $data['reject_reason'],
            ));
        } catch (ValidationException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    private function resolveCompanyId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-Company-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
    }

    private function resolveUserId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-User-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{7528}\u{6237} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
    }
}
