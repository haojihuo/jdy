<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 企业对「外部 AI」的授权（业务方案 §7.2，第三批）。
 *
 * 一个总开关拆成五项：是否允许使用外部 AI、是否允许图片外发、是否允许文件外发、是否允许个人信息处理、允许哪些 AI 服务商。
 * 一家企业一行；没有行 = 一项都没授权（默认关闭、授权后启用）。谁在什么时候授的权记在 granted_by / granted_at，
 * 每次改动都更新 updated_by，给审计用。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_company_consents', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->primary();
            $table->boolean('allow_external_ai')->default(false);
            $table->boolean('allow_images')->default(false);
            $table->boolean('allow_files')->default(false);
            $table->boolean('allow_personal_data')->default(false);
            // 允许的服务商键列表（deepseek / zhipu / tencent-ocr）；null 或空 = 不限制
            $table->json('providers')->nullable();
            // 超管已阅读并确认第三方服务说明（数据留存 / 是否用于训练 / 处理区域 / 删除机制）
            $table->boolean('terms_acknowledged')->default(false);
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamp('granted_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_company_consents');
    }
};
