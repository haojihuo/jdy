<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（审计 Z-185、Z-069）：流水号取号和业务时区。
 *
 * 取号原来的写法是「事务里对计数行 lockForUpdate → 没有就 insert → 撞唯一键再锁一次」。
 * 某个周期的第一个号上，两个并发事务都锁在「不存在的行」上（间隙锁），随后的 insert 里有一个会收到死锁错误；
 * 代码把它当成唯一键冲突处理，可这时事务已经被 MySQL 回滚了，后面的「读当前值 → 写当前值 + 1」不在事务里，
 * 极端情况下会和第三个请求重号。
 *
 * 现在一条语句完成：INSERT … ON DUPLICATE KEY UPDATE current_value = LAST_INSERT_ID(current_value + 1)。
 * 不需要事务，也没有「先锁不存在的行」这一步。号仍然是在写 Mongo 之前取的，后面失败会跳号——不保证连号。
 */
class SerialCounter
{
    /** 业务时区：流水号的日期段和重置周期按它算（forms-service 的 APP_TIMEZONE 是 UTC，差 8 小时） */
    public static function timezone(): string
    {
        $tz = (string) config('jdy2_audit.business_timezone', 'Asia/Shanghai');
        try {
            new \DateTimeZone($tz);

            return $tz;
        } catch (\Throwable) {
            // 配错了也不能让提交失败
            return 'Asia/Shanghai';
        }
    }

    public static function next(
        string $conn,
        string $seqTable,
        int $systemId,
        int $columnId,
        string $fieldCode,
        string $ruleId,
        string $periodKey,
        int $initialValue
    ): int {
        $first = max(1, $initialValue);
        $now = now()->format('Y-m-d H:i:s');
        $sql = 'INSERT INTO `'.str_replace('`', '', $seqTable).'`'
            .' (`system_id`, `column_id`, `field_code`, `rule_id`, `period_key`, `current_value`, `created_at`, `updated_at`)'
            .' VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            .' ON DUPLICATE KEY UPDATE `current_value` = LAST_INSERT_ID(`current_value` + 1), `updated_at` = VALUES(`updated_at`)';
        $bindings = [$systemId, $columnId, $fieldCode, $ruleId, $periodKey, $first, $now, $now];

        // 并发往同一个空档插入时 InnoDB 仍可能报死锁（1213），这时语句整个没执行，重试即可
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                // 直接用写连接的 PDO：受影响行数和 LAST_INSERT_ID() 必须在同一个连接上取
                $pdo = DB::connection($conn)->getPdo();
                $stmt = $pdo->prepare($sql);
                $stmt->execute($bindings);

                // 新插入的行受影响行数是 1（号就是起始值）；已有行被自增是 2，新值在 LAST_INSERT_ID() 里
                if ($stmt->rowCount() === 1) {
                    self::assertUniqueKeyWorks($pdo, $seqTable, [$systemId, $columnId, $fieldCode, $ruleId, $periodKey]);

                    return $first;
                }
                $value = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
                if ($value <= 0) {
                    throw new \RuntimeException('serial counter returned no value');
                }

                return $value;
            } catch (\PDOException $e) {
                $deadlock = (int) ($e->errorInfo[1] ?? 0) === 1213 || (string) $e->getCode() === '40001';
                if (! $deadlock || $attempt >= 3) {
                    throw $e;
                }
                usleep(random_int(5, 30) * 1000);
            }
        }
    }

    /**
     * 取号完全依赖唯一键 uk_serial_seq_scope（ON DUPLICATE KEY）。计数表如果是别的途径建的、没有这个唯一键，
     * 每次取号都会插入新行、号永远是起始值，而且不报错（第二轮复核 R3-17）。
     * 所以每次「插入了新行」之后数一下这个周期有几行：多于一行说明唯一键不在，直接报错让提交失败，
     * 不能悄悄发出重号。只在每个周期的第一个号多一次主键范围内的小查询。
     *
     * @param  array{0: int, 1: int, 2: string, 3: string, 4: string}  $keys
     */
    private static function assertUniqueKeyWorks(\PDO $pdo, string $seqTable, array $keys): void
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM `'.str_replace('`', '', $seqTable).'`'
            .' WHERE `system_id` = ? AND `column_id` = ? AND `field_code` = ? AND `rule_id` = ? AND `period_key` = ?'
        );
        $stmt->execute($keys);
        if ((int) $stmt->fetchColumn() > 1) {
            Log::critical('forms.serial_sequence_unique_key_missing', ['table' => $seqTable]);

            throw new \RuntimeException('流水号计数表缺少唯一键 uk_serial_seq_scope，无法保证不重号，请联系管理员处理');
        }
    }

    /**
     * 建计数表。
     *
     * 原来是「hasTable → Schema::create」。Schema::create 实际是两条语句：先 CREATE TABLE，再 ALTER TABLE 加唯一索引。
     * 一个应用的头几笔并发提交会出两种事：后到的那个因「表已存在」500；更糟的是它如果在唯一索引加上之前就来取号，
     * 这时表上还没有唯一约束，同一个周期会插进多行，之后唯一索引永远加不上、号永远重复。
     * 取号现在完全依赖这个唯一键（ON DUPLICATE KEY），所以必须保证「表出现的那一刻唯一键就在」：
     * 用一条 CREATE TABLE IF NOT EXISTS 把列和唯一键一起建出来。列定义和上游 ensureSequenceTable 一致。
     */
    public static function ensureTable(string $conn, string $table): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $config = DB::connection($conn)->getConfig();
        $charset = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($config['charset'] ?? 'utf8mb4')) ?: 'utf8mb4';
        $collation = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($config['collation'] ?? ''));

        DB::connection($conn)->statement(
            'CREATE TABLE IF NOT EXISTS `'.str_replace('`', '', $table).'` ('
            .'`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
            .'`system_id` INT UNSIGNED NOT NULL DEFAULT 0, '
            .'`column_id` INT UNSIGNED NOT NULL DEFAULT 0, '
            .'`field_code` VARCHAR(128) NOT NULL, '
            .'`rule_id` VARCHAR(64) NOT NULL, '
            .'`period_key` VARCHAR(32) NOT NULL, '
            .'`current_value` BIGINT UNSIGNED NOT NULL DEFAULT 0, '
            .'`created_at` TIMESTAMP NULL DEFAULT NULL, '
            .'`updated_at` TIMESTAMP NULL DEFAULT NULL, '
            .'UNIQUE KEY `uk_serial_seq_scope` (`system_id`, `column_id`, `field_code`, `rule_id`, `period_key`)'
            .') DEFAULT CHARACTER SET '.$charset.($collation !== '' ? ' COLLATE '.$collation : '')
        );
    }
}
