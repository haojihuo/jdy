<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 小工具「工作流」处理方式（logic.mode = workflow）。
 *
 *   ai_tool_runs        多三列：mode（这次按哪种处理方式跑的）、steps_total（工作流里要干活的节点数，给进度用）、
 *                       error_code（异步运行失败时前端要靠它分辨「未授权 / 输入不对 / 上游不可用」）
 *   ai_tool_run_steps   工作流每走到一个节点记一行：状态、模型、点数、耗时、输入摘要、输出
 *
 * 输入摘要与运行记录同一口径：文字截前 500 字，图片 / 文件只记张数和文件名，不存原图原文。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_tool_runs', function (Blueprint $table) {
            // prompt | ocr | workflow；老记录为 null
            $table->string('mode', 16)->nullable();
            $table->unsignedSmallInteger('steps_total')->default(0);
            $table->string('error_code', 32)->nullable();
        });

        Schema::create('ai_tool_run_steps', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('run_id');
            $table->unsignedSmallInteger('seq')->default(0);
            $table->string('node_id', 32);
            // llm | ocr | knowledge | condition | transform
            $table->string('node_type', 16);
            $table->string('node_name', 64)->default('');
            // running | succeeded | failed | skipped
            $table->string('status', 16)->default('running');
            $table->string('model', 64)->nullable();
            $table->decimal('points', 10, 4)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('inputs')->nullable();
            $table->json('outputs')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['run_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tool_run_steps');
        Schema::table('ai_tool_runs', function (Blueprint $table) {
            $table->dropColumn(['mode', 'steps_total', 'error_code']);
        });
    }
};
