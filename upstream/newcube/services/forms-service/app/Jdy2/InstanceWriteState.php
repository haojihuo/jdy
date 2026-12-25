<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（审计 Z-088、Z-115）：表单实例索引行（MySQL）上的两件小事。
 *
 * 1. 「写入中」状态。Mongo 和 MySQL 双写没有事务（Mongo 单机开不了）。原来的顺序是 Mongo 主单 → 子表行 → MySQL 索引行，
 *    进程中途被杀就留下「Mongo 里有、索引里没有」的单子：按字段查询的列表里看得见，点开却报不存在，也没有任何地方能找到它。
 *    现在先在索引表占一行 status=writing，再写 Mongo，最后把索引行改成正式状态。中途断了，留下的是一条 writing 的索引行，
 *    对账命令（jdy2:forms-reconcile）按它就能找到并收拾。
 *
 * 2. 整型版本号。乐观锁原来比的是 updated_at，只到秒，两个请求在同一秒内都能通过比对。
 *    索引表加一列 version，抢版本时用「WHERE version = 读到的值」做条件更新，只有一个请求能成功。
 *    列是按需加的（MySQL 8 加带默认值的列是瞬时操作）；加不上就退回原来按 updated_at 的做法，不影响保存。
 */
class InstanceWriteState
{
    public const WRITING = 'writing';

    /**
     * 抢版本。
     *
     * @param  object  $idx  本次请求开头读到的索引行
     * @return bool|null  true 抢到；false 被别人先改了；null 版本列不可用，调用方按原来的办法处理
     */
    public static function claimVersion(string $conn, string $indexTable, object $idx): ?bool
    {
        $hasColumn = property_exists($idx, 'version');
        if (! $hasColumn && ! self::addVersionColumn($conn, $indexTable)) {
            return null;
        }

        // 列是刚加的：这一行读出来时还没有 version，按默认值 0 算
        $readVersion = $hasColumn ? (int) $idx->version : 0;

        try {
            $affected = DB::connection($conn)->table($indexTable)
                ->where('id', (int) $idx->id)
                ->where('version', $readVersion)
                ->update([
                    'version' => DB::raw('`version` + 1'),
                    'updated_at' => GuardedInstanceWrite::nextUpdatedAt($conn), // jdy2-auto: 只往前走，不会拨回到别人手里拿着的那一秒
                ]);
        } catch (\Throwable $e) {
            Log::warning('forms.instance_version_claim_failed', ['table' => $indexTable, 'error' => $e->getMessage()]);

            return null;
        }

        return $affected > 0;
    }

    /**
     * jdy2-rowver：不走整单保存、单独改内容的（加 / 改 / 删一行明细、文档回写），动手之前先把版本号加一。
     *
     * 整单保存是先读单子、检查、再抢版本：这中间有人单独改了一行，版本号不变就抢得到，接着用打开时的明细把那一行盖掉。
     * 要在写内容之前加：加在后面，写完到加上之间还是抢得到。updated_at 一起往前走，写完以后调用方照旧再走一次。
     */
    public static function bump(string $conn, string $indexTable, object $idx): void
    {
        $set = ['updated_at' => GuardedInstanceWrite::nextUpdatedAt($conn)];
        if (property_exists($idx, 'version') || self::addVersionColumn($conn, $indexTable)) {
            $set['version'] = DB::raw('`version` + 1');
        }
        DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update($set);
    }

    private static function addVersionColumn(string $conn, string $indexTable): bool
    {
        try {
            DB::connection($conn)->statement(
                'ALTER TABLE `'.str_replace('`', '', $indexTable).'` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 0'
            );

            return true;
        } catch (\Throwable $e) {
            // 1060：另一个请求刚加上，等于成功
            if (str_contains($e->getMessage(), '1060') || str_contains(strtolower($e->getMessage()), 'duplicate column')) {
                return true;
            }
            Log::warning('forms.instance_version_column_unavailable', ['table' => $indexTable, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
