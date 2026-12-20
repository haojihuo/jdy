<?php

declare(strict_types=1);

/**
 * 本机集成冒烟：在 TENANT_APP_DB_ENABLED=true 下验证 forms 定义读写（company_1 / system_id=1）。
 * 用法（forms-service 目录）：
 *   php scripts/smoke-app-isolation.php
 *
 * 前置：已执行 tenant:migrate-app-forms 1 --apply（或本脚本会自动 dry-run 提示）。
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config(['tenant.app_db_enabled' => true]);
config(['tenant.enabled' => true]);

$companyId = 1;
$systemId = 1;
$columnId = 1;

/** @var App\Services\Tenant\TenantConnectionManager $connMgr */
$connMgr = app(App\Services\Tenant\TenantConnectionManager::class);
/** @var App\Domain\Forms\FormDesignerDefinitionService $defs */
$defs = app(App\Domain\Forms\FormDesignerDefinitionService::class);
/** @var App\Services\Tenant\AppObjectNames $names */
$names = app(App\Services\Tenant\AppObjectNames::class);

$connMgr->configureMysql($companyId);
$conn = App\Services\Tenant\TenantConnectionManager::MYSQL_CONNECTION;
$defTable = $names->formDefinitions($systemId);
$legacyTable = App\Services\Tenant\AppObjectNames::LEGACY_FORM_DEFINITIONS;

echo "=== Smoke: app isolation (company_{$companyId}, system_id={$systemId}) ===".PHP_EOL;
echo "target def table: {$defTable}".PHP_EOL;

$hasPerApp = Illuminate\Support\Facades\Schema::connection($conn)->hasTable($defTable);
$legacyCount = Illuminate\Support\Facades\Schema::connection($conn)->hasTable($legacyTable)
    ? (int) Illuminate\Support\Facades\DB::connection($conn)->table($legacyTable)->where('system_id', $systemId)->count()
    : 0;
$perAppCount = $hasPerApp
    ? (int) Illuminate\Support\Facades\DB::connection($conn)->table($defTable)->count()
    : 0;

echo "legacy {$legacyTable}: {$legacyCount} rows (system_id={$systemId})".PHP_EOL;
echo "per-app {$defTable}: ".($hasPerApp ? "{$perAppCount} rows" : '(table missing)').PHP_EOL;

if (! $hasPerApp || $perAppCount === 0) {
    echo PHP_EOL.'提示：请先执行 php artisan tenant:migrate-app-forms '.$companyId.' --apply'.PHP_EOL;
    exit(1);
}

try {
    $latestId = $defs->resolveLatestDefinitionId($companyId, $systemId, $columnId);
    echo "resolveLatestDefinitionId: ".($latestId ?? 'null').PHP_EOL;

    if ($latestId !== null && $latestId > 0) {
        $raw = $defs->getRawSchema($companyId, $latestId, null, $systemId);
        $title = $raw['definition']['title'] ?? ($raw['schema']['formSchema']['title'] ?? null);
        echo 'getRawSchema ok, title='.($title ?? '(none)').PHP_EOL;
    }
} catch (Throwable $e) {
    echo 'FAIL: '.$e->getMessage().PHP_EOL;
    exit(1);
}

echo PHP_EOL.'Smoke PASSED'.PHP_EOL;
