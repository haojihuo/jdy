<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 第 2 批：AI 产品经理。
 * 会话 / 消息 / 事件（工作台轮询）、研究卡 / 来源缓存 / 搜索词日志、需求清单 / 问题、研究报告、计划书、上传材料、运行时设置。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hs_pm_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            // idle / researching / thinking / asking / reporting / planning / plan_ready / approved / failed / stopped
            $t->string('status', 16)->default('idle')->index();
            $t->string('phase', 16)->default('requirements');        // requirements / plan
            $t->text('brief');                                        // 用户的一句话 / 多段需求
            $t->string('domain', 32)->nullable();                     // safety / erp / generic …（检查表选择）
            $t->json('stats')->nullable();                            // sources / standards / competitors / questions / searches / thinking_ms / tokens
            $t->json('budget')->nullable();                           // max_searches / max_minutes / max_tokens
            $t->json('context')->nullable();                          // 参考系统、平台组织摘要、上传材料 id
            $t->unsignedInteger('loop_count')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('hs_messages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->string('role', 12);                                   // user / assistant / card
            $t->string('kind', 16)->default('text');                  // text / question / stage / research / plan / error
            $t->text('content')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->string('type', 32);                                   // status / stats / research / question / message / report / plan / error / log
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('hs_research_cards', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->string('term', 160);
            $t->string('kind', 16);                                   // standard / regulation / industry / competitor / concept
            // pending / researching / done / unverified / skipped
            $t->string('status', 16)->default('pending')->index();
            $t->json('questions')->nullable();                        // [{q, answered:bool, answer, source_ids[]}]
            $t->json('findings')->nullable();                         // [{claim, grade, confidence, source_ids[], quotes[]}]
            $t->json('read_hashes')->nullable();                      // 这张卡已读来源的 url_hash（卡级去重）
            $t->text('summary')->nullable();
            $t->unsignedInteger('searches')->default(0);
            $t->unsignedInteger('reads')->default(0);
            $t->unsignedInteger('rounds')->default(0);
            $t->timestamps();
        });

        Schema::create('hs_sources', function (Blueprint $t): void {
            $t->id();
            $t->string('url_hash', 64)->unique();                     // sha256(normalized url)
            $t->string('url', 1024);
            $t->string('host', 160)->index();
            $t->string('title', 300)->nullable();
            // official / gov / vendor / media / forum / unknown
            $t->string('grade', 12)->default('unknown');
            $t->longText('content')->nullable();                      // 清洗后的 markdown
            $t->unsignedInteger('length')->default(0);
            $t->json('skim')->nullable();                             // {relevance, summary, kind}
            $t->string('fetch_error', 300)->nullable();
            $t->timestamp('fetched_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_search_log', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('card_id')->nullable();
            $t->string('query', 300);
            $t->json('per_provider')->nullable();
            $t->unsignedSmallInteger('results')->default(0);
            $t->boolean('scrubbed')->default(false);                  // 是否触发了客户数据剔除
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('hs_requirements', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedInteger('version')->default(1);
            // {roles[], entities[], flows[], pages[], integrations[], nfr[], open_questions[]}；每项 {id, text, confidence, source}
            $t->json('items');
            // [{key, label, category, weight, confidence, source, answer, origin: generic|domain|research}]
            $t->json('checklist');
            $t->decimal('completeness', 5, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('hs_questions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->string('checklist_key', 64);
            $t->text('question');
            $t->text('why');                                          // 为什么问（挂到检查项 / 标准条款 / 竞品）
            $t->json('options')->nullable();                          // [{value, label, note}]
            $t->string('recommended', 200)->nullable();
            $t->string('recommend_reason', 500)->nullable();
            // pending / answered / defaulted / skipped
            $t->string('status', 12)->default('pending')->index();
            $t->text('answer')->nullable();
            $t->unsignedTinyInteger('round')->default(1);
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_research_reports', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedInteger('version')->default(1);
            $t->longText('markdown');
            $t->json('data')->nullable();                             // {standards[], competitors[], practices[], adopt[], unverified[]}
            $t->json('selections')->nullable();                       // 用户勾选：{adopt_ids[], reject_ids[]}
            $t->json('review')->nullable();                           // 引用核对结果
            $t->timestamps();
        });

        Schema::create('hs_plans', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedInteger('version')->default(1);
            $t->longText('markdown');
            $t->json('data');                                         // 九节同构 JSON
            // draft / reviewed / approved / superseded
            $t->string('status', 12)->default('draft')->index();
            $t->json('review')->nullable();                           // {issues[], arbiter, verdict}
            $t->json('conflicts')->nullable();                        // 用户改 Markdown 后的冲突
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hs_uploads', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('system_id')->index();
            $t->string('filename', 255);
            $t->string('mime', 100)->nullable();
            $t->unsignedInteger('size')->default(0);
            $t->longText('text')->nullable();                         // 前端解析（docx / pdf）或模型读图得到的文本
            $t->string('kind', 12)->default('doc');                   // doc / image
            $t->timestamps();
        });

        Schema::create('hs_settings', function (Blueprint $t): void {
            $t->string('key', 64)->primary();
            $t->json('value')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::table('hs_systems', function (Blueprint $t): void {
            $t->unsignedBigInteger('current_pm_session_id')->nullable()->after('current_deployment_id');
            $t->unsignedBigInteger('current_plan_id')->nullable()->after('current_pm_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('hs_systems', function (Blueprint $t): void {
            $t->dropColumn(['current_pm_session_id', 'current_plan_id']);
        });
        foreach (['hs_settings', 'hs_uploads', 'hs_plans', 'hs_research_reports', 'hs_questions', 'hs_requirements', 'hs_search_log', 'hs_sources', 'hs_research_cards', 'hs_events', 'hs_messages', 'hs_pm_sessions'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
