<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 能力匹配与自定义页面需求书（契约 17 · A8 / A9，AG2）。
 *
 *   ai_capability_fits  一次生成会话一份匹配表（会话重跑能力匹配时覆盖）：每个需求点用表单 / 流程表单 / 仪表盘 /
 *                       聚合页 / 打印 / 数据工厂中的哪一样满足，理由、置信度，以及用户改判的记录。
 *   ai_custom_pages     判定为「标准能力满足不了」的需求点：一行一个自定义页面——需求书（结构化 + 给页面 AI 的正文）、
 *                       发布时在平台上建的栏目、page-service 里的页面号与生成任务号、状态。
 *                       状态：spec_pending 待写需求书 → spec_ready 需求书已写好（等发布）→ generating 页面 AI 在做
 *                       → ready 已生成；failed 生成失败（待生成，可重试）；not_enabled 企业没开通页面 AI（只出需求书）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_capability_fits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('session_id')->unique();
            $table->string('status', 16)->default('pending');
            $table->json('items')->nullable();
            $table->text('summary')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('runs')->default(0);
            $table->timestamps();
        });

        Schema::create('ai_custom_pages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('session_id')->index();
            $table->string('point_key', 64);
            $table->string('name', 100);
            $table->string('parent_key', 64)->nullable();
            $table->json('spec')->nullable();
            $table->longText('spec_text')->nullable();
            $table->string('status', 24)->default('spec_pending');
            $table->unsignedBigInteger('system_app_id')->nullable();
            $table->unsignedBigInteger('column_id')->nullable();
            $table->unsignedBigInteger('page_id')->nullable();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'point_key'], 'uq_ai_custom_page_point');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_custom_pages');
        Schema::dropIfExists('ai_capability_fits');
    }
};
