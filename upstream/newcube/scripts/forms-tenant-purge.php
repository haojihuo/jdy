<?php
/**
 * 清空指定租户库中的表单设计器 / 实例数据（MySQL + Mongo）。
 * 用法：php scripts/forms-tenant-purge.php [company_id]
 */
declare(strict_types=1);

$companyId = (int) ($argv[1] ?? getenv('COMPANY_ID') ?: '1');
$dbName = 'company_'.$companyId;

$mysqlUser = getenv('DB_USERNAME') ?: 'root';
$mysqlPass = getenv('DB_PASSWORD') ?: 'root';
$mysqlHost = getenv('DB_HOST') ?: '127.0.0.1';
$mysqlPort = (int) (getenv('DB_PORT') ?: '3306');

echo "Purging tenant: {$dbName}\n";

try {
    $pdo = new PDO(
        "mysql:host={$mysqlHost};port={$mysqlPort};dbname={$dbName};charset=utf8mb4",
        $mysqlUser,
        $mysqlPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    fwrite(STDERR, "MySQL connect failed: {$e->getMessage()}\n");
    exit(1);
}

$mysqlTables = ['form_instances_index', 'form_designer_definitions'];
foreach ($mysqlTables as $table) {
    $exists = $pdo->query("SHOW TABLES LIKE '{$table}'")->fetch();
    if (! $exists) {
        echo "  MySQL skip (no table): {$table}\n";
        continue;
    }
    $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    $pdo->exec("DELETE FROM `{$table}`");
    echo "  MySQL {$table}: deleted {$count} row(s)\n";
}

if (! extension_loaded('mongodb')) {
    fwrite(STDERR, "mongodb extension missing; Mongo collections not purged.\n");
    exit(1);
}

$mongoHost = getenv('MONGODB_HOST') ?: '127.0.0.1';
$mongoPort = getenv('MONGODB_PORT') ?: '27017';
$manager = new MongoDB\Driver\Manager("mongodb://{$mongoHost}:{$mongoPort}/");

$mongoCollections = ['form_instance_lines', 'form_instances', 'form_designer_schemas'];
foreach ($mongoCollections as $coll) {
    $ns = "{$dbName}.{$coll}";
    try {
        $before = $manager->executeQuery($ns, new MongoDB\Driver\Query([], ['limit' => 100000]))->toArray();
        $n = count($before);
        if ($n > 0) {
            $bulk = new MongoDB\Driver\BulkWrite;
            $bulk->delete([]);
            $manager->executeBulkWrite($ns, $bulk);
        }
        echo "  Mongo {$coll}: deleted {$n} document(s)\n";
    } catch (Throwable $e) {
        echo "  Mongo {$coll}: skip ({$e->getMessage()})\n";
    }
}

echo "Done.\n";
