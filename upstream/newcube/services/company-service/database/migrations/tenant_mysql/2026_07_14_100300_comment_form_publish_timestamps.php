<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：为 form_publish* 时间戳字段补齐中文 comment（兼容已执行建表迁移的租户）。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->commentTimestamps('form_publish');
        $this->commentTimestamps('form_publish_scope');
        $this->commentTimestamps('form_publish_scope_member');
    }

    public function down(): void
    {
        // 注释回滚无业务影响，保留空实现
    }

    private function commentTimestamps(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` MODIFY `created_at` timestamp NULL DEFAULT NULL COMMENT '创建时间'");
        DB::statement("ALTER TABLE `{$table}` MODIFY `updated_at` timestamp NULL DEFAULT NULL COMMENT '更新时间'");
    }
};
