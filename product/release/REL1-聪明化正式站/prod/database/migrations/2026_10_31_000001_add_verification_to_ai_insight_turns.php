<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ai_insight_turns.verification：回答里结构化块的回填结果与叙述数字核对
 * （blocks[] / fixed_cells / unverified_numbers / has_blocks），给前端标「已核对」与后续质量评估用。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->json('verification')->nullable()->after('evidence');
        });
    }

    public function down(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->dropColumn('verification');
        });
    }
};
