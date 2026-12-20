<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * scope_label 原来 60 字：一轮问答查了多张表、各表范围又不同时，「表 A：全部数据；表 B：仅本人数据」会超长，
 * 写库直接 1406 报错把整轮判成失败。放宽到 255，代码侧同时做了归并与截断。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->string('scope_label', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->string('scope_label', 60)->nullable()->change();
        });
    }
};
