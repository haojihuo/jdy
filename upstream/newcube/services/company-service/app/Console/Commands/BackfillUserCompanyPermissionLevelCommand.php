<?php

namespace App\Console\Commands;

use App\Domain\Org\UsersServiceClient;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;

/**
 * ???? iam_user.permission_level ??????? user_companies.permission_level?
 *
 * ???
 *   php artisan org:backfill-user-company-permission-level
 *   php artisan org:backfill-user-company-permission-level --company=5
 *   php artisan org:backfill-user-company-permission-level --apply
 */
class BackfillUserCompanyPermissionLevelCommand extends Command
{
    protected $signature = 'org:backfill-user-company-permission-level
        {--company=* : ????? company_id?????????????? provision_status=ready ???}
        {--apply : ???? users-service ???????? dry-run?}';

    protected $description = '?? user_companies.permission_level???? iam_user.permission_level ??';

    public function handle(
        UsersServiceClient $usersService,
        TenantConnectionManager $tenantConnections
    ): int {
        $apply = (bool) $this->option('apply');
        $companyIds = array_values(array_filter(
            array_map(static fn ($id) => (int) $id, (array) $this->option('company')),
            static fn (int $id) => $id > 0
        ));

        $query = Company::query()
            ->where('provision_status', 'ready')
            ->orderBy('id');

        if ($companyIds !== []) {
            $query->whereIn('id', $companyIds);
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Company> $companies */
        $companies = $query->get();

        if ($companies->isEmpty()) {
            $this->warn('??????????provision_status=ready?');

            return self::SUCCESS;
        }

        $wouldSync = 0;
        $synced = 0;
        $failed = 0;

        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $tenantConnections->configureMysql($companyId);

            $iamUsers = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', '>', 0)
                ->orderBy('id')
                ->get(['user_id', 'permission_level']);

            foreach ($iamUsers as $iam) {
                $userId = (int) $iam->user_id;
                $level = trim((string) $iam->permission_level);
                if ($level === '') {
                    $level = IamUser::PERMISSION_EMPLOYEE;
                }

                $wouldSync++;
                $this->line(
                    ($apply ? '[apply] ' : '[dry-run] ')
                    ."company_id={$companyId} user_id={$userId} permission_level={$level}"
                );

                if (! $apply) {
                    continue;
                }

                try {
                    $usersService->ensureCompanyMembership($userId, $companyId, $level);
                    $synced++;
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("  FAIL company_id={$companyId} user_id={$userId}: ".$e->getMessage());
                }
            }
        }

        $this->newLine();
        $this->info("candidates={$wouldSync} synced={$synced} failed={$failed} apply=".($apply ? 'yes' : 'no'));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
