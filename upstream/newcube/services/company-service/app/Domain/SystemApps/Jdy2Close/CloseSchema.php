<?php

namespace App\Domain\SystemApps\Jdy2Close;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §2.1）：企业库里这个功能要的 2 列 2 表。只加，不改已有数据，旧程序不受影响。
 *
 * 不放进 tenant_mysql 迁移目录：那里的迁移一失败，这家企业所有接口都会报「数据库初始化失败」，两个请求同时跑还会撞「列已存在」。
 * 发布时由 tool/sysclose-prepare.php 逐家先建好；新开的企业、漏掉的，由 ensureSchema 顺带补（补不上只记日志）。
 * 本文件只依赖框架，prepare 脚本会在旧程序里直接引入它。
 */
final class CloseSchema
{
    private const COLUMNS = ['closed_at' => 'datetime null', 'closed_by' => 'bigint unsigned null'];

    /** 等表锁最多几秒：等的时候别的查询也得排队，宁可这次不建 */
    private const WAIT = 3;

    public static function ready(string $conn): bool
    {
        $s = Schema::connection($conn);

        return $s->hasTable('system_apps') && $s->hasColumns('system_apps', array_keys(self::COLUMNS)) && $s->hasTable('jdy2_system_closures') && $s->hasTable('jdy2_system_trash');
    }

    /** 顺带补：建不成只记日志，不影响原有功能 */
    public static function tryEnsure(string $conn): bool
    {
        try {
            return self::ensure($conn);
        } catch (Throwable $e) {
            Log::warning('jdy2.system_close.schema_failed', ['error' => class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }

    /** @return bool 现在是不是建好了；别人正在建时等 $lockWait 秒，还没好返回 false */
    public static function ensure(string $conn, int $lockWait = 0): bool
    {
        if (self::ready($conn)) {
            return true;
        }
        $db = DB::connection($conn);
        if (! Schema::connection($conn)->hasTable('system_apps') || $db->transactionLevel() > 0) { // 建表语句会把没提交的事务提交掉
            return false;
        }
        if ($db->getDriverName() !== 'mysql') {
            self::build($conn);

            return self::ready($conn);
        }
        $lock = 'jdy2_sysclose:'.substr(sha1($db->getDatabaseName()), 0, 32);
        if ((int) $db->scalar('select get_lock(?, ?)', [$lock, $lockWait], false) !== 1) {
            return false;
        }
        try {
            $was = (int) $db->scalar('select @@session.lock_wait_timeout', [], false);
            $db->statement('set session lock_wait_timeout = '.self::WAIT);
            try {
                self::build($conn);
            } finally {
                $db->statement('set session lock_wait_timeout = '.$was);
            }
        } finally {
            $db->scalar('select release_lock(?)', [$lock], false);
        }
        if (! self::ready($conn)) {
            throw new RuntimeException('建完以后核对不对');
        }

        return true;
    }

    private static function build(string $conn): void
    {
        $s = Schema::connection($conn);
        $db = DB::connection($conn);
        $missing = array_filter(self::COLUMNS, static fn (string $c): bool => ! $s->hasColumn('system_apps', $c), ARRAY_FILTER_USE_KEY);
        if ($missing !== [] && $db->getDriverName() === 'mysql') {
            // INSTANT 只改表的说明，不搬数据、不挡读写；数据库做不到时直接报错，不会退成锁表的方式
            $db->statement('alter table `system_apps` '.implode(', ', array_map(static fn (string $c, string $t): string => "add column `$c` $t", array_keys($missing), $missing)).', algorithm=instant');
        } elseif ($missing !== []) {
            $s->table('system_apps', static function (Blueprint $t) use ($missing): void {
                isset($missing['closed_at']) && $t->dateTime('closed_at')->nullable();
                isset($missing['closed_by']) && $t->unsignedBigInteger('closed_by')->nullable();
            });
        }
        if (! $s->hasTable('jdy2_system_closures')) {
            $s->create('jdy2_system_closures', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('system_id')->index();
                $t->dateTime('closed_at');
                $t->unsignedBigInteger('closed_by')->nullable();
                $t->dateTime('reopened_at')->nullable();
                $t->unsignedBigInteger('reopened_by')->nullable();
            });
        }
        if (! $s->hasTable('jdy2_system_trash')) {
            $s->create('jdy2_system_trash', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('system_id');
                $t->string('name', 100);
                $t->longText('snapshot');
                $t->unsignedBigInteger('deleted_by')->nullable();
                $t->string('deleted_by_name', 100)->nullable();
                $t->dateTime('deleted_at');
                $t->dateTime('expires_at');
                $t->unsignedInteger('column_count')->default(0);
                $t->unsignedInteger('form_count')->default(0);
                $t->unsignedBigInteger('record_count')->default(0);
                $t->unsignedBigInteger('file_count')->nullable();
                $t->unsignedBigInteger('file_bytes')->nullable();
                $t->string('status', 16)->default('KEPT');
                $t->dateTime('recovered_at')->nullable();
                $t->unsignedBigInteger('recovered_by')->nullable();
                $t->string('last_op_key', 64)->nullable();
                $t->longText('purge_state')->nullable();
                $t->timestamps();
                $t->index(['system_id', 'status']);
                $t->index(['status', 'expires_at']);
            });
        }
    }
}
