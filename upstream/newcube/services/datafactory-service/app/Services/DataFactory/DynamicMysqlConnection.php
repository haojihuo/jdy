<?php

namespace App\Services\DataFactory;

use App\Models\DfExternalConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;

/**
 * 基于 df_external_connections 动态注册 MySQL 连接（仅用于元数据读取与有限预览）。
 */
final class DynamicMysqlConnection
{
    public const CONNECTION_NAME = 'df_dynamic_mysql';

    /**
     * @return array{driver: string, host: string, port: int, database: string, username: string, password: string, charset: string, collation: string}
     */
    public static function configFromModel(DfExternalConnection $conn, ?string $database = null): array
    {
        $db = $database ?? $conn->default_database;
        if ($db === null || trim($db) === '') {
            throw new InvalidArgumentException('请指定数据库名');
        }
        self::assertSafeIdentifier($db, '数据库名');

        $extra = is_array($conn->extra_json) ? $conn->extra_json : [];
        $extra = \App\Support\Jdy2ExternalDbGuard::sanitizeExtra($extra); // jdy2-audit: Z-149 charset whitelist
        $jdy2Host = \App\Support\Jdy2ExternalDbGuard::resolveAllowedHost((string) $conn->host, (int) ($conn->port ?: 3306)); // jdy2-audit: Z-043 host guard

        return [
            'driver' => 'mysql',
            'host' => $jdy2Host, // jdy2-audit: Z-043 pinned host（校验过的地址，防 DNS 重绑定）
            'port' => (int) ($conn->port ?: 3306),
            'database' => $db,
            'username' => (string) $conn->username,
            'password' => self::decryptPassword($conn),
            'charset' => (string) ($extra['charset'] ?? 'utf8mb4'),
            'collation' => (string) ($extra['collation'] ?? 'utf8mb4_unicode_ci'),
            'options' => \App\Support\Jdy2ExternalDbGuard::pdoOptions(), // jdy2-audit: Z-043 connect timeout
        ];
    }

    public static function decryptPassword(DfExternalConnection $conn): string
    {
        $enc = (string) ($conn->password_encrypted ?? '');
        if ($enc === '') {
            return '';
        }

        return \Illuminate\Support\Facades\Crypt::decryptString($enc);
    }

    public static function encryptPassword(string $plain): string
    {
        return \Illuminate\Support\Facades\Crypt::encryptString($plain);
    }

    /**
     * 注册并返回 PDO 连接（调用方勿执行任意 SQL，仅允许封装好的查询）。
     */
    public static function pdo(DfExternalConnection $conn, ?string $database = null): PDO
    {
        $cfg = self::configFromModel($conn, $database);
        DB::purge(self::CONNECTION_NAME);
        config(['database.connections.'.self::CONNECTION_NAME => array_merge($cfg, [
            'prefix' => '',
            'strict' => true,
            'options' => extension_loaded('pdo_mysql') ? [
                PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
                PDO::ATTR_TIMEOUT => \App\Support\Jdy2ExternalDbGuard::connectTimeout(), // jdy2-audit: Z-043 pdo timeout
            ] : [],
        ])]);

        return DB::connection(self::CONNECTION_NAME)->getPdo();
    }

    /** 连接测试：SELECT 1 */
    public static function test(DfExternalConnection $conn, ?string $database = null): void
    {
        if ($database !== null && $database !== '') {
            self::assertSafeIdentifier($database, '数据库名');
        }
        $cfg = self::configFromModel($conn, $database ?: ($conn->default_database ?: 'mysql'));
        if ($database === null && ($conn->default_database === null || $conn->default_database === '')) {
            // 无默认库时连 mysql 系统库做连通性探测
            $cfg['database'] = 'mysql';
        }
        DB::purge(self::CONNECTION_NAME);
        config(['database.connections.'.self::CONNECTION_NAME => $cfg]);
        DB::connection(self::CONNECTION_NAME)->select('SELECT 1');
    }

    /**
     * 校验库/表/列名：允许 Unicode 字母（含中文）、数字、下划线；禁止 SQL 注入相关字符。
     */
    public static function assertSafeIdentifier(string $name, string $label = '标识符'): void
    {
        if ($name === '') {
            throw new InvalidArgumentException($label.'格式非法');
        }
        if (preg_match('/[`;\'\x00-\x1F\x7F]/u', $name)) {
            throw new InvalidArgumentException($label.'格式非法');
        }
        if (! preg_match('/^[\p{L}\p{N}_]+$/u', $name)) {
            throw new InvalidArgumentException($label.'格式非法');
        }
    }

    /** MySQL 反引号转义后包裹标识符（库名/表名/列名）。 */
    public static function quoteIdentifier(string $name): string
    {
        self::assertSafeIdentifier($name);

        return '`'.str_replace('`', '``', $name).'`';
    }
}
