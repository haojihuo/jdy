<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 工作台自己的一套权限（不动 company-service 的管理员权限）。
 *
 * 角色：admin（管 AI 权限、专家库、所有系统）/ editor（建系统、生成、发布、同步）/ viewer（只看）。
 * 企业超级管理员（company-service permission_level=super_admin）天然是 admin，不落表。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_acl_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 16);
            $table->string('display_name', 120)->nullable();
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
            $table->index(['company_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_acl_grants');
    }
};
