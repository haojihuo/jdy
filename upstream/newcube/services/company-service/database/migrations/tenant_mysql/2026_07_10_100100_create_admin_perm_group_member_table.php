<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：管理员权限分组成员（仅 permission_level=admin）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_perm_group_member', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('group_id')->comment('admin_perm_group.id');
            $table->unsignedBigInteger('iam_user_id')->comment('iam_user.id');
            $table->timestamps();

            $table->unique(['group_id', 'iam_user_id'], 'uk_admin_perm_group_member');
            $table->index(['company_id', 'iam_user_id'], 'idx_admin_perm_group_member_user');
            $table->comment('管理员权限分组成员');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_perm_group_member');
    }
};
