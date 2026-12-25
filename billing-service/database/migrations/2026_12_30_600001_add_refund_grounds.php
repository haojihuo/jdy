<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 财务手工退款：原因码和凭证（契约 69 §5）。只加列，可以重复跑；旧程序不认识这两列也不受影响 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['reason_code' => fn (Blueprint $t) => $t->string('reason_code', 32)->nullable(), 'evidence_note' => fn (Blueprint $t) => $t->string('evidence_note', 1000)->nullable()] as $col => $add) {
            if (! Schema::hasColumn('refunds', $col)) {
                Schema::table('refunds', $add);
            }
        }
    }

    public function down(): void
    {
        // 不删列：退回旧程序不需要，删了会丢掉已经记下的凭证
    }
};
