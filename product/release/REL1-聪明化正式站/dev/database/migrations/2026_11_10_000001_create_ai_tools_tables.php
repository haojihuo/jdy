<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 小工具：企业自建的「入参 → AI 处理 → 出参」可复用能力，表单字段挂载后由填表人调用。
 *
 *   ai_tools           一个工具一行；draft 是当前编辑中的定义（inputs / outputs / logic），随时改
 *   ai_tool_versions   发布一次落一份不可变快照；运行只读快照，表单绑定钉 version
 *   ai_tool_runs       每次运行一行（test / run），记输入摘要（不存原图）、输出、用户采纳了哪些、点数、耗时
 *
 * 为「上下架 / 工具市场」预留：status 字符串不枚举、visibility 多留 platform 一级、source + source_tool_id/version
 * 记工具来源（builtin 模板 / custom 自建 / market 安装）、listing 放市场信息；第一批都不展示。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_tools', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->string('key', 64);
            $table->string('name', 100);
            $table->string('description', 500)->default('');
            $table->string('icon', 64)->nullable();
            // recognize / extract / classify / generate / check / custom
            $table->string('category', 32)->default('custom');
            // private | company | platform（上架到市场时才用）
            $table->string('visibility', 16)->default('company');
            // draft | published | disabled（下架 / 停用）
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('version')->default(0);
            $table->json('draft');
            // builtin | custom | market
            $table->string('source', 16)->default('custom');
            $table->string('source_key', 64)->nullable();
            $table->unsignedBigInteger('source_tool_id')->nullable();
            $table->unsignedInteger('source_version')->nullable();
            $table->json('listing')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'key']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('ai_tool_versions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tool_id');
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('published_by');
            $table->timestamp('published_at');

            $table->unique(['tool_id', 'version']);
        });

        Schema::create('ai_tool_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('tool_id');
            $table->unsignedInteger('tool_version')->default(0);
            // test | run | batch
            $table->string('kind', 16)->default('run');
            // queued | running | succeeded | failed
            $table->string('status', 16)->default('running');
            $table->json('context')->nullable();
            // 入参指纹（文本截断 / 图片 sha1 前缀），不存原图原文
            $table->text('inputs_digest')->nullable();
            // {outputs, confidence, warnings, notes, feedback{edited_keys, applied_keys, at}}
            $table->json('outputs')->nullable();
            // 用户在对照卡上采用(1) / 放弃(0)；null = 未反馈
            $table->boolean('accepted')->nullable();
            $table->string('model', 64)->nullable();
            $table->decimal('points', 10, 4)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'tool_id', 'created_at']);
            $table->index(['company_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tool_runs');
        Schema::dropIfExists('ai_tool_versions');
        Schema::dropIfExists('ai_tools');
    }
};
