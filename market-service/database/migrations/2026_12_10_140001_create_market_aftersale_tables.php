<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MA · AfterSale（mka_）：售后单（M1 §5.6 状态机）、日志、先行赔付（K5；契约写 mkt_compensations，按 §4.3 模块前缀改 mka_） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mka_after_sales', function (Blueprint $t) {
            $t->id();
            $t->string('as_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('order_no', 32)->index();
            $t->string('kind', 24);                               // UNUSED_REFUND / QUALITY / MANAGED_NO_REASON / BUNDLE_PARTIAL / SUB_CANCEL / INSTALL_FAILED / PLATFORM
            $t->text('line_nos');
            $t->text('reason')->nullable();
            $t->text('evidence')->nullable();
            $t->string('status', 24)->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->unsignedBigInteger('owner_company_id')->default(0)->index();
            $t->unsignedBigInteger('request_cents')->default(0);
            $t->unsignedBigInteger('refund_cents')->default(0);
            $t->text('refund_lines')->nullable();                 // [{line_no, amount_cents}]
            $t->string('responsible', 16)->default('PARTNER');    // PARTNER / PLATFORM / NONE
            $t->timestamp('partner_deadline_at')->nullable();
            $t->timestamp('buyer_deadline_at')->nullable();
            $t->unsignedInteger('repair_count')->default(0);
            $t->text('partner_reply')->nullable();
            $t->text('arbitration')->nullable();
            $t->string('refund_key', 64)->nullable()->unique();
            $t->string('billing_refund_no', 64)->nullable();
            $t->string('close_reason', 255)->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
        Schema::create('mka_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('after_sale_id')->index();
            $t->string('from', 24)->nullable();
            $t->string('to', 24);
            $t->string('actor', 16);                              // BUYER / PARTNER / PLATFORM / SYSTEM / BILLING
            $t->unsignedBigInteger('actor_id')->default(0);
            $t->text('note')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mka_compensations', function (Blueprint $t) {
            $t->id();
            $t->string('comp_no', 32)->unique();
            $t->unsignedBigInteger('after_sale_id')->nullable()->index();
            $t->string('order_no', 32)->index();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('owner_partner_id')->default(0);
            $t->unsignedBigInteger('amount_cents');
            $t->string('reason', 500);
            $t->string('status', 16)->default('PENDING_REVIEW');  // PENDING_REVIEW / PAYING / PAID / RECOVERING / RECOVERED / REJECTED
            $t->unsignedBigInteger('review_id')->nullable();
            $t->string('refund_key', 64)->nullable()->unique();
            $t->string('billing_refund_no', 64)->nullable();
            $t->text('recovery')->nullable();                     // 追偿顺序 K5：待结算款 → 保证金 → 应付平台款 → 违约账单（MH 冲回）
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['mka_compensations', 'mka_logs', 'mka_after_sales'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
