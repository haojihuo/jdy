<?php

namespace App\Domain\CompanyCert;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\Menus\AdminPermService;
use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Models\CompanyCertApplication;
use App\Models\CompanyCertProfile;
use App\Models\Tenant\IamUser;
use App\Support\PlatformCompany;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CompanyCertService
{
    /** 与管理员权限配置页 / platform_menu_template.perm_key 对齐 */
    private const PERM_KEY_ENTERPRISE_CERT = 'enterpriseCert';

    /** 企业认证读写权限 */
    public const ACCESS_EDIT = 'edit';

    public const ACCESS_VIEW = 'view';

    public const CERTIFIED_NAME_TAKEN = '该企业名称已完成实名认证，不能重复创建。';

    /**
     * 营业执照编号（腾讯 BizLicenseOCR 的 RegNum 字段，新旧执照自动区分）：
     * - 18 位统一社会信用代码（三证合一后，GB 32100 字符集，不含 I/O/Z/S/V）；
     * - 15 位工商注册号（三证合一之前的旧版执照，纯数字）。
     */
    public const CREDIT_CODE_PATTERN = '/^(?:\d{15}|[0-9A-HJ-NPQRTUWXY]{2}\d{6}[0-9A-HJ-NPQRTUWXY]{10})$/i';

    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly CompanyCertStatusResolver $statusResolver,
        private readonly TenantConnectionManager $tenantConnections,
        private readonly CompanySubscriptionService $subscriptions,
        private readonly AdminPermService $adminPerm,
        private readonly OrgProvisionService $orgProvision,
    ) {}

    /**
     * 已有认证档案的企业名称不能再被新建。没有档案的同名企业仍允许创建。
     */
    public function assertCompanyNameNotCertified(string $name): void
    {
        $normalized = trim($name);
        if ($normalized === '') {
            return;
        }

        $certified = CompanyCertProfile::query()
            ->whereHas('company', function ($query) use ($normalized): void {
                $query->where('name', $normalized);
            })
            ->exists();

        if (! $certified) {
            return;
        }

        throw ValidationException::withMessages([
            'name' => [self::CERTIFIED_NAME_TAKEN],
        ]);
    }

    /**
     * 当前用户对企业认证的读写权限（平台公司与普通企业同一套规则）。
     *
     * - super_admin：可提交/更新（edit）
     * - admin：读管理员权限配置中 enterpriseCert 的 access_level（edit → edit，其余 → view）
     * - 其余（employee 等）：仅查看（view）
     *
     * @return self::ACCESS_EDIT|self::ACCESS_VIEW
     */
    public function resolveAccess(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return self::ACCESS_VIEW;
        }

        $level = $this->resolveTenantPermissionLevel($companyId, $userId);

        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return self::ACCESS_EDIT;
        }

        if ($level === IamUser::PERMISSION_ADMIN) {
            try {
                $access = $this->adminPerm->getEffectiveAccessLevel(
                    $companyId,
                    $userId,
                    self::PERM_KEY_ENTERPRISE_CERT
                );

                return $access === self::ACCESS_EDIT
                    ? self::ACCESS_EDIT
                    : self::ACCESS_VIEW;
            } catch (\Throwable $e) {
                Log::warning('company_cert.access.admin_perm_lookup_failed', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);

                return self::ACCESS_VIEW;
            }
        }

        return self::ACCESS_VIEW;
    }

    /**
     * 读取用户在租户库的权限级别；无记录或租户未就绪返回 null。
     */
    private function resolveTenantPermissionLevel(int $companyId, int $userId): ?string
    {
        $company = $this->companies->getById($companyId);
        if ($company === null || ($company->provision_status ?? '') !== 'ready') {
            return null;
        }

        try {
            $this->tenantConnections->configureMysql($companyId);

            /** @var IamUser|null $iam */
            $iam = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $userId)
                ->first();

            return $iam !== null ? (string) $iam->permission_level : null;
        } catch (\Throwable $e) {
            Log::warning('company_cert.access.iam_lookup_failed', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(int $companyId): array
    {
        $company = $this->requireCompany($companyId);
        $profile = CompanyCertProfile::query()->where('company_id', $companyId)->first();
        $latestApplication = $this->latestApplication($companyId);
        $certificationStatus = $this->statusResolver->resolve($profile, $latestApplication);

        $pendingApplication = null;
        if ($latestApplication !== null && $latestApplication->isActiveReview()) {
            $pendingApplication = $this->formatApplication($latestApplication);
        }

        $latestPayload = $latestApplication !== null
            ? $this->formatApplication($latestApplication)
            : null;

        return [
            'company_id' => $companyId,
            'company_name' => (string) $company->name,
            'certification_status' => $certificationStatus,
            'profile' => $profile !== null ? $this->formatProfile($profile) : null,
            'pending_application' => $pendingApplication,
            'latest_application' => $latestPayload,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitApplication(int $companyId, int $userId, array $payload): array
    {
        $source = (string) ($payload['source'] ?? '');

        if ($source === CompanyCertApplication::SOURCE_RECOGNIZED) {
            return $this->submitRecognizedApplication($companyId, $userId, $payload);
        }

        if ($source === CompanyCertApplication::SOURCE_MANUAL) {
            return $this->submitHandFieldUpdateApplication($companyId, $userId, $payload);
        }

        throw ValidationException::withMessages([
            'source' => ['请先上传营业执照并一键代入后再提交'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitManualApplication(int $companyId, int $userId, array $payload): array
    {
        $company = $this->requireCompany($companyId);
        $profile = CompanyCertProfile::query()->where('company_id', $companyId)->first();
        $latestApplication = $this->latestApplication($companyId);

        $this->guardActiveSubmission($profile, $latestApplication, $payload);

        $action = (string) ($payload['action'] ?? '');
        $applicationStatus = $action === CompanyCertApplication::ACTION_UPDATE_INFO
            ? CompanyCertApplication::STATUS_CHANGE_PENDING
            : CompanyCertApplication::STATUS_PENDING;

        $fields = $this->extractCertFields($payload);
        $this->assertCreditCodeAvailable($companyId, $fields['credit_code'] ?? null);
        $beforeSnapshot = null;
        if ($action === CompanyCertApplication::ACTION_UPDATE_INFO && $profile !== null) {
            $beforeSnapshot = $this->buildBeforeSnapshot($company, $profile);
        }

        $application = CompanyCertApplication::query()->create([
            'company_id' => $companyId,
            'applicant_user_id' => $userId,
            'action' => $action,
            'source' => CompanyCertApplication::SOURCE_MANUAL,
            'status' => $applicationStatus,
            'submitted_company_name' => $this->resolveSubmittedCompanyName($payload),
            'update_content' => $payload['update_content'] ?? null,
            'submitted_at' => Carbon::now(),
            'before_snapshot' => $beforeSnapshot,
            ...$fields,
        ]);

        return [
            'application' => $this->formatApplication($application->refresh()),
            'certification_status' => $this->statusResolver->resolve($profile, $application),
        ];
    }

    /**
     * 已认证企业：未换执照、仅改手填字段。校验 OCR 字段未变后直接写入 profile。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitHandFieldUpdateApplication(int $companyId, int $userId, array $payload): array
    {
        $company = $this->requireCompany($companyId);
        $profile = CompanyCertProfile::query()->where('company_id', $companyId)->first();
        $latestApplication = $this->latestApplication($companyId);

        $action = (string) ($payload['action'] ?? '');
        if ($action !== CompanyCertApplication::ACTION_UPDATE_INFO) {
            throw ValidationException::withMessages([
                'action' => ['仅更新企业信息时可跳过营业执照识别'],
            ]);
        }

        if ($profile === null) {
            throw ValidationException::withMessages([
                'action' => ['企业尚未认证，请先上传营业执照并一键代入'],
            ]);
        }

        $this->guardActiveSubmission($profile, $latestApplication, $payload);
        $this->assertLicenseAndOcrFieldsUnchanged($company, $profile, $payload);

        $handFields = [
            'enterprise_type' => $this->nullableTrimmedString($payload['enterprise_type'] ?? null),
            'employee_count' => (int) ($payload['employee_count'] ?? 0),
            'industry' => $this->nullableTrimmedString($payload['industry'] ?? null),
            'business_address' => $this->nullableTrimmedString($payload['business_address'] ?? null),
            'legal_phone' => $this->nullableTrimmedString($payload['legal_phone'] ?? null),
        ];

        // 申请单与档案保留既有 OCR / 执照字段，只覆盖手填项。
        $fields = [
            'credit_code' => $this->normalizeCreditCode($profile->credit_code),
            'license_file_id' => $profile->license_file_id,
            'business_scope' => $profile->business_scope,
            'register_date' => $profile->register_date?->format('Y-m-d'),
            'register_address' => $profile->register_address,
            'legal_representative' => $profile->legal_representative,
            ...$handFields,
        ];

        $now = Carbon::now();
        $beforeSnapshot = $this->buildBeforeSnapshot($company, $profile);

        [$application, $profile] = DB::transaction(function () use (
            $companyId,
            $userId,
            $fields,
            $now,
            $beforeSnapshot,
            $payload,
            $profile
        ) {
            $application = CompanyCertApplication::query()->create([
                'company_id' => $companyId,
                'applicant_user_id' => $userId,
                'action' => CompanyCertApplication::ACTION_UPDATE_INFO,
                'source' => CompanyCertApplication::SOURCE_MANUAL,
                'status' => CompanyCertApplication::STATUS_APPROVED,
                'submitted_company_name' => trim((string) ($payload['company_name'] ?? '')),
                'update_content' => $payload['update_content'] ?? null,
                'submitted_at' => $now,
                'reviewed_at' => $now,
                'before_snapshot' => $beforeSnapshot,
                ...$fields,
            ]);

            $profile = $this->upsertProfile(
                $companyId,
                $fields,
                CompanyCertApplication::SOURCE_MANUAL,
                $profile
            );

            return [$application, $profile];
        });

        return [
            'application' => $this->formatApplication($application->refresh()),
            'certification_status' => $this->statusResolver->resolve($profile, $application),
        ];
    }

    /**
     * 营业执照识别且未手改：提交后直接写入 profile。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitRecognizedApplication(int $companyId, int $userId, array $payload): array
    {
        $company = $this->requireCompany($companyId);
        $profile = CompanyCertProfile::query()->where('company_id', $companyId)->first();
        $latestApplication = $this->latestApplication($companyId);

        $this->guardActiveSubmission($profile, $latestApplication, $payload);

        $action = (string) ($payload['action'] ?? '');
        $fields = $this->extractCertFields($payload);
        $this->assertCreditCodeAvailable($companyId, $fields['credit_code'] ?? null);
        $now = Carbon::now();
        $beforeSnapshot = null;

        if ($action === CompanyCertApplication::ACTION_UPDATE_INFO && $profile !== null) {
            $beforeSnapshot = $this->buildBeforeSnapshot($company, $profile);
        }

        // 建申请单 + 同步公司名 + 写档案 + 升套餐必须原子：任一失败整体回滚，
        // 避免出现“申请已通过但档案/套餐未落库”的中间态。
        [$application, $profile] = DB::transaction(function () use (
            $companyId,
            $userId,
            $action,
            $fields,
            $now,
            $beforeSnapshot,
            $payload,
            $company,
            $profile
        ) {
            $application = CompanyCertApplication::query()->create([
                'company_id' => $companyId,
                'applicant_user_id' => $userId,
                'action' => $action,
                'source' => CompanyCertApplication::SOURCE_RECOGNIZED,
                'status' => CompanyCertApplication::STATUS_APPROVED,
                'submitted_company_name' => $this->resolveSubmittedCompanyName($payload),
                'update_content' => $payload['update_content'] ?? null,
                'submitted_at' => $now,
                'reviewed_at' => $now,
                'before_snapshot' => $beforeSnapshot,
                ...$fields,
            ]);

            $company = $this->syncCompanyNameFromApplication($company, $application);
            $profile = $this->upsertProfile($companyId, $fields, CompanyCertApplication::SOURCE_RECOGNIZED, $profile);
            $this->promotePlanAfterFirstCert($company, $action);

            return [$application, $profile];
        });

        return [
            'application' => $this->formatApplication($application->refresh()),
            'certification_status' => $this->statusResolver->resolve($profile, $application),
        ];
    }

    /**
     * 企业端：当前企业的认证申请历史。
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listMyApplications(int $companyId, int $page = 1, int $perPage = 10): array
    {
        $query = CompanyCertApplication::query()
            ->where('company_id', $companyId)
            ->orderByDesc('submitted_at')
            ->orderByDesc('id');

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $total = (clone $query)->count();
        $applications = $query->forPage($page, $perPage)->get();

        return [
            'items' => $applications
                ->map(fn (CompanyCertApplication $application) => $this->formatAuditApplication($application, true))
                ->values()
                ->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 平台审核：申请单列表。
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listApplications(
        string $tab = 'pending',
        ?string $keyword = null,
        int $page = 1,
        int $perPage = 10,
        array $applicantUserIds = [],
    ): array {
        $query = CompanyCertApplication::query()->orderByDesc('submitted_at')->orderByDesc('id');

        match ($tab) {
            'pending' => $query->whereIn('status', [
                CompanyCertApplication::STATUS_PENDING,
                CompanyCertApplication::STATUS_CHANGE_PENDING,
            ]),
            'approved' => $query->where('status', CompanyCertApplication::STATUS_APPROVED),
            'rejected' => $query->where('status', CompanyCertApplication::STATUS_REJECTED),
            default => null,
        };

        $keyword = is_string($keyword) ? trim($keyword) : '';
        $applicantUserIds = array_values(array_unique(array_filter(
            array_map('intval', $applicantUserIds),
            fn (int $id) => $id > 0,
        )));

        if ($keyword !== '' || $applicantUserIds !== []) {
            $like = $keyword !== '' ? '%'.$keyword.'%' : null;
            $query->where(function ($builder) use ($like, $applicantUserIds) {
                if ($like !== null) {
                    $builder
                        ->where('submitted_company_name', 'like', $like)
                        ->orWhere('credit_code', 'like', $like);
                }
                if ($applicantUserIds !== []) {
                    $builder->orWhereIn('applicant_user_id', $applicantUserIds);
                }
            });
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $total = (clone $query)->count();
        $applications = $query->forPage($page, $perPage)->get();

        return [
            'items' => $applications
                ->map(fn (CompanyCertApplication $application) => $this->formatAuditApplication($application))
                ->values()
                ->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getApplication(int $applicationId): array
    {
        $application = $this->requireApplication($applicationId);

        return $this->formatAuditApplication($application, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function approveApplication(int $applicationId, int $reviewerUserId): array
    {
        $application = $this->requireApplication($applicationId);

        if (! $application->isActiveReview()) {
            throw ValidationException::withMessages([
                'status' => ['该申请不在待审核状态'],
            ]);
        }

        $profile = CompanyCertProfile::query()
            ->where('company_id', $application->company_id)
            ->first();

        if ($application->action === CompanyCertApplication::ACTION_UPDATE_INFO && $profile === null) {
            throw ValidationException::withMessages([
                'action' => ['变更申请缺少已生效档案'],
            ]);
        }

        $this->assertCreditCodeAvailable(
            (int) $application->company_id,
            $this->normalizeCreditCode($application->credit_code),
        );

        $now = Carbon::now();

        // 审核通过：改申请单状态 + 同步公司名 + 写档案 + 升套餐原子化。
        $profile = DB::transaction(function () use ($application, $reviewerUserId, $now, $profile) {
            $application->fill([
                'status' => CompanyCertApplication::STATUS_APPROVED,
                'reviewer_user_id' => $reviewerUserId,
                'reviewed_at' => $now,
            ]);
            $application->save();

            $company = $this->requireCompany($application->company_id);
            $company = $this->syncCompanyNameFromApplication($company, $application);

            $fields = $this->extractCertFieldsFromApplication($application);
            $profile = $this->upsertProfile(
                $application->company_id,
                $fields,
                CompanyCertApplication::SOURCE_MANUAL,
                $profile
            );
            $this->promotePlanAfterFirstCert($company, (string) $application->action);

            return $profile;
        });

        return [
            'application' => $this->formatAuditApplication($application->refresh(), true),
            'certification_status' => $this->statusResolver->resolve($profile, $application),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rejectApplication(int $applicationId, int $reviewerUserId, string $rejectReason): array
    {
        $application = $this->requireApplication($applicationId);

        if (! $application->isActiveReview()) {
            throw ValidationException::withMessages([
                'status' => ['该申请不在待审核状态'],
            ]);
        }

        $profile = CompanyCertProfile::query()
            ->where('company_id', $application->company_id)
            ->first();

        $application->fill([
            'status' => CompanyCertApplication::STATUS_REJECTED,
            'reject_reason' => $rejectReason,
            'reviewer_user_id' => $reviewerUserId,
            'reviewed_at' => Carbon::now(),
        ]);
        $application->save();

        return [
            'application' => $this->formatAuditApplication($application->refresh(), true),
            'certification_status' => $this->statusResolver->resolve($profile, $application),
        ];
    }

    private function requireApplication(int $applicationId): CompanyCertApplication
    {
        $application = CompanyCertApplication::query()->find($applicationId);
        if ($application === null) {
            throw new RuntimeException('Application not found');
        }

        return $application;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCertFieldsFromApplication(CompanyCertApplication $application): array
    {
        return [
            'credit_code' => $this->normalizeCreditCode($application->credit_code),
            'license_file_id' => $application->license_file_id,
            'enterprise_type' => $application->enterprise_type,
            'employee_count' => $application->employee_count,
            'business_scope' => $application->business_scope,
            'register_date' => $application->register_date?->format('Y-m-d'),
            'industry' => $application->industry,
            'register_address' => $application->register_address,
            'legal_representative' => $application->legal_representative,
            'business_address' => $application->business_address,
            'legal_phone' => $application->legal_phone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAuditApplication(CompanyCertApplication $application, bool $detailed = false): array
    {
        $payload = [
            ...$this->formatApplication($application),
            'company_name' => $application->submitted_company_name,
            'action_label' => $this->statusResolver->toActionLabel((string) $application->action),
            'source_label' => $this->statusResolver->toSourceLabel((string) $application->source),
            'is_reviewable' => $application->isActiveReview(),
        ];

        if ($detailed) {
            $payload['before_snapshot'] = $application->before_snapshot;
            $payload['reviewer_user_id'] = $application->reviewer_user_id;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBeforeSnapshot(Company $company, CompanyCertProfile $profile): array
    {
        return [
            ...$this->formatProfile($profile),
            'company_name' => trim((string) $company->name),
        ];
    }

    private function syncCompanyNameFromApplication(Company $company, CompanyCertApplication $application): Company
    {
        $newName = trim((string) ($application->submitted_company_name ?? ''));
        if ($newName === '') {
            return $company;
        }

        $oldName = trim((string) $company->name);
        if ($newName === $oldName) {
            return $company;
        }

        $updated = $this->companies->update($company, ['name' => $newName]);
        $this->syncRootOrgDeptNameIfMatches($updated, $oldName, $newName);

        return $updated;
    }

    /**
     * 仅当租户库根部门名仍等于旧公司名时同步改名；失败不影响认证主流程。
     */
    private function syncRootOrgDeptNameIfMatches(Company $company, string $oldName, string $newName): void
    {
        try {
            $this->orgProvision->renameRootIfMatchesOldCompanyName($company, $oldName, $newName);
        } catch (\Throwable $e) {
            Log::warning('company_cert.sync_root_org_dept_name_failed', [
                'company_id' => (int) $company->id,
                'old_name' => $oldName,
                'new_name' => $newName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 首次认证通过后，将企业套餐从试用升为免费潜在客户套餐。
     * - 仅 first_cert；信息变更（update_info）不改套餐
     * - 平台公司（PLATFORM_COMPANY_ID）跳过升档
     * - 已是免费潜在或更高档套餐时不覆盖，避免运营定制套餐被降档
     * - 写 company_subscriptions，并双写 companies.plan_id（过渡期）
     */
    private function promotePlanAfterFirstCert(Company $company, string $action): Company
    {
        if ($action !== CompanyCertApplication::ACTION_FIRST_CERT) {
            return $company;
        }

        if ($this->isPlatformCompany($company)) {
            return $company;
        }

        $companyId = (int) $company->id;
        $currentSub = $this->subscriptions->getCurrent($companyId);
        $legacyPlanId = $company->plan_id !== null ? (int) $company->plan_id : null;

        // Protect custom / higher plans (subscription first, then legacy plan_id).
        if ($currentSub !== null
            && (int) $currentSub->plan_id !== CompanySubscriptionService::PLAN_TRIAL) {
            return $company;
        }
        if ($currentSub === null
            && $legacyPlanId !== null
            && $legacyPlanId !== CompanySubscriptionService::PLAN_TRIAL) {
            return $company;
        }

        $this->subscriptions->promoteAfterFirstCert($companyId, null, [
            'plan_id' => CompanySubscriptionService::PLAN_FREE_VERIFIED,
            'plan_code' => 'FREE-VERIFIED',
            'plan_name' => 'Free Verified',
            'default_days' => 30,
            'grace_days' => 7,
            'charge_mode' => 'free',
        ]);

        return $this->companies->update($company, [
            'plan_id' => CompanySubscriptionService::PLAN_FREE_VERIFIED,
        ]);
    }

    private function isPlatformCompany(Company $company): bool
    {
        return PlatformCompany::matches((int) $company->id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function guardActiveSubmission(
        ?CompanyCertProfile $profile,
        ?CompanyCertApplication $latestApplication,
        array $payload
    ): void {
        if ($latestApplication !== null && $latestApplication->isActiveReview()) {
            throw ValidationException::withMessages([
                'status' => ['当前已有审核中的申请，请等待平台处理'],
            ]);
        }

        $certificationStatus = $this->statusResolver->resolve($profile, $latestApplication);
        $action = (string) ($payload['action'] ?? '');

        if ($profile === null) {
            if ($action !== CompanyCertApplication::ACTION_FIRST_CERT) {
                throw ValidationException::withMessages([
                    'action' => ['首次认证请使用 first_cert'],
                ]);
            }
            if ($certificationStatus === CompanyCertStatusResolver::CERT_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ['当前已有审核中的申请'],
                ]);
            }
        } else {
            if ($action !== CompanyCertApplication::ACTION_UPDATE_INFO) {
                throw ValidationException::withMessages([
                    'action' => ['已认证企业请使用 update_info 提交变更'],
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function upsertProfile(
        int $companyId,
        array $fields,
        string $certSource,
        ?CompanyCertProfile $existing
    ): CompanyCertProfile {
        $profile = $existing ?? new CompanyCertProfile(['company_id' => $companyId]);
        $isNew = ! $profile->exists;

        $profile->fill([
            ...$fields,
            'cert_source' => $certSource,
        ]);

        if ($isNew) {
            $profile->certified_at = Carbon::now();
        }

        $profile->save();

        return $profile->refresh();
    }

    private function requireCompany(int $companyId): Company
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            throw new RuntimeException("\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}");
        }

        return $company;
    }

    private function latestApplication(int $companyId): ?CompanyCertApplication
    {
        return CompanyCertApplication::query()
            ->where('company_id', $companyId)
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function resolveSubmittedCompanyName(array $payload): string
    {
        return trim((string) ($payload['company_name'] ?? ''));
    }

    private function extractCertFields(array $payload): array
    {
        return [
            'credit_code' => $this->normalizeCreditCode(
                isset($payload['credit_code']) ? (string) $payload['credit_code'] : null
            ),
            'license_file_id' => isset($payload['license_file_id']) ? (int) $payload['license_file_id'] : null,
            'enterprise_type' => $this->nullableTrimmedString($payload['enterprise_type'] ?? null),
            'employee_count' => (int) ($payload['employee_count'] ?? 0),
            'business_scope' => $payload['business_scope'] ?? null,
            'register_date' => $payload['register_date'] ?? null,
            'industry' => $this->nullableTrimmedString($payload['industry'] ?? null),
            'register_address' => $payload['register_address'] ?? null,
            'legal_representative' => $payload['legal_representative'] ?? null,
            'business_address' => $this->nullableTrimmedString($payload['business_address'] ?? null),
            'legal_phone' => $this->nullableTrimmedString($payload['legal_phone'] ?? null),
        ];
    }

    /**
     * 未换执照手填更新：执照与 OCR 字段必须与当前档案一致。
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertLicenseAndOcrFieldsUnchanged(
        Company $company,
        CompanyCertProfile $profile,
        array $payload
    ): void {
        $licenseFileId = isset($payload['license_file_id']) ? (int) $payload['license_file_id'] : 0;
        if ($licenseFileId !== (int) ($profile->license_file_id ?? 0)) {
            throw ValidationException::withMessages([
                'license_file_id' => ['更换营业执照后请先点击一键代入再提交'],
            ]);
        }

        $submittedName = trim((string) ($payload['company_name'] ?? ''));
        $currentName = trim((string) $company->name);
        if ($submittedName !== $currentName) {
            throw ValidationException::withMessages([
                'company_name' => ['企业名称等识别字段不可手改，请重新上传营业执照并一键代入'],
            ]);
        }

        $checks = [
            'credit_code' => [
                $this->normalizeCreditCode(isset($payload['credit_code']) ? (string) $payload['credit_code'] : null),
                $this->normalizeCreditCode($profile->credit_code),
            ],
            'legal_representative' => [
                $this->nullableTrimmedString($payload['legal_representative'] ?? null),
                $this->nullableTrimmedString($profile->legal_representative),
            ],
            'business_scope' => [
                $this->nullableTrimmedString($payload['business_scope'] ?? null),
                $this->nullableTrimmedString($profile->business_scope),
            ],
            'register_date' => [
                $this->nullableTrimmedString($payload['register_date'] ?? null),
                $profile->register_date?->format('Y-m-d'),
            ],
            'register_address' => [
                $this->nullableTrimmedString($payload['register_address'] ?? null),
                $this->nullableTrimmedString($profile->register_address),
            ],
        ];

        foreach ($checks as $field => [$submitted, $expected]) {
            if ((string) ($submitted ?? '') !== (string) ($expected ?? '')) {
                throw ValidationException::withMessages([
                    $field => ['识别字段不可手改，请重新上传营业执照并一键代入'],
                ]);
            }
        }
    }

    /**
     * 校验统一社会信用代码格式，并确保未被其他企业档案/待审申请占用。
     */
    private function assertCreditCodeAvailable(int $companyId, ?string $creditCode): void
    {
        $normalized = $this->normalizeCreditCode($creditCode);
        if ($normalized === null) {
            throw ValidationException::withMessages([
                'credit_code' => ['请填写统一社会信用代码'],
            ]);
        }

        if (! $this->isValidCreditCode($normalized)) {
            throw ValidationException::withMessages([
                'credit_code' => ['营业执照编号格式不正确（应为18位统一社会信用代码或15位工商注册号）'],
            ]);
        }

        $takenByProfile = CompanyCertProfile::query()
            ->whereRaw('UPPER(credit_code) = ?', [$normalized])
            ->where('company_id', '!=', $companyId)
            ->exists();

        if ($takenByProfile) {
            throw ValidationException::withMessages([
                'credit_code' => ['该统一社会信用代码已被其他企业认证使用'],
            ]);
        }

        $takenByPending = CompanyCertApplication::query()
            ->whereRaw('UPPER(credit_code) = ?', [$normalized])
            ->where('company_id', '!=', $companyId)
            ->whereIn('status', [
                CompanyCertApplication::STATUS_PENDING,
                CompanyCertApplication::STATUS_CHANGE_PENDING,
            ])
            ->exists();

        if ($takenByPending) {
            throw ValidationException::withMessages([
                'credit_code' => ['该统一社会信用代码已有其他企业在审核中，请勿重复提交'],
            ]);
        }
    }

    private function normalizeCreditCode(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = strtoupper(trim($value));

        return $trimmed === '' ? null : $trimmed;
    }

    private function isValidCreditCode(?string $value): bool
    {
        $normalized = $this->normalizeCreditCode($value);
        if ($normalized === null) {
            return false;
        }

        return (bool) preg_match(self::CREDIT_CODE_PATTERN, $normalized);
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatProfile(CompanyCertProfile $profile): array
    {
        return [
            'company_id' => $profile->company_id,
            'credit_code' => $profile->credit_code,
            'license_file_id' => $profile->license_file_id,
            'enterprise_type' => $profile->enterprise_type,
            'employee_count' => $profile->employee_count,
            'business_scope' => $profile->business_scope,
            'register_date' => $profile->register_date?->format('Y-m-d'),
            'industry' => $profile->industry,
            'register_address' => $profile->register_address,
            'legal_representative' => $profile->legal_representative,
            'business_address' => $profile->business_address,
            'legal_phone' => $profile->legal_phone,
            'cert_source' => $profile->cert_source,
            'certified_at' => $profile->certified_at?->toIso8601String(),
            'updated_at' => $profile->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatApplication(CompanyCertApplication $application): array
    {
        return [
            'id' => $application->id,
            'company_id' => $application->company_id,
            'applicant_user_id' => $application->applicant_user_id,
            'action' => $application->action,
            'source' => $application->source,
            'application_status' => $application->status,
            'application_status_label' => $this->statusResolver->toApplicationStatusLabel($application->status),
            'submitted_company_name' => $application->submitted_company_name,
            'update_content' => $application->update_content,
            'reject_reason' => $application->reject_reason,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'credit_code' => $application->credit_code,
            'license_file_id' => $application->license_file_id,
            'enterprise_type' => $application->enterprise_type,
            'employee_count' => $application->employee_count,
            'business_scope' => $application->business_scope,
            'register_date' => $application->register_date?->format('Y-m-d'),
            'industry' => $application->industry,
            'register_address' => $application->register_address,
            'legal_representative' => $application->legal_representative,
            'business_address' => $application->business_address,
            'legal_phone' => $application->legal_phone,
        ];
    }
}
