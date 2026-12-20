<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：表单发布自定义权限成员（仅 member_scope=custom 时有数据）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_publish_scope_member', function (Blueprint $table) {
            $table->id()->comment('主键');
            $table->unsignedBigInteger('company_id')->comment('企业ID');
            $table->unsignedBigInteger('scope_id')->comment('权限块ID，对应 form_publish_scope.id');
            $table->unsignedBigInteger('publish_id')->comment('发布主表ID（冗余，便于按发布级联清理）');
            $table->unsignedBigInteger('system_app_id')->comment('业务系统ID（冗余）');
            $table->unsignedBigInteger('iam_user_id')->comment('成员ID，对应 iam_user.id；必须属于该系统 sys_app_access_member 且 status=1');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['scope_id', 'iam_user_id'], 'uk_form_publish_scope_member');
            $table->index(['company_id', 'iam_user_id'], 'idx_form_publish_scope_member_user');
            $table->index(['publish_id'], 'idx_form_publish_scope_member_publish');
            $table->index(['scope_id'], 'idx_form_publish_scope_member_scope');

            $table->comment('表单发布自定义权限成员（仅 member_scope=custom 时有数据）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_publish_scope_member');
    }
};
