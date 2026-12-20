<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add user_companies.permission_level (ASCII-only source).
 * Comment is applied via PDO::quote after SET NAMES utf8mb4
 * to avoid Windows source encoding issues and invalid COMMENT _utf8mb4 0x... syntax.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('user_companies', 'permission_level')) {
            Schema::table('user_companies', function (Blueprint $table) {
                $table->string('permission_level', 16)
                    ->default('employee')
                    ->after('is_owner');

                $table->index(
                    ['company_id', 'permission_level'],
                    'user_companies_company_id_permission_level_index'
                );
            });
        }

        $this->applyPermissionLevelComment();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('user_companies', 'permission_level')) {
            return;
        }

        Schema::table('user_companies', function (Blueprint $table) {
            $table->dropIndex('user_companies_company_id_permission_level_index');
            $table->dropColumn('permission_level');
        });
    }

    private function applyPermissionLevelComment(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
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
};
