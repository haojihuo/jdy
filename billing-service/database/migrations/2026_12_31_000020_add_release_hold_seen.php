<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 停用（契约 product/67 §8）：审批服务最近一次来问「停没停」的时间。半小时没来问过，就一家都不停用。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rel_runtime', 'hold_seen_at')) {
            Schema::table('rel_runtime', fn (Blueprint $t) => $t->dateTime('hold_seen_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('rel_runtime', 'hold_seen_at')) {
            Schema::table('rel_runtime', fn (Blueprint $t) => $t->dropColumn('hold_seen_at'));
        }
    }
};
