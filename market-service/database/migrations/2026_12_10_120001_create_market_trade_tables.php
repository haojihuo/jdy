<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MA · Trade：确认单令牌、订单与订单行（价格快照、组合展开、凑单抵扣、撮合预留字段）、订单快照、日志、采购申请、采购清单。
 * 订单行字段照契约 §4.3；撮合预留 settle_mode / seller_partner_id / payee_id / invoice_issuer_id 固定 RESALE / 1 / PLATFORM / 1。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkt_checkout_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('token_hash', 64)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->longText('quote');
            $t->string('quote_hash', 64);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->string('order_no', 32)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkt_orders', function (Blueprint $t) {
            $t->id();
            $t->string('order_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('requester_user_id')->nullable(); // 采购申请人（财务代付时）
            $t->string('kind', 16)->default('NEW');                  // NEW / RENEW / ADDON / GIFT / TRIAL
            $t->string('billing_type', 16)->nullable();              // MARKET / MARKET_RENEW / MARKET_ADDON
            $t->string('billing_order_no', 64)->nullable()->index();
            $t->string('status', 24)->index();                       // PENDING_PAY / TRANSFER_REVIEW / PAID / FULFILLING / PARTIAL / DELIVERED / COMPLETED / CLOSED / REFUNDED
            $t->string('title', 255);
            $t->unsignedBigInteger('list_cents')->default(0);
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('owned_deduct_cents')->default(0);
            $t->unsignedBigInteger('coupon_cents')->default(0);
            $t->unsignedBigInteger('subsidy_cents')->default(0);
            $t->unsignedBigInteger('pay_cents')->default(0);
            $t->unsignedBigInteger('paid_cents')->default(0);
            $t->unsignedBigInteger('refunded_cents')->default(0);
            $t->longText('target')->nullable();
            $t->longText('invoice')->nullable();
            $t->longText('promos')->nullable();
            $t->unsignedBigInteger('purchase_request_id')->nullable();
            $t->unsignedBigInteger('cart_id')->nullable();
            $t->unsignedBigInteger('renew_license_id')->nullable();
            $t->boolean('install_now')->default(false);
            $t->string('pay_channel', 16)->nullable();
            $t->timestamp('pay_deadline_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('close_reason', 255)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->string('quote_hash', 64)->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
        Schema::create('mkt_order_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->index();
            $t->string('order_no', 32)->index();
            $t->unsignedInteger('line_no');
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('sku_id');
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('product_type', 16);
            $t->string('title', 128)->nullable();
            $t->string('fulfill_type', 16);                          // INSTALL / ENTITLE / SERVICE
            $t->string('bundle_group', 16)->nullable();
            $t->unsignedBigInteger('bundle_product_id')->nullable();
            $t->unsignedInteger('depends_on_line_no')->nullable();
            $t->boolean('is_core')->default(false);
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index();
            $t->unsignedBigInteger('listing_role_id')->nullable();
            $t->unsignedInteger('qty')->default(1);
            $t->unsignedBigInteger('list_price_cents')->default(0);
            $t->unsignedBigInteger('promo_price_cents')->default(0);
            $t->unsignedBigInteger('alloc_cents')->default(0);
            $t->unsignedBigInteger('owned_deduct_cents')->default(0);
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->string('discount_bearer', 16)->default('PARTNER');    // PLATFORM / PARTNER
            $t->unsignedBigInteger('subsidy_cents')->default(0);
            $t->unsignedBigInteger('coupon_cents')->default(0);
            $t->unsignedBigInteger('platform_borne_cents')->default(0); // 平台出的优惠 + 补贴：不影响伙伴结算基数
            $t->unsignedBigInteger('pay_cents')->default(0);
            $t->unsignedBigInteger('refunded_cents')->default(0);
            $t->unsignedInteger('commission_bp')->default(0);
            $t->unsignedBigInteger('partner_net_cents')->default(0);
            $t->string('tax_code', 32)->nullable();
            $t->string('pricing_snapshot_id', 64)->nullable();
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->unsignedBigInteger('owned_license_id')->nullable();
            $t->string('status', 24)->index();                       // 见 OrderLines::STATES
            $t->unsignedBigInteger('license_id')->nullable()->index();
            $t->string('task_id', 64)->nullable();
            $t->string('installation_id', 64)->nullable();
            // 撮合预留（契约 §4.3 / M2 §5.6）
            $t->string('settle_mode', 16)->default('RESALE');
            $t->unsignedBigInteger('seller_partner_id')->default(1);
            $t->string('payee_id', 32)->default('PLATFORM');
            $t->unsignedBigInteger('invoice_issuer_id')->default(1);
            $t->unsignedInteger('after_sale_days')->default(7);
            $t->boolean('aftersale_open')->default(false);
            $t->unsignedInteger('retry_count')->default(0);
            $t->timestamp('next_retry_at')->nullable();
            $t->timestamp('failed_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('installed_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('settle_pushed_at')->nullable();
            $t->unsignedBigInteger('obligation_id')->nullable();
            $t->unsignedInteger('period_months')->nullable();
            $t->unsignedInteger('seats')->nullable();
            $t->longText('meta')->nullable();
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
            $t->unique(['order_id', 'line_no']);
        });
        Schema::create('mkt_order_snapshots', function (Blueprint $t) {
            $t->id();
            $t->string('order_no', 32)->unique();
            $t->unsignedBigInteger('company_id');
            $t->longText('lines_json');
            $t->longText('quote_json');
            $t->timestamps();
        });
        Schema::create('mkt_order_logs', function (Blueprint $t) {
            $t->id();
            $t->string('order_no', 32)->index();
            $t->unsignedInteger('line_no')->nullable();
            $t->string('from', 24)->nullable();
            $t->string('to', 24);
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('operator_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        // 退款单（市场侧）：一次退款请求 = 一行，refund_key 幂等；billing 回调按 refund_key 回来时照这里的计划改行、收授权
        Schema::create('mkt_refunds', function (Blueprint $t) {
            $t->id();
            $t->string('refund_key', 64)->unique();
            $t->string('order_no', 32)->index();
            $t->unsignedBigInteger('company_id');
            $t->string('source', 16);                                // AFTERSALE / COMPENSATION / AUTO / ADMIN
            $t->unsignedBigInteger('source_id')->nullable();
            $t->longText('lines');                                   // [{line_no, amount_cents, revoke(bool), uninstall(bool)}]
            $t->unsignedBigInteger('amount_cents');
            $t->string('reason', 255);
            $t->string('responsible', 16)->default('PARTNER');       // PARTNER / PLATFORM（平台 / 安装器原因不冲伙伴）
            $t->string('status', 16)->default('PENDING')->index();   // PENDING（未提交 billing）/ SUBMITTED / PROCESSING / SUCCESS / FAILED / REJECTED
            $t->string('billing_refund_no', 64)->nullable();
            $t->unsignedBigInteger('operator_id')->default(0);
            $t->unsignedBigInteger('approver_id')->nullable();          // market 侧已两人审核时的审批人（传给 billing 直接执行）
            $t->text('error')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_purchase_requests', function (Blueprint $t) {
            $t->id();
            $t->string('pr_no', 32)->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->longText('items');                                   // [{sku_id, qty, bundle_options?}]
            $t->text('purpose')->nullable();
            $t->string('status', 16)->default('PENDING')->index();   // PENDING / APPROVED / ORDERED / REJECTED / EXPIRED / CANCELLED
            $t->unsignedBigInteger('handler_user_id')->nullable();
            $t->string('handle_note', 255)->nullable();
            $t->string('order_no', 32)->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::create('mkt_carts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
            $t->unique(['company_id', 'user_id']);
        });
        Schema::create('mkt_cart_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cart_id')->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('sku_id');
            $t->unsignedInteger('qty')->default(1);
            $t->text('bundle_options')->nullable();
            $t->boolean('selected')->default(true);
            $t->timestamps();
            $t->unique(['cart_id', 'sku_id']);
        });
    }

    public function down(): void
    {
        foreach (['mkt_cart_items', 'mkt_carts', 'mkt_purchase_requests', 'mkt_refunds', 'mkt_order_logs', 'mkt_order_snapshots', 'mkt_order_lines', 'mkt_orders', 'mkt_checkout_tokens'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
