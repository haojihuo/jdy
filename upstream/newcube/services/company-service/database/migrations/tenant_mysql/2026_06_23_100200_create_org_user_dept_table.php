<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：成员与部门多对多关系（一人可多部门）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_user_dept', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('iam_user_id')->comment('企业成员 ID');
            $table->unsignedBigInteger('dept_id')->comment('部门 ID');
            $table->boolean('is_primary')->default(false)->comment('是否主部门');
            $table->boolean('is_dept_head')->default(false)->comment('是否该部门负责人');
            $table->timestamp('joined_at')->nullable()->comment('加入该部门时间');
            $table->timestamps();

            $table->unique(['iam_user_id', 'dept_id'], 'uk_org_user_dept');
            $table->index(['company_id', 'dept_id'], 'idx_org_user_dept_dept');
            $table->index(['company_id', 'iam_user_id'], 'idx_org_user_dept_user');

            $table->comment('成员与部门多对多关系表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_user_dept');
    }
};
