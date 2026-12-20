<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 第 3 批收口：模型调用记到企业 AI 额度账本（ai-service ai_usage_ledger）需要知道算谁的、算了多少点。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hs_model_calls', function (Blueprint $t): void {
            $t->unsignedBigInteger('company_id')->nullable()->after('run_id')->index();
            $t->unsignedBigInteger('user_id')->nullable()->after('company_id');
            $t->decimal('points', 14, 4)->nullable()->after('finish_reason');
            $t->timestamp('billed_at')->nullable()->after('points');
        });
    }

    public function down(): void
    {
        Schema::table('hs_model_calls', function (Blueprint $t): void {
            $t->dropColumn(['company_id', 'user_id', 'points', 'billed_at']);
        });
    }
};
