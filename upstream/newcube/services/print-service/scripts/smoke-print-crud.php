<?php

/**
 * 阶段 1 冒烟：真实租户 MySQL + Mongo CRUD。
 * 仅在已由平台创建的隔离测试租户中运行，结束时硬删除本次数据。
 * 用法：
 *   SMOKE_COMPANY_ID=999 SMOKE_SYSTEM_A=900001 SMOKE_SYSTEM_B=900002 \
 *   SMOKE_COLUMN_ID=1 SMOKE_ALLOW_HARD_CLEANUP=YES php scripts/smoke-print-crud.php
 *
 * 环境变量（可选）：
 *   SMOKE_COMPANY_ID          必填：隔离测试租户 ID（不得为 1）
 *   SMOKE_SYSTEM_A            必填：测试应用 A ID
 *   SMOKE_SYSTEM_B            必填：测试应用 B ID，且必须不同于 A
 *   SMOKE_COLUMN_ID           必填：测试栏目 ID
 *   SMOKE_ALLOW_HARD_CLEANUP  必填：固定值 YES，确认允许清理本次写入的数据
 *   SMOKE_ALLOW_COMPANY_1     当 company_id=1 时必填：固定值 YES
 *
 * 注意：禁止在 try 内 exit()/die()，否则 finally 清理不会执行。
 */

use App\Domain\PrintTemplate\PrintTemplateService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$companyId = (int) getenv('SMOKE_COMPANY_ID');
$systemA = (int) getenv('SMOKE_SYSTEM_A');
$systemB = (int) getenv('SMOKE_SYSTEM_B');
$columnId = (int) getenv('SMOKE_COLUMN_ID');
$cleanupConfirmed = getenv('SMOKE_ALLOW_HARD_CLEANUP') === 'YES';
$companyOneConfirmed = getenv('SMOKE_ALLOW_COMPANY_1') === 'YES';

if ($companyId <= 0 || ($companyId === 1 && ! $companyOneConfirmed) || $systemA <= 0 || $systemB <= 0 || $systemA === $systemB || $columnId <= 0 || ! $cleanupConfirmed) {
    fwrite(STDERR, "SMOKE_CONFIG_INVALID: require a positive company_id, explicit SMOKE_ALLOW_COMPANY_1=YES for company_1, distinct positive system IDs, positive column_id, and SMOKE_ALLOW_HARD_CLEANUP=YES\n");
    exit(2);
}

/** @var PrintTemplateService $svc */
$svc = $app->make(PrintTemplateService::class);
/** @var TenantConnectionManager $connections */
$connections = $app->make(TenantConnectionManager::class);
/** @var AppObjectNames $names */
$names = $app->make(AppObjectNames::class);
/** @var TenantMongoWriter $writer */
$writer = $app->make(TenantMongoWriter::class);

/** @var array<int, array{id: int, mongo_object_id: string, system_id: int}> $createdRows */
$createdRows = [];

$hardPurge = static function (int $templateId, string $mongoObjectId, int $systemId) use ($connections, $names, $writer, $companyId): bool {
    $connections->configureMysql($companyId);
    $conn = TenantConnectionManager::MYSQL_CONNECTION;
    $table = $names->printTemplates($systemId);
    $dbName = $connections->tenantMysqlDatabaseName($companyId);
    $collection = $names->mongoPrintTemplates($systemId);
    $ok = true;

    try {
        if ($mongoObjectId !== '') {
            try {
                $writer->deleteById($dbName, $mongoObjectId, $collection);
            } catch (Throwable $e) {
                fwrite(STDERR, "ERROR: mongo purge failed id={$mongoObjectId}: {$e->getMessage()}\n");
                $ok = false;
            }
        }
        try {
            DB::connection($conn)->table($table)->where('id', $templateId)->delete();
        } catch (Throwable $e) {
            fwrite(STDERR, "ERROR: mysql purge failed id={$templateId}: {$e->getMessage()}\n");
            $ok = false;
        }
    } finally {
        DB::purge($conn);
    }

    return $ok;
};

$exitCode = 0;

try {
    echo "== store A (system={$systemA}) ==\n";
    $created = $svc->store($companyId, 99, $systemA, $columnId, 'smoke-a', [
        'cells' => [['v' => 'hello']],
        'paper' => ['size' => 'A4'],
    ]);
    $createdRows[] = ['id' => $created['id'], 'mongo_object_id' => $created['mongo_object_id'], 'system_id' => $systemA];
    $idA = $created['id'];
    echo "id={$idA} mongo={$created['mongo_object_id']}\n";

    echo "== list A ==\n";
    $list = $svc->list($companyId, $systemA, $columnId);
    echo 'count='.count($list)."\n";

    echo "== show A ==\n";
    $show = $svc->show($companyId, $idA, $systemA);
    echo 'name='.$show['template']['name']."\n";

    echo "== cross system isolation (expect not found) ==\n";
    try {
        $svc->show($companyId, $idA, $systemB);
        throw new RuntimeException('FAIL: cross access succeeded');
    } catch (RuntimeException $e) {
        if (str_starts_with($e->getMessage(), 'FAIL:')) {
            throw $e;
        }
        echo 'OK: '.$e->getMessage()."\n";
    } catch (Throwable $e) {
        echo 'OK: '.$e->getMessage()."\n";
    }

    echo "== update A ==\n";
    $svc->update($companyId, $idA, $systemA, 'smoke-a-updated', ['cells' => [['v' => 'world']]]);

    echo "== store second + setDefault ==\n";
    $created2 = $svc->store($companyId, 99, $systemA, $columnId, 'smoke-a2', ['cells' => []]);
    $createdRows[] = ['id' => $created2['id'], 'mongo_object_id' => $created2['mongo_object_id'], 'system_id' => $systemA];
    $idA2 = $created2['id'];
    $svc->setDefault($companyId, $idA2, $systemA);
    $list2 = $svc->list($companyId, $systemA, $columnId);
    $defaults = array_values(array_filter($list2, fn ($r) => $r['is_default']));
    echo 'default_count='.count($defaults).' default_id='.($defaults[0]['id'] ?? 0)."\n";

    echo "== soft delete A (业务语义) ==\n";
    $svc->destroy($companyId, $idA, $systemA);
    try {
        $svc->show($companyId, $idA, $systemA);
        throw new RuntimeException('FAIL: soft-deleted still visible');
    } catch (RuntimeException $e) {
        if (str_starts_with($e->getMessage(), 'FAIL:')) {
            throw $e;
        }
        echo 'OK: '.$e->getMessage()."\n";
    } catch (Throwable $e) {
        echo 'OK: '.$e->getMessage()."\n";
    }

    echo "== soft delete second ==\n";
    $svc->destroy($companyId, $idA2, $systemA);

    echo "SMOKE_OK\n";
} catch (Throwable $e) {
    $exitCode = 1;
    echo $e->getMessage()."\n";
} finally {
    echo "== hard cleanup created rows ==\n";
    $cleanupOk = true;
    foreach ($createdRows as $row) {
        if ($hardPurge($row['id'], $row['mongo_object_id'], $row['system_id'])) {
            echo "purged id={$row['id']} system={$row['system_id']}\n";
        } else {
            $cleanupOk = false;
            echo "purge FAILED id={$row['id']} system={$row['system_id']}\n";
        }
    }
    if (! $cleanupOk) {
        $exitCode = 1;
        echo "SMOKE_CLEANUP_FAILED\n";
    }
}

exit($exitCode);
