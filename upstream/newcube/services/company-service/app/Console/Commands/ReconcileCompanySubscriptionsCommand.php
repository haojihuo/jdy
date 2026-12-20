<?php

namespace App\Console\Commands;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Support\PlatformCompany;
use Illuminate\Console\Command;

/**
 * Reconcile companies.plan_id vs company_subscriptions (is_current=1).
 *
 * Usage:
 *   php artisan company:reconcile-subscriptions
 *   php artisan company:reconcile-subscriptions --company=5
 *   php artisan company:reconcile-subscriptions --fix
 */
class ReconcileCompanySubscriptionsCommand extends Command
{
    protected $signature = 'company:reconcile-subscriptions
        {--company=* : Only these company_id values}
        {--fix : Apply safe repairs (see description)}';

    protected $description = 'Reconcile companies.plan_id with current subscriptions; optional --fix';

    public function handle(CompanySubscriptionService $subscriptions): int
    {
        $fix = (bool) $this->option('fix');
        $filterIds = array_values(array_filter(
            array_map(static fn ($id) => (int) $id, (array) $this->option('company')),
            static fn (int $id) => $id > 0
        ));

        $issues = [
            'missing_subscription' => [],
            'plan_mismatch' => [],
            'orphan_subscription' => [],
            'multi_current' => [],
            'platform_has_plan' => [],
            'platform_has_subscription' => [],
        ];

        $fixed = [
            'backfilled' => 0,
            'plan_id_synced' => 0,
            'platform_plan_cleared' => 0,
            'platform_subs_cleared' => 0,
        ];

        $companyQuery = Company::query()->orderBy('id');
        if ($filterIds !== []) {
            $companyQuery->whereIn('id', $filterIds);
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Company> $companies */
        $companies = $companyQuery->get();

        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $legacyPlanId = $company->plan_id !== null ? (int) $company->plan_id : null;
            $isPlatform = PlatformCompany::matches($companyId);

            $currentRows = CompanySubscription::query()
                ->where('company_id', $companyId)
                ->where('is_current', 1)
                ->orderBy('id')
                ->get();

            if ($currentRows->count() > 1) {
                $issues['multi_current'][] = [
                    'company_id' => $companyId,
                    'count' => $currentRows->count(),
                    'subscription_ids' => $currentRows->pluck('id')->all(),
                ];
            }

            /** @var CompanySubscription|null $current */
            $current = $currentRows->last();

            if ($isPlatform) {
                if ($legacyPlanId !== null) {
                    $issues['platform_has_plan'][] = [
                        'company_id' => $companyId,
                        'plan_id' => $legacyPlanId,
                    ];
                    if ($fix) {
                        $company->plan_id = null;
                        $company->save();
                        $fixed['platform_plan_cleared']++;
                    }
                }
                if ($currentRows->isNotEmpty()) {
                    $issues['platform_has_subscription'][] = [
                        'company_id' => $companyId,
                        'subscription_ids' => $currentRows->pluck('id')->all(),
                    ];
                    if ($fix) {
                        CompanySubscription::query()
                            ->where('company_id', $companyId)
                            ->where('is_current', 1)
                            ->update([
                                'is_current' => 0,
                                'status' => CompanySubscription::STATUS_CANCELLED,
                            ]);
                        $fixed['platform_subs_cleared']++;
                    }
                }

                continue;
            }

            if ($current === null && $legacyPlanId !== null && $legacyPlanId > 0) {
                $issues['missing_subscription'][] = [
                    'company_id' => $companyId,
                    'plan_id' => $legacyPlanId,
                ];
                if ($fix) {
                    $subscriptions->migrateFromLegacyPlan(
                        $companyId,
                        $legacyPlanId,
                        [
                            'started_at' => $company->registered_at ?? $company->created_at,
                        ],
                        'reconcile fix: missing subscription'
                    );
                    $fixed['backfilled']++;
                }

                continue;
            }

            if ($current !== null) {
                $subPlanId = (int) $current->plan_id;
                if ($legacyPlanId === null || $legacyPlanId <= 0) {
                    $issues['orphan_subscription'][] = [
                        'company_id' => $companyId,
                        'subscription_plan_id' => $subPlanId,
                        'companies_plan_id' => $legacyPlanId,
                    ];
                    if ($fix) {
                        $company->plan_id = $subPlanId;
                        $company->save();
                        $fixed['plan_id_synced']++;
                    }
                } elseif ($legacyPlanId !== $subPlanId) {
                    $issues['plan_mismatch'][] = [
                        'company_id' => $companyId,
                        'companies_plan_id' => $legacyPlanId,
                        'subscription_plan_id' => $subPlanId,
                        'subscription_id' => (int) $current->id,
                    ];
                    if ($fix) {
                        // Subscription is source of truth during dual-write period.
                        $company->plan_id = $subPlanId;
                        $company->save();
                        $fixed['plan_id_synced']++;
                    }
                }
            }
        }

        // Orphan currents for company ids not in filter set when filtering � skipped.
        // Detect multi_current globally for filtered companies already done above.

        $this->renderReport($issues, $fix, $fixed);

        $hasBlocking = $issues['multi_current'] !== [];
        if ($hasBlocking) {
            $this->error('Found multi_current rows; fix manually (keep one is_current=1).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $issues
     * @param  array<string, int>  $fixed
     */
    private function renderReport(array $issues, bool $fix, array $fixed): void
    {
        $this->info($fix ? 'Reconcile report (with --fix applied)' : 'Reconcile report (dry-run; pass --fix to repair)');

        $summary = [];
        foreach ($issues as $type => $rows) {
            $summary[] = [$type, count($rows)];
        }
        $this->table(['issue', 'count'], $summary);

        foreach ($issues as $type => $rows) {
            if ($rows === []) {
                continue;
            }
            $this->newLine();
            $this->warn($type.':');
            foreach (array_slice($rows, 0, 50) as $row) {
                $this->line('  '.json_encode($row, JSON_UNESCAPED_UNICODE));
            }
            if (count($rows) > 50) {
                $this->line('  ... and '.(count($rows) - 50).' more');
            }
        }

        if ($fix) {
            $this->newLine();
            $this->info('Fixes applied:');
            $this->table(
                ['fix', 'count'],
                [
                    ['backfilled', $fixed['backfilled']],
                    ['plan_id_synced', $fixed['plan_id_synced']],
                    ['platform_plan_cleared', $fixed['platform_plan_cleared']],
                    ['platform_subs_cleared', $fixed['platform_subs_cleared']],
                ]
            );
        }
    }
}
