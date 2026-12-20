<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MB · Pricing（M2 §4 定价规则引擎）。
 *   mkp_fields             字段注册表的落库镜像（只给页面展示与运营查阅；语义以代码 FieldRegistry 为准，种子每次覆盖）
 *   mkp_price_rules        规则：每次发布一个不可变版本（code + version 唯一）；状态 DRAFT → PENDING_APPROVAL → SCHEDULED / ACTIVE → RETIRED
 *   mkp_pricing_snapshots  下单时用到的已解析策略（按内容哈希去重，订单行 pricing_snapshot_id 指向它，结算按快照不追溯）
 *   mkp_price_changes      伙伴改价日志（改价频率、涨价冷却、价格稳定性指标都靠它）
 *   mkp_adjust_states      规则变更导致越界的商品：宽限期起点；满期未改 → PAUSED
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mkp_fields', function (Blueprint $t) {
            $t->string('code', 48)->primary();
            $t->string('grp', 2);
            $t->string('name', 64);
            $t->string('type', 12);
            $t->string('merge', 2);
            $t->text('layers');
            $t->timestamps();
        });
        Schema::create('mkp_price_rules', function (Blueprint $t) {
            $t->id();
            $t->string('code', 48);
            $t->unsignedInteger('version')->default(1);
            $t->string('name', 128);
            $t->string('layer', 4)->index();
            $t->string('status', 20)->default('DRAFT')->index();
            $t->text('scope')->nullable();
            $t->longText('constraints');
            $t->integer('priority')->default(0);
            $t->timestamp('effective_from')->nullable();
            $t->timestamp('effective_to')->nullable();
            $t->unsignedInteger('grace_days')->nullable();
            $t->string('reason', 500)->nullable();
            $t->string('change_ticket', 64)->nullable();
            $t->unsignedBigInteger('dual_review_id')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->unique(['code', 'version']);
        });
        Schema::create('mkp_pricing_snapshots', function (Blueprint $t) {
            $t->string('snapshot_id', 40)->primary();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('owner_partner_id')->default(0);
            $t->longText('policy');
            $t->text('rules')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('mkp_price_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->unsignedBigInteger('sku_id')->index();
            $t->unsignedBigInteger('old_cents');
            $t->unsignedBigInteger('new_cents');
            $t->string('kind', 12)->default('LIST');     // LIST / PROMO
            $t->unsignedBigInteger('operator_id')->default(0);
            $t->timestamp('created_at')->nullable()->index();
        });
        Schema::create('mkp_adjust_states', function (Blueprint $t) {
            $t->unsignedBigInteger('product_id')->primary();
            $t->timestamp('since');
            $t->unsignedInteger('grace_days')->default(14);
            $t->boolean('paused_by_price')->default(false);
            $t->text('errors')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['mkp_adjust_states', 'mkp_price_changes', 'mkp_pricing_snapshots', 'mkp_price_rules', 'mkp_fields'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
