<?php

declare(strict_types=1);

$pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=company_1', 'root', 'root', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
echo 'company_1 tables: '.implode(', ', $tables).PHP_EOL;

foreach (['system_columns', 'form_designer_definitions', 'form_instances_index'] as $t) {
    if (in_array($t, $tables, true)) {
        $n = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
        echo "  {$t}: {$n} rows".PHP_EOL;
        if ($t === 'system_columns' && $n > 0) {
            $apps = $pdo->query('SELECT DISTINCT system_app_id FROM system_columns ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
            echo '    distinct system_app_id: '.implode(', ', $apps).PHP_EOL;
        }
        if ($t === 'form_designer_definitions' && $n > 0) {
            $apps = $pdo->query('SELECT DISTINCT system_id FROM form_designer_definitions ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
            echo '    distinct system_id: '.implode(', ', $apps).PHP_EOL;
        }
    } else {
        echo "  {$t}: (missing)".PHP_EOL;
    }
}

if (class_exists(MongoDB\Driver\Manager::class)) {
    $m = new MongoDB\Driver\Manager('mongodb://127.0.0.1:27017');
    foreach (['form_designer_schemas', 'form_instances', 'form_instance_lines'] as $coll) {
        $cmd = new MongoDB\Driver\Command(['count' => $coll, 'query' => new stdClass]);
        try {
            $cur = $m->executeCommand('company_1', $cmd);
            $n = (int) (($cur->toArray()[0]->n ?? 0));
            echo "  mongo company_1.{$coll}: {$n} docs".PHP_EOL;
        } catch (Throwable $e) {
            echo "  mongo company_1.{$coll}: ".$e->getMessage().PHP_EOL;
        }
    }
}
