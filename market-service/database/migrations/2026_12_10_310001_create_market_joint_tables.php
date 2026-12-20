<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · Joint：联合组合 / 跨伙伴软服一体的协议（M2 §3.2）。一条协议对应一个组合商品；一方一行（按组合子项），
 * 份额万分比合计 10000，每方声明自己的最低到手；所有方同意（记 IP / 用户 / 时间）才能提审；任一方退出 → 组合暂停 14 天，期满未替换下架。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkj_agreements', function (Blueprint $t) {
            $t->id();
            $t->string('agreement_no', 32)->unique();
            $t->unsignedBigInteger('bundle_product_id')->index();
            $t->string('kind', 16);                                   // JOINT / SOLUTION
            $t->unsignedBigInteger('lead_partner_id')->index();
            $t->unsignedBigInteger('lead_company_id');
            $t->string('status', 20)->index();                        // DRAFT / PENDING_CONSENT / ACTIVE / REJECTED / PAUSED / TERMINATED
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('price_cents')->default(0);        // 提交时组合的标价（份额折算基准）
            $t->text('terms')->nullable();                            // 售后责任划分、退款规则（文本）
            $t->timestamp('active_at')->nullable();
            $t->timestamp('paused_at')->nullable();
            $t->timestamp('pause_until')->nullable()->index();
            $t->string('end_reason', 500)->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
        Schema::create('mkj_parties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agreement_id')->index();
            $t->unsignedBigInteger('bundle_item_id');
            $t->unsignedBigInteger('child_product_id');
            $t->unsignedBigInteger('partner_subject_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedInteger('share_bp');
            $t->unsignedBigInteger('min_net_cents')->default(0);
            $t->unsignedBigInteger('alloc_cents')->default(0);
            $t->text('after_sale_duty')->nullable();
            $t->string('consent', 16)->default('PENDING');            // PENDING / AGREED / DECLINED / EXITED
            $t->unsignedInteger('consent_revision')->nullable();
            $t->unsignedBigInteger('consent_user_id')->nullable();
            $t->string('consent_ip', 64)->nullable();
            $t->timestamp('consent_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
            $t->unique(['agreement_id', 'child_product_id']);
        });
        Schema::create('mkj_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agreement_id')->index();
            $t->string('action', 24);
            $t->unsignedBigInteger('partner_subject_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('ip', 64)->nullable();
            $t->text('note')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['mkj_logs', 'mkj_parties', 'mkj_agreements'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
