<?php

namespace App\Domain\Companies;

use App\Domain\Org\UsersServiceClient;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Lightweight org summary for customer-manage list subline:
 * super admin display name + admin/employee counts (tenant DB).
 */
final class CompanyOrgSummaryResolver
{
    public function __construct(
        private readonly TenantConnectionManager $tenantConnections,
        private readonly UsersServiceClient $usersService,
    ) {}

    /**
     * @param  Collection<int, Company>  $companies
     * @return array<int, array{super_admin_name: string|null, admin_count: int, employee_count: int}>
     */
    public function resolveForCompanies(Collection $companies): array
    {
        $out = [];
        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $out[$companyId] = $this->resolveOne($company);
        }

        return $out;
    }

    /**
     * @return array{super_admin_name: string|null, admin_count: int, employee_count: int}
     */
    public function resolveOne(Company $company): array
    {
        $defaults = [
            'super_admin_name' => null,
            'admin_count' => 0,
            'employee_count' => 0,
        ];

        $companyId = (int) $company->id;
        if ($companyId <= 0) {
            return $defaults;
        }

        if (($company->provision_status ?? '') !== 'ready') {
            return $defaults;
        }

        try {
            $this->tenantConnections->configureMysql($companyId);

            $roleRows = IamUser::query()
                ->where('company_id', $companyId)
                ->selectRaw('permission_level, COUNT(*) as cnt')
                ->groupBy('permission_level')
                ->get();

            $adminCount = 0;
            $employeeCount = 0;
            foreach ($roleRows as $row) {
                $level = (string) $row->permission_level;
                $cnt = (int) $row->cnt;
                if ($level === IamUser::PERMISSION_ADMIN) {
                    $adminCount = $cnt;
                } elseif ($level === IamUser::PERMISSION_EMPLOYEE) {
                    $employeeCount = $cnt;
                }
            }

            /** @var IamUser|null $superAdmin */
            $superAdmin = IamUser::query()
                ->where('company_id', $companyId)
                ->where('permission_level', IamUser::PERMISSION_SUPER_ADMIN)
                ->orderBy('id')
                ->first();

            $name = null;
            if ($superAdmin !== null) {
                $trimmed = trim((string) $superAdmin->display_name);
                $name = $trimmed !== '' ? $trimmed : null;
            }

            return [
                'super_admin_name' => $name,
                'admin_count' => $adminCount,
                'employee_count' => $employeeCount,
            ];
        } catch (\Throwable $e) {
            Log::warning('company_org_summary.resolve_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return $defaults;
        }
    }

    /**
     * 企业账号列表（平台客户管理「企业账号」弹窗，只读）。
     *
     * @return array{
     *     summary: array{total: int, super_admin_count: int, admin_count: int, employee_count: int},
     *     items: list<array{
     *         iam_user_id: int,
     *         user_id: int,
     *         display_name: string|null,
     *         mobile: string|null,
     *         wechat_bound: bool,
     *         permission_level: string,
     *         is_creator: bool,
     *         remark: string|null
     *     }>
     * }
     */
    public function listAccounts(Company $company): array
    {
        $empty = [
            'summary' => [
                'total' => 0,
                'super_admin_count' => 0,
                'admin_count' => 0,
                'employee_count' => 0,
            ],
            'items' => [],
        ];

        $companyId = (int) $company->id;
        if ($companyId <= 0 || ($company->provision_status ?? '') !== 'ready') {
            return $empty;
        }

        try {
            $this->tenantConnections->configureMysql($companyId);

            $iamUsers = IamUser::query()
                ->where('company_id', $companyId)
                ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)
                ->orderByRaw("FIELD(permission_level, 'super_admin', 'admin', 'employee')")
                ->orderBy('id')
                ->get();

            $userIds = $iamUsers->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
            $profiles = $this->usersService->batchProfiles($userIds, $companyId);
            $creatorUserId = (int) ($company->creator_user_id ?? 0);

            $superAdminCount = 0;
            $adminCount = 0;
            $employeeCount = 0;
            $items = [];

            foreach ($iamUsers as $iam) {
                $level = (string) $iam->permission_level;
                if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
                    $superAdminCount++;
                } elseif ($level === IamUser::PERMISSION_ADMIN) {
                    $adminCount++;
                } else {
                    $employeeCount++;
                }

                $userId = (int) $iam->user_id;
                $profile = $profiles[$userId] ?? null;
                $isCreator = $creatorUserId > 0 && $userId === $creatorUserId;
                $displayName = trim((string) ($iam->display_name ?? ''));

                $items[] = [
                    'iam_user_id' => (int) $iam->id,
                    'user_id' => $userId,
                    'display_name' => $displayName !== '' ? $displayName : null,
                    'mobile' => $profile['mobile'] ?? null,
                    'wechat_bound' => (bool) ($profile['wechat_bound'] ?? false),
                    'permission_level' => $level,
                    'is_creator' => $isCreator,
                    'remark' => $isCreator ? '公司创建人' : null,
                ];
            }

            return [
                'summary' => [
                    'total' => count($items),
                    'super_admin_count' => $superAdminCount,
                    'admin_count' => $adminCount,
                    'employee_count' => $employeeCount,
                ],
                'items' => $items,
            ];
        } catch (\Throwable $e) {
            Log::warning('company_org_summary.list_accounts_failed', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return $empty;
        }
    }
}
