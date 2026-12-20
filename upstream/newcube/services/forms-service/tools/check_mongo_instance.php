<?php

declare(strict_types=1);

use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

require __DIR__.'/../vendor/autoload.php';

$dsn = getenv('MONGODB_HOST')
    ? sprintf('mongodb://%s:%s/', getenv('MONGODB_HOST'), getenv('MONGODB_PORT') ?: '27017')
    : 'mongodb://127.0.0.1:27017/';

$db = $argv[1] ?? 'company_1';
$hex = $argv[2] ?? null;

if ($hex === null) {
    fwrite(STDERR, "Usage: php tools/check_mongo_instance.php <dbName> <instanceObjectIdHex>\n");
    exit(2);
}

$manager = new Manager($dsn);
$instanceNs = $db.'.form_instances';
$linesNs = $db.'.form_instance_lines';

$instance = $manager->executeQuery($instanceNs, new Query(['_id' => new ObjectId($hex)]))->toArray();
if (count($instance) === 0) {
    fwrite(STDERR, "instance not found\n");
    exit(1);
}

$lines = $manager->executeQuery($linesNs, new Query(['instance_id' => new ObjectId($hex)]))->toArray();

echo json_encode([
    'instance_id' => $hex,
    'definition_id' => $instance[0]->definition_id ?? null,
    'status' => $instance[0]->status ?? null,
    'root_values_keys' => array_keys((array) ($instance[0]->root_values ?? [])),
    'lines_count' => count($lines),
    'first_line' => isset($lines[0]) ? [
        'subform_field_id' => $lines[0]->subform_field_id ?? null,
        'line_no' => $lines[0]->line_no ?? null,
        'values' => $lines[0]->values ?? null,
    ] : null,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;

