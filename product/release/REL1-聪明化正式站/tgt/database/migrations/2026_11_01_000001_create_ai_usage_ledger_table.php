<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 用量账本：每一次模型调用一行（账本是唯一事实源，配额判定 / 月报 / 对账都从这里出）。
 *
 *   period     自然月 YYYY-MM（按应用时区），判额按 (company_id, period) 聚合
 *   scene      generate / modify / chat / demo / expert / insight / report / other
 *   ref_type   gen_session / insight_turn / report / knowledge …，ref_id 对应主键
 *   points     按模型加权后的点数（1 点 = tokens_per_point 个 token），小数保留，汇总后再取整展示
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_ledger', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('period', 7);
            $table->string('scene', 24)->default('other');
            $table->string('ref_type', 32)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('model', 64)->default('');
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedInteger('cache_hit_tokens')->default(0);
            $table->decimal('multiplier', 6, 3)->default(1);
            $table->decimal('points', 14, 4)->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'period']);
            $table->index(['company_id', 'created_at']);
            $table->index(['ref_type', 'ref_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_ledger');
    }
};
