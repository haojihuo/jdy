<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：沙箱企业登记（company-service 主库 = 企业中心库 jdy2_newcube_company）。
 *
 * 一行 = 一张搭建类委托单的影子企业（P5 §3.2）。三方共用这张表：
 *  - company-service 自己：沙箱企业不进平台客户列表、组织 / 管理员 / 公众号等写接口关闭（Jdy2SandboxGuard）；
 *  - I 包的授权助手 jdy2-sandbox-grant（root 拥有、sudo 只放行它）：只给「本表里 destroyed_at 为空」的企业的租户库
 *    授 jdy2_installer_rw 读写——所以字段 company_id、destroyed_at 不能删改名（I 包交接单约定，可以加字段）；
 *  - 销毁：DROP 租户库后写 destroyed_at，助手随即不再认它。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_sandbox_companies')) {
            return;
        }
        Schema::create('jdy2_sandbox_companies', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id')->unique()->comment('沙箱企业 id（companies.id）');
            $table->unsignedBigInteger('parent_company_id')->comment('客户（生产）企业 id');
            $table->unsignedBigInteger('delegation_id')->comment('partner-service 委托单 id');
            $table->string('delegation_no', 64)->default('');
            // creating → ready | failed → destroyed
            $table->string('status', 16)->default('creating');
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable()->comment('计划销毁时间（委托结束 + 30 天，partner-service 回写）');
            $table->timestamp('destroyed_at')->nullable();
            $table->timestamps();
            $table->index(['delegation_id'], 'jdy2_sbx_delegation');
            $table->index(['parent_company_id'], 'jdy2_sbx_parent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_sandbox_companies');
    }
};
