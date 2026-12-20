<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ai_insight_turns.intent：这一轮按哪种意图跑的（chat / lookup / detail / compare / analysis / report，快慢双模）；
 * ai_insight_turns.follow_ups：回答后给用户的追问建议（规则生成，最多 3 条）。
 * status 新增取值 cancelled（用户点了停止），列本身是 string(16)，不用改。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->string('intent', 16)->nullable()->after('verification');
            $table->json('follow_ups')->nullable()->after('intent');
        });
    }

    public function down(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->dropColumn(['intent', 'follow_ups']);
        });
    }
};
