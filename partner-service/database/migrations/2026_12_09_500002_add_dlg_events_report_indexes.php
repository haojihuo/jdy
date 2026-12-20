<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W4（F §5 第 25 条）：平台报表改为按「进入各状态的时间」统计，查询走 dlg_events 的 to_status / event + created_at。
 * 原表只有 delegation_id 索引，按时间区间扫全表；加两个组合索引。只加索引，不动数据。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dlg_events', function (Blueprint $t) {
            $t->index(['to_status', 'created_at'], 'idx_dlg_events_to_status_at');
            $t->index(['event', 'created_at'], 'idx_dlg_events_event_at');
        });
    }

    public function down(): void
    {
        Schema::table('dlg_events', function (Blueprint $t) {
            $t->dropIndex('idx_dlg_events_to_status_at');
            $t->dropIndex('idx_dlg_events_event_at');
        });
    }
};
