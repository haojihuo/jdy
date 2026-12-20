<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 官网 Q4 · 商品分销佣金（product/29 J6；接口见 product/site-handoff/Q4-分销接口.md）。只加列，不改既有列：
 *   market_order_lines   distributor_partner_id / distributor_company_id / dist_rate_bp（market 下单时快照的分销人与比例）、
 *                        product_kind（TEMPLATE:site_theme 等，平台官方主题 / 区块记 OFFICIAL_SITE_THEME 用）
 *   commission_sources   subject_id / partner_company_id / rate_bp（DISTRIBUTION 来源的分销人与比例快照；推荐分佣来源不用这三列）
 * 卖家代扣行复用 partner_settlement_items（item_type = DIST_DEDUCT），不用新表。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('market_order_lines')) {
            Schema::table('market_order_lines', function (Blueprint $t): void {
                if (! Schema::hasColumn('market_order_lines', 'distributor_partner_id')) {
                    $t->unsignedBigInteger('distributor_partner_id')->nullable();
                }
                if (! Schema::hasColumn('market_order_lines', 'distributor_company_id')) {
                    $t->unsignedBigInteger('distributor_company_id')->nullable();
                }
                if (! Schema::hasColumn('market_order_lines', 'dist_rate_bp')) {
                    $t->unsignedInteger('dist_rate_bp')->nullable();
                }
                if (! Schema::hasColumn('market_order_lines', 'product_kind')) {
                    $t->string('product_kind', 40)->nullable();
                }
            });
        }
        if (Schema::hasTable('commission_sources')) {
            Schema::table('commission_sources', function (Blueprint $t): void {
                if (! Schema::hasColumn('commission_sources', 'subject_id')) {
                    $t->unsignedBigInteger('subject_id')->nullable();
                }
                if (! Schema::hasColumn('commission_sources', 'partner_company_id')) {
                    $t->unsignedBigInteger('partner_company_id')->nullable();
                }
                if (! Schema::hasColumn('commission_sources', 'rate_bp')) {
                    $t->unsignedInteger('rate_bp')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['market_order_lines' => ['distributor_partner_id', 'distributor_company_id', 'dist_rate_bp', 'product_kind'],
            'commission_sources' => ['subject_id', 'partner_company_id', 'rate_bp']] as $table => $cols) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($cols as $c) {
                if (Schema::hasColumn($table, $c)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
                }
            }
        }
    }
};
