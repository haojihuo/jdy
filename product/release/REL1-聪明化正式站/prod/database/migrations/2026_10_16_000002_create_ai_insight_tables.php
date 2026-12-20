<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 问数（Insight）：语义卡、对话、报告。
 *
 *  - ai_form_semantics：AI 托管系统里每张表单一张「语义卡」——表是干什么的、哪个字段是业务日期、
 *    哪些是度量 / 维度 / 状态。问数 Agent 靠它选表选字段，不靠反问用户。
 *  - ai_insight_sessions / ai_insight_turns：一个会话绑定一个系统；每一轮记录问题、工具调用轨迹、回答与依据。
 *  - ai_reports：由对话或一句要求生成的报告（结构化 JSON + Markdown + docx 文件路径）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_form_semantics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('column_id');
            $table->unsignedBigInteger('definition_id')->nullable();
            $table->string('column_key', 120)->nullable();
            $table->string('name', 120);
            $table->string('node_type', 32)->default('form');
            $table->json('card');
            // generated：从蓝图推出；refreshed：按设计器最新定义重建；enriched：模型补过用途 / 同义词
            $table->string('source', 16)->default('generated');
            $table->string('fingerprint', 64)->nullable();
            $table->boolean('stale')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'system_app_id', 'column_id'], 'ai_form_semantics_scope');
            $table->index(['company_id', 'system_app_id']);
        });

        Schema::create('ai_insight_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('system_app_id');
            $table->string('title', 120)->nullable();
            $table->unsignedInteger('turn_count')->default(0);
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'system_app_id']);
        });

        Schema::create('ai_insight_turns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->text('question');
            // running / done / failed
            $table->string('status', 16)->default('running');
            $table->longText('reasoning')->nullable();
            $table->longText('answer_md')->nullable();
            $table->json('steps')->nullable();
            $table->json('evidence')->nullable();
            // 当前轮完整的 messages（含 tool 消息），下一轮只取 user/assistant 摘要
            $table->json('messages')->nullable();
            $table->json('token_usage')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('scope_label', 60)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'id']);
            $table->index(['company_id', 'created_at']);
        });

        Schema::create('ai_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('system_app_id');
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('title', 160)->nullable();
            $table->text('prompt');
            // queued / running / done / failed
            $table->string('status', 16)->default('queued');
            $table->json('structure')->nullable();
            $table->longText('markdown')->nullable();
            $table->json('steps')->nullable();
            $table->json('evidence')->nullable();
            $table->string('docx_path', 255)->nullable();
            $table->json('token_usage')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'system_app_id', 'id']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reports');
        Schema::dropIfExists('ai_insight_turns');
        Schema::dropIfExists('ai_insight_sessions');
        Schema::dropIfExists('ai_form_semantics');
    }
};
