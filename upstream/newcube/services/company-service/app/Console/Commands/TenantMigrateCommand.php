<?php

namespace App\Console\Commands;

use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Console\Command;

/**
 * php artisan tenant:migrate 12
 * php artisan tenant:migrate 12 13 14
 * php artisan tenant:migrate --all
 */
class TenantMigrateCommand extends Command
{
    protected $signature = 'tenant:migrate
        {companyId?* : ?? ID??????? 12 13 14?}
        {--all : ??? provision_status=ready ???????}';

    protected $description = '??????????? tenant_mysql migrations';

    public function handle(TenantMysqlMigrationService $migrationService): int
    {
        $companyIds = $this->resolveCompanyIds();

        if ($companyIds === []) {
            $this->error('??????? companyId???? --all ???');
            $this->line('  ??: php artisan tenant:migrate 12');
            $this->line('        php artisan tenant:migrate 12 13 14');
            $this->line('        php artisan tenant:migrate --all');

            return self::FAILURE;
        }

        $this->info(sprintf('???? %d ????...', count($companyIds)));

        $success = 0;
        $failed = 0;

        foreach ($companyIds as $companyId) {
            try {
                $migrationService->ensureSchema($companyId);
                $this->line("  <info>?</info> company_{$companyId} ????");
                $success++;
            } catch (\Throwable $e) {
                $this->line("  <error>?</error> company_{$companyId} ????: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->newLine();
        $this->info("??: ?? {$success}, ?? {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function resolveCompanyIds(): array
    {
        if ($this->option('all')) {
            return $this->allReadyCompanyIds();
        }

        $raw = $this->argument('companyId');
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($v) => (int) $v, $raw),
            static fn (int $id) => $id > 0
        ));
    }

    /**
     * @return list<int>
     */
    private function allReadyCompanyIds(): array
    {
        return \App\Models\Company::query()
            ->where('provision_status', 'ready')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
