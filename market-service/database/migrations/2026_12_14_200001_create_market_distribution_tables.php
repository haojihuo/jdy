<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 官网 Q4 · 商品分销（product/29 J6；接口见 product/site-handoff/Q4-分销接口.md）。
 *   mkt_order_lines 只加列：distributor_partner_id / distributor_company_id / dist_rate_bp（下单时比例快照）/ dist_link_id / dist_clicked_at
 *   新表：mkt_dist_settings（卖家分销设置）、mkt_dist_setting_logs、mkt_dist_links（分销链接）、mkt_dist_clicks、mkt_dist_attributions（30 天最后点击归因）
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mkt_order_lines')) {
            Schema::table('mkt_order_lines', function (Blueprint $t): void {
                if (! Schema::hasColumn('mkt_order_lines', 'distributor_partner_id')) {
                    $t->unsignedBigInteger('distributor_partner_id')->nullable()->index();
                }
                if (! Schema::hasColumn('mkt_order_lines', 'distributor_company_id')) {
                    $t->unsignedBigInteger('distributor_company_id')->nullable();
                }
                if (! Schema::hasColumn('mkt_order_lines', 'dist_rate_bp')) {
                    $t->unsignedInteger('dist_rate_bp')->nullable();
                }
                if (! Schema::hasColumn('mkt_order_lines', 'dist_link_id')) {
                    $t->unsignedBigInteger('dist_link_id')->nullable()->index();
                }
                if (! Schema::hasColumn('mkt_order_lines', 'dist_clicked_at')) {
                    $t->timestamp('dist_clicked_at')->nullable();
                }
            });
        }
        if (! Schema::hasTable('mkt_dist_settings')) {
            Schema::create('mkt_dist_settings', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('product_id')->unique();
                $t->unsignedBigInteger('owner_partner_id')->index();
                $t->unsignedTinyInteger('rate_pct')->default(0);          // 0–30 整数百分比
                $t->boolean('enabled')->default(false);
                $t->unsignedBigInteger('updated_by')->default(0);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('mkt_dist_setting_logs')) {
            Schema::create('mkt_dist_setting_logs', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('product_id')->index();
                $t->unsignedBigInteger('owner_partner_id');
                $t->unsignedTinyInteger('from_pct')->nullable();
                $t->boolean('from_enabled')->nullable();
                $t->unsignedTinyInteger('to_pct');
                $t->boolean('to_enabled');
                $t->unsignedBigInteger('operator_id')->default(0);
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('mkt_dist_links')) {
            Schema::create('mkt_dist_links', function (Blueprint $t): void {
                $t->id();
                $t->string('code', 24)->unique();
                $t->unsignedBigInteger('distributor_partner_id');
                $t->unsignedBigInteger('distributor_company_id')->default(0);
                $t->unsignedBigInteger('product_id')->index();
                $t->string('status', 16)->default('ACTIVE');              // ACTIVE / DISABLED
                $t->string('disable_reason', 255)->nullable();
                $t->unsignedBigInteger('clicks')->default(0);
                $t->timestamp('last_click_at')->nullable();
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamps();
                $t->unique(['distributor_partner_id', 'product_id']);
            });
        }
        if (! Schema::hasTable('mkt_dist_clicks')) {
            Schema::create('mkt_dist_clicks', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('link_id')->index();
                $t->unsignedBigInteger('company_id')->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('visitor_hash', 64)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['link_id', 'visitor_hash', 'created_at']);
            });
        }
        if (! Schema::hasTable('mkt_dist_attributions')) {
            Schema::create('mkt_dist_attributions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('product_id');
                $t->unsignedBigInteger('link_id');
                $t->unsignedBigInteger('distributor_partner_id')->index();
                $t->unsignedBigInteger('user_id')->default(0);
                $t->string('via', 16)->default('LOGIN');                  // LOGIN（登录后点击）/ COOKIE（未登录签名令牌换来）
                $t->timestamp('clicked_at');
                $t->timestamp('expires_at');
                $t->timestamps();
                $t->unique(['company_id', 'product_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['mkt_dist_attributions', 'mkt_dist_clicks', 'mkt_dist_links', 'mkt_dist_setting_logs', 'mkt_dist_settings'] as $t) {
            Schema::dropIfExists($t);
        }
        if (Schema::hasTable('mkt_order_lines')) {
            foreach (['distributor_partner_id', 'distributor_company_id', 'dist_rate_bp', 'dist_link_id', 'dist_clicked_at'] as $c) {
                if (Schema::hasColumn('mkt_order_lines', $c)) {
                    Schema::table('mkt_order_lines', fn (Blueprint $t) => $t->dropColumn($c));
                }
            }
        }
    }
};
