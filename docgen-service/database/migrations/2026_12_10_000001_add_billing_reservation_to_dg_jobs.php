<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 生成任务在 billing-service 的预留号（docgen_docs 整笔预留，任务结束时释放）。没接 billing / 不受限的企业为空。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('dg_jobs', 'billing_reservation_id')) {
            return;
        }
        Schema::table('dg_jobs', function (Blueprint $table): void {
            $table->string('billing_reservation_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('dg_jobs', 'billing_reservation_id')) {
            Schema::table('dg_jobs', function (Blueprint $table): void {
                $table->dropColumn('billing_reservation_id');
            });
        }
    }
};
