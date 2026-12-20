<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Q5：企业领取 / 购买的主题与区块（契约 product/29 J4）。由 SiteMarketServiceProvider::loadMigrationsFrom 带进 migrate，
 * 不放 database/migrations（那是 S1 的目录）。时间戳段 2026_12_14_5xxxxx，表名前缀 site_market_。
 *
 * 一行 = 一家企业 × 一个主题 / 区块：授权快照（market License 的镜像，market 问不到时 fail-closed 用它）+ 是否放进编辑器「添加区块」列表。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_market_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('kind', 16);                       // theme / section
            $t->string('item_key', 64);                   // 主题键 / 区块类型键（渲染器里的键）
            $t->string('product_code', 64)->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('license_id')->nullable();
            $t->string('owner', 40)->default('platform'); // platform / partner:<id>
            $t->string('title', 120)->default('');
            $t->string('version', 32)->default('');
            $t->string('license_state', 16)->default('NONE'); // ACTIVE / EXPIRED / REVOKED / SUSPENDED / NONE
            $t->timestamp('license_expires_at')->nullable();
            $t->boolean('in_editor')->default(false);
            $t->timestamp('applied_at')->nullable();
            $t->unsignedBigInteger('applied_by')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'kind', 'item_key']);
            $t->index(['company_id', 'in_editor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_market_items');
    }
};
