<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MA · Catalog：类目、标签、税目、商品、版本、发布通道、SKU、组合项、状态日志、成交价记录（K10 划线价用）。
 * 字段以 M3 §9.1 为底，补 M1 §1.2 §2.2、M2 §2.5 §3.2 §5.6；撮合预留字段现在就建（§4.3）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkt_categories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('parent_id')->nullable()->index();
            $t->string('kind', 8)->default('FRONT');          // FRONT 前台（可多挂）/ BACK 后台（单挂，决定定价规则与税目）
            $t->string('code', 64)->unique();
            $t->string('name', 64);
            $t->integer('sort')->default(0);
            $t->string('icon', 255)->nullable();
            $t->text('industry_tags')->nullable();
            $t->string('tax_code', 32)->nullable();
            $t->text('admission')->nullable();                 // 类目准入（MB 用）
            $t->string('status', 16)->default('ACTIVE');
            $t->timestamps();
        });
        Schema::create('mkt_tags', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 16);                             // INDUSTRY / SCENE / PROMISE
            $t->string('name', 64);
            $t->integer('sort')->default(0);
            $t->timestamps();
            $t->unique(['kind', 'name']);
        });
        Schema::create('mkt_tax_codes', function (Blueprint $t) {
            $t->string('code', 32)->primary();
            $t->string('name', 64);
            $t->unsignedInteger('tax_rate_bp')->default(600);  // 万分比
            $t->string('goods_code', 32)->nullable();           // 税收分类编码
            $t->timestamps();
        });
        Schema::create('mkt_products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 128)->unique();                   // com.<owner>.<slug>
            $t->string('product_type', 16)->index();             // APP_SYSTEM / TEMPLATE / AI_TOOL / BUNDLE / SERVICE / ADDON
            $t->string('template_subtype', 16)->nullable();      // form / section / approval / print / dataflow / dashboard / update（ADDON）
            $t->string('bundle_kind', 16)->nullable();           // SAME_OWNER / CURATED / JOINT / SOLUTION / ADD_ON
            $t->string('service_kind', 16)->nullable();
            $t->string('title', 128);
            $t->string('subtitle', 255)->nullable();
            $t->string('icon', 255)->nullable();
            $t->longText('media')->nullable();
            $t->longText('description')->nullable();
            $t->unsignedBigInteger('owner_partner_id')->default(0)->index(); // 0 = 平台自营；> 0 = 伙伴主体 id
            $t->unsignedBigInteger('owner_company_id')->default(0)->index(); // 主人企业（权限判断用：伙伴端只看自己企业的商品）
            $t->unsignedBigInteger('seller_partner_id')->default(1);         // 经销制：平台
            $t->unsignedBigInteger('listing_role_id')->nullable();           // 以哪个伙伴身份上架（membership id）
            $t->unsignedBigInteger('lead_partner_id')->nullable();           // 组合牵头方
            $t->string('sale_mode', 16)->default('RESALE');                  // RESALE / MARKETPLACE（撮合，MS2）
            $t->string('source_type', 24)->nullable();
            $t->string('source_ref', 128)->nullable();
            $t->string('ip_consent_ref', 128)->nullable();                   // MZ8
            $t->string('status', 16)->default('DRAFT')->index();
            $t->string('prev_status', 16)->nullable();                       // LOCKED 前的状态，解锁时恢复
            $t->string('price_status', 16)->default('OK');                   // OK / NEEDS_ADJUST
            $t->unsignedBigInteger('current_version_id')->nullable();
            $t->unsignedBigInteger('back_category_id')->nullable();
            $t->string('install_mode', 8)->default('COPY');                  // COPY / MANAGED（C4）
            $t->boolean('ai_generated')->default(false);
            $t->unsignedInteger('after_sale_days')->nullable();              // 空 = 规则默认（7）
            $t->string('usage_cost_mode', 16)->nullable();
            $t->longText('depends')->nullable();                             // {features:[], products:[], target:{}, min_edition}
            $t->boolean('allow_curated')->default(false);
            $t->unsignedBigInteger('curated_floor_cents')->nullable();
            $t->boolean('allow_joint')->default(false);
            $t->timestamp('on_sale_from')->nullable();
            $t->timestamp('on_sale_to')->nullable();
            $t->timestamp('off_shelf_at')->nullable();
            $t->timestamp('first_listed_at')->nullable();
            $t->unsignedInteger('sales_count')->default(0);
            $t->longText('meta')->nullable();                                // P6 A.3.6 其余字段（MB 用）
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedInteger('cas')->default(0);
            $t->timestamps();
        });
        Schema::create('mkt_product_categories', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('category_id')->index();
            $t->primary(['product_id', 'category_id']);
        });
        Schema::create('mkt_product_tags', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('tag_id')->index();
            $t->primary(['product_id', 'tag_id']);
        });
        Schema::create('mkt_product_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->string('version', 32);
            $t->unsignedInteger('version_no')->default(1);
            $t->string('edition', 32)->nullable();               // 版本档（一个商品多个包变体）
            $t->string('package_sha256', 64)->nullable();
            $t->string('package_kind', 16)->nullable();
            $t->longText('manifest_json')->nullable();
            $t->longText('inventory_json')->nullable();
            $t->string('review_status', 16)->default('DRAFT')->index();
            $t->unsignedBigInteger('build_id')->nullable();
            $t->unsignedBigInteger('machine_report_id')->nullable();
            $t->unsignedBigInteger('smoke_report_id')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->string('key_id', 64)->nullable();
            $t->string('channel', 16)->default('stable');
            $t->boolean('is_major')->default(false);
            $t->text('changelog')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamp('yanked_at')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'version', 'edition']);
        });
        Schema::create('mkt_releases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id')->index();
            $t->string('channel', 16)->default('stable');
            $t->unsignedTinyInteger('rollout_percent')->default(100);
            $t->text('allow_company_ids')->nullable();
            $t->text('deny_company_ids')->nullable();
            $t->string('min_from_version', 32)->nullable();
            $t->string('security_level', 16)->nullable();        // null / NORMAL / SECURITY（强制安全更新）
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamps();
        });
        Schema::create('mkt_skus', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->string('sku_code', 64)->unique();
            $t->string('name', 64)->default('默认');
            $t->text('spec')->nullable();                        // {edition, seats, duration, service_tier, region}
            $t->string('pricing_mode', 16);                      // FREE / ONE_TIME / SUBSCRIPTION / PER_SEAT / FIXED_SERVICE / PER_MANDAY / MILESTONE / QUOTE
            $t->string('license_type', 16);                      // FREE / PERPETUAL / SUBSCRIPTION / TRIAL ...（C1）
            $t->string('install_mode', 8)->default('COPY');
            $t->unsignedInteger('period_months')->nullable();
            $t->unsignedInteger('seats')->nullable();
            $t->unsignedInteger('max_instances')->default(1);    // K6
            $t->text('version_policy')->nullable();
            $t->unsignedInteger('update_months')->nullable();    // 买断含更新支持月数，默认 12
            $t->unsignedInteger('trial_days')->nullable();
            $t->unsignedBigInteger('list_price_cents')->default(0);
            $t->unsignedBigInteger('original_price_cents')->nullable(); // K10：系统按近 30 天最低成交价算，不收前端值
            $t->unsignedInteger('min_qty')->default(1);
            $t->unsignedInteger('max_qty')->default(1);
            $t->string('edition', 32)->nullable();
            $t->text('milestones')->nullable();                  // 服务：[{no, name, pct}]
            $t->text('regions')->nullable();
            $t->string('status', 16)->default('ACTIVE');         // ACTIVE / DISABLED
            $t->unsignedBigInteger('private_company_id')->nullable()->index(); // 询价专属 SKU（MS2）
            $t->string('source_ref', 128)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('mkt_bundle_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bundle_product_id')->index();
            $t->unsignedBigInteger('child_product_id')->index();
            $t->unsignedBigInteger('child_sku_id');
            $t->unsignedInteger('qty')->default(1);
            $t->boolean('required')->default(true);
            $t->boolean('is_core')->default(false);
            $t->integer('sort')->default(0);
            $t->string('version_policy', 16)->default('FOLLOW_LATEST'); // FOLLOW_LATEST / PINNED
            $t->unsignedBigInteger('pinned_version_id')->nullable();
            $t->string('version_range', 64)->nullable();
            $t->text('install_after')->nullable();               // 子商品 id 列表
            $t->text('target_json')->nullable();
            $t->string('alloc_mode', 16)->default('BY_LIST_PRICE'); // BY_LIST_PRICE / FIXED
            $t->unsignedBigInteger('alloc_fixed_cents')->nullable();
            $t->unsignedBigInteger('alloc_floor_cents')->nullable();
            $t->unsignedBigInteger('addon_price_cents')->nullable(); // 搭配购的搭配价
            $t->string('partner_confirm_status', 16)->default('CONFIRMED');
            $t->timestamps();
            $t->unique(['bundle_product_id', 'child_product_id']);
        });
        Schema::create('mkt_product_status_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('version_id')->nullable();
            $t->string('from', 16)->nullable();
            $t->string('to', 16);
            $t->string('reason', 500)->nullable();
            $t->unsignedBigInteger('operator_id')->nullable();
            $t->text('ctx')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkt_deal_prices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sku_id')->index();
            $t->unsignedBigInteger('price_cents');
            $t->string('order_no', 32);
            $t->timestamp('dealt_at')->index();
            $t->unique(['sku_id', 'order_no']);
        });
    }

    public function down(): void
    {
        foreach (['mkt_deal_prices', 'mkt_product_status_log', 'mkt_bundle_items', 'mkt_skus', 'mkt_releases', 'mkt_product_versions', 'mkt_product_tags', 'mkt_product_categories', 'mkt_products', 'mkt_tax_codes', 'mkt_tags', 'mkt_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
