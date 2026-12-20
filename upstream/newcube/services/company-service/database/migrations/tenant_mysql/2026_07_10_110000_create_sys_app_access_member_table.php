<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：业务系统访问成员（控制 CUBE 动态子菜单可见性）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sys_app_access_member', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('system_app_id')->comment('system_apps.id');
            $table->unsignedBigInteger('iam_user_id')->comment('iam_user.id');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=有效 0=无效');
            $table->unsignedBigInteger('granted_by')->nullable()->comment('授权人 iam_user.id 或 platform user_id');
            $table->timestamps();

            $table->unique(['company_id', 'system_app_id', 'iam_user_id'], 'uk_sys_app_access_member');
            $table->index(['company_id', 'iam_user_id'], 'idx_sys_app_access_member_user');
            $table->index(['company_id', 'system_app_id', 'status'], 'idx_sys_app_access_member_app');

            $table->comment('业务系统访问成员（CUBE 子菜单）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_app_access_member');
    }
};
