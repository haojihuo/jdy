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
    fwrite(STDERR, "Usage: php tools/check_mongo_schema.php <dbName> <objectIdHex>\n");
    exit(2);
}

$manager = new Manager($dsn);
$namespace = $db.'.form_designer_schemas';

$cursor = $manager->executeQuery($namespace, new Query(['_id' => new ObjectId($hex)]));
$rows = $cursor->toArray();

if (count($rows) === 0) {
    fwrite(STDERR, "not found\n");
    exit(1);
}

$doc = (array) $rows[0];
$schema = (array) ($doc['schema'] ?? []);
$formSchema = (array) ($schema['formSchema'] ?? []);
$fieldSchema = (array) ($schema['fieldSchema'] ?? []);

echo json_encode([
    '_id' => (string) ($doc['_id'] ?? ''),
    'system_id' => $doc['system_id'] ?? null,
    'column_id' => $doc['column_id'] ?? null,
    'title' => $formSchema['title'] ?? null,
    'first_label' => isset($fieldSchema[0]) ? (($fieldSchema[0]->label ?? null) ?: ($fieldSchema[0]['label'] ?? null)) : null,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;

