<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * X1 复核修复（R2 P2-9）：违约账单执行后撤销（投诉处罚被撤销 / 申诉成立）的原路退回。
 * penalties 加「冲正」记录：退回现金 / 退回类型化钱包 / 冲销未缴欠款各多少、谁发起谁复核、幂等键。
 * 状态多一个 REVERSED（已冲正）。订单原来的 paid_* 不改（保留当时实际扣款的历史），对账按 reversed_*_cents 扣减。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('penalties') || Schema::hasColumn('penalties', 'reversed_at')) {
            return;
        }
        Schema::table('penalties', function (Blueprint $t): void {
            $t->bigInteger('reversed_cash_cents')->default(0);
            $t->bigInteger('reversed_gift_cents')->default(0);
            $t->bigInteger('reversed_typed_cents')->default(0);
            $t->string('reversed_wallet_code', 32)->nullable();
            // 冲销的未缴欠款（没真扣到钱，不用退，只是不再追缴）
            $t->bigInteger('written_off_cents')->default(0);
            $t->string('reverse_idem_key', 128)->nullable()->unique();
            $t->string('reverse_reason', 255)->nullable();
            $t->unsignedBigInteger('reversed_by')->default(0);
            $t->unsignedBigInteger('reverse_approver_id')->default(0);
            $t->timestamp('reversed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('penalties', 'reversed_at')) {
            return;
        }
        Schema::table('penalties', function (Blueprint $t): void {
            $t->dropUnique(['reverse_idem_key']);
            $t->dropColumn(['reversed_cash_cents', 'reversed_gift_cents', 'reversed_typed_cents', 'reversed_wallet_code', 'written_off_cents',
                'reverse_idem_key', 'reverse_reason', 'reversed_by', 'reverse_approver_id', 'reversed_at']);
        });
    }
};
