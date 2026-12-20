<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 钱：钱包（余额缓存）+ 复式流水、报价、订单、支付单、充值单、退款、调账、回调原文、审计、提醒、对账记录。
 * 金额一律 bigint 分；按量应付累计用微元（1 元 = 1,000,000，1 分 = 10,000 微元）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            // 以下三个余额只是缓存，可以由 wallet_entries 重算（billing:reconcile 会对）
            $t->bigInteger('cash_cents')->default(0);
            $t->bigInteger('gift_cents')->default(0);
            $t->bigInteger('frozen_cents')->default(0);
            // 余额续用：已记应付但还没从钱包扣的（微元，不足一分的余数也在这里结转）
            $t->bigInteger('overage_pending_micros')->default(0);
            // 已经从钱包扣掉的按量应付（微元），对账用
            $t->bigInteger('overage_settled_micros')->default(0);
            $t->timestamps();
        });

        Schema::create('wallet_txns', function (Blueprint $t): void {
            $t->id();
            $t->string('txn_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('biz_type', 32);
            $t->string('biz_no', 64)->nullable();
            $t->string('idempotency_key', 128)->unique();
            $t->bigInteger('amount_cents');
            $t->string('memo', 255)->nullable();
            $t->unsignedBigInteger('operator_user_id')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->index(['biz_type', 'biz_no']);
        });

        Schema::create('wallet_entries', function (Blueprint $t): void {
            $t->id();
            $t->string('txn_no', 40)->index();
            $t->unsignedBigInteger('company_id');
            // COMPANY_CASH / COMPANY_GIFT / COMPANY_FROZEN / PLATFORM_REVENUE / PLATFORM_CLEARING / CHANNEL_IN_TRANSIT / ADJUSTMENT
            $t->string('account', 32);
            // D = 借 / C = 贷
            $t->char('direction', 1);
            $t->bigInteger('amount_cents');
            $t->string('biz_type', 32);
            $t->timestamp('created_at')->nullable();
            $t->index(['company_id', 'account']);
        });

        Schema::create('quotes', function (Blueprint $t): void {
            $t->id();
            $t->string('quote_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('type', 16);
            $t->string('sku_code', 48)->nullable();
            $t->string('pack_code', 48)->nullable();
            $t->string('edition_code', 32)->nullable();
            $t->string('cycle', 16)->nullable();
            $t->unsignedInteger('qty')->default(1);
            $t->unsignedInteger('months')->default(0);
            $t->bigInteger('list_cents')->default(0);
            $t->bigInteger('credit_cents')->default(0);
            $t->bigInteger('payable_cents')->default(0);
            $t->json('breakdown')->nullable();
            $t->unsignedInteger('basis_revision')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t): void {
            $t->id();
            $t->string('order_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            // 一张报价只能下一张单
            $t->string('quote_no', 40)->nullable()->unique();
            $t->string('type', 16);
            $t->string('sku_code', 48)->nullable();
            $t->string('pack_code', 48)->nullable();
            $t->string('edition_code', 32)->nullable();
            $t->string('cycle', 16)->nullable();
            $t->unsignedInteger('qty')->default(1);
            $t->unsignedInteger('months')->default(0);
            $t->bigInteger('list_cents')->default(0);
            $t->bigInteger('credit_cents')->default(0);
            $t->bigInteger('payable_cents')->default(0);
            $t->bigInteger('paid_gift_cents')->default(0);
            $t->bigInteger('paid_cash_cents')->default(0);
            // PENDING / PAID / CANCELLED / CLOSED
            $t->string('status', 16)->default('PENDING');
            $t->unsignedInteger('basis_revision')->default(0);
            $t->json('breakdown')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('fulfilled_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            // 开票（D6：一期只预留字段，不开票）
            $t->string('invoice_title', 128)->nullable();
            $t->string('invoice_tax_no', 64)->nullable();
            // 税率：万分比（600 = 6%）
            $t->unsignedInteger('invoice_tax_rate_bp')->nullable();
            $t->string('invoice_status', 16)->default('NONE');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
            $t->index(['status', 'expires_at']);
        });

        Schema::create('payments', function (Blueprint $t): void {
            $t->id();
            // 商户单号，全局唯一（回调按它幂等入账）
            $t->string('pay_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            // RECHARGE / ORDER
            $t->string('biz_type', 16);
            $t->string('biz_no', 40);
            $t->string('channel', 24);
            $t->bigInteger('amount_cents');
            // PENDING / PAID / CLOSED / FAILED
            $t->string('status', 16)->default('PENDING');
            $t->string('channel_trade_no', 64)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->json('extra')->nullable();
            $t->timestamps();
            $t->index(['status', 'expires_at']);
        });

        Schema::create('recharges', function (Blueprint $t): void {
            $t->id();
            $t->string('recharge_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->bigInteger('amount_cents');
            $t->string('channel', 24);
            $t->string('pay_no', 40)->nullable();
            // PENDING（等回单）/ SUBMITTED（回单已传，等审核）/ PAID（已入账）/ REJECTED / CLOSED
            $t->string('status', 16)->default('PENDING');
            $t->string('receipt_file_id', 128)->nullable();
            $t->string('receipt_url', 500)->nullable();
            $t->string('receipt_note', 255)->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->default(0);
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });

        Schema::create('refunds', function (Blueprint $t): void {
            $t->id();
            $t->string('refund_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->bigInteger('amount_cents');
            $t->string('channel', 24);
            $t->string('recharge_no', 40)->nullable();
            // 平台填的关联订单号（只做记录：退的是钱包现金，不是撤销订单）
            $t->string('order_no', 40)->nullable();
            $t->string('reason', 255);
            // PENDING（现金已冻结）/ APPROVED / REJECTED
            $t->string('status', 16)->default('PENDING');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('reviewed_by')->default(0);
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->timestamps();
        });

        Schema::create('wallet_adjustments', function (Blueprint $t): void {
            $t->id();
            $t->string('adj_no', 40)->unique();
            $t->unsignedBigInteger('company_id')->index();
            // ADJUST（调账）/ ADMIN_CREDIT（后台入账）
            $t->string('kind', 16);
            // CASH / GIFT
            $t->string('account', 8);
            // INCREASE / DECREASE
            $t->string('direction', 8);
            $t->bigInteger('amount_cents');
            $t->string('reason', 255);
            // 后台入账的线下收款凭证说明
            $t->string('voucher', 255)->nullable();
            // 赠送金到期日：一期只记录展示，不自动扣回（见交接单「已知问题」）
            $t->timestamp('gift_expires_at')->nullable();
            $t->string('status', 16)->default('PENDING');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('reviewed_by')->default(0);
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->string('txn_no', 40)->nullable();
            $t->timestamps();
        });

        Schema::create('callback_logs', function (Blueprint $t): void {
            $t->id();
            $t->string('channel', 24);
            $t->string('pay_no', 40)->nullable()->index();
            $t->json('headers')->nullable();
            $t->longText('body')->nullable();
            $t->boolean('verified')->default(false);
            $t->string('result', 64)->default('');
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('audit_logs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('actor_user_id')->default(0);
            $t->unsignedBigInteger('actor_company_id')->default(0);
            $t->string('action', 64);
            $t->string('target_type', 48)->nullable();
            $t->string('target_id', 64)->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['target_type', 'target_id']);
        });

        Schema::create('alerts', function (Blueprint $t): void {
            $t->id();
            // null = 平台级（对账告警等）
            $t->unsignedBigInteger('company_id')->nullable()->index();
            // INFO / WARN / CRITICAL
            $t->string('level', 16)->default('INFO');
            $t->string('type', 48);
            $t->string('title', 128);
            $t->string('message', 500)->nullable();
            $t->json('data')->nullable();
            // 同一件事只提醒一次（例如「某月某计量项到 80%」「某天宽限提醒」）
            $t->string('dedupe_key', 160)->nullable()->unique();
            $t->timestamp('read_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('reconcile_runs', function (Blueprint $t): void {
            $t->id();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->boolean('ok')->default(true);
            $t->unsignedInteger('checked')->default(0);
            $t->unsignedInteger('mismatches')->default(0);
            $t->json('result')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['reconcile_runs', 'alerts', 'audit_logs', 'callback_logs', 'wallet_adjustments', 'refunds', 'recharges', 'payments', 'orders', 'quotes', 'wallet_entries', 'wallet_txns', 'wallets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
