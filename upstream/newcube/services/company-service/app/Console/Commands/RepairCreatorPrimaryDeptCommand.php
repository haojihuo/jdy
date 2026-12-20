<?php

namespace App\Console\Commands;

use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use Illuminate\Console\Command;

/**
 * 修复创建人主部门被开通种子改回根部门的历史数据。
 *
 * 用法：
 *   php artisan org:repair-creator-primary-dept              # 预演全部 ready 企业
 *   php artisan org:repair-creator-primary-dept --company=18 # 仅指定企业
 *   php artisan org:repair-creator-primary-dept --apply      # 实际写入
 */
class RepairCreatorPrimaryDeptCommand extends Command
{
    protected $signature = 'org:repair-creator-primary-dept
        {--company=* : 仅处理指定 company_id，可多次传入；不传则处理全部 provision_status=ready 的企业}
        {--apply : 实际写入（默认仅预演 dry-run）}';

    protected $description = '修复创建人主部门被改回根部门的历史数据';

    public function handle(OrgProvisionService $orgProvision): int
    {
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

        $matched = 0;
        foreach ($query->get() as $company) {
            $summary = $orgProvision->repairCreatorPrimaryDepartment($company, $apply);
            if ($summary === null) {
                continue;
            }

            $matched++;
            $prefix = $apply ? 'fixed' : 'dry-run';
            $this->line("  {$prefix} company_id={$company->id} {$summary}");
        }

        $mode = $apply ? 'apply' : 'dry-run';
        $this->newLine();
        $this->info("mode={$mode} matched={$matched}");

        return self::SUCCESS;
    }
}
