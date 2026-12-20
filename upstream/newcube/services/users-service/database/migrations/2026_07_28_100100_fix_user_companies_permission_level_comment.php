<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repair garbled permission_level COMMENT (idempotent).
 * Uses PDO::quote after SET NAMES utf8mb4 (ASCII source via json_decode).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasColumn('user_companies', 'permission_level')) {
            return;
        }

        $comment = json_decode(
            '"\u4f01\u4e1a\u5185\u89d2\u8272\uff1asuper_admin=\u4f01\u4e1a\u8d85\u7ea7\u7ba1\u7406\u5458/admin=\u7ba1\u7406\u5458/employee=\u5458\u5de5\uff1b\u4e0e\u79df\u6237 iam_user.permission_level \u5bf9\u9f50"'
        );
        if (! is_string($comment) || $comment === '') {
            throw new \RuntimeException('Failed to decode permission_level comment');
        }

        $pdo = DB::connection()->getPdo();
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        $quoted = $pdo->quote($comment);

        DB::unprepared(
            "ALTER TABLE `user_companies` MODIFY `permission_level` "
            ."VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci "
            ."NOT NULL DEFAULT 'employee' COMMENT {$quoted}"
        );
    }

    public function down(): void
    {
        // no-op
    }
};
