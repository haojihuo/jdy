<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 记录创建人（users-service 的用户主键，网关传入 X-User-Id）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by_user_id')
                ->nullable()
                ->after('code')
                ->comment('创建人用户 ID（跨库语义实体 users.id）');
            $table->index('created_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->dropIndex(['created_by_user_id']);
            $table->dropColumn('created_by_user_id');
        });
    }
};
