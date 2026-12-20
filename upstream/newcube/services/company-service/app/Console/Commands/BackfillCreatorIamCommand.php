<?php

namespace App\Console\Commands;

use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;

/**
 * 为历史企业补齐创建人 iam_user（租户库内部组织成员）。
 *
 * 用法：
 *   php artisan org:backfill-creator-iam              # 预演全部 ready 企业
 *   php artisan org:backfill-creator-iam --company=5  # 仅指定企业
 *   php artisan org:backfill-creator-iam --apply        # 实际写入
 */
class BackfillCreatorIamCommand extends Command
{
    protected $signature = 'org:backfill-creator-iam
        {--company=* : 仅处理指定 company_id，可多次传入；不传则处理全部 provision_status=ready 的企业}
        {--apply : 实际写入（默认仅预演 dry-run）}';

    protected $description = '补齐租户库 iam_user：将 companies.creator_user_id 同步为内部组织超级管理员';

    public function handle(
        OrgProvisionService $orgProvision,
        TenantConnectionManager $tenantConnections
    ): int {
        $apply = (bool) $this->option('apply');
        $companyIds = array_values(array_filter(
            array_map(static fn ($id) => (int) $id, (array) $this->option('company')),
            static fn (int $id) => $id > 0
        ));

        $query = Company::query()
            ->where('provision_status', 'ready')
            ->whereNotNull('creator_user_id')
            ->where('creator_user_id', '>', 0)
            ->orderBy('id');

        if ($companyIds !== []) {
            $query->whereIn('id', $companyIds);
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Company> $companies */
        $companies = $query->get();

        if ($companies->isEmpty()) {
            $this->warn('没有符合条件的企业（provision_status=ready 且 creator_user_id>0）');

            return self::SUCCESS;
        }

        $wouldFix = 0;
        $fixed = 0;
        $skipped = 0;

        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $creatorUserId = (int) $company->creator_user_id;

            $tenantConnections->configureMysql($companyId);

            $exists = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $creatorUserId)
                ->exists();

            if ($exists) {
                $skipped++;
                $this->line("  skip company_id={$companyId} creator_user_id={$creatorUserId} (iam_user exists)");

                continue;
            }

            $wouldFix++;
            $label = (string) $company->name;

            if (! $apply) {
                $this->line("  dry-run company_id={$companyId} name={$label} creator_user_id={$creatorUserId}");

                continue;
            }

            $orgProvision->seedIfNeeded($company->fresh() ?? $company);

            $existsAfter = IamUser::query()
                ->where('company_id', $companyId)
                ->where('user_id', $creatorUserId)
                ->exists();

            if ($existsAfter) {
                $fixed++;
                $this->info("  fixed company_id={$companyId} name={$label} creator_user_id={$creatorUserId}");
            } else {
                $this->error("  failed company_id={$companyId} name={$label} creator_user_id={$creatorUserId}");
            }
        }

        $mode = $apply ? 'apply' : 'dry-run';
        $this->newLine();
        $this->info("mode={$mode} total={$companies->count()} would_fix={$wouldFix} fixed={$fixed} skipped={$skipped}");

        return self::SUCCESS;
    }
}
