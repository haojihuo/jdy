<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S13-5 订单退款和原路退款分开（只加列，可重复执行）：
 *   refunds.kind                PAYOUT（把余额退回客户的银行 / 微信 / 支付宝，默认，旧单都是它）/ ORDER（套餐、资源包订单退到企业余额）
 *   refunds.entitlement_action  订单退款怎么处理权益：REVOKE / KEEP / GONE / MANUAL
 *   refunds.entitlement_note    给财务看的说明
 *   refunds.unused_cents        发起时算出的「还没用掉的实付」
 *   orders.refunded_cents       套餐 / 资源包订单累计已退到余额的现金；全部处理完的订单状态改成 REFUNDED
 *   subscriptions.upgrade_quota 升级当期按剩余天数折算的月度额度（S13-3，只有 BILLING_UPGRADE_QUOTA_MODE=prorated 时才写）
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = static function (string $table, string $col, callable $def): void {
            if (! Schema::hasColumn($table, $col)) {
                Schema::table($table, static function (Blueprint $t) use ($def): void {
                    $def($t);
                });
            }
        };
        $add('refunds', 'kind', fn (Blueprint $t) => $t->string('kind', 10)->default('PAYOUT'));
        $add('refunds', 'entitlement_action', fn (Blueprint $t) => $t->string('entitlement_action', 12)->nullable());
        $add('refunds', 'entitlement_note', fn (Blueprint $t) => $t->string('entitlement_note', 255)->nullable());
        $add('refunds', 'unused_cents', fn (Blueprint $t) => $t->bigInteger('unused_cents')->nullable());
        $add('subscriptions', 'upgrade_quota', fn (Blueprint $t) => $t->text('upgrade_quota')->nullable());
        $add('orders', 'refunded_cents', fn (Blueprint $t) => $t->bigInteger('refunded_cents')->default(0));
    }

    public function down(): void
    {
        // 不删列：里面记着退款事实
    }
};
