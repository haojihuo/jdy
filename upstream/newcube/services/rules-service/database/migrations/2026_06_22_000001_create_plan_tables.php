<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 套餐配置三张表（rules-service 库 newcube_rules）。
 *
 *
 * 仅建套餐表（不跑框架 users/cache/jobs 迁移时）：
 *   php artisan migrate --path=database/migrations/2026_06_12_000001_create_plan_tables.php --force
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code', 64)->comment('套餐编码（MVP 不强制唯一）');
            $table->string('name', 100)->comment('套餐名称');
            $table->string('customer_type', 32)->default('paid')->comment('客户类型：trial/freeVerified/paid/vip');
            $table->string('plan_type', 16)->default('account')->comment('套餐类型：account 账号 / product 产品（二期）');
            $table->string('charge_mode', 16)->default('free')->comment('套餐性质：free 免费 / paid 收费');
            $table->string('price_type', 32)->default('免费')->comment('价格类型：免费/一次性费用/按月/按年/自定义周期/架上产品费用/线下报价');
            $table->decimal('price', 12, 2)->default(0)->comment('标准价格（元）');
            $table->decimal('discount_price', 12, 2)->default(0)->comment('折扣价（元）');
            $table->integer('default_days')->default(0)->comment('默认使用天数');
            $table->integer('grace_days')->default(0)->comment('宽限天数');
            $table->tinyInteger('status')->default(1)->comment('状态：0 停用 / 1 启用');
            $table->tinyInteger('confirmed')->default(0)->comment('是否已确认生效：0 待生效 / 1 已生效');
            $table->tinyInteger('default_plan')->default(0)->comment('是否系统内置套餐：0 否 / 1 是（不可删除）');
            $table->integer('sort_order')->default(99)->comment('套餐排序，升序展示');
            $table->string('description', 500)->nullable()->comment('套餐说明（运营备注）');
            $table->json('extra_json')->nullable()->comment('二期留口字段');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人用户ID');
            $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人用户ID');
            $table->timestamps();
            $table->softDeletes();

            $table->index('code', 'idx_plans_code');
            $table->index('status', 'idx_plans_status');
            $table->index('confirmed', 'idx_plans_confirmed');
            $table->index('customer_type', 'idx_plans_customer_type');
            $table->index('sort_order', 'idx_plans_sort_order');

            $table->comment('套餐主表');
        });

        Schema::create('plan_quotas', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('plan_id')->comment('套餐ID（plans.id）');
            $table->string('quota_key', 64)->comment('限额项编码：max_admins / max_cube_systems 等');
            $table->bigInteger('quota_value')->default(0)->comment('限额值（统一存数字，0 表示禁用）');
            $table->timestamps();

            $table->unique(['plan_id', 'quota_key'], 'uk_plan_quotas_plan_key');
            $table->index('quota_key', 'idx_plan_quotas_quota_key');

            $table->comment('套餐限额表');
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('plan_id')->comment('套餐ID（plans.id）');
            $table->string('feature_key', 64)->comment('模块编码：approvalFlow / apiAccess 等');
            $table->tinyInteger('enabled')->default(0)->comment('是否开启：0 关 / 1 开');
            $table->json('config_json')->nullable()->comment('复杂配置预留');
            $table->timestamps();

            $table->unique(['plan_id', 'feature_key'], 'uk_plan_features_plan_key');
            $table->index('feature_key', 'idx_plan_features_feature_key');

            $table->comment('套餐模块开关表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('plan_quotas');
        Schema::dropIfExists('plans');
    }
};
