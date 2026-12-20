<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MA · Promo（mkc_）：限时折扣、组合优惠活动、优惠券 / 满减 / 加价购的数据与计算，券成本承担方（平台券不影响伙伴结算基数，伙伴券从伙伴分摊额扣）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkc_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('kind', 24)->index();                     // FLASH_SALE / BUNDLE_DEAL / COUPON / FULL_REDUCTION / ADD_ON_PURCHASE
            $t->string('name', 128);
            $t->string('bearer', 16)->default('PLATFORM');       // PLATFORM / PARTNER
            $t->unsignedBigInteger('partner_id')->nullable();     // 伙伴活动的伙伴主体
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->string('status', 16)->default('DRAFT')->index(); // DRAFT / ACTIVE / ENDED / CANCELLED
            $t->longText('rules')->nullable();                   // 券：{type:AMOUNT|PERCENT, value, threshold_cents, max_off_cents, scope:{product_ids, category_ids, owner_partner_id}, per_company_limit, total, valid_days}
            $t->unsignedBigInteger('budget_cents')->nullable();
            $t->unsignedBigInteger('used_cents')->default(0);
            $t->unsignedInteger('issued')->default(0);
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mkc_campaign_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('sku_id')->index();
            $t->unsignedBigInteger('promo_price_cents')->nullable();
            $t->unsignedInteger('stock')->nullable();
            $t->unsignedInteger('sold')->default(0);
            $t->timestamps();
            $t->unique(['campaign_id', 'sku_id']);
        });
        Schema::create('mkc_coupons', function (Blueprint $t) {
            $t->id();
            $t->string('coupon_no', 32)->unique();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('claimed_by')->default(0);
            $t->string('status', 16)->default('UNUSED')->index(); // UNUSED / LOCKED / USED / EXPIRED / REVOKED
            $t->timestamp('valid_from')->nullable();
            $t->timestamp('valid_to')->nullable();
            $t->string('order_no', 32)->nullable()->index();
            $t->unsignedBigInteger('off_cents')->default(0);
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkc_usages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->string('order_no', 32)->index();
            $t->unsignedBigInteger('coupon_id')->nullable();
            $t->unsignedInteger('line_no')->nullable();
            $t->unsignedBigInteger('off_cents');
            $t->string('bearer', 16);
            $t->string('status', 16)->default('LOCKED');          // LOCKED（待支付）/ USED / RELEASED
            $t->timestamps();
            $t->unique(['campaign_id', 'order_no', 'line_no']);
        });
    }

    public function down(): void
    {
        foreach (['mkc_usages', 'mkc_coupons', 'mkc_campaign_items', 'mkc_campaigns'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
