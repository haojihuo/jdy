<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 平台素材：电脑端横幅裁切时上下取哪一段（0 顶、50 居中、100 底）。只加一列，有默认值，旧代码不受影响。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('site_library_items', 'focus_y')) {
            Schema::table('site_library_items', function (Blueprint $t): void {
                $t->unsignedTinyInteger('focus_y')->default(50)->after('overlay');
            });
        }
    }

    public function down(): void
    {
        Schema::table('site_library_items', function (Blueprint $t): void {
            $t->dropColumn('focus_y');
        });
    }
};
