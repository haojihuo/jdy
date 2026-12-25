<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Companies\CompanyPublicView;
use App\Domain\Companies\CompanyStatusService;
use App\Domain\Companies\UsersAuthException;
use App\Domain\Companies\ViewerCompanyScope;
use App\Domain\CompanyCert\CompanyCertService;
use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\Companies\ProvisionDatabaseService;
use App\Domain\Companies\TenantDatabaseCrudProbeService;
use App\Domain\Plans\RulesPlanClient;
use App\Domain\Weixin\WeixinConfigService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Support\PlatformCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CompaniesController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly ViewerCompanyScope $access,
        private readonly ProvisionDatabaseService $provisionService,
        private readonly TenantDatabaseCrudProbeService $crudProbeService,
        private readonly CompanySubscriptionService $subscriptions,
        private readonly RulesPlanClient $rulesPlans,
        private readonly WeixinConfigService $weixinConfig,
        private readonly CompanyCertService $companyCert,
        private readonly CompanyStatusService $companyStatus,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $authorization = $this->bearerAuthorization($request);
        if ($authorization === null) {
            return $this->unauthenticated();
        }

        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:128'],
            'company_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        try {
            $scope = $this->access->resolve($authorization);
        } catch (UsersAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $perPage = array_key_exists('per_page', $data)
            ? (int) $data['per_page']
            : (int) ($data['limit'] ?? 50);
        $page = (int) ($data['page'] ?? 1);
        $code = isset($data['code']) && is_string($data['code']) && $data['code'] !== '' ? $data['code'] : null;
        $keyword = isset($data['keyword']) && is_string($data['keyword']) && trim($data['keyword']) !== ''
            ? trim($data['keyword'])
            : null;
        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;

        $rows = $this->companies->listVisible(
            $scope['unrestricted'],
            $scope['company_ids'],
            $page,
            $perPage,
            $code,
            $keyword,
            $companyId,
        );

        return response()->json(
            $rows->map(static fn (Company $company) => CompanyPublicView::from($company))->values()
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $authorization = $this->bearerAuthorization($request);
        if ($authorization === null) {
            return $this->unauthenticated();
        }

        try {
            $scope = $this->access->resolve($authorization);
        } catch (UsersAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $company = $this->companies->getById($id);
        if ($company === null || ! $this->companyIsVisible($scope, (int) $company->id)) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        return response()->json(CompanyPublicView::from($company));
    }

    public function summary(Request $request, int $id): JsonResponse
    {
        if (! $this->internalTokenMatches($request)) {
            return $this->unauthenticated();
        }

        $company = $this->companies->getById($id);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        return response()->json(CompanyPublicView::summary($company));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'name' => ['required', 'string', \App\Support\Jdy2\CompanyNameLimit::rule()], // jdy2-xq: name limit
            'code' => 'required|string|max:64|unique:companies,code',
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
            'plan_id' => 'sometimes|nullable|integer|min:1',
            'identity_type' => 'sometimes|nullable|string|max:32',
            'creator_user_id' => 'sometimes|nullable|integer|min:1',
        ], $this->wechatConfigRules()), \App\Support\Jdy2\CompanyNameLimit::MESSAGES);

        $this->companyCert->assertCompanyNameNotCertified((string) $data['name']);

        if (! empty($data['creator_user_id'])) {
            $data['registered_at'] = now();
            $data['status'] = $data['status'] ?? 'active';
        }

        $explicitPlanId = array_key_exists('plan_id', $data) && $data['plan_id'] !== null
            ? (int) $data['plan_id']
            : null;

        // Dual-write transition: companies.plan_id still defaults to trial (plans.id=1 / TRIAL).
        if ($explicitPlanId === null || $explicitPlanId <= 0) {
            $data['plan_id'] = CompanySubscriptionService::PLAN_TRIAL;
        }

        $company = $this->companies->create($data);
        $companyId = (int) $company->id;
        $operatorUserId = isset($data['creator_user_id']) ? (int) $data['creator_user_id'] : null;

        $this->weixinConfig->syncFromLegacyCompanyFields($companyId, $data);

        // Platform company is outside customer plan system: clear plan_id, no subscription.
        if (PlatformCompany::matches($companyId)) {
            $company = $this->companies->update($company, ['plan_id' => null]);

            return response()->json($company, 201);
        }

        $this->bootstrapSubscriptionAfterCreate($company, $explicitPlanId, $operatorUserId);

        return response()->json($company->refresh(), 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        /** @var Company|null $company */
        $company = $this->companies->getById($id);

        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        $data = $request->validate(array_merge([
            'name' => ['sometimes', 'string', \App\Support\Jdy2\CompanyNameLimit::rule($request->input('name'), $company)], // jdy2-xq: name limit
            'code' => 'sometimes|string|max:64|unique:companies,code,' . $id,
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
        ], $this->wechatConfigRules()), \App\Support\Jdy2\CompanyNameLimit::MESSAGES);

        $company = $this->companies->update($company, $data);
        $this->weixinConfig->syncFromLegacyCompanyFields($id, $data);

        return response()->json($company);
    }

    public function destroy(int $id): JsonResponse
    {
        $company = $this->companies->getById($id);

        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        try {
            $result = $this->companyStatus->cancel($id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    /**
     * Physical delete for a failed enterprise create. Not used by the public delete API.
     */
    public function purge(Request $request, int $id): JsonResponse
    {
        if (! $this->internalTokenMatches($request)) {
            return $this->unauthenticated();
        }

        $company = $this->companies->getById($id);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        $this->companies->delete($company);

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }

    /**
     * Sync / detect tenant DB provisioning.
     *
     * Contract for backend:
     * - ready    -> 200
     * - creating -> 202
     * - failed   -> 409
     */
    public function provisionDatabase(int $id): JsonResponse
    {
        $company = $this->companies->getById($id);
        if ($company === null) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}",
                'status' => 'failed',
            ], 404);
        }

        $result = $this->provisionService->provision($company);

        return response()->json([
            'company_id' => $result['company_id'],
            'mysql_database' => $result['mysql_database'],
            'mongodb_database' => $result['mongodb_database'],
            'status' => $result['status'],
            'message' => $result['message'],
            'error' => $result['error'] ?? null,
        ], (int) $result['http_status']);
    }

    /**
     * Fixed user_id=6/company_id=1 tenant CRUD probe (integration only).
     */
    public function fixedTenantCrudProbe(): JsonResponse
    {
        $result = $this->crudProbeService->runFixedProbe();

        return response()->json($result, (int) ($result['http_status'] ?? 500));
    }

    /**
     * After company create: open current subscription aligned with companies.plan_id.
     */
    private function bootstrapSubscriptionAfterCreate(
        Company $company,
        ?int $explicitPlanId,
        ?int $operatorUserId
    ): void {
        $planId = (int) ($company->plan_id ?? 0);
        if ($planId <= 0) {
            return;
        }

        if ($explicitPlanId === null || $planId === CompanySubscriptionService::PLAN_TRIAL) {
            // Default trial: prefer the live rules-service template snapshot, fall
            // back to the service's hard-coded defaults when rules is unavailable.
            $snapshot = $this->rulesPlans->planSnapshot(CompanySubscriptionService::PLAN_TRIAL) ?? [];
            $this->subscriptions->assignDefaultTrial((int) $company->id, $operatorUserId, $snapshot);

            return;
        }

        // Explicit non-trial plan: use the rules snapshot when available, otherwise
        // keep the previous minimal fallback (no derived period).
        $snapshot = $this->rulesPlans->planSnapshot($planId) ?? [
            'default_days' => 0,
            'grace_days' => 0,
        ];
        $snapshot['plan_id'] = $planId;

        $this->subscriptions->assign(
            (int) $company->id,
            $snapshot,
            CompanySubscription::SOURCE_REGISTER_DEFAULT,
            $operatorUserId,
            null
        );
    }

    private function bearerAuthorization(Request $request): ?string
    {
        $authorization = $request->headers->get('Authorization');
        if (! is_string($authorization) || preg_match('/^Bearer\s+\S+/i', $authorization) !== 1) {
            return null;
        }

        return $authorization;
    }

    /**
     * @param  array{unrestricted: bool, company_ids: list<int>}  $scope
     */
    private function companyIsVisible(array $scope, int $companyId): bool
    {
        if ($scope['unrestricted']) {
            return true;
        }

        return in_array($companyId, $scope['company_ids'], true);
    }

    private function internalTokenMatches(Request $request): bool
    {
        $configured = (string) config('services.internal.token', '');
        $provided = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($configured === '' || $provided === '' || strlen($configured) !== strlen($provided)) {
            return false;
        }

        return hash_equals($configured, $provided);
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json(['message' => "\u{672A}\u{767B}\u{5F55}\u{6216}\u{4EE4}\u{724C}\u{65E0}\u{6548}"], 401);
    }

    /**
     * @return array<string, string>
     */
    private function wechatConfigRules(): array
    {
        return [
            'wechat_appid' => 'sometimes|nullable|string|max:64',
            'wechat_appsecret' => 'sometimes|nullable|string|max:128',
            'wechat_token' => 'sometimes|nullable|string|max:128',
        ];
    }
}
