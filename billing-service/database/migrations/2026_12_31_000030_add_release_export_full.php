<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 导出内容补齐的日期（契约 67 §18.11）：清除要从这天起再等 30 天 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rel_runtime', 'export_full_at')) {
            Schema::table('rel_runtime', fn (Blueprint $t) => $t->dateTime('export_full_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('rel_runtime', 'export_full_at')) {
            Schema::table('rel_runtime', fn (Blueprint $t) => $t->dropColumn('export_full_at'));
        }
    }
};
