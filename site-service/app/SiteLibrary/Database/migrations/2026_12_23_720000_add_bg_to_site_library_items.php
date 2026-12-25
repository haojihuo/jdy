<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 平台素材：图上的底色 {pc, m}，导入时取。可空（没有就用清单 colors 的第一个），旧代码不受影响。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('site_library_items', 'bg')) {
            Schema::table('site_library_items', function (Blueprint $t): void {
                $t->json('bg')->nullable()->after('colors');
            });
        }
    }

    public function down(): void
    {
        Schema::table('site_library_items', function (Blueprint $t): void {
            $t->dropColumn('bg');
        });
    }
};
