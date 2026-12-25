<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 生成后的检查器（E3）：ai_gen_sessions.review_json 记「不用管」的那几条，和最近一次角色复核的结果。
 *
 * 只加可空列，老数据不用回填；回退代码时可以不动它（老代码不读）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_gen_sessions', 'review_json')) {
            return;
        }
        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->json('review_json')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ai_gen_sessions', 'review_json')) {
            return;
        }
        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->dropColumn('review_json');
        });
    }
};
