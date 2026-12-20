<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 答卷超出套餐的月度答卷数时照样收下（契约 §3：不丢答卷），只在这里打个标记，管理端可以据此提示。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('survey_responses', 'over_quota')) {
            return;
        }
        Schema::table('survey_responses', function (Blueprint $table): void {
            $table->boolean('over_quota')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('survey_responses', 'over_quota')) {
            Schema::table('survey_responses', function (Blueprint $table): void {
                $table->dropColumn('over_quota');
            });
        }
    }
};
