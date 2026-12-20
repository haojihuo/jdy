<?php

namespace App\Console\Commands;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Support\PlatformCompany;
use Illuminate\Console\Command;

/**
 * Backfill company_subscriptions from legacy companies.plan_id.
 *
 * Usage:
 *   php artisan company:backfill-subscriptions
 *   php artisan company:backfill-subscriptions --company=5
 *   php artisan company:backfill-subscriptions --apply
 */
class BackfillCompanySubscriptionsCommand extends Command
{
    protected $signature = 'company:backfill-subscriptions
        {--company=* : Only these company_id values; omit to process all with plan_id}
        {--apply : Persist writes (default is dry-run)}';

    protected $description = 'Backfill company_subscriptions from companies.plan_id (skip platform; idempotent)';

    public function handle(CompanySubscriptionService $subscriptions): int
    {
        $apply = (bool) $this->option('apply');
        $companyIds = array_values(array_filter(
            array_map(static fn ($id) => (int) $id, (array) $this->option('company')),
            static fn (int $id) => $id > 0
        ));

        $query = Company::query()
            ->whereNotNull('plan_id')
            ->where('plan_id', '>', 0)
            ->orderBy('id');

        if ($companyIds !== []) {
            $query->whereIn('id', $companyIds);
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Company> $companies */
        $companies = $query->get();

        if ($companies->isEmpty()) {
            $this->warn('No companies with plan_id > 0');

            return self::SUCCESS;
        }

        $wouldMigrate = 0;
        $migrated = 0;
        $skippedExisting = 0;
        $skippedPlatform = 0;

        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $planId = (int) $company->plan_id;

            if (PlatformCompany::matches($companyId)) {
                $skippedPlatform++;
                $this->line("  skip platform company_id={$companyId}");

                continue;
            }

            $current = $subscriptions->getCurrent($companyId);
            if ($current !== null) {
                $skippedExisting++;
                $this->line("  skip company_id={$companyId} (current subscription id={$current->id} plan_id={$current->plan_id})");

                continue;
            }

            $startedAt = $company->registered_at ?? $company->created_at;
            $label = (string) $company->name;
            $wouldMigrate++;
            $this->line("  migrate company_id={$companyId} name={$label} plan_id={$planId}");

            if (! $apply) {
                continue;
            }

            $subscriptions->migrateFromLegacyPlan(
                $companyId,
                $planId,
                [
                    'started_at' => $startedAt,
                ],
                'backfill from companies.plan_id'
            );
            $migrated++;
        }

        $this->newLine();
        $this->info($apply ? 'Apply summary' : 'Dry-run summary (pass --apply to write)');
        $this->table(
            ['metric', 'count'],
            [
                ['candidates', $companies->count()],
                ['would_migrate / migrated', $apply ? $migrated : $wouldMigrate],
                ['skipped_existing', $skippedExisting],
                ['skipped_platform', $skippedPlatform],
            ]
        );

        return self::SUCCESS;
    }
}
