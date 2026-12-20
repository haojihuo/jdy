<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MS2 · Promotion：付费推广位（C11：billing MARKET_PROMO，伙伴企业付）。
 * 位置（PromotionSeeder 预置）× 日期排期；加权上限 15%、每页最多 3 个，前端标「推广」（MB 排序时调 PromotedListings）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkm_slots', function (Blueprint $t) {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 64);
            $t->string('placement', 32)->index();                 // search / category / home / detail_related（MB 调 boosts 时传）
            $t->unsignedBigInteger('price_per_day_cents');
            $t->unsignedInteger('boost_bp');                      // ≤ 1500
            $t->unsignedInteger('capacity')->default(3);          // 同一天同一位置最多几个
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });
        Schema::create('mkm_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('campaign_no', 32)->unique();              // MP… = billing MARKET_PROMO 的 market_order_no
            $t->unsignedBigInteger('partner_subject_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('slot_id');
            $t->string('placement', 32)->index();
            $t->date('start_date');
            $t->date('end_date');                                 // 含当天
            $t->unsignedInteger('days');
            $t->unsignedInteger('boost_bp');
            $t->unsignedBigInteger('amount_cents');
            $t->string('billing_order_no', 64)->nullable();
            $t->string('status', 16)->index();                    // PENDING_PAY / IN_REVIEW / APPROVED / RUNNING / ENDED / CANCELLED / REJECTED
            $t->timestamp('pay_expires_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->unsignedBigInteger('refund_cents')->default(0);
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mkm_campaigns');
        Schema::dropIfExists('mkm_slots');
    }
};
