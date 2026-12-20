<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 附件权限（S06-1 / S06-10）：
 *   jdy2_used_at  被业务数据引用过的时间；有值就不许从文件接口删。已有的文件查不到有没有被引用，一律当作引用过。
 *   路径索引      打开附件时按路径查归属、查有没有删掉，没有索引每张图都要全表扫。
 * 只加不改；回退代码时不用回退这个迁移。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('oss_files', 'jdy2_used_at')) {
            Schema::table('oss_files', function (Blueprint $table) {
                $table->timestamp('jdy2_used_at')->nullable();
            });
            DB::table('oss_files')->whereNull('jdy2_used_at')->update(['jdy2_used_at' => now()]);
        }
        if (! Schema::hasIndex('oss_files', 'idx_oss_files_jdy2_key')) {
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                // 路径最长 1024，整列建不了索引；前 191 个字符已经包含随机编号
                DB::statement('ALTER TABLE `oss_files` ADD INDEX `idx_oss_files_jdy2_key` (`object_key`(191))');
            } else {
                Schema::table('oss_files', fn (Blueprint $table) => $table->index('object_key', 'idx_oss_files_jdy2_key'));
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('oss_files', 'idx_oss_files_jdy2_key')) {
            Schema::table('oss_files', fn (Blueprint $table) => $table->dropIndex('idx_oss_files_jdy2_key'));
        }
        if (Schema::hasColumn('oss_files', 'jdy2_used_at')) {
            Schema::table('oss_files', fn (Blueprint $table) => $table->dropColumn('jdy2_used_at'));
        }
    }
};
