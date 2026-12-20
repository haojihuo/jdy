<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 目录：版本、版本配额（带版本号，只增不改）、计量项（含功能开关）、价格（SKU）、资源包。
 * 种子数据见 database/seeders/CatalogSeeder.php（契约 §3、§4）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('editions', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name', 64);
            // 版本高低：FREE=0 < BASIC=1 < PRO=2 < FLAGSHIP=3；INTERNAL=99（不参与升降级）
            $t->unsignedInteger('rank')->default(0);
            $t->boolean('sellable')->default(false);
            $t->boolean('trial_allowed')->default(false);
            // 当前配额模板版本号：平台改配额时 +1 并写一套新的 edition_quotas，已售订阅仍按它买时的版本号取
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('upstream_plan_id')->nullable();
            $t->unsignedTinyInteger('status')->default(1);
            $t->integer('sort')->default(0);
            $t->string('description', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('edition_quotas', function (Blueprint $t): void {
            $t->id();
            $t->string('edition_code', 32);
            $t->unsignedInteger('version');
            $t->string('meter_key', 48);
            // -1 = 不限；FEATURE 类为 0 / 1
            $t->bigInteger('limit_value');
            $t->timestamps();
            $t->unique(['edition_code', 'version', 'meter_key']);
        });

        Schema::create('meters', function (Blueprint $t): void {
            $t->id();
            $t->string('key', 48)->unique();
            $t->string('name', 64);
            // STOCK / FLOW / CAP / RATE / FEATURE
            $t->string('type', 16);
            $t->string('unit', 16)->default('');
            // 超额单价 / 平台单位成本：微元（1 元 = 1,000,000），可以表示小数分
            $t->bigInteger('unit_price_micros')->default(0);
            $t->bigInteger('unit_cost_micros')->default(0);
            $t->boolean('enforce')->default(true);
            // 越小越好（df_min_schedule_minutes）：检查方向相反
            $t->boolean('reverse')->default(false);
            $t->string('executors', 255)->default('');
            $t->string('route_hint', 255)->nullable();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('skus', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('edition_code', 32);
            // MONTH / YEAR
            $t->string('cycle', 16);
            $t->unsignedInteger('months');
            $t->bigInteger('price_cents');
            $t->unsignedTinyInteger('status')->default(1);
            $t->timestamps();
            $t->unique(['edition_code', 'cycle']);
        });

        Schema::create('packs', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 48)->unique();
            $t->string('name', 64);
            $t->string('meter_key', 48);
            $t->bigInteger('amount');
            $t->bigInteger('price_cents');
            // PLAN = 跟随主套餐剩余期；12M = 12 个月（算力点包）
            $t->string('validity', 8)->default('PLAN');
            // 当前版本至少要到这个 rank 才能买（BASIC = 1）
            $t->unsignedInteger('min_edition_rank')->default(1);
            $t->unsignedTinyInteger('status')->default(1);
            $t->integer('sort')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['packs', 'skus', 'meters', 'edition_quotas', 'editions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
