<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 契约 30 · B3：待确认操作、记忆库、规则模板去重。
 *
 *   ai_pending_actions          对话里提出、等人点「确认执行」的一次写操作。payload 是程序校验过的执行参数，不存模型原话。
 *   ai_memories                 用户要 AI 记住的偏好（企业级 / 会话级）。
 *   ai_gen_rules.template_code  这条规则是从哪个模板加的；(company_id, template_code) 唯一，重复点「批量添加」不会加出两条。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_pending_actions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('kind', 32);
            $table->string('title', 200);
            $table->string('summary', 1000)->default('');
            $table->string('risk', 16)->default('normal');
            $table->json('payload_json');
            $table->json('preview_json');
            $table->string('status', 16)->default('pending');
            $table->json('result_json')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'session_id', 'status'], 'ix_ai_pending_actions_session');
            $table->index(['session_id', 'user_id', 'status'], 'ix_ai_pending_actions_user');
        });

        Schema::create('ai_memories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('scope', 16);
            $table->unsignedBigInteger('session_id')->nullable();
            $table->string('content', 500);
            $table->boolean('enabled')->default(true);
            $table->string('source', 16)->default('manual');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'scope', 'session_id'], 'ix_ai_memories_scope');
        });

        Schema::table('ai_gen_rules', function (Blueprint $table) {
            $table->string('template_code', 64)->nullable()->after('company_id');
            $table->unique(['company_id', 'template_code'], 'uq_ai_gen_rules_template');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_rules', function (Blueprint $table) {
            $table->dropUnique('uq_ai_gen_rules_template');
        });
        Schema::table('ai_gen_rules', function (Blueprint $table) {
            $table->dropColumn('template_code');
        });
        Schema::dropIfExists('ai_memories');
        Schema::dropIfExists('ai_pending_actions');
    }
};
