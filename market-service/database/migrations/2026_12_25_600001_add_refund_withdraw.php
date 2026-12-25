<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 撤销特批退款（契约 69 §5）：记下钱什么时候送去退的、谁为什么撤销。只加列，旧程序不受影响 */
return new class extends Migration
{
    public function up(): void
    {
        // 一列一列加：断在中间时重跑只补没有的
        foreach ([
            ['mkt_refunds', 'sent_at', fn (Blueprint $t) => $t->timestamp('sent_at')->nullable()],
            ['mka_special_refunds', 'withdrawn_by', fn (Blueprint $t) => $t->unsignedBigInteger('withdrawn_by')->nullable()],
            ['mka_special_refunds', 'withdraw_reason', fn (Blueprint $t) => $t->string('withdraw_reason', 500)->nullable()],
        ] as [$table, $col, $add]) {
            if (! Schema::hasColumn($table, $col)) {
                Schema::table($table, $add);
            }
        }
        // 以前批过、可能已经送出去的，当作送过：不能撤销
        DB::table('mkt_refunds')->whereNotNull('approver_id')->whereNull('sent_at')->where(fn ($q) => $q->where('status', '<>', 'PENDING')->orWhereNull('phase')->orWhere('phase', 'CLEAN')->orWhereNotNull('error'))
            ->update(['sent_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        // 送款时间、撤销记录都是凭据，退回程序时留着，旧程序用不到
    }
};
