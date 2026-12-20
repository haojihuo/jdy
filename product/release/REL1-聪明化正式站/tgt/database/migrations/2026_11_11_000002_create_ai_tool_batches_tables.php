<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 小工具批量运行（第四批）：列表勾选多行 → 先估算 → 确认后异步跑，结果由前端写回字段。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_tool_batches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('tool_id');
            $table->unsignedInteger('tool_version')->default(0);
            // queued | running | succeeded | failed | cancelled
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('succeeded_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->decimal('points', 12, 4)->default(0);
            $table->json('context')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'tool_id']);
        });

        Schema::create('ai_tool_batch_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('batch_id');
            $table->unsignedInteger('seq')->default(0);
            // 前端列表行的 mongo_instance_id / index_id，原样回传方便写回
            $table->string('record_id', 128)->default('');
            $table->json('inputs');
            // queued | running | succeeded | failed | skipped
            $table->string('status', 16)->default('queued');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->json('outputs')->nullable();
            $table->json('confidence')->nullable();
            $table->json('evidence')->nullable();
            $table->json('warnings')->nullable();
            $table->boolean('must_confirm')->default(false);
            $table->decimal('points', 10, 4)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'seq']);
            $table->index(['batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tool_batch_items');
        Schema::dropIfExists('ai_tool_batches');
    }
};
