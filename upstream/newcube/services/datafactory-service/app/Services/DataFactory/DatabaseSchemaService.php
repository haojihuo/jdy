<?php

namespace App\Services\DataFactory;

use App\Models\DfExternalConnection;
use PDO;

/**
 * 通过 information_schema 读取远程库表/字段元数据（禁止任意 SQL）。
 */
final class DatabaseSchemaService
{
    /**
     * @return list<array{table_name: string, table_comment: string|null}>
     */
    public function listTables(DfExternalConnection $conn, string $databaseName): array
    {
        DynamicMysqlConnection::assertSafeIdentifier($databaseName, '数据库名');
        $pdo = DynamicMysqlConnection::pdo($conn, $databaseName);

        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'BASE TABLE\'
             ORDER BY TABLE_NAME'
        );
        $stmt->execute([$databaseName]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $name = (string) ($r['TABLE_NAME'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = [
                'table_name' => $name,
                'table_comment' => isset($r['TABLE_COMMENT']) && $r['TABLE_COMMENT'] !== ''
                    ? (string) $r['TABLE_COMMENT']
                    : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{column_name: string, data_type: string, column_type: string, is_nullable: bool, column_comment: string|null, ordinal_position: int}>
     */
    public function listColumns(DfExternalConnection $conn, string $databaseName, string $tableName): array
    {
        DynamicMysqlConnection::assertSafeIdentifier($databaseName, '数据库名');
        DynamicMysqlConnection::assertSafeIdentifier($tableName, '表名');
        $pdo = DynamicMysqlConnection::pdo($conn, $databaseName);

        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_COMMENT, ORDINAL_POSITION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([$databaseName, $tableName]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $col = (string) ($r['COLUMN_NAME'] ?? '');
            if ($col === '') {
                continue;
            }
            $out[] = [
                'column_name' => $col,
                'data_type' => (string) ($r['DATA_TYPE'] ?? 'string'),
                'column_type' => (string) ($r['COLUMN_TYPE'] ?? ''),
                'is_nullable' => strtoupper((string) ($r['IS_NULLABLE'] ?? '')) === 'YES',
                'column_comment' => isset($r['COLUMN_COMMENT']) && $r['COLUMN_COMMENT'] !== ''
                    ? (string) $r['COLUMN_COMMENT']
                    : null,
                'ordinal_position' => (int) ($r['ORDINAL_POSITION'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Map MySQL DATA_TYPE / COLUMN_TYPE to a data-factory field type.
     * tinyint(1) is boolean; other tinyint stays integer.
     */
    public static function mapMysqlTypeToFieldType(string $dataType, ?string $columnType = null): string
    {
        $t = strtolower(trim($dataType));
        $ct = strtolower(trim((string) $columnType));

        if ($t === 'tinyint' && preg_match('/^tinyint\\(1\\)(\\s+unsigned)?$/', $ct) === 1) {
            return 'boolean';
        }

        return match (true) {
            in_array($t, ['tinytext', 'text', 'mediumtext', 'longtext'], true) => 'text',
            $t === 'json' => 'json',
            $t === 'time' => 'time',
            in_array($t, ['int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint'], true) => 'integer',
            in_array($t, ['decimal', 'numeric', 'float', 'double', 'real'], true) => 'decimal',
            in_array($t, ['date'], true) => 'date',
            in_array($t, ['datetime', 'timestamp'], true) => 'datetime',
            in_array($t, ['bit', 'bool', 'boolean'], true) => 'boolean',
            default => 'string',
        };
    }
}
