<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * commission_refunds.mode 原来只有 12 位，装不下 BEFORE_ACCRUAL（14 位）：MySQL 严格模式下，佣金还没计提的订单一退款就整笔回滚。
 * sqlite 不限长度，所以单元测试没发现。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_refunds', fn (Blueprint $t) => $t->string('mode', 24)->change());
    }

    public function down(): void
    {
        // 不缩回去：缩回会截断已有数据，而且列宽一些对旧代码没有影响
    }
};
