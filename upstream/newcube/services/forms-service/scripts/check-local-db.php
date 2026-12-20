<?php

declare(strict_types=1);

echo 'mongo ext: '.(class_exists(MongoDB\Driver\Manager::class) ? 'yes' : 'no').PHP_EOL;

try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', 'root', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $dbs = $pdo->query("SHOW DATABASES LIKE 'company_%'")->fetchAll(PDO::FETCH_COLUMN);
    echo 'mysql: ok, tenant dbs: '.implode(', ', $dbs ?: ['(none)']).PHP_EOL;
} catch (Throwable $e) {
    echo 'mysql: '.$e->getMessage().PHP_EOL;
}

if (class_exists(MongoDB\Driver\Manager::class)) {
    try {
        $m = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
        $cmd = new MongoDB\Driver\Command(['ping' => 1]);
        $m->executeCommand('admin', $cmd);
        echo 'mongo ping: ok'.PHP_EOL;
    } catch (Throwable $e) {
        echo 'mongo ping: '.$e->getMessage().PHP_EOL;
    }
}
