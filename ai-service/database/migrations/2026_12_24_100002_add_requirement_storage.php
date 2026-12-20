<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 契约 30 · 第 3 节（B2）：附件里表格的完整数据 + 用户硬要求清单。只加列 / 加表，可回滚。
 *
 * extract_json：{v, sheets: [{name, columns: [{name, distinct: [], distinct_count, filled, samples, type_guess}], row_count}], truncated}
 * ai_session_requirements：每个会话一行。
 *   items_json    从用户原话抽出来的硬要求（字段 → 控件 / 选项来源 / 必填 / 默认值 / 数量）
 *   results_json  最近一次逐条核对的结果
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ai_session_attachments', 'extract_json')) {
            Schema::table('ai_session_attachments', function (Blueprint $table) {
                $table->longText('extract_json')->nullable();
            });
        }

        if (! Schema::hasTable('ai_session_requirements')) {
            Schema::create('ai_session_requirements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('session_id')->unique();
                $table->longText('items_json')->nullable();
                $table->longText('results_json')->nullable();
                $table->timestamps();
                $table->index('company_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_session_requirements');

        if (Schema::hasColumn('ai_session_attachments', 'extract_json')) {
            Schema::table('ai_session_attachments', function (Blueprint $table) {
                $table->dropColumn('extract_json');
            });
        }
    }
};
