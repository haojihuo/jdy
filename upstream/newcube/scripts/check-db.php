<?php
declare(strict_types=1);
$hosts = [['127.0.0.1', 3306, 'root', 'root'], ['127.0.0.1', 3306, 'newcube', 'newcube']];
foreach ($hosts as [$h, $p, $u, $pw]) {
    try {
        $pdo = new PDO("mysql:host={$h};port={$p}", $u, $pw);
        echo "MySQL OK user={$u}\n";
        foreach (['company_1', 'newcube_forms'] as $db) {
            $st = $pdo->query("SHOW DATABASES LIKE '{$db}'");
            echo "  db {$db}: " . ($st->fetch() ? 'yes' : 'no') . "\n";
        }
    } catch (Throwable $e) {
        echo "MySQL fail user={$u}: {$e->getMessage()}\n";
    }
}
if (extension_loaded('mongodb')) {
    echo "mongodb extension: yes\n";
    try {
        $m = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
        echo "mongo ping: ok\n";
    } catch (Throwable $e) {
        echo "mongo: {$e->getMessage()}\n";
    }
} else {
    echo "mongodb extension: no\n";
}
