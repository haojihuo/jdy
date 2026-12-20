<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托影子成员登记（company-service 主库，不在租户库里）。
 *
 * 一行 = 某平台账号因某张委托单在某企业里有一条影子 iam_user。
 * scope_json 是这张委托单在这家企业的范围（系统 → 栏目 → 操作），带 X-Delegate-Id 的请求按它回答「能看哪些系统 / 栏目、
 * 每个栏目能做什么」，不读客户自己的发布配置（P5 §1.2：发布配置是企业自己的权限设置，委托不动它）。
 * meta_json：本行加过的系统访问成员 id、复用的历史成员行原来的字段（移除时还原）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_delegate_members')) {
            return;
        }
        Schema::create('jdy2_delegate_members', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('iam_user_id')->default(0);
            $table->unsignedBigInteger('delegation_id');
            $table->string('delegation_no', 64)->default('');
            $table->unsignedBigInteger('partner_subject_id')->default(0);
            $table->string('partner_name', 128)->default('');
            $table->string('target_kind', 16); // sandbox | production
            $table->string('role', 32)->default('');
            $table->longText('scope_json')->nullable();
            $table->longText('meta_json')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'user_id', 'delegation_id'], 'jdy2_dlg_members_unique');
            $table->index(['delegation_id'], 'jdy2_dlg_members_delegation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_delegate_members');
    }
};
